<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Operator actions on single deliveries (R-12). Each one is a conditional update
 * plus an append-only row in afina_delivery_actions with the actor and reason.
 *
 * Redelivery reuses the same row and event id, so subscriber idempotency on the
 * event id still holds; it never creates a new event.
 */
final class DeliveryOperations
{
    public const REDELIVER = 'redeliver';
    public const IGNORE = 'ignore';

    public function __construct(private ?string $connection = null)
    {
    }

    /** Queues a dead or ignored delivery again with a fresh attempt budget. */
    public function redeliver(string $deliveryId, string $actorId, string $reason): void
    {
        $now = Carbon::now();

        $this->transition($deliveryId, $actorId, $reason, self::REDELIVER, [DeliveryStatus::DEAD, DeliveryStatus::IGNORED], [
            'status' => DeliveryStatus::QUEUED,
            'attempts' => 0,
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
        $actorId = trim($actorId);
        $reason = trim($reason);

        if ($actorId === '' || strlen($actorId) > 64) {
            throw new \InvalidArgumentException('An operator id is 1 to 64 bytes.');
        }

        if ($reason === '') {
            throw new \InvalidArgumentException('A reason is required.');
        }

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

            $db->table('afina_delivery_actions')->insert([
                'id' => (string) Str::uuid(),
                'delivery_id' => $id,
                'action' => $action,
                'from_status' => $row->status,
                'actor_id' => $actorId,
                'reason' => SecretMask::redact($reason, 500),
                'created_at' => $now,
            ]);
        });
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
