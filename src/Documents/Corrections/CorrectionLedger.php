<?php

namespace Elcreator\aFina\Documents\Corrections;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Where packages and managers record what corrections do to issued documents and how they were settled. Optional: a
 * package that never calls it keeps working, and its correcting documents are still counted from their totals.
 *
 * A correction is checked under the original's row lock against what is left per tax treatment, per line whose
 * original amounts are known, and in total, so two workers can never credit more than was issued between them. A
 * package reserves a correction before asking the issuer (reserve()) and confirms it once issued (record()); one that
 * cannot issue it says so (block()), and a manager then issues it outside and records it with the external route and
 * its evidence. An issued correction whose correcting document the issuer voided is taken back (withdraw()), alone or
 * with its replacement reserved in the same call. Nothing here moves money or asks for a refund: a refund is made, and a payment received, elsewhere and
 * only named by a settlement.
 *
 * Each call is one transaction that starts by locking the original, so what it reads next is what other workers
 * committed. Call it outside a transaction of your own that has read already: there, the database may show it older rows.
 */
final class CorrectionLedger
{
    private CorrectionQueries $queries;

    public function __construct(?CorrectionQueries $queries = null, private ?string $connection = null)
    {
        $this->queries = $queries ?? new CorrectionQueries($connection);
    }

    /**
     * Reserves a correction before the issuer is asked: `pending`, counted against what is left until issued or abandoned.
     *
     * @throws CorrectionException
     */
    public function reserve(Correction $correction): CorrectionRecord
    {
        return $this->write($correction, CorrectionRecord::PENDING);
    }

    /**
     * Records an issued correction, or issues the reserved one of the same source and key.
     *
     * @throws CorrectionException
     */
    public function record(Correction $correction): CorrectionRecord
    {
        return $this->write($correction, CorrectionRecord::ISSUED);
    }

    /**
     * The issuer cannot issue a reserved correction through its API (`second_correction_unsupported`, ...): it stays
     * reserved, and its issue duty carries the code until someone issues it by the external route.
     */
    public function block(string $correctionId, string $code): CorrectionRecord
    {
        return $this->move($correctionId, $code, ['blocked_code' => $code]);
    }

    /**
     * abandon() of a reservation and record() of the correcting document under another key, in one transaction under
     * the original's lock: such as when the issuer issued another amount than was reserved. When the record is refused,
     * nothing is stored and the reservation stays pending. Repeated after it succeeded, it returns both as stored; the
     * abandoned reservation names the correction it was reissued as (CorrectionRecord::$reissuedAs).
     *
     * @return array{0: CorrectionRecord, 1: CorrectionRecord} the abandoned reservation and the issued correction
     * @throws CorrectionException not_pending, conflict when a correction under that key is recorded already, and what record() refuses
     */
    public function reissue(string $pendingId, string $reasonCode, Correction $correction): array
    {
        self::assertCodes($reasonCode, null);
        $originalId = $this->originalOf($pendingId);

        return $this->db()->transaction(function (DbConnection $db) use ($originalId, $pendingId, $reasonCode, $correction) {
            [$original, $row] = $this->lockCorrection($db, $originalId, $pendingId);

            if ($original->uuid !== $correction->originalId) {
                throw new \InvalidArgumentException("The correction corrects {$correction->originalId}, not {$original->uuid}.");
            }

            if ($row->source === $correction->source && $row->correction_key === $correction->key) {
                throw new \InvalidArgumentException('A reservation is reissued under another key.');
            }

            $target = $db->table('afina_document_corrections')->where('original_id', $original->id)->where('source', $correction->source)
                ->where('correction_key', $correction->key)->first();
            // A retry only when this reservation was reissued as that very correction: another one under the key is unrelated.
            $done = $row->status === CorrectionRecord::ABANDONED && $row->reason_code === $reasonCode && $target !== null
                && ($row->reissued_as_id ?? null) !== null && (int) $row->reissued_as_id === (int) $target->id;

            if (!$done) {
                if ($row->status !== CorrectionRecord::PENDING) {
                    throw new CorrectionException('not_pending', "Correction {$pendingId} is {$row->status}.");
                }

                if ($target !== null) {
                    throw new CorrectionException('conflict', "Correction {$correction->source}:{$correction->key} is recorded already; a reservation is reissued under a new key.");
                }

                $db->table('afina_document_corrections')->where('id', $row->id)->update(['status' => CorrectionRecord::ABANDONED, 'reason_code' => $reasonCode,
                    'status_at' => self::now(), 'updated_at' => self::now()]);
            }

            $issued = $this->writeLocked($db, $original, $correction, CorrectionRecord::ISSUED);

            if (!$done) {
                $db->table('afina_document_corrections')->where('id', $row->id)
                    ->update(['reissued_as_id' => $db->table('afina_document_corrections')->where('uuid', $issued->id)->value('id')]);
            }

            return [$this->queries->records($db, [$db->table('afina_document_corrections')->where('id', $row->id)->first()])[0], $issued];
        });
    }

    /** Takes back a reservation that will not be issued; what it held is free again. */
    public function abandon(string $correctionId, string $reasonCode): CorrectionRecord
    {
        return $this->move($correctionId, $reasonCode, ['status' => CorrectionRecord::ABANDONED, 'reason_code' => $reasonCode]);
    }

    /**
     * Takes back an issued correction whose correcting document the issuer voided (cancelled in aFina's documents): it
     * is `withdrawn` and no longer counted against what is left. Its lines, document link and settlements stay; when it
     * holds settlements, a `withdrawn_settled` review duty asks a person where that money belongs. No money moves. The same
     * reason again returns the stored correction; another reason is `conflict`.
     *
     * @param string|null $actor who took it back, such as `manager:7` or the package
     * @throws CorrectionException not_issued, document_not_cancelled, conflict
     */
    public function withdraw(string $correctionId, string $reasonCode, ?string $actor = null): CorrectionRecord
    {
        self::assertCodes($reasonCode, $actor);
        $originalId = $this->originalOf($correctionId);

        return $this->db()->transaction(fn (DbConnection $db) => $this->withdrawLocked($db, $originalId, $correctionId, $reasonCode, $actor));
    }

