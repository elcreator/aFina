<?php

namespace Elcreator\aFina\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\JcsException;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\ForbiddenDataException;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Drains afina_deliveries for the subscribers registered in this process.
 *
 * Claiming is two steps, so it works the same on MySQL 8, MariaDB 10.6 and
 * SQLite: a plain read picks candidate ids, then each one is claimed in a short
 * transaction that locks the row, re-checks it and moves it to `running` with a
 * conditional UPDATE on the status, attempts and token it just read. Exactly one
 * worker gets the affected row; the others skip it. A running row whose lease
 * ran out is claimable again.
 *
 * Every outcome write is fenced: it matches the lease token and `running`, so a
 * worker whose lease was taken over cannot complete, retry or bury the delivery.
 *
 * Ordering: a consumer gets event n+1 of an aggregate only after its delivery of
 * every earlier event of that aggregate is succeeded, ignored or cancelled. A dead
 * predecessor blocks until an operator redelivers or ignores it. Other consumers
 * and other aggregates are not affected.
 *
 * Batching: a BatchRecordSubscriberInterface consumer gets its claimed deliveries of
 * one claim round in one call. A batch never holds two events of one aggregate,
 * since a later event stays blocked until the earlier one settles.
 */
final class DeliveryWorker
{
    use DetectsConcurrencyErrors;

    public const WORKER = 'deliver';

    /** A completion the lease token no longer matches. */
    public const FENCED = 'fenced';

    public function __construct(
        private SubscriptionRegistry $subscriptions,
        private EventStore $events,
        private Backoff $backoff,
        private Heartbeat $heartbeat,
        private int $leaseSeconds = 300,
        private int $batchSize = 50,
        private ?string $connection = null,
        private ?Minimiser $minimiser = null,
        private ?CatchUpInterface $catchUp = null,
    ) {
        if ($leaseSeconds < 1 || $batchSize < 1) {
            throw new \InvalidArgumentException('Lease seconds and batch size are positive.');
        }
    }

    /**
     * One bounded pass: attempts each due delivery at most once, at most $limit of them.
     *
     * @param (callable(): bool)|null $shouldStop checked between deliveries
     */
    public function run(int $limit = 100, ?callable $shouldStop = null): DeliveryReport
    {
        $report = new DeliveryReport();
        $seen = [];
        $this->heartbeat->beat(self::WORKER, $report->toArray());

        while (count($seen) < $limit) {
            $this->catchUp?->catchUp();
            $ids = $this->candidates(min($this->batchSize, $limit - count($seen)), $seen);
            $claimedAny = false;
            $stopped = false;
            /** @var array<string, list<Lease>> $batches */
            $batches = [];
            $sizes = [];

            foreach ($ids as $id) {
                if ($shouldStop !== null && $shouldStop()) {
                    $stopped = true;
                    break;
                }

                $seen[] = $id;
                $lease = $this->claim($id, $report);

                if ($lease === null) {
                    continue;
                }

                $claimedAny = true;
                $report->claimed++;
                $size = $sizes[$lease->consumerId] ??= $this->batchSizeFor($lease->consumerId);

                if ($size < 2) {
                    $report->record($this->process($lease));
                    continue;
                }

                $batches[$lease->consumerId][] = $lease;

                if (count($batches[$lease->consumerId]) >= $size) {
                    $this->processBatch($batches[$lease->consumerId], $report);
                    unset($batches[$lease->consumerId]);
                }
            }

            // Also when stopping: a claimed delivery is never left running until its lease runs out.
            foreach ($batches as $leases) {
                $this->processBatch($leases, $report);
            }

            $this->heartbeat->beat(self::WORKER, $report->toArray());

            // Nothing claimable left: the rest is not due, blocked or taken by another worker.
            if ($stopped || !$claimedAny) {
                break;
            }
        }

        $this->heartbeat->beat(self::WORKER, $report->toArray());

        return $report;
    }

    /** Claims the next due delivery without running it. */
    public function claimNext(): ?Lease
    {
        foreach ($this->candidates(1) as $id) {
            return $this->claim($id);
        }

        return null;
    }

