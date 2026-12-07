<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Operator actions on single deliveries (R-12), resume of a paused consumer, and pause or
 * resume of a consumer's history lane. Each one is a conditional update plus an
 * append-only row in afina_delivery_actions with the actor and reason.
 *
 * Redelivery reuses the same row and event id, so subscriber idempotency on the
 * event id still holds; it never creates a new event.
 *
 * retryNow(), retryCode() and wake() are idempotent: they change only deliveries that are not due
 * yet (or dead), so a repeat changes nothing. Every call is recorded with the count it changed in
 * `affected`; a bulk call as one row with an empty delivery_id and its filters in `scope`.
 */
final class DeliveryOperations
{
    public const REDELIVER = 'redeliver';
    public const IGNORE = 'ignore';
    public const RESUME = 'resume';
    public const PAUSE_HISTORY = 'pause_history';
    public const RESUME_HISTORY = 'resume_history';
    public const RETRY_NOW = 'retry_now';
    public const RETRY_CODE = 'retry_code';
    public const WAKE = 'wake';

    /** Waiting deliveries retryNow(), retryCode() and wake() make due at once; dead ones are queued again. */
    private const WAITING = [DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::PARKED];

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

    /** Queues a dead or ignored delivery again with a fresh attempt budget, wait limit and park deadline. */
    public function redeliver(string $deliveryId, string $actorId, string $reason): void
    {
        $this->transition($deliveryId, $actorId, $reason, self::REDELIVER, [DeliveryStatus::DEAD, DeliveryStatus::IGNORED], self::requeued(Carbon::now()));
    }

    /**
     * Settles a delivery without running it, which releases later events of the
     * same aggregate for that consumer. A running delivery has to finish or lose its lease first.
     */
    public function ignore(string $deliveryId, string $actorId, string $reason): void
    {
        $this->transition($deliveryId, $actorId, $reason, self::IGNORE, [DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::PARKED, DeliveryStatus::DEAD], [
            'status' => DeliveryStatus::IGNORED,
            'completed_at' => Carbon::now(),
        ] + Parking::RESET);
    }

    /**
     * Runs a waiting delivery (queued, retry or parked) at its next claim instead of its next_at,
     * without touching its attempts or its park; a dead one is queued again like redeliver().
     *
     * @return bool whether it changed: false when it was due already
     */
    public function retryNow(string $deliveryId, string $actorId, string $reason): bool
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $db = $this->db();
        $from = [...self::WAITING, DeliveryStatus::DEAD];