    /**
     * withdraw() and reserve() of its replacement under one lock of the original, so a voided correcting document is
     * swapped for a new one with nothing in between: both are stored, or neither. Repeated, it returns both as stored.
     * The withdrawn correction names its replacement (CorrectionRecord::$replacedBy): when that is settled by the same
     * refund, balance or document, it takes over what the withdrawn one held of it.
     *
     * @return array{0: CorrectionRecord, 1: CorrectionRecord} the withdrawn correction and the reserved replacement
     * @throws CorrectionException
     */
    public function withdrawAndReserve(string $correctionId, string $reasonCode, Correction $replacement, ?string $actor = null): array
    {
        self::assertCodes($reasonCode, $actor);
        $originalId = $this->originalOf($correctionId);

        return $this->db()->transaction(function (DbConnection $db) use ($originalId, $correctionId, $reasonCode, $replacement, $actor) {
            $withdrawn = $this->withdrawLocked($db, $originalId, $correctionId, $reasonCode, $actor);

            if ($withdrawn->originalId !== $replacement->originalId) {
                throw new \InvalidArgumentException("The replacement corrects {$replacement->originalId}, not {$withdrawn->originalId}.");
            }

            $reserved = $this->writeLocked($db, $db->table('afina_documents')->where('id', $originalId)->first(), $replacement, CorrectionRecord::PENDING);

            return [$this->replacedBy($db, $correctionId, $reserved->id) ?? $withdrawn, $reserved];
        });
    }

    /** Names the replacement of a withdrawn correction, unless the one named before still counts. */
    private function replacedBy(DbConnection $db, string $withdrawnId, string $replacementId): ?CorrectionRecord
    {
        if (!$this->queries->tracesMoves($db)) {
            return null;
        }

        $corrections = static fn () => $db->table('afina_document_corrections');
        $row = $corrections()->where('uuid', $withdrawnId)->first();
        $before = $row->replaced_by_id === null ? null : $corrections()->where('id', $row->replaced_by_id)->value('status');

        if (!in_array($before, [CorrectionRecord::PENDING, CorrectionRecord::ISSUED], true)) {
            $corrections()->where('id', $row->id)->update(['replaced_by_id' => $corrections()->where('uuid', $replacementId)->value('id'), 'updated_at' => self::now()]);
        }

        return $this->queries->records($db, [$corrections()->where('id', $row->id)->first()])[0];
    }

    /**
     * Names what settled part of an issued correction. The same kind and ref again with the same amount returns the
     * stored settlement. A credit applied to the corrected document itself (APPLIED) is capped at what that document
     * still had open, read under its lock. A refund (REFUND) settles at most its own amount across the corrections that
     * stand; more of the same refund later, such as a top-up, takes the ref `<refund uuid>#<tag>`.
     *
     * @throws CorrectionException
     */
    public function settle(string $correctionId, Settlement $settlement): SettlementRecord
    {
        $originalId = $this->originalOf($correctionId);

        return $this->db()->transaction(function (DbConnection $db) use ($correctionId, $settlement, $originalId) {
            [$original, $row] = $this->lockCorrection($db, $originalId, $correctionId);

            return $this->settleLocked($db, $original, $row, $settlement);
        });
    }

    /**
     * A withdrawn correction's settlement, or part of it, belongs to a correction of the same document that stands: that one
     * is settled by the same money, and the withdrawn one no longer holds the part. A person's decision, so it is taken
     * through CorrectionDecisions, which keeps who took it.
     *
     * @internal for CorrectionDecisions
     * @throws CorrectionException not_withdrawn, target_unknown, exceeds_held, already_recorded, refund_exhausted, and what settle() refuses
     */
    public function moveSettlement(string $settlementId, string $targetId, int $amountMinor, string $actor): SettlementRecord
    {
        return $this->held($settlementId, function (DbConnection $db, object $original, SettlementRecord $from, CorrectionRecord $withdrawn, object $row) use ($targetId, $amountMinor, $actor) {
            $target = $db->table('afina_document_corrections')->where('uuid', $targetId)->where('original_id', $original->id)->lockForUpdate()->first();
            $record = $target === null ? null : $this->queries->records($db, [$target])[0];

            if ($record === null || $record->direction !== $withdrawn->direction) {
                throw new CorrectionException('target_unknown', "No {$withdrawn->direction} {$targetId} of document {$original->uuid}.");
            }

            if ($amountMinor > $from->heldMinor()) {
                throw new CorrectionException('exceeds_held', "Correction {$withdrawn->id} holds " . $from->heldMinor() . " of {$from->kind} {$from->ref}.");
            }

            // More than the identified refund has left would arrive as money of no refund; a refund of its own kind is checked when settled.
            if ($from->kind === Settlement::EXTERNAL_REFUND && $from->identifiedAs !== null
                && $db->table('afina_refunds')->where('uuid', $from->identifiedAs)->lockForUpdate()->value('status') !== 'failed'
                && $amountMinor > $from->heldMinor() - $from->heldRefundMinor() + ($left = max(0, $this->refundLeft($db, $from->identifiedAs)))) {
                throw new CorrectionException('refund_exhausted', "Refund {$from->identifiedAs} has {$left} left to allocate.");
            }

            $ref = match ($from->kind) {
                Settlement::REFUND => $record->freeRef(Settlement::REFUND, (string) $from->refundId()),
                Settlement::APPLIED => $record->freeRef(Settlement::APPLIED, (string) $original->uuid),
                default => $from->ref,
            };

            if ($record->names($from->kind, $ref)) {
                throw new CorrectionException('already_recorded', "Correction {$targetId} holds {$from->kind} {$ref} already.");
            }

            return $this->settleLocked($db, $original, $target, new Settlement($from->kind, $ref, $amountMinor, $from->currency, $from->settledOn, $from->evidence, $actor), $row);
        });
    }

