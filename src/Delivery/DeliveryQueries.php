<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only views of deliveries and consumer pauses for packages, which never query `afina_deliveries`,
 * `afina_events` or `afina_consumer_pauses` themselves. Lists are newest first (last change, then creation).
 */
final class DeliveryQueries
{
    /** The most rows one list() call returns. */
    public const MAX_LIMIT = 500;

    private const COLUMNS = ['d.id', 'd.consumer_id', 'd.event_id', 'd.status', 'd.attempts', 'd.next_at', 'd.last_error', 'd.remedy', 'd.error_code',
        'd.remote_receipt', 'd.created_at', 'd.updated_at', 'd.completed_at', 'd.park_code', 'd.park_reason', 'd.wake_on', 'd.parked_at',
        'd.parked_ts', 'd.parked_until', 'd.parked_until_ts', 'd.park_checks', 'e.event_type', 'e.source', 'e.source_entity_type', 'e.source_entity_id'];

    /** What EventStore::hydrate() reads, for the payload. */
    private const EVENT_COLUMNS = ['e.canonical_bytes', 'e.stream_seq', 'e.aggregate_key', 'e.aggregate_seq', 'e.payload_hash', 'e.residency', 'e.redactions'];

    /** @param Minimiser|null $minimiser the site's policies; null takes the container's, as the delivery worker does */
    public function __construct(private ?Minimiser $minimiser = null, private ?string $connection = null)
    {
    }

    /**
     * Deliveries of the consumer by status.
     *
     * @return array<string, int> every DeliveryStatus value, 0 when it has none
     */
    public function statusCounts(string $consumerId): array
    {
        $counts = array_fill_keys(DeliveryStatus::ALL, 0);

        foreach ($this->db()->table('afina_deliveries')->selectRaw('status, count(*) as n')->where('consumer_id', $consumerId)->groupBy('status')->get() as $row) {
            if (array_key_exists((string) $row->status, $counts)) {
                $counts[(string) $row->status] = (int) $row->n;
            }
        }

        return $counts;
    }

    /** The consumer's delivery of one event; null when it has none. */
    public function find(string $consumerId, string $eventId, bool $withPayload = false): ?DeliveryRecord
    {
        $row = $this->select($withPayload)->where('d.consumer_id', $consumerId)->where('d.event_id', $eventId)->first();

        return $row === null ? null : $this->record($row, $withPayload);
    }

    /**
     * find() for Parking::hold(): locks the delivery row, and only that one, to the end of the caller's transaction.
     * Everything that can change comes from the locking read, as a plain read could show an older snapshot.
     *
     * @internal packages call Parking::hold()
     */
    public function locked(string $consumerId, string $eventId): ?DeliveryRecord
    {
        $db = $this->db();
        // First, as the delivery is the last lock. An event's identity never changes; the shared read finds one stored
        // after the transaction's snapshot.
        $event = static fn () => $db->table('afina_events')->where('event_id', $eventId)->select(['event_type', 'source', 'source_entity_type', 'source_entity_id']);
        $identity = $event()->first() ?? $event()->sharedLock()->first();

        if ($identity === null) {
            return null;
        }

        $delivery = static fn () => $db->table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', $consumerId);

        if ($db->getDriverName() === 'sqlite') {
            // No row locks there: a write that changes nothing takes the database's write lock.
            $delivery()->update(['status' => $db->raw('status')]);
        }

        $row = $delivery()->lockForUpdate()->first();

        return $row === null ? null : $this->record((object) ((array) $row + (array) $identity), false);
    }

    /**
     * Only the status of the delivery of an event to a consumer, such as another package's consumer whose work yours
     * waits for; null when that consumer has no delivery of the event.
     */
    public function statusOf(string $consumerId, string $eventId): ?string
    {
        $status = $this->db()->table('afina_deliveries')->where('consumer_id', $consumerId)->where('event_id', $eventId)->value('status');

        return $status === null ? null : (string) $status;
    }