        return $db->transaction(function () use ($db, $deliveryId, $actorId, $reason, $from) {
            // Wake rows first, like a publisher: a dead one drops them below.
            Parking::lock($db, $deliveryId);
            $row = $db->table('afina_deliveries')->where('id', $deliveryId)->lockForUpdate()->first();

            if ($row === null) {
                throw new DeliveryException("Delivery {$deliveryId} does not exist.");
            }

            if (!in_array($row->status, $from, true)) {
                throw new DeliveryException("Delivery {$deliveryId} is {$row->status}; " . self::RETRY_NOW . ' applies to ' . implode(', ', $from) . '.');
            }

            $now = Carbon::now();
            $values = $row->status === DeliveryStatus::DEAD ? self::requeued($now) : ['next_at' => $now];
            $changed = ($row->status === DeliveryStatus::DEAD || ($row->next_at !== null && Carbon::parse($row->next_at)->greaterThan($now)))
                && $db->table('afina_deliveries')->where('id', $deliveryId)->where('status', $row->status)
                    ->update($values + ['lease_token' => null, 'lease_until' => null, 'updated_at' => $now]) === 1;

            if ($changed && $row->status === DeliveryStatus::DEAD) {
                Parking::forget($db, $deliveryId);
            }

            $this->record($db, $deliveryId, (string) $row->consumer_id, self::RETRY_NOW, (string) $row->status, $actorId, $reason, $now, $changed ? 1 : 0);

            return $changed;
        });
    }

    /**
     * Retries every delivery whose error code or park code is $code: dead ones are queued again with a
     * fresh budget, waiting ones (retry, parked) become due now. Ignored, running and settled ones are
     * left alone.
     *
     * @param list<string>|null $consumers only these consumers; null: every consumer
     * @param Subject|null $subject only deliveries of an event of this subject or parked on it
     * @return int deliveries changed
     */
    public function retryCode(string $code, string $actorId, string $reason, ?array $consumers = null, ?Subject $subject = null): int
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $code = strtoupper(trim($code));

        if (preg_match('/^[A-Z][A-Z0-9_]{1,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('An error code is letters, digits and underscores, such as UNMAPPED_PRODUCT.');
        }

        $scope = self::scope(['code' => $code, 'consumers' => $consumers === null ? null : implode(',', $consumers), 'subject' => $subject?->key()]);
        $match = fn (Builder $q) => $q->where(static fn (Builder $q) => $q->where('error_code', $code)->orWhere('park_code', $code));

        return $this->bulk(self::RETRY_CODE, $actorId, $reason, $scope, $consumers, $subject, $match, true);
    }

    /**
     * Makes deliveries of a subject due now: parked ones waiting on it, and waiting (queued, retry,
     * parked) ones of its own events. Dead ones are left to retryCode() or redeliver().
     *
     * @return int deliveries changed
     */
    public function wake(Subject $subject, string $actorId, string $reason, ?string $consumerId = null): int
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $scope = self::scope(['subject' => $subject->key(), 'consumers' => $consumerId]);

        return $this->bulk(self::WAKE, $actorId, $reason, $scope, $consumerId === null ? null : [$consumerId], $subject, static fn (Builder $q) => $q, false);
    }

    /**
     * Consumers subscribed in this process for an environment, optionally narrowed to one consumer.
     * Consumers registered only in other processes are not known here.
     *
     * @return list<string>
     */
    public static function consumersIn(SubscriptionRegistry $subscriptions, string $environment, ?string $consumerId = null): array
    {
        return array_values(array_filter(
            $subscriptions->consumers(),
            static fn (string $id) => $subscriptions->environment($id) === $environment && ($consumerId === null || $id === $consumerId),
        ));
    }

    /**
     * @param list<string>|null $consumers
     * @param \Closure(Builder): Builder $match
     * @param bool $requeueDead whether dead deliveries are queued again
     */
    private function bulk(string $action, string $actorId, string $reason, string $scope, ?array $consumers, ?Subject $subject, \Closure $match, bool $requeueDead): int
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $action, $actorId, $reason, $scope, $consumers, $subject, $match, $requeueDead) {
            $now = Carbon::now();
            $changed = 0;
            // Plain reads pick the candidates and take no lock. The rows are then changed by id, conditions
            // checked again, and the wake rows of dead ones are locked before them, in a publisher's order.
            $select = fn (array $statuses) => $match($db->table('afina_deliveries'))
                ->whereIn('status', $statuses)
                ->when($consumers !== null, static fn (Builder $q) => $q->whereIn('consumer_id', $consumers === [] ? [''] : $consumers))
                ->when($subject !== null, static fn (Builder $q) => $q->where(static fn (Builder $q) => $q
                    ->whereIn('event_id', static fn (Builder $q) => $q->select('event_id')->from('afina_events')
                        ->where('source', $subject->source)->where('source_entity_type', $subject->entityType)->where('source_entity_id', $subject->entityId))
                    ->orWhereIn('id', static fn (Builder $q) => $q->select('delivery_id')->from('afina_delivery_wakes')->where('subject_key', $subject->key()))));
            $ids = static fn (Builder $q) => $q->pluck('id')->map(static fn ($id) => (string) $id)->all();
            $dead = $requeueDead ? $ids($select([DeliveryStatus::DEAD])) : [];
            $waiting = $ids($select(self::WAITING)->where('next_at', '>', $now));
            Parking::lock($db, $dead);

            foreach (array_chunk($dead, 500) as $chunk) {
                $locked = $ids($match($db->table('afina_deliveries'))->whereIn('id', $chunk)->where('status', DeliveryStatus::DEAD)->lockForUpdate());

                if ($locked !== []) {
                    $changed += $db->table('afina_deliveries')->whereIn('id', $locked)->where('status', DeliveryStatus::DEAD)
                        ->update(self::requeued($now) + ['lease_token' => null, 'lease_until' => null, 'updated_at' => $now]);
                    Parking::forget($db, $locked);
                }
            }

            foreach (array_chunk($waiting, 500) as $chunk) {
                $changed += $match($db->table('afina_deliveries'))->whereIn('id', $chunk)->whereIn('status', self::WAITING)->where('next_at', '>', $now)
                    ->update(['next_at' => $now, 'updated_at' => $now]);
            }

            $this->record($db, '', $consumers !== null && count($consumers) === 1 ? $consumers[0] : '', $action, '', $actorId, $reason, $now, $changed, $scope);

            return $changed;
        });
    }

    /** @return array<string, mixed> the columns of a delivery queued again with a fresh budget */
    private static function requeued(Carbon $now): array
    {
        return [
            'status' => DeliveryStatus::QUEUED,
            'attempts' => 0,
            'waits' => 0,
            'first_wait_at' => null,
            'next_at' => $now,
            'completed_at' => null,
        ] + Parking::RESET;
    }

    /** @param array<string, string|null> $filters */
    private static function scope(array $filters): string
    {
        $parts = [];

        foreach ($filters as $key => $value) {
            if ($value !== null && $value !== '') {
                $parts[] = "{$key}={$value}";
            }
        }

        return mb_substr(implode(' ', $parts), 0, 500, 'UTF-8');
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
            if (array_key_exists('park_code', $values)) {
                // Wake rows first, like a publisher: they are dropped below.
                Parking::lock($db, $id);
            }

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

            if (array_key_exists('park_code', $values)) {
                Parking::forget($db, $id);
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

    private function record(DbConnection $db, string $deliveryId, string $consumerId, string $action, string $from, string $actorId, string $reason, Carbon $now,
        ?int $affected = null, ?string $scope = null): void
    {
        $db->table('afina_delivery_actions')->insert([
            'affected' => $affected,
            // Built from checked codes, ids and subjects only; redact() would mask a long id.
            'scope' => $scope,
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
