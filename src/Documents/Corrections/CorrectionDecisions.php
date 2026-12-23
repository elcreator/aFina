<?php

namespace Elcreator\aFina\Documents\Corrections;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a person decides about the corrections of a document, for the manager's Documents tab: what settled a credit,
 * that a reserved correction was issued by hand, or that none is due. Each decision goes through CorrectionLedger, whose
 * refusals stand, and is kept with who took it. Nothing here moves money or asks for a refund.
 *
 * options() gives each correction's choices with `seen`, a fingerprint of what they were made from. A decision takes it
 * back and is refused (`changed`) when anything differs under the original's lock, so of two people deciding from the
 * same page only the first is recorded. The caller checks the permission (afina_refund).
 */
final class CorrectionDecisions
{
    public const SETTLE = 'settle';
    public const RECORD = 'record';
    public const ABANDON = 'abandon';

    /** Why a person takes back a blocked reservation. */
    public const ABANDON_REASONS = ['no_correction_due', 'corrected_otherwise', 'reserved_by_mistake'];

    public const NOTE_MAX = 500;

    private const TABLE = 'afina_document_correction_decisions';

    private CorrectionQueries $queries;
    private CorrectionLedger $ledger;

    public function __construct(?CorrectionQueries $queries = null, ?CorrectionLedger $ledger = null, private ?string $connection = null)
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
     * holds for it. `abandon`: whether it may be taken back.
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
     * @param list<string> $correctionIds
     * @return array<string, list<array{action: string, amount_minor: int, currency: string, reason_code: ?string, evidence: ?string, note: ?string, actor: string, at: string}>>
     */
    public function history(array $correctionIds): array
    {
        $out = [];
        $rows = $this->db()->table(self::TABLE . ' as d')->join('afina_document_corrections as c', 'c.id', '=', 'd.correction_id')
            ->whereIn('c.uuid', $correctionIds)->orderBy('d.id')->get(['c.uuid as correction', 'd.*']);

        foreach ($rows as $r) {
            $out[(string) $r->correction][] = ['action' => (string) $r->action, 'amount_minor' => (int) $r->amount_minor, 'currency' => (string) $r->currency,
                'reason_code' => $r->reason_code, 'evidence' => $r->evidence, 'note' => $r->note, 'actor' => (string) $r->actor,
                'at' => Timestamp::format(Carbon::parse((string) $r->created_at, 'UTC'))];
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

            return $this->settle($record, new Settlement(Settlement::REFUND, self::freeRef($record, Settlement::REFUND, $refundId), $refund['settles_minor'],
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

            return $this->settle($record, new Settlement(Settlement::APPLIED, self::freeRef($record, Settlement::APPLIED, $record->originalId), $amount,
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
     * One decision: the original locked before anything is read, the choices compared with what the person saw, the
     * ledger's call, and who decided, all in one transaction.
     *
     * @template T of CorrectionRecord|SettlementRecord
     * @param callable(CorrectionRecord, array<string, mixed>, DbConnection, object): T $act
     * @return T
     */
    private function decide(string $correctionId, string $seen, string $action, string $actor, ?string $note, callable $act, ?string $evidence = null, ?string $reasonCode = null): CorrectionRecord|SettlementRecord
    {
        if (!EventValidator::boundedString($actor, 1, 64)) {
            throw new \InvalidArgumentException('A decision names its actor in 1 to 64 characters.');
        }

        // Read before the transaction, as the ledger does: it never changes.
        $originalId = $this->db()->table('afina_document_corrections')->where('uuid', $correctionId)->value('original_id')
            ?? throw new CorrectionException('correction_unknown', "No correction {$correctionId}.");

        return $this->db()->transaction(function (DbConnection $db) use ($originalId, $correctionId, $seen, $action, $actor, $note, $act, $evidence, $reasonCode) {
            $original = $db->table('afina_documents')->where('id', $originalId)->lockForUpdate()->first();
            $options = $this->optionsOf($db, $original)[$correctionId] ?? null;

            if ($options === null || !hash_equals($options['seen'], $seen)) {
                throw new CorrectionException('changed', "Correction {$correctionId} changed since it was shown; nothing was stored.");
            }

            $row = $db->table('afina_document_corrections')->where('uuid', $correctionId)->first();
            $record = $this->queries->records($db, [$row])[0];
            $result = $act($record, $options, $db, $original);
            $settled = $result instanceof SettlementRecord;
            $note = $note === null || $original->restricted_at !== null ? null : SecretMask::redact($note, self::NOTE_MAX);

            $db->table(self::TABLE)->insert([
                'uuid' => (string) Str::uuid(), 'correction_id' => $row->id, 'action' => $action,
                'settlement_id' => $settled ? $db->table('afina_document_correction_settlements')->where('uuid', $result->id)->value('id') : null,
                'amount_minor' => $settled ? $result->amountMinor : abs($record->netMinor), 'currency' => $record->currency, 'reason_code' => $reasonCode,
                'evidence' => $settled ? $result->evidence : $evidence, 'note' => $note === '' ? null : $note, 'actor' => $actor,
                'created_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.v'),
            ]);

            return $result;
        });
    }

    /** settle(), where the same settlement again is refused: the person would be told that it was stored now, by them. */
    private function settle(CorrectionRecord $record, Settlement $settlement): SettlementRecord
    {
        foreach ($record->settlements as $s) {
            if ($s->kind === $settlement->kind && $s->ref === $settlement->ref) {
                throw new CorrectionException('already_recorded', "Correction {$record->id} holds {$s->kind} {$s->ref} already.");
            }
        }

        return $this->ledger->settle($record->id, $settlement);
    }

    /** The ref, or `ref#n` for the next part when the correction holds that one already. */
    private static function freeRef(CorrectionRecord $record, string $kind, string $ref): string
    {
        $held = array_map(static fn (SettlementRecord $s) => $s->kind === $kind ? $s->ref : null, $record->settlements);

        for ($free = $ref, $n = 2; in_array($free, $held, true); $n++) {
            $free = $ref . '#' . $n;
        }

        return $free;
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
            }

            if ($options !== []) {
                $seen = [$r->id, $r->status, $r->blockedCode, $r->documentId, array_map(static fn (SettlementRecord $s) => [$s->id, $s->status], $r->settlements), $options];
                $out[$r->id] = $options + ['seen' => hash('sha256', (string) json_encode($seen, JSON_THROW_ON_ERROR))];
            }
        }

        return $out;
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