    /**
     * What a withdrawn correction still holds of a settlement belongs to no correction: an aFina refund is then money
     * returned without a correction again (`correction_due`), and other money is followed no further, which confirms
     * nothing about it. A person's decision, as moveSettlement().
     *
     * @param int|null $amountMinor less than it holds when corrections that stand use up the refund part of it: that part stays
     * @internal for CorrectionDecisions
     * @throws CorrectionException not_withdrawn, exceeds_held
     */
    public function releaseSettlement(string $settlementId, ?int $amountMinor = null): SettlementRecord
    {
        return $this->held($settlementId, function (DbConnection $db, object $original, SettlementRecord $from, CorrectionRecord $withdrawn, object $row) use ($amountMinor) {
            $amountMinor = min($from->heldMinor(), $amountMinor ?? $from->heldMinor());
            $this->free($db, (int) $row->id, null, $amountMinor, max(0, $amountMinor - ($from->heldMinor() - $from->heldRefundMinor())));

            return self::settlementOf($this->queries->records($db, [$db->table('afina_document_corrections')->where('uuid', $withdrawn->id)->first()])[0], $from->id);
        });
    }

    /**
     * An external refund (EXTERNAL_REFUND) turned out to be this aFina refund, recorded later for the same money: the refund
     * is then held by that settlement, up to its amount, and no correction is due for it. The settlement keeps its kind,
     * ref, evidence and actor, and no money moves. The same pair again returns it as stored; another refund is `conflict`.
     * A settlement of which any part was moved or released is `exceeds_held`: identify the one that took a part over.
     *
     * @param string|null $actor who or what told that they are one, such as `manager:7` or the package
     * @throws CorrectionException settlement_unknown, wrong_settlement, conflict, exceeds_held, refund_unknown, refund_failed,
     *     refund_not_related, currency_mismatch, refund_exhausted when corrections that stand leave less of the refund than the settlement's amount,
     *     not_installed until the migrations have run
     */
    public function identifySettlement(string $settlementId, string $refundId, ?string $actor = null): SettlementRecord
    {
        if ($actor !== null && (trim($actor) === '' || mb_strlen($actor) > 64)) {
            throw new \InvalidArgumentException('An actor is 1 to 64 characters.');
        }

        return $this->onSettlement($settlementId, function (DbConnection $db, object $original, object $row, object $settled) use ($settlementId, $refundId, $actor) {
            if ($settled->kind !== Settlement::EXTERNAL_REFUND) {
                throw new CorrectionException('wrong_settlement', "Settlement {$settlementId} is {$settled->kind}: only a refund made outside aFina is identified as an aFina refund.");
            }

            if ($settled->refund_uuid !== $refundId) {
                // A refund that failed was not that money after all: another one may be.
                if ($settled->refund_uuid !== null && $db->table('afina_refunds')->where('uuid', $settled->refund_uuid)->value('status') !== 'failed') {
                    throw new CorrectionException('conflict', "Settlement {$settlementId} is identified as refund {$settled->refund_uuid}.");
                }

                // The refund would otherwise cover the parts gone elsewhere, and whoever took one would not be identified.
                if (self::settlementOf($this->queries->records($db, [$row])[0], $settlementId)->freedMinor > 0) {
                    throw new CorrectionException('exceeds_held', "Settlement {$settlementId} is no longer held in full: identify the settlements that took a part of it over.");
                }

                $this->checkRefund($db, $original, $refundId, (int) $settled->amount_minor, (string) $settled->currency);
                $db->table('afina_document_correction_settlements')->where('id', $settled->id)->update(['refund_uuid' => $refundId, 'refund_minor' => $settled->amount_minor, 'refund_linked_by' => $actor]);
            }

            return self::settlementOf($this->queries->records($db, [$row])[0], $settlementId);
        });
    }

    /** @param object|null $from the settlement row of a withdrawn correction the amount is taken from; else its predecessors are asked */
    private function settleLocked(DbConnection $db, object $original, object $row, Settlement $settlement, ?object $from = null): SettlementRecord
    {
        $correctionId = (string) $row->uuid;
        $record = $this->queries->records($db, [$row])[0];
        $refuse = static fn (string $reason, string $message) => new CorrectionException($reason, $message);
        $stored = $db->table('afina_document_correction_settlements')->where('correction_id', $row->id)->where('kind', $settlement->kind)->where('ref', $settlement->ref)->first();

        if ($stored !== null) {
            if ((int) $stored->amount_minor !== $settlement->amountMinor || $stored->currency !== $settlement->currency) {
                throw $refuse('conflict', "Correction {$correctionId} already holds {$settlement->kind} {$settlement->ref} with another amount.");
            }

            return self::settlementOf($this->queries->records($db, [$row])[0], (string) $stored->uuid);
        }

        $allowed = match ($record->direction) {
            CorrectionRecord::CREDIT => [Settlement::REFUND, Settlement::EXTERNAL_REFUND, Settlement::OFFSET, Settlement::RETAINED, Settlement::APPLIED],
            CorrectionRecord::DEBIT => [Settlement::PAYMENT, Settlement::OFFSET],
            default => [],
        };

        match (true) {
            $record->status !== CorrectionRecord::ISSUED => throw $refuse('not_issued', "Correction {$correctionId} is not issued."),
            $allowed === [] => throw $refuse('nothing_to_settle', "Correction {$correctionId} changes no amount owed."),
            !in_array($settlement->kind, $allowed, true) => throw $refuse('wrong_settlement', "A {$record->direction} is settled by " . implode(', ', $allowed) . '.'),
            $settlement->currency !== $record->currency => throw $refuse('currency_mismatch', "Correction {$correctionId} is in {$record->currency}."),
            $record->settledMinor() + $settlement->amountMinor > abs($record->netMinor) => throw $refuse('exceeds_settleable',
                "Correction {$correctionId} has " . (abs($record->netMinor) - $record->settledMinor()) . ' left to settle.'),
            default => null,
        };

        if ($settlement->kind === Settlement::REFUND) {
            // Without its tag; a malformed one names no refund.
            $this->checkRefund($db, $original, Settlement::refundId($settlement->ref), $settlement->amountMinor, $settlement->currency, $settlement->ref);
        }

        $target = $settlement->kind === Settlement::OFFSET ? $db->table('afina_documents')->where('uuid', $settlement->ref)->first() : null;

        if ($settlement->kind === Settlement::OFFSET && ($target === null || $target->uuid === $original->uuid || $target->environment !== $original->environment
            || ($target->currency !== null && $target->currency !== $settlement->currency))) {
            throw $refuse('offset_unknown', "An offset names another recorded document of the environment and currency: {$settlement->ref}.");
        }

        if ($settlement->kind === Settlement::APPLIED) {
            $this->checkApplied($db, $original, $settlement);
        }

        $uuid = (string) Str::uuid();
        $id = (int) $db->table('afina_document_correction_settlements')->insertGetId([
            'uuid' => $uuid, 'correction_id' => $row->id, 'kind' => $settlement->kind, 'ref' => $settlement->ref, 'amount_minor' => $settlement->amountMinor,
            'currency' => $settlement->currency, 'settled_on' => $settlement->settledOn, 'evidence' => $settlement->evidence, 'actor' => $settlement->actor,
            'created_at' => self::now(),
        ]);
        $this->takeOver($db, $original, $row, $id, $from);

        return self::settlementOf($this->queries->records($db, [$row])[0], $uuid);
    }

