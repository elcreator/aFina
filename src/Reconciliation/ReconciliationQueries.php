<?php

namespace Elcreator\aFina\Reconciliation;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Timestamp;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/** Reads of the reconciliation records. Stored values are normalized, and personal ones are fingerprints only. */
final class ReconciliationQueries
{
    public const RECORDS = 'afina_reconciliations';
    public const OBSERVATIONS = 'afina_reconciliation_observations';
    public const BASELINES = 'afina_reconciliation_baselines';
    public const LOG = 'afina_reconciliation_log';
    public const REVIEWS = 'afina_reconciliation_reviews';

    public function __construct(private ?string $connection = null)
    {
    }

    public function find(EntityIdentity $identity): ?ReconciliationRecord
    {
        return $this->one('identity_hash', $identity->hash());
    }

    public function get(string $id): ?ReconciliationRecord
    {
        return $this->one('uuid', $id);
    }

    /**
     * The external entities linked to a local one, such as the documents of an order, oldest first.
     *
     * @return list<ReconciliationRecord>
     */
    public function ofLocal(Subject $local, ?string $provider = null): array
    {
        return array_map($this->hydrate(...), array_values($this->db()->table(self::RECORDS)
            ->where(['local_source' => $local->source, 'local_type' => $local->entityType, 'local_id' => $local->entityId])
            ->when($provider !== null, static fn ($q) => $q->where('provider', $provider))->orderBy('id')->get()->all()));
    }

    /**
     * What both sides had at the last reading and what they agreed on, field by field, for a person (Values::shown()):
     * null when nothing is stored, `********` for a hidden text, `(reason)` for what could not be read.
     *
     * @return array<string, array{local: ?string, agreed_local: ?string, agreed_external: ?string, external: ?string}>
     */
    public function shown(string $id, EntitySchema $schema): array
    {
        $row = $this->db()->table(self::RECORDS)->where('uuid', $id)->first();

        if ($row === null) {
            return [];
        }

        [$agreedLocal, $agreedExternal] = $this->baseline($row->baseline_id);
        $sides = ['local' => $this->observation($row->local_observation_id), 'agreed_local' => $agreedLocal, 'agreed_external' => $agreedExternal,
            'external' => $this->observation($row->external_observation_id)];

        return array_map(static fn (FieldSpec $field) => array_map(static fn (?Snapshot $side) => Values::shown($side?->value($field)), $sides), $schema->fields);
    }

    /**
     * The changes of a record, oldest first. A decision is the event `decided`, with the ids of what it was about.
     *
     * @return list<array{id: int, revision: int, event: string, data: array<string, mixed>, actor: ?string, reason: ?string, at: string}>
     */
    public function history(string $id, ?string $event = null): array
    {
        $rows = $this->db()->table(self::LOG . ' as l')->join(self::RECORDS . ' as r', 'r.id', '=', 'l.reconciliation_id')->where('r.uuid', $id)
            ->when($event !== null, static fn ($q) => $q->where('l.event', $event))->orderBy('l.id')->get(['l.*'])->all();

        return array_map(static fn (object $row) => ['id' => (int) $row->id, 'revision' => (int) $row->revision, 'event' => (string) $row->event, 'data' => self::decode($row->data),
            'actor' => $row->actor, 'reason' => $row->reason, 'at' => Timestamp::format(Carbon::parse((string) $row->created_at))], array_values($rows));
    }

    /** Whether any record belongs to the connection, such as before deleting it. */
    public function existsForConnection(string $connectionId, ?string $provider = null): bool
    {
        return $this->db()->table(self::RECORDS)->where('connection_id', $connectionId)->when($provider !== null, static fn ($q) => $q->where('provider', $provider))->exists();
    }

    /** @internal */
    public function observation(int|string|null $id): ?Snapshot
    {
        $row = $id === null ? null : $this->db()->table(self::OBSERVATIONS)->where('id', $id)->sharedLock()->first();

        return $row === null ? null : Snapshot::fromArray(self::decode($row->content));
    }

    /**
     * @return array{0: ?Snapshot, 1: ?Snapshot, 2: list<string>} both sides, and the fields accepted as different
     * @internal
     */
    public function baseline(int|string|null $id): array
    {
        $row = $id === null ? null : $this->db()->table(self::BASELINES)->where('id', $id)->sharedLock()->first();

        return $row === null ? [null, null, []] : [Snapshot::fromArray(self::decode($row->local)), Snapshot::fromArray(self::decode($row->external)), array_values(self::decode($row->accepted))];
    }

    /** @internal */
    public function hydrate(object $row): ReconciliationRecord
    {
        $decision = $row->decision_id === null ? null : $this->db()->table(self::LOG)->where('id', $row->decision_id)->first();

        return new ReconciliationRecord(
            (string) $row->uuid,
            new EntityIdentity($row->provider, $row->environment, $row->entity_type, (string) $row->stable_id, (string) $row->connection_id, (string) $row->organization),
            $row->local_id === null ? null : Subject::of(['source' => $row->local_source, 'entity_type' => $row->local_type, 'entity_id' => (string) $row->local_id]),
            (int) $row->revision,
            $row->classification,
            self::decode($row->comparison),
            $row->review_code,
            $decision === null ? null : ['id' => (int) $decision->id, 'action' => (string) self::decode($decision->data)['action'], 'actor' => (string) $decision->actor, 'reason' => $decision->reason],
            self::writing($row),
            $row->baseline_id === null ? null : (int) $row->baseline_id,
            $row->local_revision,
            $row->external_revision,
            $row->checked_at,
            $row->recheck_at,
            $row->failure,
        );
    }

    /** @internal */
    public static function writing(object $row): bool
    {
        return $row->write_key !== null && $row->write_until > Timestamp::format(Carbon::now());
    }

    /**
     * @return array<string, mixed>
     * @internal
     */
    public static function decode(?string $json): array
    {
        return $json === null ? [] : (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function one(string $column, string $value): ?ReconciliationRecord
    {
        $row = $this->db()->table(self::RECORDS)->where($column, $value)->first();

        return $row === null ? null : $this->hydrate($row);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