    /** Runs the subscriber for a claimed delivery and records the outcome. */
    public function process(Lease $lease): string
    {
        $subscriber = $this->subscriptions->subscriber($lease->consumerId);

        if ($subscriber === null) {
            return $this->complete($lease, DeliveryOutcome::retry("No subscriber {$lease->consumerId} is registered."));
        }

        $view = $this->prepare($lease);

        if (is_string($view)) {
            return $view;
        }

        try {
            $outcome = $subscriber instanceof RecordSubscriberInterface
                ? $subscriber->handleRecord($view)
                : $subscriber->handle($view->event);
        } catch (\Throwable $e) {
            $outcome = self::failure($e);
        }

        return $this->complete($lease, $outcome);
    }

    /**
     * The record a consumer gets for an event: the stored record through the consumer's
     * minimisation policy, exactly as process() hands it over. Null when the event is missing.
     *
     * @throws ForbiddenDataException when the view would carry card data
     */
    public function view(string $eventId, string $consumerId): ?EventRecord
    {
        $record = $this->events->find($eventId);

        return $record === null ? null : $this->project($record, $consumerId);
    }

    /**
     * The leased event as its consumer may see it, or the status recorded when it cannot be delivered.
     */
    private function prepare(Lease $lease): EventRecord|string
    {
        try {
            $record = $this->events->find($lease->eventId);
        } catch (InvalidEventException|JcsException|\JsonException $e) {
            return $this->complete($lease, DeliveryOutcome::permanent(self::describe($e), 'Restore the stored event or ignore the delivery.'));
        } catch (\Throwable $e) {
            return $this->complete($lease, DeliveryOutcome::retry(self::describe($e)));
        }

        if ($record === null) {
            return $this->complete($lease, DeliveryOutcome::permanent("Event {$lease->eventId} is missing.", 'Restore the event or ignore the delivery.'));
        }

        try {
            return $this->project($record, $lease->consumerId);
        } catch (ForbiddenDataException $e) {
            return $this->complete($lease, DeliveryOutcome::permanent(self::describe($e), 'Remove the card data at the source; it is never sent.'));
        }
    }

    private function project(EventRecord $record, string $consumerId): EventRecord
    {
        // Observe-only unless the consumer is configured otherwise; card data fails the delivery.
        return ($this->minimiser ??= new Minimiser())->project($record, $consumerId);
    }

    private function batchSizeFor(string $consumerId): int
    {
        $subscriber = $this->subscriptions->subscriber($consumerId);

        return $subscriber instanceof BatchRecordSubscriberInterface ? $subscriber->maxBatchSize() : 1;
    }

    /**
     * One handleBatch() call for leases of one consumer; each lease is completed on its own.
     *
     * @param non-empty-list<Lease> $leases
     */
    private function processBatch(array $leases, DeliveryReport $report): void
    {
        $subscriber = $this->subscriptions->subscriber($leases[0]->consumerId);

        if (!$subscriber instanceof BatchRecordSubscriberInterface) {
            foreach ($leases as $lease) {
                $report->record($this->process($lease));
            }

            return;
        }

        $ready = [];

        foreach ($leases as $lease) {
            $view = $this->prepare($lease);
            if (is_string($view)) {
                $report->record($view);
            } else {
                $ready[] = [$lease, $view];
            }
        }

        if ($ready === []) {
            return;
        }

        $failure = null;
        $outcomes = [];

        try {
            $outcomes = $subscriber->handleBatch(array_column($ready, 1));
        } catch (\Throwable $e) {
            $failure = self::failure($e);
        }

        foreach ($ready as [$lease, $view]) {
            $outcome = $failure ?? $outcomes[$view->event->event_id] ?? null;

            $report->record($this->complete($lease, $outcome instanceof DeliveryOutcome
                ? $outcome
                : DeliveryOutcome::retry('The subscriber returned no outcome for the event.')));
        }
    }

    private static function failure(\Throwable $e): DeliveryOutcome
    {
        return match (true) {
            $e instanceof PermanentIntegrationException => DeliveryOutcome::permanent(self::describe($e), $e->remedy),
            $e instanceof RetryableIntegrationException => DeliveryOutcome::retry(self::describe($e), $e->retryAfterSeconds),
            default => DeliveryOutcome::retry(self::describe($e)),
        };
    }