    /**
     * The settlement just stored takes its amount from the withdrawn one a person named, or from the corrections this one
     * replaced, as far as they still hold the same refund, balance or document. Money outside aFina that was identified as
     * a refund stays that refund, as far as the refund has left; what cannot keep it stays where it was. Only the part
     * taken over as the refund is identified: a larger settlement may be other money too, also when the refund has more.
     */
    private function takeOver(DbConnection $db, object $original, object $row, int $settlementId, ?object $from): void
    {
        if (!$this->queries->tracesMoves($db)) {
            return;
        }

        $settlements = static fn () => $db->table('afina_document_correction_settlements');
        $stored = $settlements()->where('id', $settlementId)->first();
        $same = static fn (object $s) => $s->kind . "\n" . ($s->kind === Settlement::APPLIED ? $original->uuid : $s->ref);
        $held = $from !== null ? [$from] : array_filter($settlements()->whereIn('correction_id', $this->replacedCorrections($db, $original, (int) $row->id))->orderBy('id')->get()->all(),
            static fn (object $s) => $same($s) === $same($stored) || (CorrectionQueries::refundOf($s) !== null && CorrectionQueries::refundOf($s) === CorrectionQueries::refundOf($stored)));
        $moves = $this->queries->moves($db, array_map(static fn (object $s) => (int) $s->id, $held));
        $left = (int) $stored->amount_minor;
        $identified = 0;

        foreach ($held as $s) {
            $free = (int) $s->amount_minor - ($moves[(int) $s->id]['freed'] ?? 0);
            $refund = CorrectionQueries::refundOf($s);
            // A failed refund was not that money: nothing of it is to be kept.
            $ofRefund = $refund === null || $db->table('afina_refunds')->where('uuid', $refund)->lockForUpdate()->value('status') === 'failed' ? 0
                : min($free, CorrectionQueries::refundMinorOf($s) - ($moves[(int) $s->id]['refund'] ?? 0));

            $mine = CorrectionQueries::refundOf($stored);
            $kept = $refund !== null && ($mine === null || $mine === $refund) ? min($left, $ofRefund) : 0;

            if ($kept > 0 && $stored->kind === Settlement::EXTERNAL_REFUND && ($kept = min($kept, max(0, $this->refundLeft($db, $refund)))) > 0) {
                $identified += $kept;
                $settlements()->where('id', $settlementId)->update(['refund_uuid' => $refund, 'refund_minor' => $identified,
                    'refund_linked_by' => $stored->refund_linked_by ??= $s->refund_linked_by]);
                $stored->refund_uuid = $refund;
            }

            $part = $kept + ($stored->kind === Settlement::REFUND ? 0 : min($left - $kept, $free - $ofRefund));

            if ($part > 0) {
                $this->free($db, (int) $s->id, $settlementId, $part, $kept);
                $left -= $part;
            }
        }
    }

    /**
     * The withdrawn corrections this one replaced, also through replacements withdrawn, abandoned or reissued since.
     *
     * @return list<int>
     */
    private function replacedCorrections(DbConnection $db, object $original, int $correctionId): array
    {
        $rows = $db->table('afina_document_corrections')->where('original_id', $original->id)->orderBy('id')->get(['id', 'status', 'replaced_by_id', 'reissued_as_id'])->all();
        $ids = [$correctionId => false];

        do {
            $known = count($ids);

            foreach ($rows as $r) {
                if (!isset($ids[(int) $r->id]) && (isset($ids[(int) $r->replaced_by_id]) || isset($ids[(int) $r->reissued_as_id]))) {
                    $ids[(int) $r->id] = $r->status === CorrectionRecord::WITHDRAWN;
                }
            }
        } while (count($ids) > $known);

        return array_keys(array_filter($ids));
    }

    /**
     * A withdrawn correction no longer holds that much of a settlement: another one took it over, or none did (null).
     *
     * @param int $refundMinor how much of it is the aFina refund the settlement names or was identified as
     */
    private function free(DbConnection $db, int $fromId, ?int $toId, int $amountMinor, int $refundMinor): void
    {
        $db->table('afina_document_correction_moves')->insert(['from_settlement_id' => $fromId, 'to_settlement_id' => $toId, 'amount_minor' => $amountMinor,
            'refund_minor' => $refundMinor, 'created_at' => self::now()]);
    }

    /**
     * Runs with the settlement of a withdrawn correction that still holds some of it, under the original's lock.
     *
     * @param callable(DbConnection, object, SettlementRecord, CorrectionRecord, object): SettlementRecord $act
     */
    private function held(string $settlementId, callable $act): SettlementRecord
    {
        return $this->onSettlement($settlementId, function (DbConnection $db, object $original, object $row, object $settled) use ($settlementId, $act) {
            $record = $this->queries->records($db, [$row])[0];
            $from = self::settlementOf($record, $settlementId);

            return match (true) {
                $record->status !== CorrectionRecord::WITHDRAWN => throw new CorrectionException('not_withdrawn', "Correction {$record->id} is {$record->status}: it keeps its settlements."),
                $from->heldMinor() === 0 => throw new CorrectionException('exceeds_held', "Correction {$record->id} holds nothing of {$from->kind} {$from->ref} any more."),
                default => $act($db, $original, $from, $record, $settled),
            };
        });
    }

