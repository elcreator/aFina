<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Operator actions on single deliveries (R-12), resume of a paused consumer, and pause or
 * resume of a consumer's history lane. Each one is a conditional update plus an
 * append-only row in afina_delivery_actions with the actor and reason.
 *
 * Redelivery reuses the same row and event id, so subscriber idempotency on the
 * event id still holds; it never creates a new event.
 */
final class DeliveryOperations
{
    public const REDELIVER = 'redeliver';
    public const IGNORE = 'ignore';
    public const RESUME = 'resume';
    public const PAUSE_HISTORY = 'pause_history';
    public const RESUME_HISTORY = 'resume_history';

    private ConsumerPauses $pauses;

    private HistoryLane $history;

    public function __construct(private ?string $connection = null, ?ConsumerPauses $pauses = null, ?HistoryLane $history = null)
    {
        $this->pauses = $pauses ?? new ConsumerPauses(connection: $connection);
        $this->history = $history ?? new HistoryLane(connection: $connection);
    }

    /**
     * Stops claiming the consumer's history deliveries until resumeHistory(); live deliveries
     * carry on. Recorded like resume(), with the consumer_id.
     */
    public function pauseHistory(string $consumerId, string $actorId, string $reason): void
    {
        $this->historyLane($consumerId, $actorId, $reason, self::PAUSE_HISTORY);
    }

    /** Lets the consumer's history deliveries go again, within the history rate. */
    public function resumeHistory(string $consumerId, string $actorId, string $reason): void
    {
        $this->historyLane($consumerId, $actorId, $reason, self::RESUME_HISTORY);
    }

    private function historyLane(string $consumerId, string $actorId, string $reason, string $action): void
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $db = $this->db();
        $logs = [];

        $db->transaction(function () use ($db, $consumerId, $actorId, $reason, $action, &$logs) {
            $now = Carbon::now();
            $pause = $action === self::PAUSE_HISTORY;
            $logs = $pause ? $this->history->pauseLocked($db, $consumerId, $now) : $this->history->resumeLocked($db, $consumerId, $now);

            if ($logs === null) {
                throw new DeliveryException("The history lane of {$consumerId} is " . ($pause ? 'paused already.' : 'not paused.'));
            }

            $this->record($db, '', $consumerId, $action, $pause ? 'running' : 'paused', $actorId, $reason, $now);
        });

        $this->history->log($logs ?? []);
    }

    /**
     * Lifts a consumer's pause at once instead of waiting for the next successful probe.
     * The row in afina_delivery_actions has an empty delivery_id and the consumer_id.
     */
    public function resume(string $consumerId, string $actorId, string $reason): void
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $db = $this->db();
        $logs = [];

        $db->transaction(function () use ($db, $consumerId, $actorId, $reason, &$logs) {
            $now = Carbon::now();
            $logs = $this->pauses->resumeLocked($db, $consumerId, $now);

            if ($logs === null) {
                throw new DeliveryException("Consumer {$consumerId} is not paused.");
            }

            $this->record($db, '', $consumerId, self::RESUME, 'paused', $actorId, $reason, $now);
        });

        $this->pauses->log($logs ?? []);
    }

    /** Queues a dead or ignored delivery again with a fresh attempt budget and wait limit. */
    public function redeliver(string $deliveryId, string $actorId, string $reason): void
    {
        $now = Carbon::now();

        $this->transition($deliveryId, $actorId, $reason, self::REDELIVER, [DeliveryStatus::DEAD, DeliveryStatus::IGNORED], [
            'status' => DeliveryStatus::QUEUED,
            'attempts' => 0,
            'waits' => 0,
            'first_wait_at' => null,
            'next_at' => $now,
            'completed_at' => null,
        ]);
    }

    /**
     * Settles a delivery without running it, which releases later events of the
     * same aggregate for that consumer. A running delivery has to finish or lose its lease first.
     */
    public function ignore(string $deliveryId, string $actorId, string $reason): void
    {
        $this->transition($deliveryId, $actorId, $reason, self::IGNORE, [DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::DEAD], [
            'status' => DeliveryStatus::IGNORED,
            'completed_at' => Carbon::now(),
        ]);
    }

    /**
     * @param list<string> $from
     * @param array<string, mixed> $values
     */
    private function transition(string $id, string $actorId, string $reason, string $action, array $from, array $values): void
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $db = $this->db();

        $db->transaction(function () use ($db, $id, $actorId, $reason, $action, $from, $values) {
            $row = $db->table('afina_deliveries')->where('id', $id)->lockForUpdate()->first();

            if ($row === null) {
                throw new DeliveryException("Delivery {$id} does not exist.");
            }

            if (!in_array($row->status, $from, true)) {
                throw new DeliveryException("Delivery {$id} is {$row->status}; {$action} applies to " . implode(', ', $from) . '.');
            }

            $now = Carbon::now();
            $updated = $db->table('afina_deliveries')->where('id', $id)->where('status', $row->status)
                ->update($values + ['lease_token' => null, 'lease_until' => null, 'updated_at' => $now]);

            if ($updated !== 1) {
                throw new DeliveryException("Delivery {$id} changed concurrently; try again.");
            }

            $this->record($db, $id, (string) $row->consumer_id, $action, (string) $row->status, $actorId, $reason, $now);
        });
    }

    /** @return array{0: string, 1: string} the trimmed operator id and reason */
    private static function operator(string $actorId, string $reason): array
    {
        $actorId = trim($actorId);
        $reason = trim($reason);

        if ($actorId === '' || strlen($actorId) > 64) {
            throw new \InvalidArgumentException('An operator id is 1 to 64 bytes.');
        }

        if ($reason === '') {
            throw new \InvalidArgumentException('A reason is required.');
        }

        return [$actorId, $reason];
    }

    private function record(DbConnection $db, string $deliveryId, string $consumerId, string $action, string $from, string $actorId, string $reason, Carbon $now): void
    {
        $db->table('afina_delivery_actions')->insert([
            'id' => (string) Str::uuid(),
            'delivery_id' => $deliveryId,
            'consumer_id' => $consumerId,
            'action' => $action,
            'from_status' => $from,
            'actor_id' => $actorId,
            'reason' => SecretMask::redact($reason, 500),
            'created_at' => $now,
        ]);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