    /**
     * Records an outcome if the lease is still current.
     *
     * @return string the new status, or self::FENCED when the lease was taken over
     */
    public function complete(Lease $lease, DeliveryOutcome $outcome): string
    {
        $now = Carbon::now();
        $values = ['lease_token' => null, 'lease_until' => null, 'updated_at' => $now];

        if ($outcome->kind === DeliveryOutcome::SUCCEEDED) {
            $status = DeliveryStatus::SUCCEEDED;
            $values += [
                'completed_at' => $now,
                'last_error' => null,
                // Never throws: the remote effect has happened, so a malformed receipt must not block the ack.
                'remote_receipt' => $outcome->receipt === null ? null
                    : (json_encode($outcome->receipt, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null),
                // Same reason: a value the columns cannot hold is left to remote_receipt.
                'ledger_index' => $outcome->ledgerIndex !== null && $outcome->ledgerIndex >= 0 ? $outcome->ledgerIndex : null,
                'entry_hash' => $outcome->entryHash !== null && preg_match('/^[\x21-\x7e]{1,71}$/', $outcome->entryHash) === 1
                    ? $outcome->entryHash : null,
            ];
        } elseif ($outcome->kind === DeliveryOutcome::PERMANENT) {
            $status = DeliveryStatus::DEAD;
            $values += [
                'completed_at' => $now,
                'last_error' => SecretMask::redact($outcome->error . ($outcome->remedy === '' ? '' : ' Remedy: ' . $outcome->remedy)),
            ];
        } elseif ($this->backoff->exhausted($lease->attempts)) {
            $status = DeliveryStatus::DEAD;
            $values += [
                'completed_at' => $now,
                'last_error' => SecretMask::redact("{$outcome->error} Gave up after {$lease->attempts} attempts."),
            ];
        } else {
            $status = DeliveryStatus::RETRY;
            $values += [
                'next_at' => $now->copy()->addSeconds($this->backoff->delay($lease->attempts, $outcome->retryAfterSeconds)),
                'last_error' => SecretMask::redact($outcome->error),
            ];
        }

        $updated = $this->db()->table('afina_deliveries')
            ->where('id', $lease->deliveryId)
            ->where('lease_token', $lease->token)
            ->where('status', DeliveryStatus::RUNNING)
            ->update(['status' => $status] + $values);

        return $updated === 1 ? $status : self::FENCED;
    }

    /**
     * Due, unblocked deliveries of registered subscribers, in stream order.
     *
     * @param list<string> $exclude
     * @return list<string>
     */
    private function candidates(int $limit, array $exclude = []): array
    {
        $consumers = $this->subscriptions->handledConsumers();

        if ($consumers === []) {
            return [];
        }

        $now = Carbon::now();
        $query = $this->db()->table('afina_deliveries as d')
            ->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
            ->whereIn('d.consumer_id', $consumers)
            ->where(static fn (Builder $q) => $q
                ->where(static fn (Builder $q) => $q
                    ->whereIn('d.status', DeliveryStatus::DUE)
                    ->where(static fn (Builder $q) => $q->whereNull('d.next_at')->orWhere('d.next_at', '<=', $now)))
                ->orWhere(static fn (Builder $q) => $q
                    ->where('d.status', DeliveryStatus::RUNNING)
                    ->where(static fn (Builder $q) => $q->whereNull('d.lease_until')->orWhere('d.lease_until', '<', $now))))
            ->whereNotExists(static fn (Builder $q) => $q
                ->selectRaw('1')
                ->from('afina_deliveries as p')
                ->join('afina_events as pe', 'pe.event_id', '=', 'p.event_id')
                ->whereColumn('p.consumer_id', 'd.consumer_id')
                ->whereColumn('pe.source', 'e.source')
                ->whereColumn('pe.source_entity_type', 'e.source_entity_type')
                ->whereColumn('pe.source_entity_id', 'e.source_entity_id')
                ->whereColumn('pe.aggregate_seq', '<', 'e.aggregate_seq')
                ->whereNotIn('p.status', DeliveryStatus::SETTLED));

        if ($exclude !== []) {
            $query->whereNotIn('d.id', $exclude);
        }

        return $query->orderBy('e.stream_seq')->orderBy('d.consumer_id')->limit($limit)
            ->pluck('d.id')->map(static fn ($id) => (string) $id)->all();
    }

    private function claim(string $id, ?DeliveryReport $report = null): ?Lease
    {
        $db = $this->db();

        try {
            return $db->transaction(fn () => $this->claimLocked($db, $id, Carbon::now(), $report));
        } catch (QueryException $e) {
            // A lock wait or deadlock against another claimer: that worker has it.
            if ($this->causedByConcurrencyError($e)) {
                return null;
            }

            throw $e;
        }
    }

    private function claimLocked(DbConnection $db, string $id, Carbon $now, ?DeliveryReport $report): ?Lease
    {
        $row = $db->table('afina_deliveries')->where('id', $id)->lockForUpdate()->first();

        if ($row === null || !self::due($row, $now) || $this->blocked($db, $row)) {
            return null;
        }

        $attempts = (int) $row->attempts;
        $guard = $db->table('afina_deliveries')->where('id', $id)->where('status', $row->status)->where('attempts', $attempts);
        $row->lease_token === null ? $guard->whereNull('lease_token') : $guard->where('lease_token', $row->lease_token);

        // The last attempt lost its lease, most likely by killing the worker: do not run it again.
        if ($row->status === DeliveryStatus::RUNNING && $this->backoff->exhausted($attempts)) {
            $updated = $guard->update([
                'status' => DeliveryStatus::DEAD,
                'lease_token' => null,
                'lease_until' => null,
                'completed_at' => $now,
                'last_error' => "The lease expired during attempt {$attempts} of {$this->backoff->maxAttempts}; the subscriber may have stopped the worker.",
                'updated_at' => $now,
            ]);

            if ($updated === 1 && $report !== null) {
                $report->dead++;
            }

            return null;
        }

        $token = bin2hex(random_bytes(16));
        $until = $now->copy()->addSeconds($this->leaseSeconds);
        $updated = $guard->update([
            'status' => DeliveryStatus::RUNNING,
            'lease_token' => $token,
            'lease_until' => $until,
            'attempts' => $attempts + 1,
            'updated_at' => $now,
        ]);

        return $updated === 1 ? new Lease($id, (string) $row->event_id, (string) $row->consumer_id, $token, $attempts + 1, $until) : null;
    }

    private static function due(object $row, Carbon $now): bool
    {
        if (in_array($row->status, DeliveryStatus::DUE, true)) {
            return $row->next_at === null || Carbon::parse($row->next_at)->lessThanOrEqualTo($now);
        }

        return $row->status === DeliveryStatus::RUNNING
            && ($row->lease_until === null || Carbon::parse($row->lease_until)->lessThan($now));
    }

    /**
     * Whether an earlier event of the aggregate is still unsettled for this consumer.
     * A shared lock on those rows keeps an operator redelivery from reopening one
     * between this check and the claim.
     */
    private function blocked(DbConnection $db, object $row): bool
    {
        $event = $db->table('afina_events')->where('event_id', $row->event_id)
            ->first(['source', 'source_entity_type', 'source_entity_id', 'aggregate_seq']);

        if ($event === null) {
            return false;
        }

        // Status is checked here, not in SQL, so settled rows are locked too (READ COMMITTED unlocks non-matching rows).
        $statuses = $db->table('afina_deliveries')
            ->where('consumer_id', $row->consumer_id)
            ->whereIn('event_id', static fn (Builder $q) => $q->select('event_id')->from('afina_events')
                ->where('source', $event->source)
                ->where('source_entity_type', $event->source_entity_type)
                ->where('source_entity_id', $event->source_entity_id)
                ->where('aggregate_seq', '<', $event->aggregate_seq))
            ->sharedLock()
            ->pluck('status')
            ->all();

        return array_diff($statuses, DeliveryStatus::SETTLED) !== [];
    }

    /** Class and message only: traces and request bodies stay out of the stored error. */
    private static function describe(\Throwable $e): string
    {
        return (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