    /** @param callable(DbConnection, object, object, object): SettlementRecord $act with the original and the correction locked, and the settlement's row */
    private function onSettlement(string $settlementId, callable $act): SettlementRecord
    {
        // Read before the transaction, as originalOf(): neither ever changes.
        $correction = $this->db()->table('afina_document_correction_settlements as s')->join('afina_document_corrections as c', 'c.id', '=', 's.correction_id')
            ->where('s.uuid', $settlementId)->first(['c.uuid', 'c.original_id']) ?? throw new CorrectionException('settlement_unknown', "No settlement {$settlementId}.");

        if (!$this->queries->tracesMoves($this->db())) {
            throw new CorrectionException('not_installed', 'Run the aFina migrations first.');
        }

        return $this->db()->transaction(function (DbConnection $db) use ($correction, $settlementId, $act) {
            [$original, $row] = $this->lockCorrection($db, (int) $correction->original_id, (string) $correction->uuid);

            return $act($db, $original, $row, $db->table('afina_document_correction_settlements')->where('uuid', $settlementId)->first());
        });
    }

    private function write(Correction $c, string $status): CorrectionRecord
    {
        return $this->db()->transaction(function (DbConnection $db) use ($c, $status) {
            $original = $db->table('afina_documents')->where('uuid', $c->originalId)->lockForUpdate()->first()
                ?? throw new CorrectionException('original_unknown', "No document {$c->originalId}.");

            return $this->writeLocked($db, $original, $c, $status);
        });
    }

