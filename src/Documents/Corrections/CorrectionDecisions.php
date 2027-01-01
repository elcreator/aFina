<?php

namespace Elcreator\aFina\Documents\Corrections;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a person decides about the corrections of a document, for the manager's Documents tab: what settled a credit,
 * that a reserved correction was issued by hand, that none is due, or where the money a withdrawn correction still holds
 * belongs. Each decision goes through CorrectionLedger, whose
 * refusals stand, and is kept with who took it. Nothing here moves money or asks for a refund.
 *
 * options() gives each correction's choices with `seen`, a fingerprint of what they were made from. A decision takes it
 * back and is refused (`changed`) when anything differs under the original's lock, so of two people deciding from the
 * same page only the first is recorded. The caller checks the permission (afina_refund).
 *
 * Every decision publishes one CorrectionDecided in its own transaction; a refused one publishes nothing.
 */
final class CorrectionDecisions
{
    public const SETTLE = 'settle';
    public const RECORD = 'record';
    public const ABANDON = 'abandon';
    public const MOVE = 'move';
    public const RELEASE = 'release';

    /** What history() tells of the reason of a hand-over. */
    public const REASON_RECORDED = 'recorded';
    public const REASON_NOT_RECORDED = 'not_recorded';
    /** The personal data of the document was erased, and any reason with it. */
    public const REASON_NOT_KEPT = 'not_kept';

    /** Why a person takes back a blocked reservation. */
    public const ABANDON_REASONS = ['no_correction_due', 'corrected_otherwise', 'reserved_by_mistake'];

    public const NOTE_MAX = 500;

    private const TABLE = 'afina_document_correction_decisions';

    private CorrectionQueries $queries;
    private CorrectionLedger $ledger;

    public function __construct(?CorrectionQueries $queries = null, ?CorrectionLedger $ledger = null, private ?string $connection = null,
        private ?EventPublisher $publisher = null)
    {
        $this->queries = $queries ?? new CorrectionQueries($connection);
        $this->ledger = $ledger ?? new CorrectionLedger($this->queries, $connection);
    }

