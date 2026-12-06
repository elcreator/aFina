<?php

namespace Elcreator\aFina\Outbox;

use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;

/** Reads stored event records, rebuilt from their canonical envelope bytes. */
final class EventStore
{
    public function __construct(private ?string $connection = null)
    {
    }

    public function find(string $eventId): ?EventRecord
    {
        $row = $this->db()->table('afina_events')->where('event_id', $eventId)->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Committed records after a stream position, in stream order. Stops before the
     * first missing position, so a checkpoint never moves past a position that
     * could still appear; the serialized allocator leaves none.
     *
     * @return list<EventRecord>
     */
    public function after(int $streamSeq, int $limit = 100): array
    {
        $rows = $this->db()->table('afina_events')
            ->where('stream_seq', '>', $streamSeq)
            ->orderBy('stream_seq')
            ->limit(max(1, $limit))
            ->get();

        $records = [];
        $expected = $streamSeq + 1;

        foreach ($rows as $row) {
            if ((int) $row->stream_seq !== $expected++) {
                break;
            }

            $records[] = self::hydrate($row);
        }

        return $records;
    }

    /** Never from the payload or timestamp columns: the database may reorder JSON or shift time zones. */
    public static function hydrate(object $row): EventRecord
    {
        return new EventRecord(
            IntegrationEvent::fromJson($row->canonical_bytes),
            (int) $row->stream_seq,
            $row->aggregate_key,
            (int) $row->aggregate_seq,
            $row->payload_hash,
            $row->residency,
            $row->redactions === null ? [] : json_decode($row->redactions, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