    /** write() with the original locked already. */
    private function writeLocked(DbConnection $db, object $original, Correction $c, string $status): CorrectionRecord
    {
        if ($c->inPlace()) {
            self::assertCancelledInPlace($original, $status);
        }

        $existing = $db->table('afina_document_corrections')->where('original_id', $original->id)->where('source', $c->source)
            ->where('correction_key', $c->key)->first();
        $document = $this->correctingDocument($db, $original, $c, $existing?->document_external_id ?? null);

        if ($existing !== null) {
            return $this->again($db, $existing, $c, $status, $document);
        }

        if ($status === CorrectionRecord::ISSUED && !$c->inPlace()) {
            self::assertIssued($document);
        }

        $this->assertDocumentFree($db, $original, $document, null);

        if ($original->lifecycle === DocumentStatus::DRAFT) {
            throw new CorrectionException('original_not_issued', "Document {$c->originalId} is a draft: it changes itself, it is not corrected.");
        }

        if ($original->lifecycle === DocumentStatus::CANCELLED && $c->relation === Correction::CORRECTS) {
            throw new CorrectionException('original_cancelled', "Document {$c->originalId} is cancelled.");
        }

        if ($original->currency !== null && $original->currency !== $c->currency) {
            throw new CorrectionException('currency_mismatch', "Document {$c->originalId} is in {$original->currency}; a correction is in the same currency.");
        }

        $records = $this->queries->records($db, $db->table('afina_document_corrections')->where('original_id', $original->id)->orderBy('id')->get()->all());
        $before = $this->queries->state($db, $original, $records, null, $c);

        foreach ($c->lines as $line) {
            $told = $before['originals'][$line->lineKey . '|' . $line->treatment()] ?? null;

            if ($told !== null && $line->originalBaseMinor !== null && $told !== [$line->originalBaseMinor, $line->originalVatMinor]) {
                throw new CorrectionException('line_mismatch', "Line {$line->lineKey} was told with other original amounts before.");
            }
        }

        [$lines, $net] = $this->effect($c, $before, $document, $original);
        $this->assertMatches($c, $lines, $net, $document, $original);
        $closes = $c->relation !== Correction::CORRECTS;

        if ($closes && $c->lines !== []) {
            // Lines given for a cancellation or replacement take exactly what is left, before closing sets the rest to zero.
            // When what is left is not known, the lines named are what closes it.
            $open = $this->queries->state($db, $original, $records, [$lines, $net, false], $c);

            if ($open['total'] !== null) {
                self::check($before, $open, $lines, $net, false);
                $left = array_filter($open['buckets'] ?? [], static fn (array $b) => $b['base_minor'] !== 0 || $b['vat_minor'] !== 0);

                if ($open['total'] !== 0 || $left !== []) {
                    throw new CorrectionException('remaining_not_covered', "The lines leave {$open['total']} of document {$c->originalId} open; a cancellation or replacement takes everything left.");
                }
            }
        }

        self::check($before, $this->queries->state($db, $original, $records, [$lines, $net, $closes], $c), $lines, $net, $closes);

        $now = self::now();
        $uuid = (string) Str::uuid();
        $id = $db->table('afina_document_corrections')->insertGetId([
            'uuid' => $uuid, 'original_id' => $original->id, 'document_id' => $document?->id, 'source' => $c->source, 'correction_key' => $c->key,
            'relation' => $c->relation, 'direction' => CorrectionRecord::directionOf($net), 'currency' => $c->currency, 'net_minor' => $net,
            'status' => $status, 'route' => $c->route, 'issued_on' => $c->issuedOn, 'evidence' => $c->evidence, 'actor' => $c->actor,
            'reason_code' => $c->reasonCode, 'status_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ] + ($c->documentExternalId === null ? [] : ['document_external_id' => $c->documentExternalId]));

        if ($lines !== []) {
            $db->table('afina_document_correction_lines')->insert(array_map(static fn (CorrectionLine $l) => ['correction_id' => $id] + $l->toRow(), $lines));
        }

        return $this->queries->records($db, [$db->table('afina_document_corrections')->where('id', $id)->first()])[0];
    }

    /** The same source and key again: nothing new, or the reserved correction issued. */
    private function again(DbConnection $db, object $row, Correction $c, string $status, ?object $document): CorrectionRecord
    {
        $stored = $this->queries->records($db, [$row])[0];
        $same = $stored->relation === $c->relation && $stored->currency === $c->currency
            && ($c->lines === [] || array_map(static fn (CorrectionLine $l) => $l->toRow(), $stored->lines) == array_map(static fn (CorrectionLine $l) => $l->toRow(), $c->lines))
            && ($document === null || $row->document_id === null || (int) $row->document_id === (int) $document->id)
            && ($c->documentExternalId === null || ($row->document_external_id ?? null) === null || $row->document_external_id === $c->documentExternalId);

        if (!$same) {
            throw new CorrectionException('conflict', "Correction {$c->source}:{$c->key} is recorded with other content.");
        }

        if ($c->documentExternalId !== null && ($row->document_external_id ?? null) === null && $row->document_id !== null) {
            // An expectation reported late must agree with the document already attached.
            self::assertExpected($db->table('afina_documents')->where('id', $row->document_id)->first(), $c, $c->documentExternalId);
        }

        if ($document !== null && $row->document_id === null) {
            $this->assertDocumentFree($db, (object) ['id' => $row->original_id], $document, (int) $row->id);
            $this->assertMatches($c, $stored->lines, $stored->netMinor, $document, $db->table('afina_documents')->where('id', $row->original_id)->first());
        }

        if (in_array($stored->status, [CorrectionRecord::ABANDONED, CorrectionRecord::WITHDRAWN], true)) {
            throw new CorrectionException('not_pending', "Correction {$c->source}:{$c->key} was {$stored->status}; report another key.");
        }

        // Fills in what was not known when it was reserved; never moves an issued one back.
        $update = array_filter(['document_id' => $row->document_id === null ? $document?->id : null, 'issued_on' => $row->issued_on === null ? $c->issuedOn : null,
            'evidence' => $row->evidence === null ? $c->evidence : null, 'actor' => $row->actor === null ? $c->actor : null,
            'document_external_id' => ($row->document_external_id ?? null) === null ? $c->documentExternalId : null], static fn ($v) => $v !== null);

        $issuing = $status === CorrectionRecord::ISSUED && $stored->status === CorrectionRecord::PENDING;

        if ($issuing || ($stored->status === CorrectionRecord::ISSUED && $document !== null && $row->document_id === null)) {
            // A reservation may name a draft; it is issued, or gets a document after issue, only with an issued one.
            $effective = $document ?? ($row->document_id === null ? null : $db->table('afina_documents')->where('id', $row->document_id)->first());
            // A cancellation reserved before the issuer cancelled the original is issued in place by the cancelled original.
            $c->inPlace() || self::assertIssued($effective);

            if ($issuing && $effective !== null) {
                // A draft named at reservation may have changed before it was issued.
                $this->assertMatches($c, $stored->lines, $stored->netMinor, $effective, $db->table('afina_documents')->where('id', $row->original_id)->first());
            }
        }

        if ($issuing) {
            // Issued outside: the evidence and the person of that, whatever the package put on its reservation.
            $update = ($c->route === Correction::EXTERNAL ? ['evidence' => $c->evidence, 'actor' => $c->actor] : []) + $update
                + ['status' => CorrectionRecord::ISSUED, 'route' => $c->route, 'blocked_code' => null, 'status_at' => self::now()];
        }

        if ($update !== []) {
            $db->table('afina_document_corrections')->where('id', $row->id)->update($update + ['updated_at' => self::now()]);
        }

        return $this->queries->records($db, [$db->table('afina_document_corrections')->where('id', $row->id)->first()])[0];
    }

    /**
     * The lines and net amount the correction stands for: as given, everything left for a cancellation or replacement,
     * or from the correcting document's own VAT breakdown.
     *
     * @return array{0: list<CorrectionLine>, 1: int}
     */
    private function effect(Correction $c, array $before, ?object $document, object $original): array
    {
        if ($c->relation !== Correction::CORRECTS && $before['closed']) {
            throw new CorrectionException('exceeds_correctable', "Document {$c->originalId} is already cancelled or replaced.");
        }

        if ($c->lines !== []) {
            return [$c->lines, $c->netMinor()];
        }

        if ($c->relation !== Correction::CORRECTS) {
            if ($before['total'] === null) {
                throw new CorrectionException('remaining_unknown', "What is left of document {$c->originalId} is not known; name the lines.");
            }

            $lines = array_values(array_map(static fn (array $b) => new CorrectionLine($b['rate'], -$b['base_minor'], -$b['vat_minor'], $b['category']),
                array_filter($before['buckets'] ?? [], static fn (array $b) => $b['base_minor'] !== 0 || $b['vat_minor'] !== 0)));

            return [$lines, -$before['total']];
        }

        $effect = $document === null ? null : $this->queries->effectOf($this->db(), (object) ((array) $document + ['relation' => $c->relation]), $original);

        if ($effect === null) {
            throw new CorrectionException('lines_required', 'Name the lines: the correcting document does not tell what it changed.');
        }

        return [$effect[0], $effect[1]];
    }

    /** A correcting document stands for one correction of the original. */
    private function assertDocumentFree(DbConnection $db, object $original, ?object $document, ?int $ownId): void
    {
        if ($document !== null && $db->table('afina_document_corrections')->where('original_id', $original->id)->where('document_id', $document->id)
            ->when($ownId !== null, static fn ($q) => $q->where('id', '!=', $ownId))->exists()) {
            throw new CorrectionException('conflict', "Document {$document->uuid} is recorded for another correction already.");
        }
    }

    /** The lines must be what the correcting document says it changed, where its own totals tell. */
    private function assertMatches(Correction $c, array $lines, int $net, ?object $document, object $original): void
    {
        $effect = $document === null || $c->relation !== Correction::CORRECTS ? null
            : $this->queries->effectOf($this->db(), (object) ((array) $document + ['relation' => $c->relation]), $original);

        if (!CorrectionQueries::matches($effect, $lines, $net)) {
            throw new CorrectionException('document_mismatch', "Document {$document->uuid} changes other amounts than correction {$c->source}:{$c->key}.");
        }
    }

    /**
     * Refuses a correction that would leave a known remaining amount below zero, or lower than it was, and a credit
     * whose remaining amounts cannot be told. Upward changes are always taken.
     */
    private static function check(array $before, array $after, array $lines, int $net, bool $closes): void
    {
        $credits = $net < 0 || array_filter($lines, static fn (CorrectionLine $l) => $l->baseDeltaMinor < 0 || $l->vatDeltaMinor < 0) !== [];

        if (!$credits || $closes) {
            return;
        }

        if ($after['total'] === null || ($net >= 0 && $after['buckets'] === null)) {
            // A tax-only change can only be checked per tax treatment.
            throw new CorrectionException('remaining_unknown', 'What is left of the document is not known, so a credit cannot be checked against it.');
        }

        $worse = static fn (int $now, int $was) => $now < 0 && $now < $was;

        if ($worse($after['total'], (int) $before['total'])) {
            throw new CorrectionException('exceeds_correctable', 'The correction credits more than is left: ' . $before['total'] . ' in total.');
        }

        foreach (['buckets', 'lines'] as $level) {
            foreach ($after[$level] ?? [] as $key => $b) {
                $was = $before[$level][$key] ?? ['base_minor' => 0, 'vat_minor' => 0];

                if ($worse($b['base_minor'], $was['base_minor']) || $worse($b['vat_minor'], $was['vat_minor'])) {
                    throw new CorrectionException('exceeds_correctable', "The correction credits more than is left of {$key}.");
                }
            }
        }
    }

    /**
     * The correcting document: the one named, which must be recorded in the same environment, by the same issuer, link
     * the original, and be the source's document of the expected external id when one is given or stored; else the source's own document of the expected external id (given, or stored at reservation),
     * or of the key, when it links the original. A cancellation in place has the original itself.
     */
    private function correctingDocument(DbConnection $db, object $original, Correction $c, ?string $storedExternalId = null): ?object
    {
        if ($c->inPlace()) {
            // The original is no correcting document: it cannot be the one expected.
            self::assertExpected($original, $c, $c->documentExternalId ?? $storedExternalId);

            return $original;
        }

        $document = $c->documentId !== null ? $db->table('afina_documents')->where('uuid', $c->documentId)->first()
            : $db->table('afina_documents')->where('provider', $c->source)->where('environment', $original->environment)
                ->where('external_id', $c->documentExternalId ?? $storedExternalId ?? $c->key)->first();
        $linked = $document !== null && $db->table('afina_document_links')->where('document_id', $document->id)->where('type', DocumentLink::DOCUMENT)
            ->where('relation', $c->relation)->where('target_id', $original->uuid)->exists();

        if (!$linked && $c->documentId === null) {
            return null;
        }

        if (!$linked) {
            throw new CorrectionException('not_linked', "Document {$c->documentId} is not recorded as {$c->relation} {$c->originalId}.");
        }

        $expected = $c->documentExternalId ?? $storedExternalId;

        if ($c->documentId !== null) {
            self::assertExpected($document, $c, $expected);
        }

        $differs = static fn (?string $a, ?string $b) => $a !== null && $b !== null && $a !== $b;

        if ($document->environment !== $original->environment || $differs($document->issuer_id, $original->issuer_id) || $differs($document->jurisdiction, $original->jurisdiction)) {
            throw new CorrectionException('issuer_mismatch', "Document {$document->uuid} is not of the issuer of {$c->originalId}.");
        }

        return $document;
    }

    /** Else the expected document, not counted apart while expected, would be counted on its own once recorded. */
    private static function assertExpected(object $document, Correction $c, ?string $expected): void
    {
        if ($expected !== null && ($document->provider !== $c->source || $document->external_id !== $expected)) {
            throw new CorrectionException('conflict', "Document {$document->uuid} is not {$c->source}:{$expected}, the correcting document expected.");
        }
    }

    /**
     * The issuer cancelled the original itself and made no correcting document (a non-payer's storno): recorded, never
     * reserved, and only once the original is cancelled in aFina's documents.
     */
    private static function assertCancelledInPlace(object $original, string $status): void
    {
        match (true) {
            $original->lifecycle === DocumentStatus::DRAFT => throw new CorrectionException('original_not_issued', "Document {$original->uuid} is a draft: it changes itself, it is not corrected."),
            $status !== CorrectionRecord::ISSUED => throw new CorrectionException('in_place_not_reserved', "A cancellation in place of {$original->uuid} is recorded once made, not reserved."),
            $original->lifecycle !== DocumentStatus::CANCELLED => throw new CorrectionException('original_not_cancelled', "Document {$original->uuid} is {$original->lifecycle}: record its cancellation first."),
            default => null,
        };
    }

    /** A correction counts as issued only with its correcting document issued, never a draft or a cancelled one. */
    private static function assertIssued(?object $document): void
    {
        if ($document !== null && $document->lifecycle !== DocumentStatus::ISSUED) {
            throw new CorrectionException('document_not_issued', "Document {$document->uuid} is {$document->lifecycle}, not issued.");
        }
    }

    private function checkRefund(DbConnection $db, object $original, ?string $refundId, int $amountMinor, string $currency, ?string $ref = null): void
    {
        $ref ??= $refundId;
        $refund = $refundId !== null && $db->getSchemaBuilder()->hasTable('afina_refunds')
            ? $db->table('afina_refunds')->where('uuid', $refundId)->lockForUpdate()->first() : null;

        match (true) {
            // A database may compare ids without case: the ref names the refund exactly, or its parts would not add up.
            $refund === null || $refund->uuid !== $refundId => throw new CorrectionException('refund_unknown', "No refund {$ref}."),
            $refund->status === 'failed' => throw new CorrectionException('refund_failed', "Refund {$ref} failed: no money went back."),
            $refund->currency !== $currency => throw new CorrectionException('currency_mismatch', "Refund {$ref} is in {$refund->currency}."),
            !in_array((int) $refund->payment_id, $this->queries->relatedPayments($db, $original), true) => throw new CorrectionException('refund_not_related',
                "Refund {$ref} returns a payment that is neither linked to the document nor made for its order."),
            default => null,
        };

        $left = $this->refundLeft($db, $refundId);

        if ($amountMinor > $left) {
            throw new CorrectionException('refund_exhausted', "Refund {$ref} has {$left} left to allocate.");
        }
    }

    /** What corrections that stand leave of a refund, read under its lock; 0 when it is not known or failed. */
    private function refundLeft(DbConnection $db, string $refundId): int
    {
        $refund = $db->table('afina_refunds')->where('uuid', $refundId)->lockForUpdate()->first();

        if ($refund === null || $refund->status === 'failed') {
            return 0;
        }

        // Every part of the refund, untagged or tagged, held by a correction that stands: a withdrawn one no longer holds it.
        // The corrections are read, not locked: they may be of other originals, and the refund's lock serialises its allocation.
        // Withdrawn ones are left out, not standing ones kept, so a correction an older snapshot misses still counts.
        $allocated = 0;
        $standing = static fn () => $db->table('afina_document_correction_settlements')
            ->whereNotIn('correction_id', static fn ($q) => $q->select('id')->from('afina_document_corrections')->where('status', CorrectionRecord::WITHDRAWN))->lockForUpdate();
        // Two queries, so each locks by its own index.
        $parts = [...$standing()->where('kind', Settlement::REFUND)->where(static fn ($q) => $q->where('ref', $refund->uuid)->orWhere('ref', 'like', $refund->uuid . '#%'))
            ->get(['kind', 'ref', 'amount_minor'])->all(), ...!$this->queries->tracesMoves($db) ? [] : $standing()->where('refund_uuid', $refund->uuid)
            ->get(['kind', 'ref', 'amount_minor', 'refund_uuid', 'refund_minor'])->all()];

        foreach ($parts as $s) {
            $allocated += CorrectionQueries::refundOf($s) === $refund->uuid ? CorrectionQueries::refundMinorOf($s) : 0;
        }

        return (int) $refund->amount_minor - $allocated;
    }

    /**
     * Applied only to the corrected document itself, and never above what it still had open, which must be known.
     * The ref is its id, or the id and `#tag` to apply the rest of a credit later: kind and ref are one settlement's identity.
     */
    private function checkApplied(DbConnection $db, object $original, Settlement $settlement): void
    {
        if ($settlement->ref !== $original->uuid && preg_match('/^' . preg_quote($original->uuid, '/') . '#[A-Za-z0-9._:-]{1,64}$/D', $settlement->ref) !== 1) {
            throw new CorrectionException('applied_not_original', "A credit is applied to the document it corrects, {$original->uuid}, not {$settlement->ref}.");
        }

        $open = $this->queries->openMinor($db, $original);

        match (true) {
            $open === null => throw new CorrectionException('open_unknown', "What document {$original->uuid} still has open cannot be told."),
            $settlement->amountMinor > $open => throw new CorrectionException('exceeds_open', "Document {$original->uuid} has " . max(0, $open) . ' open.'),
            default => null,
        };
    }

    private function move(string $correctionId, string $code, array $update): CorrectionRecord
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('A code is a lowercase id of up to 64 characters.');
        }

        $originalId = $this->originalOf($correctionId);

        return $this->db()->transaction(function (DbConnection $db) use ($correctionId, $update, $originalId) {
            [, $row] = $this->lockCorrection($db, $originalId, $correctionId);

            if ($row->status !== CorrectionRecord::PENDING) {
                throw new CorrectionException('not_pending', "Correction {$correctionId} is {$row->status}.");
            }

            $db->table('afina_document_corrections')->where('id', $row->id)->update($update + ['status_at' => self::now(), 'updated_at' => self::now()]);

            return $this->queries->records($db, [$db->table('afina_document_corrections')->where('id', $row->id)->first()])[0];
        });
    }