    /**
     * Deliveries of one consumer, newest first. Page with $offset; the order is stable for rows that do not change.
     *
     * @param int $limit 1 to MAX_LIMIT
     * @return list<DeliveryRecord>
     */
    public function list(DeliveryFilter $filter, int $limit = 50, int $offset = 0): array
    {
        if ($filter->entityIds === []) {
            return [];
        }

        $query = $this->select($filter->withPayload)->where('d.consumer_id', $filter->consumerId)
            ->when($filter->statuses !== [], static fn (Builder $q) => $q->whereIn('d.status', $filter->statuses))
            ->when($filter->eventType !== null, static fn (Builder $q) => $q->where('e.event_type', $filter->eventType))
            ->when($filter->source !== null, static fn (Builder $q) => $q->where('e.source', $filter->source))
            ->when($filter->exceptSource !== null, static fn (Builder $q) => $q->where('e.source', '!=', $filter->exceptSource))
            ->when($filter->entityType !== null, static fn (Builder $q) => $q->where('e.source_entity_type', $filter->entityType))
            ->when($filter->entityIds !== null, static fn (Builder $q) => $q->whereIn('e.source_entity_id', array_values(array_unique($filter->entityIds))))
            // `!` escapes the wildcards on every driver; SQLite has no default LIKE escape.
            // PostgreSQL's like is case-sensitive, unlike MySQL collations and SQLite: ilike matches them.
            ->when($filter->errorContains !== null, static fn (Builder $q) => $q->whereRaw($q->getGrammar()->wrap('d.last_error') . ' ' . ($q->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like') . " ? escape '!'",
                ['%' . strtr((string) $filter->errorContains, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%']));

        $rows = $query->orderByDesc('d.updated_at')->orderByDesc('d.created_at')->orderByDesc('d.id')
            ->offset(max(0, $offset))->limit(max(1, min(self::MAX_LIMIT, $limit)))->get();

        return array_values($rows->map(fn (object $row) => $this->record($row, $filter->withPayload))->all());
    }

    /** The consumer's pause state; not paused when it never waited. */
    public function pause(string $consumerId): ConsumerPauseState
    {
        $row = $this->db()->table('afina_consumer_pauses')->where('consumer_id', $consumerId)->first();
        $paused = $row !== null && $row->paused_at !== null;

        return new ConsumerPauseState(
            $consumerId,
            $paused,
            $paused && $row->reason !== null ? (string) $row->reason : null,
            $paused ? self::time($row->paused_at) : null,
            $paused ? self::time($row->probe_at) : null,
            (int) ($row->waits ?? 0),
        );
    }

    private function select(bool $withPayload): Builder
    {
        return $this->db()->table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
            ->select($withPayload ? [...self::COLUMNS, ...self::EVENT_COLUMNS] : self::COLUMNS);
    }

    private function record(object $row, bool $withPayload): DeliveryRecord
    {
        $failure = Remedy::fromRow($row->last_error, $row->remedy);
        $code = (string) ($row->error_code ?? '');
        $receipt = $row->remote_receipt === null ? null : json_decode((string) $row->remote_receipt, true);

        return new DeliveryRecord(
            (string) $row->id,
            (string) $row->consumer_id,
            (string) $row->event_id,
            (string) $row->event_type,
            (string) $row->source,
            (string) $row->source_entity_type,
            (string) $row->source_entity_id,
            (string) $row->status,
            (int) $row->attempts,
            // Rows from before the error_code column carry the code only in the text.
            $code !== '' ? $code : ErrorCode::of($failure['error']),
            $failure['error'] === '' ? '' : ErrorCode::redact($failure['error'], $code),
            $failure['remedy'],
            is_array($receipt) ? $receipt : null,
            in_array($row->status, DeliveryStatus::DUE, true) ? self::time($row->next_at) : null,
            self::time($row->created_at),
            self::time($row->updated_at),
            self::time($row->completed_at),
            self::park($row),
            $withPayload ? $this->payload($row) : null,
        );
    }

    private static function park(object $row): ?DeliveryPark
    {
        if ($row->park_code === null) {
            return null;
        }

        return new DeliveryPark(
            (string) $row->park_code,
            SecretMask::redact((string) $row->park_reason),
            Parking::subjectsOf($row->wake_on),
            self::kept($row, 'parked_at'),
            self::kept($row, 'parked_until'),
            (int) $row->park_checks,
        );
    }

    /** @return array<string, mixed>|null */
    private function payload(object $row): ?array
    {
        try {
            return $this->minimiser()->project(EventStore::hydrate($row), (string) $row->consumer_id)->event->payload;
        } catch (\Throwable) {
            // An unreadable event or card data in the payload: the consumer gets no view, so neither does this list.
            return null;
        }
    }

    private function minimiser(): Minimiser
    {
        if ($this->minimiser === null) {
            $container = Container::getInstance();
            $this->minimiser = $container->bound(Minimiser::class) ? $container->make(Minimiser::class) : new Minimiser();
        }

        return $this->minimiser;
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return $value === null || $value === '' ? null : Carbon::parse((string) $value)->utc()->toImmutable();
    }

    /** A moment kept in both columns (EventTime). */
    private static function kept(object $row, string $column): ?\DateTimeImmutable
    {
        $at = EventTime::read($row, $column, EventTime::LATER);

        return $at === null ? null : Carbon::instance($at)->toImmutable();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
