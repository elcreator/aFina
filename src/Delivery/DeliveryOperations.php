<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Connection as DbConnection;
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
 * retryNow(), retryCode(), wake() and wakeParked() are idempotent: they change only deliveries that are not due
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
    public const WAKE_PARKED = 'wake_parked';
    /** Recorded beside a wake that found matching deliveries running: `affected` is how many were marked. */
    public const WAKE_DEFERRED = 'wake_deferred';
    public const REQUEUE_SKIPPED = 'requeue_skipped';

    /** Most parked deliveries one wakeParked() call makes due; a repeat takes the next ones. */
    public const WAKE_PARKED_BATCH = 500;

    /** Most batches wakeParkedFor() takes per consumer. */
    public const WAKE_PARKED_FOR_BATCHES = 20;

    /** The actor recorded for the kernel's own wakeParked() calls. */
    public const KERNEL_ACTOR = 'afina';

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
     * without touching its attempts or its park; a dead one is queued again like redeliver(), and an
     * ignored one only with $reopenIgnored.
     *
     * @return bool whether it changed: false when it was due already
     */
    public function retryNow(string $deliveryId, string $actorId, string $reason, bool $reopenIgnored = false): bool
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $db = $this->db();
        $settled = $reopenIgnored ? [DeliveryStatus::DEAD, DeliveryStatus::IGNORED] : [DeliveryStatus::DEAD];
        $from = [...self::WAITING, ...$settled];

        return $db->transaction(function () use ($db, $deliveryId, $actorId, $reason, $from, $settled) {
            // Wake rows first, like a publisher: a dead one drops them below.
            Parking::lock($db, $deliveryId);
            $row = $db->table('afina_deliveries')->where('id', $deliveryId)->lockForUpdate()->first();

            if ($row === null) {
                throw new DeliveryException("Delivery {$deliveryId} does not exist.", DeliveryException::MISSING);
            }

            if (!in_array($row->status, $from, true)) {
                throw new DeliveryException("Delivery {$deliveryId} is {$row->status}; " . self::RETRY_NOW . ' applies to ' . implode(', ', $from) . '.');
            }

            $now = Carbon::now();
            $requeue = in_array($row->status, $settled, true);
            $values = $requeue ? self::requeued($now) : ['next_at' => $now];
            $changed = ($requeue || ($row->next_at !== null && Carbon::parse($row->next_at)->greaterThan($now)))
                && $db->table('afina_deliveries')->where('id', $deliveryId)->where('status', $row->status)
                    ->update($values + ['lease_token' => null, 'lease_until' => null, 'updated_at' => $now]) === 1;

            if ($changed && $requeue) {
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

        return $this->bulk(self::RETRY_CODE, $actorId, $reason, $scope, $consumers, $subject, $match, true, false);
    }

    /**
     * Makes deliveries of a subject due now: parked ones waiting on it, and waiting (queued, retry,
     * parked) ones of its own events. Dead ones are left to retryCode() or redeliver(). Matching running
     * ones are not interrupted: a park they return is due at once (recorded as WAKE_DEFERRED).
     *
     * @return int deliveries changed
     */
    public function wake(Subject $subject, string $actorId, string $reason, ?string $consumerId = null): int
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $scope = self::scope(['subject' => $subject->key(), 'consumers' => $consumerId]);

        return $this->bulk(self::WAKE, $actorId, $reason, $scope, $consumerId === null ? null : [$consumerId], $subject, static fn (Builder $q) => $q, false, true);
    }

    /**
     * Makes the consumer's parked deliveries due now, for a change their park may wait for that is
     * not an event: a mapping saved, a connection changed or enabled. Parked ones only: retries keep
     * their backoff. Running ones are marked so that a park they return is due at once (recorded as
     * WAKE_DEFERRED, not counted here). At most WAKE_PARKED_BATCH parked ones per call, the earliest due
     * first, and as many running ones; a repeat takes the next ones and changes nothing once none is
     * left, as woken ones are due and marked ones are left out.
     *
     * An operator call (with $actorId) needs a reason and is always recorded; the kernel's own calls
     * (no $actorId) are recorded as KERNEL_ACTOR only when they changed something.
     *
     * @param ?string $connectionId only deliveries of events of this connection or of none (shop events), not of another connection
     * @return int deliveries changed
     */
    public function wakeParked(string $consumerId, ?string $connectionId = null, ?string $reason = null, ?string $actorId = null): int
    {
        $consumerId = trim($consumerId);

        if ($consumerId === '' || strlen($consumerId) > 128) {
            throw new \InvalidArgumentException('A consumer id is 1 to 128 bytes.');
        }

        $operator = $actorId !== null;
        [$actorId, $reason] = self::operator($actorId ?? self::KERNEL_ACTOR, $reason ?? ($operator ? '' : self::WAKE_PARKED));
        $connectionId = $connectionId === null || trim($connectionId) === '' ? null : trim($connectionId);

        return $this->wakeParkedBatch($consumerId, $connectionId, $reason, $actorId, $operator)[0];
    }

    /**
     * One wakeParked() batch.
     *
     * @return array{int, bool} deliveries changed, and whether a parked or running batch was full (more may be left)
     */
    private function wakeParkedBatch(string $consumerId, ?string $connectionId, string $reason, string $actorId, bool $operator): array
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $consumerId, $connectionId, $reason, $actorId, $operator) {
            $now = Carbon::now();
            $select = static fn (string $status) => $db->table('afina_deliveries')
                ->select(['id', 'status'])
                ->where('consumer_id', $consumerId)
                ->where('status', $status)
                ->when($connectionId !== null, static fn (Builder $q) => $q->whereIn('event_id', static fn (Builder $q) => $q->select('event_id')->from('afina_events')
                    ->where(static fn (Builder $q) => $q->whereNull('connection_id')->orWhereIn('connection_id', ['', $connectionId]))));
            // One statement, so one snapshot also under read committed: a delivery that parks meanwhile is seen
            // running or parked, never in neither. Each kind has its own batch; marked running ones are left
            // out before the limit, so that a repeat reaches the rest.
            $rows = $select(DeliveryStatus::PARKED)->where('next_at', '>', $now)->orderBy('next_at')->orderBy('id')->limit(self::WAKE_PARKED_BATCH)
                ->unionAll($select(DeliveryStatus::RUNNING)->whereNull('wake_pending_at')->orderBy('id')->limit(self::WAKE_PARKED_BATCH))
                ->get();
            $ids = $rows->map(static fn ($row) => (string) $row->id)->all();
            $running = $rows->where('status', DeliveryStatus::RUNNING)->map(static fn ($row) => (string) $row->id)->values()->all();
            // Running ones first, and the parked update takes them too: one that parks in between is then parked.
            $deferred = Parking::markPending($db, $running, $now);
            // Checked again by id: one that ran or was woken meanwhile is left alone.
            $changed = $ids === [] ? 0 : $db->table('afina_deliveries')->whereIn('id', $ids)
                ->where('status', DeliveryStatus::PARKED)->where('next_at', '>', $now)
                ->update(['next_at' => $now, 'updated_at' => $now]);
            $scope = self::scope(['consumers' => $consumerId, 'connection' => $connectionId]);

            if ($operator || $changed > 0) {
                $this->record($db, '', $consumerId, self::WAKE_PARKED, DeliveryStatus::PARKED, $actorId, $reason, $now, $changed, $scope);
            }

            if ($deferred > 0) {
                $this->record($db, '', $consumerId, self::WAKE_DEFERRED, DeliveryStatus::RUNNING, $actorId, $reason, $now, $deferred, $scope);
            }

            return [$changed, count($running) === self::WAKE_PARKED_BATCH || count($ids) - count($running) === self::WAKE_PARKED_BATCH];
        });
    }

    /**
     * wakeParked() for every consumer in this process a change of a connection (or, with an empty
     * id, of the default mapping scope of an environment) may concern: the consumers bound to it,
     * and the consumers bound to no connection in that environment, such as a package that routes
     * orders between its connections. The kernel's own call: not recorded unless something woke.
     * Takes batch after batch while one is full, up to WAKE_PARKED_FOR_BATCHES per consumer; the
     * safety recheck covers any left beyond that.
     *
     * @return int deliveries changed
     */
    public function wakeParkedFor(SubscriptionRegistry $subscriptions, string $connectionId, string $environment, string $reason): int
    {
        $woken = 0;
        [$actorId, $why] = self::operator(self::KERNEL_ACTOR, $reason);
        $scope = trim($connectionId) === '' ? null : trim($connectionId);

        foreach (self::consumersOfConnection($subscriptions, $connectionId, $environment) as $consumerId) {
            $batches = 0;

            do {
                [$changed, $full] = $this->wakeParkedBatch($consumerId, $scope, $why, $actorId, false);
                $woken += $changed;
            } while ($full && ++$batches < self::WAKE_PARKED_FOR_BATCHES);
        }

        return $woken;
    }

    /**
     * Consumers in this process bound to the connection, plus those bound to none in its environment
     * (a consumer of every environment counts for each). An empty connection id takes every consumer
     * of the environment.
     *
     * @return list<string>
     */
    public static function consumersOfConnection(SubscriptionRegistry $subscriptions, string $connectionId, string $environment): array
    {
        return array_values(array_filter($subscriptions->consumers(), static function (string $id) use ($subscriptions, $connectionId, $environment) {
            $bound = (string) ($subscriptions->get($id)['connection_id'] ?? '');
            $inEnvironment = in_array($subscriptions->environment($id), [SubscriptionRegistry::ALL, $environment], true);

            return $connectionId === '' ? $inEnvironment : ($bound === $connectionId || ($bound === '' && $inEnvironment));
        }));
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
     * Queues the deliveries of a subject's events again that ended without doing anything, with the receipt
     * `['skipped' => $skipped]`: the reason they were skipped no longer holds. Joins the caller's transaction.
     *
     * @return int deliveries changed
     * @internal for the kernel (Documents\Issuers\DocumentIssuers)
     */
    public function requeueSkipped(Subject $subject, string $skipped, string $actorId, string $reason): int
    {
        [$actorId, $reason] = self::operator($actorId, $reason);
        $db = $this->db();

        return $db->transaction(function () use ($db, $subject, $skipped, $actorId, $reason) {
            $now = Carbon::now();
            $ids = $db->table('afina_deliveries')->where('status', DeliveryStatus::SUCCEEDED)->where('remote_receipt->skipped', $skipped)
                ->whereIn('event_id', static fn (Builder $q) => $q->select('event_id')->from('afina_events')
                    ->where('source', $subject->source)->where('source_entity_type', $subject->entityType)->where('source_entity_id', $subject->entityId))
                ->lockForUpdate()->pluck('id')->all();
            $changed = 0;

            foreach (array_chunk($ids, 500) as $chunk) {
                $changed += $db->table('afina_deliveries')->whereIn('id', $chunk)->where('status', DeliveryStatus::SUCCEEDED)
                    ->update(self::requeued($now) + ['remote_receipt' => null, 'updated_at' => $now]);
            }

            if ($changed > 0) {
                $this->record($db, '', '', self::REQUEUE_SKIPPED, DeliveryStatus::SUCCEEDED, $actorId, $reason, $now, $changed,
                    self::scope(['subject' => $subject->key(), 'skipped' => $skipped]));
            }

            return $changed;
        });
    }

    /**
     * @param list<string>|null $consumers
     * @param \Closure(Builder): Builder $match
     * @param bool $requeueDead whether dead deliveries are queued again
     * @param bool $deferRunning whether running ones are marked so that a park they return is due at once
     */
    private function bulk(string $action, string $actorId, string $reason, string $scope, ?array $consumers, ?Subject $subject, \Closure $match, bool $requeueDead,
        bool $deferRunning): int
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $action, $actorId, $reason, $scope, $consumers, $subject, $match, $requeueDead, $deferRunning) {
            $now = Carbon::now();
            $changed = 0;

            // Before the candidate read, as in Parking::wakeKey(): a delivery that parks on the subject later in its run finds it.
            if ($action === self::WAKE && $subject !== null) {
                Parking::signal($db, $subject->key(), $now, $consumers[0] ?? null);
            }
            // A plain read picks the candidates and takes no lock. The rows are then changed by id, conditions
            // checked again, and the wake rows of dead ones are locked before them, in a publisher's order.
            $select = fn (array $statuses) => $match($db->table('afina_deliveries'))
                ->whereIn('status', $statuses)
                ->when($consumers !== null, static fn (Builder $q) => $q->whereIn('consumer_id', $consumers === [] ? [''] : $consumers))
                ->when($subject !== null, static fn (Builder $q) => $q->where(static fn (Builder $q) => $q
                    ->whereIn('event_id', static fn (Builder $q) => $q->select('event_id')->from('afina_events')
                        ->where('source', $subject->source)->where('source_entity_type', $subject->entityType)->where('source_entity_id', $subject->entityId))
                    ->orWhereIn('id', static fn (Builder $q) => $q->select('delivery_id')->from('afina_delivery_wakes')->where('subject_key', $subject->key()))));
            $ids = static fn (Builder $q) => $q->pluck('id')->map(static fn ($id) => (string) $id)->all();
            // One statement for every status, so one snapshot also under read committed: a delivery that parks
            // meanwhile is seen running or waiting, never in neither.
            $statuses = array_merge($requeueDead ? [DeliveryStatus::DEAD] : [], self::WAITING, $deferRunning ? [DeliveryStatus::RUNNING] : []);
            $rows = $select($statuses)
                ->where(static fn (Builder $q) => $q->whereNotIn('status', self::WAITING)->orWhere('next_at', '>', $now))
                ->get(['id', 'status']);
            $of = static fn (array $statuses) => $rows->whereIn('status', $statuses)->map(static fn ($row) => (string) $row->id)->values()->all();
            $dead = $of([DeliveryStatus::DEAD]);
            $waiting = $of(self::WAITING);
            $running = $of([DeliveryStatus::RUNNING]);
            Parking::lock($db, $dead);
            // Running ones first, and the waiting update takes them too: one that parks in between is then parked.
            $deferred = Parking::markPending($db, $running, $now);
            $waiting = array_values(array_unique(array_merge($waiting, $running)));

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

            $consumer = $consumers !== null && count($consumers) === 1 ? $consumers[0] : '';
            $this->record($db, '', $consumer, $action, '', $actorId, $reason, $now, $changed, $scope);

            if ($deferred > 0) {
                $this->record($db, '', $consumer, self::WAKE_DEFERRED, DeliveryStatus::RUNNING, $actorId, $reason, $now, $deferred, $scope);
            }

            return $changed;
        });
    }

    /**
     * @internal also used by RemoteBackfill
     * @return array<string, mixed> the columns of a delivery queued again with a fresh budget
     */
    public static function requeued(Carbon $now): array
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
                throw new DeliveryException("Delivery {$id} does not exist.", DeliveryException::MISSING);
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