    private function withdrawLocked(DbConnection $db, int $originalId, string $correctionId, string $reasonCode, ?string $actor): CorrectionRecord
    {
        [, $row] = $this->lockCorrection($db, $originalId, $correctionId);

        if ($row->status === CorrectionRecord::WITHDRAWN) {
            if ($row->withdrawn_reason !== $reasonCode) {
                throw new CorrectionException('conflict', "Correction {$correctionId} was withdrawn as {$row->withdrawn_reason}.");
            }

            return $this->queries->records($db, [$row])[0];
        }

        if ($row->status !== CorrectionRecord::ISSUED) {
            throw new CorrectionException('not_issued', "Correction {$correctionId} is {$row->status}, not issued.");
        }

        $lifecycle = $row->document_id === null ? null : $db->table('afina_documents')->where('id', $row->document_id)->value('lifecycle');

        if ((int) $row->document_id === (int) $row->original_id) {
            // Its "correcting document" is the original, and a cancelled document never leaves that state.
            throw new CorrectionException('cancelled_in_place', "Correction {$correctionId} records the original's own cancellation: it stays.");
        }

        if ($lifecycle !== DocumentStatus::CANCELLED) {
            throw new CorrectionException('document_not_cancelled', "Correction {$correctionId} stands while its correcting document is not cancelled.");
        }

        $db->table('afina_document_corrections')->where('id', $row->id)->update(['status' => CorrectionRecord::WITHDRAWN, 'withdrawn_reason' => $reasonCode,
            'withdrawn_by' => $actor, 'status_at' => self::now(), 'updated_at' => self::now()]);

        return $this->queries->records($db, [$db->table('afina_document_corrections')->where('id', $row->id)->first()])[0];
    }

