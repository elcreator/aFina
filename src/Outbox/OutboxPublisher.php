<?php

namespace Elcreator\aFina\Outbox;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\DocumentContract;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\PublishResult;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Minimisation\ForbiddenDataException;
use Elcreator\aFina\Minimisation\PanScanner;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transactional outbox: the event row and its delivery rows are written in one
 * transaction on the kernel connection, joining the caller's when one is open,
 * so a rollback leaves neither. Workers see them only after commit.
 *
 * stream_seq comes from a serialized allocator, not an auto-increment. The first
 * statement increments the `stream` counter row, which takes an InnoDB row lock
 * (MySQL 8 / MariaDB 10.6) or the SQLite write lock, held until the outermost
 * commit. A later publisher waits there, so numbers are handed out in commit
 * order, and a rollback returns its number: readers never meet a gap that fills
 * in later. The cost is that publishers serialize until commit, so publish late
 * in the source transaction. A post-commit journal drain would avoid that wait,
 * but needs a relay process and could not return stream_seq to the caller.
 *
 * A new event also wakes the parked deliveries waiting on its subject (Parking), in the same
 * transaction: a rollback wakes nobody.
 *
 * A PaymentCaptured, PaymentRefunded or PaymentFailed that breaks the payment event contract is
 * refused before anything is written (PaymentContract), whoever publishes it; so is a DocumentIssued or
 * DocumentStatusChanged that breaks the document event contract (DocumentContract), and a subscription event
 * that breaks the subscription event contract (SubscriptionContract).
 */
final class OutboxPublisher implements EventPublisher
{
    public const STREAM = 'stream';

    public function __construct(
        private SubscriptionRegistry $subscriptions,
        private string $residency,
        private ?string $connection = null,
    ) {
        if ($residency === '' || strlen($residency) > 32) {
            throw new \InvalidArgumentException('Residency is 1 to 32 bytes.');
        }
    }

    public function publish(IntegrationEvent $event): PublishResult
    {
        PaymentContract::assertValid($event);
        DocumentContract::assertValid($event);
        SubscriptionContract::assertValid($event);

        // Before the counter, the serialization and the hash: card data is never stored or hashed.
        $hit = PanScanner::find($event->payload);

        if ($hit !== null) {
            throw new ForbiddenDataException($hit);
        }

        $db = $this->db();
        $joined = $db->transactionLevel() > 0;

        // Always a transaction: under autocommit the counter lock would end before the event insert.
        return $db->transaction(fn () => $this->write($db, $event, $joined));
    }

    /** Whether a source write on this connection shares the publisher's transaction. */
    public function joins(DbConnection $source): bool
    {
        // Identity, not equal settings: a second connection object is a second transaction.
        return $source === $this->db();
    }

    private function write(DbConnection $db, IntegrationEvent $event, bool $joined): PublishResult
    {
        $counter = $db->table('afina_sequences')->where('name', self::STREAM);

        if ($counter->clone()->increment('value') !== 1) {
            throw new OutboxException('The stream counter row is missing; run the aFina migrations.');
        }

        $canonical = $event->toJson();
        $canonicalHash = 'sha256:' . hash('sha256', $canonical);
        // Locking reads from here on: under REPEATABLE READ a plain read could use a snapshot older than the lock.
        $existing = $db->table('afina_events')->where('event_id', $event->event_id)->lockForUpdate()->first();

        if ($existing !== null) {
            $counter->clone()->decrement('value');

            if (!hash_equals($existing->canonical_hash, $canonicalHash)) {
                throw new OutboxException("Event {$event->event_id} is already stored with different content.");
            }

            return new PublishResult(EventStore::hydrate($existing), $this->storedConsumers($db, $event->event_id), true, $joined);
        }

        $streamSeq = (int) $counter->clone()->value('value');
        $aggregateSeq = 1 + (int) $db->table('afina_events')
            ->where('source', $event->source)
            ->where('source_entity_type', $event->source_entity_type)
            ->where('source_entity_id', $event->source_entity_id)
            ->orderByDesc('aggregate_seq')
            ->lockForUpdate() // PostgreSQL refuses FOR UPDATE on an aggregate, so lock the newest row instead
            ->value('aggregate_seq');

        $record = EventRecord::forEvent($event, $streamSeq, $this->residency, $aggregateSeq);
        $now = Carbon::now();

        $db->table('afina_events')->insert([
            'event_id' => $event->event_id,
            'event_type' => $event->event_type,
            'schema_version' => $event->schema_version,
            'source' => $event->source,
            'source_entity_type' => $event->source_entity_type,
            'source_entity_id' => $event->source_entity_id,
            'connection_id' => $event->connection_id,
            'occurred_at' => self::dateTime($event->occurred_at),
            'recorded_at' => self::dateTime($event->recorded_at),
            'correlation_id' => $event->correlation_id,
            'causation_id' => $event->causation_id,
            'payload' => Jcs::encode($event->toArray()['payload']),
            'stream_seq' => $streamSeq,
            'aggregate_key' => $record->aggregate_key,
            'aggregate_seq' => $aggregateSeq,
            'payload_hash' => $record->payload_hash,
            'residency' => $this->residency,
            'redactions' => null,
            'canonical_bytes' => $canonical,
            'canonical_hash' => $canonicalHash,
            'created_at' => $now,
        ]);

        $consumers = $this->subscriptions->consumersFor($event);

        if ($consumers !== []) {
            $db->table('afina_deliveries')->insert(array_map(static fn (string $consumer) => [
                'id' => (string) Str::uuid(),
                'event_id' => $event->event_id,
                'consumer_id' => $consumer,
                'status' => 'queued',
                'attempts' => 0,
                'next_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], $consumers));
        }

        Parking::wakeKey($db, $record->aggregate_key, $now, null, false);

        return new PublishResult($record, $consumers, false, $joined);
    }

    /** @return list<string> */
    private function storedConsumers(DbConnection $db, string $eventId): array
    {
        return $db->table('afina_deliveries')->where('event_id', $eventId)->orderBy('consumer_id')
            ->pluck('consumer_id')->map(static fn ($id) => (string) $id)->all();
    }

    private static function dateTime(string $rfc3339): string
    {
        return Timestamp::parse($rfc3339)->format('Y-m-d H:i:s.v');
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