    /** Whether decisions can be stored: the ledger's tables and the decisions table exist. */
    public function installed(): bool
    {
        return $this->queries->installed() && $this->db()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * What can be decided now about each correction of the document; a correction with nothing to decide is left out.
     *
     * `settle`: the amount still owed, the confirmed refunds that can settle it and how much of each it takes, and how
     * much can be applied to the document's own open amount (null: not known). `record`: the correcting documents aFina
     * holds for it. `abandon`: whether it may be taken back. `held`: what a withdrawn correction still holds of each
     * settlement, the corrections that can take it over with how much each takes, and how much of it a release would hand
     * over to external settlement (`hands_over_minor`), which needs a reason.
     *
     * @return array<string, array<string, mixed>> by correction id
     */
    public function options(string $originalId): array
    {
        $db = $this->db();
        $original = $db->table('afina_documents')->where('uuid', $originalId)->first();

        return $original === null ? [] : $this->optionsOf($db, $original);
    }

    /**
     * Decisions taken about these corrections, oldest first, by correction id.
     *
     * `target`: move, the correction that took the part over. `settlement`: settle, move and release, the settlement
     * decided about; its `ref` may be text of a person. `handed_over_minor`: release, how much of the amount went to
     * external settlement, which never tells that it was returned; null when not known. `reason`: for such a hand-over,
     * one of the REASON_ constants; the reason itself is the note.
     *
     * @param list<string> $correctionIds
     * @return array<string, list<array{action: string, amount_minor: int, currency: string, reason_code: ?string, evidence: ?string, note: ?string, actor: string, at: string, target: ?string, settlement: ?array{id: string, kind: string, ref: string}, handed_over_minor: ?int, reason: ?string}>>
     */
    public function history(array $correctionIds): array
    {
        $out = [];
        $moves = $this->queries->tracesMoves($this->db());
        $rows = $this->db()->table(self::TABLE . ' as d')->join('afina_document_corrections as c', 'c.id', '=', 'd.correction_id')
            ->join('afina_documents as o', 'o.id', '=', 'c.original_id')->leftJoin('afina_document_correction_settlements as s', 's.id', '=', 'd.settlement_id')
            ->when($moves, static fn ($q) => $q->leftJoin('afina_document_correction_settlements as ts', 'ts.id', '=', 'd.target_id')->leftJoin('afina_document_corrections as tc', 'tc.id', '=', 'ts.correction_id'))
            ->whereIn('c.uuid', $correctionIds)->orderBy('d.id')->get(['c.uuid as correction', 'd.*', 'o.restricted_at', 's.uuid as settlement', 's.kind as settlement_kind', 's.ref as settlement_ref', ...$moves ? ['tc.uuid as target'] : []]);

        foreach ($rows as $r) {
            $handedOver = match (true) {
                ($r->handed_over_minor ?? null) !== null => (int) $r->handed_over_minor,
                $r->action === self::RELEASE && in_array($r->settlement_kind, [Settlement::REFUND, Settlement::APPLIED], true) => 0,
                default => null,
            };
            $out[(string) $r->correction][] = ['action' => (string) $r->action, 'amount_minor' => (int) $r->amount_minor, 'currency' => (string) $r->currency,
                'reason_code' => $r->reason_code, 'evidence' => $r->evidence, 'note' => $r->note, 'actor' => (string) $r->actor,
                'at' => Timestamp::format(Carbon::parse((string) $r->created_at, 'UTC')), 'target' => $r->target ?? null,
                'settlement' => $r->settlement === null ? null : ['id' => (string) $r->settlement, 'kind' => (string) $r->settlement_kind, 'ref' => (string) $r->settlement_ref],
                'handed_over_minor' => $handedOver,
                'reason' => match (true) {
                    ($handedOver ?? 0) === 0 => null,
                    $r->note !== null => self::REASON_RECORDED,
                    default => $r->restricted_at === null ? self::REASON_NOT_RECORDED : self::REASON_NOT_KEPT,
                }];
        }

        return $out;
    }

    /**
     * An aFina refund settled the credit: as much of it as the credit still owes and the refund has left.
     *
     * @throws CorrectionException
     */
    public function settleWithRefund(string $correctionId, string $refundId, string $seen, string $actor, ?string $note = null): SettlementRecord
    {
        return $this->decide($correctionId, $seen, self::SETTLE, $actor, $note, function (CorrectionRecord $record, array $options) use ($refundId, $actor) {
            $refund = array_values(array_filter($options['settle']['refunds'] ?? [], static fn (array $r) => $r['id'] === $refundId))[0]
                ?? throw new CorrectionException('refund_unknown', "Refund {$refundId} cannot settle correction {$record->id}.");

            return $this->settle($record, new Settlement(Settlement::REFUND, $record->freeRef(Settlement::REFUND, $refundId), $refund['settles_minor'],
                $record->currency, actor: $actor));
        });
    }

    /**
     * Money returned outside aFina settled the credit, or part of it.
     *
     * @param string $day the day the money went back (Y-m-d)
     * @param string $evidence where the proof is; it is the settlement's identity too, so the same one is recorded once
     * @throws CorrectionException
     */
    public function settleOutside(string $correctionId, int $amountMinor, string $day, string $evidence, string $seen, string $actor, ?string $note = null): SettlementRecord
    {
        return $this->decide($correctionId, $seen, self::SETTLE, $actor, $note, function (CorrectionRecord $record) use ($amountMinor, $day, $evidence, $actor) {
            return $this->settle($record, new Settlement(Settlement::EXTERNAL_REFUND, $evidence, $amountMinor, $record->currency, $day, $evidence, $actor));
        });
    }

    /**
     * The credit lowered what the corrected document itself still had open: as much as is open.
     *
     * @throws CorrectionException
     */
    public function applyToDocument(string $correctionId, string $seen, string $actor, ?string $note = null): SettlementRecord
    {
        return $this->decide($correctionId, $seen, self::SETTLE, $actor, $note, function (CorrectionRecord $record, array $options) use ($actor) {
            if (!isset($options['settle'])) {
                throw new CorrectionException('not_issued', "Correction {$record->id} is {$record->status} and owes no credit.");
            }

            $amount = $options['settle']['applies_minor'];

            if ($amount === null || $amount <= 0) {
                throw new CorrectionException($amount === null ? 'open_unknown' : 'exceeds_open', "Nothing open is known on document {$record->originalId}.");
            }

            return $this->settle($record, new Settlement(Settlement::APPLIED, $record->freeRef(Settlement::APPLIED, $record->originalId), $amount,
                $record->currency, actor: $actor));
        });
    }

    /**
     * The reserved correction was issued by hand, as the correcting document with that number: recorded by the external
     * route. aFina must hold the document already, linked to the original; a cancellation may name the original itself,
     * when the issuer cancelled it in place.
     *
     * @throws CorrectionException
     */
    public function recordIssued(string $correctionId, string $number, string $evidence, string $seen, string $actor, ?string $note = null): CorrectionRecord
    {
        return $this->decide($correctionId, $seen, self::RECORD, $actor, $note, function (CorrectionRecord $record, array $options, DbConnection $db, object $original) use ($number, $evidence, $actor) {
            if (!isset($options['record'])) {
                throw new CorrectionException('not_pending', "Correction {$record->id} is {$record->status}.");
            }

            $documentId = $this->numbered($db, $original, $record, $number);
            $document = (new DocumentQueries($this->connection))->find($documentId);

            return $this->ledger->record(new Correction($record->originalId, $record->source, $record->key, $record->currency, relation: $record->relation,
                documentId: $documentId, issuedOn: $documentId === $record->originalId ? null : $document?->dates?->issue, route: Correction::EXTERNAL,
                evidence: $evidence, actor: $actor));
        }, $evidence);
    }

    /**
     * No correction will be issued for a reservation the package could not issue: its amount is free again. One that is
     * not blocked stays the package's, which may be asking the issuer right now.
     *
     * @param string $reasonCode one of ABANDON_REASONS
     * @throws CorrectionException
     */
    public function abandon(string $correctionId, string $reasonCode, string $seen, string $actor, ?string $note = null): CorrectionRecord
    {
        if (!in_array($reasonCode, self::ABANDON_REASONS, true)) {
            throw new \InvalidArgumentException('The reason is one of ' . implode(', ', self::ABANDON_REASONS) . '.');
        }

        return $this->decide($correctionId, $seen, self::ABANDON, $actor, $note, function (CorrectionRecord $record) use ($reasonCode) {
            if ($record->status === CorrectionRecord::PENDING && $record->blockedCode === null) {
                throw new CorrectionException('not_blocked', "Correction {$record->id} is reserved and not blocked: its package may be issuing it.");
            }

            return $this->ledger->abandon($record->id, $reasonCode);
        }, reasonCode: $reasonCode);
    }

    /**
     * The money of a settlement a withdrawn correction still holds settled another correction of the document instead: as
     * much of it as that one still owes. The withdrawn correction keeps the settlement in its history.
     *
     * @return SettlementRecord the settlement of the correction that took it over
     * @throws CorrectionException
     */
    public function move(string $correctionId, string $settlementId, string $targetId, string $seen, string $actor, ?string $note = null): SettlementRecord
    {
        return $this->decide($correctionId, $seen, self::MOVE, $actor, $note, function (CorrectionRecord $record, array $options) use ($settlementId, $targetId, $actor) {
            $target = array_values(array_filter(self::heldOf($record, $options, $settlementId)['targets'], static fn (array $t) => $t['correction'] === $targetId))[0]
                ?? throw new CorrectionException('target_unknown', "Correction {$targetId} cannot take settlement {$settlementId} over.");

            return $this->ledger->moveSettlement($settlementId, $targetId, $target['takes_minor'], $actor);
        }, settlementId: $settlementId, targetId: $targetId);
    }

    /**
     * What a withdrawn correction still holds of a settlement belongs to no correction of the document. An aFina refund is
     * then money returned without a correction again. Any other money is handed over to external settlement: aFina follows
     * it no further and does not confirm that it was returned, so the note must tell the reason. A credit applied to the
     * document itself was never money: it is neither.
     *
     * @param int|null $handedOver set to what this release handed over; the record's sum counts every release of it
     * @return SettlementRecord the settlement released
     * @throws CorrectionException reason_required when money is handed over without a note
     */
    public function release(string $correctionId, string $settlementId, string $seen, string $actor, ?string $note = null, ?int &$handedOver = null): SettlementRecord
    {
        return $this->decide($correctionId, $seen, self::RELEASE, $actor, $note, function (CorrectionRecord $record, array $options) use ($settlementId, $note, &$handedOver) {
            $held = self::heldOf($record, $options, $settlementId);
            $handedOver = $held['hands_over_minor'];

            if ($held['hands_over_minor'] > 0 && trim((string) $note) === '') {
                throw new CorrectionException('reason_required', "Handing settlement {$settlementId} over to external settlement needs a reason.");
            }

            return $this->ledger->releaseSettlement($settlementId, $held['held_minor']);
        }, settlementId: $settlementId);
    }

    /** @return array<string, mixed> the choices for a settlement the withdrawn correction still holds */
    private static function heldOf(CorrectionRecord $record, array $options, string $settlementId): array
    {
        return array_values(array_filter($options['held'] ?? [], static fn (array $h) => $h['id'] === $settlementId))[0]
            ?? throw new CorrectionException('settlement_unknown', "Correction {$record->id} holds no settlement {$settlementId}.");
    }

    /**
     * One decision: the original locked before anything is read, the choices compared with what the person saw, the
     * ledger's call, who decided and the event that tells it, all in one transaction.
     *
     * @template T of CorrectionRecord|SettlementRecord
     * @param callable(CorrectionRecord, array<string, mixed>, DbConnection, object): T $act
     * @param string|null $settlementId move and release: the settlement decided about, stored with the one that took it over
     * @param string|null $targetId move: the correction that took it over
     * @return T
     */
    private function decide(string $correctionId, string $seen, string $action, string $actor, ?string $note, callable $act, ?string $evidence = null, ?string $reasonCode = null, ?string $settlementId = null, ?string $targetId = null): CorrectionRecord|SettlementRecord
    {
        if (!EventValidator::boundedString($actor, 1, 64)) {
            throw new \InvalidArgumentException('A decision names its actor in 1 to 64 characters.');
        }

        // Read before the transaction, as the ledger does: it never changes.
        $originalId = $this->db()->table('afina_document_corrections')->where('uuid', $correctionId)->value('original_id')
            ?? throw new CorrectionException('correction_unknown', "No correction {$correctionId}.");

        return $this->db()->transaction(function (DbConnection $db) use ($originalId, $correctionId, $seen, $action, $actor, $note, $act, $evidence, $reasonCode, $settlementId, $targetId) {
            $original = $db->table('afina_documents')->where('id', $originalId)->lockForUpdate()->first();
            $options = $this->optionsOf($db, $original)[$correctionId] ?? null;

            if ($options === null || !hash_equals($options['seen'], $seen)) {
                throw new CorrectionException('changed', "Correction {$correctionId} changed since it was shown; nothing was stored.");
            }

            $row = $db->table('afina_document_corrections')->where('uuid', $correctionId)->first();
            $record = $this->queries->records($db, [$row])[0];
            $result = $act($record, $options, $db, $original);
            $settled = $result instanceof SettlementRecord;
            $rowId = static fn (string $uuid) => $db->table('afina_document_correction_settlements')->where('uuid', $uuid)->value('id');
            // Released: what the person was shown as held.
            $released = $action === self::RELEASE ? self::heldOf($record, $options, (string) $settlementId) : null;
            $amount = !$settled ? abs($record->netMinor) : $released['held_minor'] ?? $result->amountMinor;
            $note = $note === null || $original->restricted_at !== null ? null : SecretMask::redact($note, self::NOTE_MAX);

            $decisionId = (string) Str::uuid();
            $now = Carbon::now('UTC');

            $db->table(self::TABLE)->insert([
                'uuid' => $decisionId, 'correction_id' => $row->id, 'action' => $action,
                'settlement_id' => $settled ? $rowId($settlementId ?? $result->id) : null, 'amount_minor' => $amount, 'currency' => $record->currency, 'reason_code' => $reasonCode,
                'evidence' => $settled ? $result->evidence : $evidence, 'note' => $note === '' ? null : $note, 'actor' => $actor,
                'created_at' => $now->format('Y-m-d H:i:s.v'),
            ] + ($action === self::MOVE ? ['target_id' => $rowId($result->id)] : [])
                + ($released !== null && $this->queries->tracesHandOvers($db) ? ['handed_over_minor' => $released['hands_over_minor']] : []));

            $held = $settlementId === null ? null : self::heldOf($record, $options, $settlementId);
            $this->publish($db, CorrectionDecided::event($record, $original, [
                'decision_id' => $decisionId,
                'decision' => $action,
                'amount_minor' => $amount,
                'correcting_document_id' => $settled ? $record->documentId : $result->documentId,
                'settlement_id' => $settled ? $settlementId ?? $result->id : null,
                'settlement_kind' => $settled ? $result->kind : null,
                'refund_id' => $held['refund_id'] ?? ($settled ? $result->refundId() : null),
                'target_correction_id' => $targetId,
                'target_settlement_id' => $action === self::MOVE ? $result->id : null,
                'handed_over_minor' => $released['hands_over_minor'] ?? null,
                'reason_code' => $reasonCode,
            ], $actor, $now));

            // Read again: what was handed over is told by the decision just stored.
            return $released === null ? $result
                : array_values(array_filter($this->queries->records($db, [$row])[0]->settlements, static fn (SettlementRecord $s) => $s->id === $result->id))[0];
        });
    }

    /** Last in the transaction: publishers wait for each other until it ends. */
    private function publish(DbConnection $db, IntegrationEvent $event): void
    {
        $app = Container::getInstance();

        // aFina's service provider always binds one. Code that builds this class without it, as a package's test may, has no outbox.
        if ($this->publisher === null && !$app->bound(EventPublisher::class)) {
            return;
        }

        $publisher = $this->publisher ??= $app->make(EventPublisher::class);

        if ($publisher instanceof OutboxPublisher && !$publisher->joins($db)) {
            throw new \LogicException('The outbox uses another database connection, so the decision could not commit with its event.');
        }

        $publisher->publish($event);
    }

    /** settle(), where the same settlement again is refused: the person would be told that it was stored now, by them. */
    private function settle(CorrectionRecord $record, Settlement $settlement): SettlementRecord
    {
        if ($record->names($settlement->kind, $settlement->ref)) {
            throw new CorrectionException('already_recorded', "Correction {$record->id} holds {$settlement->kind} {$settlement->ref} already.");
        }

        return $this->ledger->settle($record->id, $settlement);
    }

    /** The correcting document of that number: linked to the original by the correction's relation, or the original itself for a cancellation. */
    private function numbered(DbConnection $db, object $original, CorrectionRecord $record, string $number): string
    {
        $named = array_values(array_filter($this->linkedDocuments($db, $original, $record->relation), static fn (array $d) => $d['number'] === $number));

        if ($named === [] && $record->relation === Correction::CANCELS && $original->number === $number) {
            return (string) $original->uuid;
        }

        return match (true) {
            count($named) === 1 => $named[0]['id'],
            $named !== [] => throw new CorrectionException('number_ambiguous', "Several documents linked to {$original->uuid} have the number {$number}."),
            $db->table('afina_documents')->where('environment', $original->environment)->where('number', $number)->exists() => throw new CorrectionException('not_linked',
                "The document {$number} is not recorded as {$record->relation} {$original->uuid}."),
            default => throw new CorrectionException('document_unknown', "aFina holds no document with the number {$number}."),
        };
    }

    /** @return list<array{id: string, number: ?string, issued: bool}> */
    private function linkedDocuments(DbConnection $db, object $original, string $relation): array
    {
        return $db->table('afina_document_links as l')->join('afina_documents as d', 'd.id', '=', 'l.document_id')->where('l.type', DocumentLink::DOCUMENT)
            ->where('l.relation', $relation)->where('l.target_id', $original->uuid)->where('d.environment', $original->environment)->orderBy('d.id')
            ->get(['d.uuid', 'd.number', 'd.lifecycle'])->unique('uuid')
            ->map(static fn (object $d) => ['id' => (string) $d->uuid, 'number' => $d->number, 'issued' => $d->lifecycle === DocumentStatus::ISSUED])->values()->all();
    }

    /** @return array<string, array<string, mixed>> as options() */
    private function optionsOf(DbConnection $db, object $original): array
    {
        $records = $this->queries->records($db, $db->table('afina_document_corrections')->where('original_id', $original->id)->orderBy('id')->get()->all());
        $credits = array_filter($records, static fn (CorrectionRecord $r) => $r->direction === CorrectionRecord::CREDIT && $r->outstandingMinor() > 0);
        $refunds = $credits === [] ? [] : $this->queries->refundsLeft($db, $original);
        $open = $credits === [] ? null : $this->queries->openMinor($db, $original, $records);
        $held = $this->held($db, $original, $records, $open);
        $taken = array_filter(array_map(static fn (CorrectionRecord $r) => $r->documentId, $records));
        $out = [];

        foreach ($records as $r) {
            $options = [];
            $owed = $r->outstandingMinor();

            if ($r->direction === CorrectionRecord::CREDIT && $owed > 0) {
                $options['settle'] = [
                    'outstanding_minor' => $owed,
                    'refunds' => array_values(array_map(static fn (array $f) => $f + ['settles_minor' => min($owed, $f['left_minor'])],
                        array_filter($refunds, static fn (array $f) => $f['currency'] === $r->currency))),
                    'applies_minor' => $open === null ? null : max(0, min($owed, $open)),
                ];
            } elseif ($r->status === CorrectionRecord::PENDING) {
                $options['record'] = ['documents' => array_values(array_filter($this->linkedDocuments($db, $original, $r->relation),
                    static fn (array $d) => $d['issued'] && $d['number'] !== null && ($d['id'] === $r->documentId || !in_array($d['id'], $taken, true))))];
                $options['abandon'] = $r->blockedCode !== null;
            } elseif (isset($held[$r->id])) {
                $options['held'] = $held[$r->id];
            }

            if ($options !== []) {
                $seen = [$r->id, $r->status, $r->blockedCode, $r->documentId, array_map(static fn (SettlementRecord $s) => [$s->id, $s->status], $r->settlements), $options];
                $out[$r->id] = $options + ['seen' => hash('sha256', (string) json_encode($seen, JSON_THROW_ON_ERROR))];
            }
        }

        return $out;
    }

    /**
     * What withdrawn corrections still hold and which corrections that stand can take it over, by correction id.
     *
     * @param list<CorrectionRecord> $records
     * @param int|null $open what the document itself has open, null when not known
     * @return array<string, list<array{id: string, kind: string, refund_id: ?string, held_minor: int, hands_over_minor: int, targets: list<array{correction: string, key: string, document_id: ?string, takes_minor: int}>}>>
     */
    private function held(DbConnection $db, object $original, array $records, ?int $open): array
    {
        $undecided = $this->queries->tracesMoves($db) ? $this->queries->undecided($db, $records) : [];
        $refunds = $undecided === [] ? [] : array_column($this->queries->refundsLeft($db, $original, true), 'left_minor', 'id');
        $identified = array_filter(array_merge([], ...array_map(static fn (CorrectionRecord $r) => array_column($r->settlements, 'identifiedAs'), $records)));
        $failed = $undecided === [] || $identified === [] ? []
            : array_flip($db->table('afina_refunds')->whereIn('uuid', $identified)->where('status', 'failed')->pluck('uuid')->all());
        $out = [];

        foreach ($undecided === [] ? [] : $records as $r) {
            foreach ($r->settlements as $s) {
                if (!isset($undecided[$s->id])) {
                    continue;
                }

                $targets = [];
                // An external refund identified as an aFina one is that refund's money too; a failed one says nothing about it.
                $refundId = $s->refundId();
                $ofRefund = $refundId === null || isset($failed[$refundId]) ? PHP_INT_MAX : $s->heldMinor() - $s->heldRefundMinor() + ($refunds[$refundId] ?? 0);

                foreach ($records as $t) {
                    $takes = $t->direction !== $r->direction ? 0 : min($undecided[$s->id], $t->outstandingMinor(), $ofRefund, match ($s->kind) {
                        Settlement::REFUND => PHP_INT_MAX,
                        Settlement::APPLIED => $open ?? 0,
                        // Its ref is the same money: a correction that names it already does not take it twice.
                        default => $t->names($s->kind, $s->ref) ? 0 : PHP_INT_MAX,
                    });

                    if ($takes > 0) {
                        $targets[] = ['correction' => $t->id, 'key' => $t->key, 'document_id' => $t->documentId, 'takes_minor' => $takes];
                    }
                }

                $out[$r->id][] = ['id' => $s->id, 'kind' => $s->kind, 'refund_id' => $s->refundId(), 'held_minor' => $undecided[$s->id],
                    'hands_over_minor' => match (true) {
                        // A refund is followed as one, and a credit applied to the document was never money.
                        in_array($s->kind, [Settlement::REFUND, Settlement::APPLIED], true) => 0,
                        $refundId !== null && isset($failed[$refundId]) => $undecided[$s->id],
                        default => min($undecided[$s->id], $s->heldMinor() - $s->heldRefundMinor()),
                    }, 'targets' => $targets];
            }
        }

        return $out;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