    private static function assertCodes(string $reasonCode, ?string $actor): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $reasonCode) !== 1 || ($actor !== null && (trim($actor) === '' || mb_strlen($actor) > 64))) {
            throw new \InvalidArgumentException('A reason is a lowercase code of up to 64 characters; an actor is 1 to 64 characters.');
        }
    }

    /** Read before the transaction: it never changes, and a read inside would fix what the transaction sees before the lock. */
    private function originalOf(string $correctionId): int
    {
        return (int) ($this->db()->table('afina_document_corrections')->where('uuid', $correctionId)->value('original_id')
            ?? throw new CorrectionException('correction_unknown', "No correction {$correctionId}."));
    }

    /**
     * Locks the original first, as every call does, then the correction.
     *
     * @return array{0: object, 1: object}
     */
    private function lockCorrection(DbConnection $db, int $originalId, string $correctionId): array
    {
        $original = $db->table('afina_documents')->where('id', $originalId)->lockForUpdate()->first();

        return [$original, $db->table('afina_document_corrections')->where('uuid', $correctionId)->lockForUpdate()->first()];
    }

    private static function settlementOf(CorrectionRecord $record, string $uuid): SettlementRecord
    {
        return array_values(array_filter($record->settlements, static fn (SettlementRecord $s) => $s->id === $uuid))[0];
    }

    private static function now(): string
    {
        return Carbon::now('UTC')->format('Y-m-d H:i:s.v');
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
