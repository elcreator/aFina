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
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LogLevel;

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
 * A delivery cancelled while its lease ran (a history `none`) keeps that token, so its
 * worker's late completion still records the answer and receipt; the status stays cancelled.
 *
 * Each claim counts a send (`sends`) and marks the answer unknown until the outcome is
 * recorded (DeliveryAnswer); unlike `attempts`, a wait outcome gives no send back.
 *
 * Ordering: a consumer gets event n+1 of an aggregate only after its live delivery of
 * every earlier event of that aggregate is succeeded, ignored or cancelled. A dead
 * predecessor blocks until an operator redelivers or ignores it. Other consumers
 * and other aggregates are not affected.
 *
 * Lanes (DeliveryLane): each claim round takes live deliveries first. History deliveries
 * go only with what the round has left, one batch per consumer when its HistoryLane slot
 * is due, in stream order but without aggregate order; live never waits for history and
 * history never waits for live.
 *
 * Batching: a BatchRecordSubscriberInterface consumer gets its claimed deliveries of
 * one claim round and lane in one call. A live batch never holds two events of one
 * aggregate, since a later event stays blocked until the earlier one settles. A claim
 * round reads at least the largest batch size of the consumers it serves. A lingering
 * run holds a partial live batch of a LaneSubscriberInterface consumer until it is full
 * or its oldest ready delivery has waited the consumer's lingerSeconds().
 *
 * Outages: a wait outcome keeps the delivery pending without using up an attempt, and
 * repeated waits pause the consumer (ConsumerPauses); a batch push counts as one wait. A
 * paused consumer's deliveries are not claimed, except one probe delivery per probe
 * interval, run on its own. Any answer to the probe but a free wait lifts the pause; the
 * probe delivery itself settles as usual. A push the service took only partly, deferring
 * the rest with a Retry-After, slows the consumer down instead (HistoryLane::slowDown()).
 *
 * Wait limit: an `inactive` wait (the service is down) is always free, however long the outage.
 * Waits of one delivery (`deferred`, `no_receipt`: the service is up) are free only up to
 * $maxWaits of them and $maxWaitSeconds after the first (0: no limit), counted since the
 * delivery was last queued. Past either, such a wait is a plain retry: it uses up an attempt,
 * leaves the pause state alone and, on the last attempt, buries the delivery with the code
 * `waits_exhausted`.
 *
 * Parking (DeliveryOutcome::park(), Parking): a parked delivery costs no attempt, never counts for
 * the wait limit or the pause, and stays unsettled, so later events of its aggregate wait for this
 * consumer. It is due again when an event of a subject it waits on is stored, on its safety recheck
 * or at its deadline; a park answered at or after the deadline buries it with the code `parked_expired`,
 * unless it was woken during a run that began before the deadline, or by its holder (Parking::wakeHeld()):
 * then it runs once more.
 */
final class DeliveryWorker
{
    use DetectsConcurrencyErrors;

    public const WORKER = 'deliver';

    /** A completion the lease token no longer matches. */
    public const FENCED = 'fenced';

    /** Wake signals are kept this long past a lease, and pruned at most this often (pruneSignals()). */
    private const SIGNAL_RETENTION_SECONDS = 86400;
    private const SIGNAL_PRUNE_SECONDS = 3600;
    /** Signals deleted per statement, and most statements per run(); a full last one prunes again at the next run(). */
    private const SIGNAL_PRUNE_BATCH = 1000;
    private const SIGNAL_PRUNE_BATCHES = 10;
    /** Due deliveries a probe reads at a time; it reads on while it cannot claim one. */
    private const PROBE_CANDIDATES = 5;

    private ConsumerPauses $pauses;

    private HistoryLane $history;

    private Parking $parking;

    /** @var array{waiting: int, probes: int, history: int} heartbeat counters of the current run */
    private array $runStats = ['waiting' => 0, 'probes' => 0, 'history' => 0];

    /** The probe delivery being processed, so its success is logged as the probe's. */
    private ?string $probing = null;

    /** When this worker last deleted old wake signals (pruneSignals()). */
    private ?int $signalsPrunedAt = null;

    /** The lock of a claim (RowLocks::skippingHeld()), asked of the server once. */
    private string|bool|null $claimLock = null;

    private string $probeCode = '';

    /** Whether the probe delivery reached its subscriber, so its answer came from the service. */
    private bool $probeSent = false;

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
        ?ConsumerPauses $pauses = null,
        ?HistoryLane $history = null,
        private int $maxWaits = 50,
        private int $maxWaitSeconds = 86400,
        ?Parking $parking = null,
    ) {
        if ($leaseSeconds < 1 || $batchSize < 1) {
            throw new \InvalidArgumentException('Lease seconds and batch size are positive.');
        }

        if ($maxWaits < 0 || $maxWaitSeconds < 0) {
            throw new \InvalidArgumentException('Wait limits are zero (no limit) or positive.');
        }

        $this->pauses = $pauses ?? new ConsumerPauses(connection: $connection);
        $this->history = $history ?? new HistoryLane(connection: $connection);
        $this->parking = $parking ?? new Parking(connection: $connection);
    }

    /**
     * One bounded pass: attempts each due delivery at most once, at most $limit of them. Those it cannot claim (held,
     * taken by another worker) do not count for the limit, so they never keep the ones behind them from their turn.
     *
     * @param (callable(): bool)|null $shouldStop checked between deliveries
     * @param bool $linger hold partial live batches of consumers that linger (see LaneSubscriberInterface)
     */
    public function run(int $limit = 100, ?callable $shouldStop = null, bool $linger = false): DeliveryReport
    {
        $report = new DeliveryReport();
        $seen = [];
        $this->runStats = ['waiting' => 0, 'probes' => 0, 'history' => 0];
        $this->beat($report);
        $this->pruneSignals();

        while ($report->claimed < $limit) {
            $tried = count($seen);
            $this->catchUp?->catchUp();
            $handled = $this->subscriptions->handledConsumers();
            $paused = $this->pauses->paused($handled);

            if ($this->probe($paused, $limit, $seen, $report, $shouldStop)) {
                $paused = $this->pauses->paused($handled);
            }

            $now = Carbon::now();
            $active = array_values(array_diff($handled, array_keys($paused), $this->history->slowed($handled, $now)));
            $capacity = min($this->roundSize($active), $limit - $report->claimed);
            $live = $capacity > 0 ? $this->candidates($capacity, $seen, $active, DeliveryLane::LIVE) : [];
            $held = $linger ? $this->lingering($live, count($live) >= $capacity, $now) : [];
            $ready = array_values(array_filter($live, static fn (object $row) => !in_array($row->id, $held, true)));
            [$stopped] = $this->claimAll($ready, DeliveryLane::LIVE, $seen, $report, $shouldStop);

            // History only with what the round has left: one throttled batch per consumer.
            if (!$stopped && count($live) < $capacity) {
                foreach ($this->history->open($active, $now) as $consumerId) {
                    $room = $limit - $report->claimed;

                    if ($room < 1) {
                        break;
                    }

                    $rows = $this->candidates($this->historyBatchSize($consumerId), $seen, [$consumerId], DeliveryLane::HISTORY);

                    // Full batches only, so a batch that does not fit this run waits for the next one. The slot
                    // is taken only with due deliveries, so an empty pass cannot waste it.
                    if ($rows === [] || count($rows) > $room || !$this->history->take($consumerId, count($rows), $now)) {
                        continue;
                    }

                    [$stopped, $claimed] = $this->claimAll($rows, DeliveryLane::HISTORY, $seen, $report, $shouldStop);
                    $this->history->release($consumerId, count($rows), $claimed, $now);

                    if ($stopped) {
                        break;
                    }
                }
            }

            $this->beat($report);

            // Nothing left to try: the rest is not due, blocked or lingering. A round that claimed nothing goes on.
            // A stop is asked again here, as a probe that found nothing to claim may have ended on it.
            if ($stopped || count($seen) === $tried || ($shouldStop !== null && $shouldStop())) {
                break;
            }
        }

        $this->beat($report);

        return $report;
    }

    /**
     * Claims and runs the given deliveries of one lane, batching per consumer.
     * A batch consumer's deliveries are claimed only when its batch is sent, so no lease waits behind other work.
     *
     * @param list<object{id: string, consumer_id: string}> $rows candidates in claim order
     * @param list<string> $seen
     * @return array{0: bool, 1: int} whether $shouldStop stopped it, and the deliveries claimed
     */
    private function claimAll(array $rows, string $lane, array &$seen, DeliveryReport $report, ?callable $shouldStop): array
    {
        /** @var array<string, list<string>> $batches */
        $batches = [];
        $sizes = [];
        $claimed = 0;
        $stopped = false;

        foreach ($rows as $row) {
            if ($shouldStop !== null && $shouldStop()) {
                $stopped = true;
                break;
            }

            $seen[] = $row->id;
            $size = $sizes[$row->consumer_id] ??= $this->grouping($row->consumer_id, $lane);

            if ($size === 0) {
                $lease = $this->claimCounted($row->id, $report, $claimed);

                if ($lease !== null) {
                    $report->record($this->process($lease));
                }

                continue;
            }

            $batches[$row->consumer_id][] = $row->id;

            if (count($batches[$row->consumer_id]) >= $size) {
                $this->claimBatch($batches[$row->consumer_id], $report, $lane, $claimed);
                unset($batches[$row->consumer_id]);
            }
        }

        // Also when stopping: the deliveries a stop interrupts still go in this run.
        foreach ($batches as $ids) {
            $this->claimBatch($ids, $report, $lane, $claimed);
        }

        return [$stopped, $claimed];
    }

    /** @param list<string> $ids */
    private function claimBatch(array $ids, DeliveryReport $report, string $lane, int &$claimed): void
    {
        $leases = [];

        foreach ($ids as $id) {
            $lease = $this->claimCounted($id, $report, $claimed);

            if ($lease !== null) {
                $leases[] = $lease;
            }
        }

        if ($leases !== []) {
            $this->processBatch($leases, $report, $lane);
        }
    }

    private function claimCounted(string $id, DeliveryReport $report, int &$claimed): ?Lease
    {
        $lease = $this->claim($id, $report);

        if ($lease !== null) {
            $claimed++;
            $report->claimed++;
            $this->runStats['history'] += $lease->lane === DeliveryLane::HISTORY ? 1 : 0;
        }

        return $lease;
    }

    /** Claims the next due delivery of a consumer that is not paused, without running it; live first. */
    public function claimNext(): ?Lease
    {
        foreach ($this->dueIds($this->subscriptions->handledConsumers(), $this->batchSize) as $id) {
            // Null when it is held or taken by another worker: go on to the next one.
            if (($lease = $this->claim($id)) !== null) {
                return $lease;
            }
        }

        return null;
    }

    /**
     * Ids of due deliveries to try one by one, live lane first, read page by page so that those which cannot be
     * claimed do not hide the ones behind them. Pauses are read again for each page.
     *
     * @param list<string> $consumers
     * @param int $page deliveries per read
     * @param list<string> $exclude delivery ids
     * @param bool $probe the caller holds the consumers' probe slot, so their pause does not hide them
     * @return \Generator<int, string>
     */
    private function dueIds(array $consumers, int $page, array $exclude = [], bool $probe = false): \Generator
    {

        foreach ([DeliveryLane::LIVE, DeliveryLane::HISTORY] as $lane) {
            do {
                $open = $probe ? $consumers : array_values(array_diff($consumers, array_keys($this->pauses->paused($consumers))));
                $open = $lane === DeliveryLane::HISTORY ? array_values(array_diff($open, $this->history->paused($open))) : $open;
                $ids = array_column($this->candidates($page, $exclude, $open, $lane), 'id');

                foreach ($ids as $id) {
                    $exclude[] = $id;
                    yield $id;
                }
            } while ($ids !== []);
        }
    }

    /**
     * One probe delivery for each paused consumer whose probe is due, if this worker wins its probe slot.
     *
     * @param array<string, Carbon|null> $paused
     * @param list<string> $seen
     * @param (callable(): bool)|null $shouldStop checked after a delivery it cannot claim
     * @return bool whether a probe delivery was claimed
     */
    private function probe(array $paused, int $limit, array &$seen, DeliveryReport $report, ?callable $shouldStop): bool
    {
        $now = Carbon::now();
        $claimed = false;

        foreach ($paused as $consumerId => $probeAt) {
            if ($report->claimed >= $limit || ($probeAt !== null && $probeAt->greaterThan($now))) {
                continue;
            }

            // The slot is taken only with a due delivery, so a pass between probes cannot waste it.
            $ids = $this->dueIds([$consumerId], self::PROBE_CANDIDATES, $seen, true);

            if (!$ids->valid() || !$this->pauses->takeProbe($consumerId, $now)) {
                continue;
            }

            $probed = false;

            // Those it cannot claim do not count for the limit: the next pass would start with the same ones.
            foreach ($ids as $id) {
                $seen[] = $id;
                $lease = $this->claim($id, $report, true);

                if ($lease === null) {
                    if ($shouldStop !== null && $shouldStop()) {
                        break;
                    }

                    continue;
                }

                $claimed = $probed = true;
                $report->claimed++;
                $this->runStats['probes']++;
                $this->probing = $lease->deliveryId;
                $this->probeCode = '';
                $this->probeSent = false;

                try {
                    $result = $this->process($lease);
                } finally {
                    $this->probing = null;
                    $this->probeSent = false;
                }

                $report->record($result);
                $this->pauses->log([[LogLevel::DEBUG, 'aFina delivery probe', [
                    'consumer_id' => $consumerId,
                    'delivery_id' => $lease->deliveryId,
                    'event_id' => $lease->eventId,
                    'result' => $result,
                    'code' => $this->probeCode,
                ]]]);

                break; // one probe
            }

            // Nothing could be claimed, so no probe ran: the next pass may try again at once.
            if (!$probed) {
                $this->pauses->releaseProbe($consumerId, $now);
            }
        }

        return $claimed;
    }

    /** The run counters plus the pause counters: consumers paused and their pending deliveries. */
    private function beat(DeliveryReport $report): void
    {
        $paused = $this->pauses->paused($this->subscriptions->handledConsumers());
        $pending = $paused === [] ? 0 : $this->db()->table('afina_deliveries')
            ->whereIn('consumer_id', array_keys($paused))->whereIn('status', DeliveryStatus::DUE)->count();

        $this->heartbeat->beat(self::WORKER, $report->toArray() + $this->runStats + ['paused' => count($paused), 'paused_pending' => $pending]);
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

        if ($lease->deliveryId === $this->probing) {
            $this->probeSent = true;
        }

        try {
            $outcome = CurrentDelivery::during($lease->deliveryId, static fn () => match (true) {
                $lease->lane === DeliveryLane::HISTORY && $subscriber instanceof LaneSubscriberInterface => $subscriber->handleHistoryBatch([$view])[$view->event->event_id]
                    ?? DeliveryOutcome::retry('The subscriber returned no outcome for the event.'),
                $subscriber instanceof ContextAwareSubscriberInterface => $subscriber->handleInContext($view, DeliveryContext::of($lease)),
                $subscriber instanceof RecordSubscriberInterface => $subscriber->handleRecord($view),
                default => $subscriber->handle($view->event),
            });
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
            return $this->complete($lease, DeliveryOutcome::permanent(self::describe($e), 'Restore the stored event or ignore the delivery.', 'event_unreadable'));
        } catch (\Throwable $e) {
            return $this->complete($lease, DeliveryOutcome::retry(self::describe($e)));
        }

        if ($record === null) {
            return $this->complete($lease, DeliveryOutcome::permanent("Event {$lease->eventId} is missing.", 'Restore the event or ignore the delivery.', 'event_missing'));
        }

        if ($lease->parkRelease !== null && $this->releasedBy($lease->parkRelease) !== null
            && ($released = $this->release($lease, $lease->parkRelease)) !== null) {
            return $released;
        }

        try {
            return $this->project($record, $lease->consumerId);
        } catch (ForbiddenDataException $e) {
            return $this->complete($lease, DeliveryOutcome::permanent(self::describe($e), 'Remove the card data at the source; it is never sent.', 'card_data'));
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

    private function historyBatchSize(string $consumerId): int
    {
        return $this->history->batchSize($this->batchSizeFor($consumerId));
    }

    /** Batch size for a consumer's deliveries of a lane; 0 runs each one through process(). */
    private function grouping(string $consumerId, string $lane): int
    {
        if ($lane === DeliveryLane::HISTORY) {
            // A lane-aware consumer gets even a single history record as a history batch.
            return $this->subscriptions->subscriber($consumerId) instanceof LaneSubscriberInterface || $this->batchSizeFor($consumerId) > 1
                ? $this->historyBatchSize($consumerId) : 0;
        }

        $size = $this->batchSizeFor($consumerId);

        return $size > 1 ? $size : 0;
    }

    /**
     * Candidate rows a claim round reads: at least the largest batch any of these consumers takes.
     *
     * @param list<string> $consumers
     */
    private function roundSize(array $consumers): int
    {
        $size = $this->batchSize;

        foreach ($consumers as $consumerId) {
            $size = max($size, $this->batchSizeFor($consumerId));
        }

        return $size;
    }

    /**
     * Ids of live candidates to hold back: a lingering consumer's partial batch whose oldest
     * delivery became ready less than its linger time ago. Nothing is held when the read was
     * cut at its limit, since more ready rows may follow.
     *
     * @param list<object{id: string, consumer_id: string, ready: Carbon}> $rows
     * @return list<string>
     */
    private function lingering(array $rows, bool $truncated, Carbon $now): array
    {
        if ($truncated) {
            return [];
        }

        $groups = [];

        foreach ($rows as $row) {
            $groups[$row->consumer_id][] = $row;
        }

        $held = [];

        foreach ($groups as $consumerId => $group) {
            $subscriber = $this->subscriptions->subscriber((string) $consumerId);
            $linger = $subscriber instanceof LaneSubscriberInterface ? $subscriber->lingerSeconds() : 0;

            if ($linger < 1 || count($group) >= $this->batchSizeFor((string) $consumerId)) {
                continue;
            }

            $oldest = min(array_map(static fn (object $row) => $row->ready->getTimestamp(), $group));

            if ($oldest > $now->getTimestamp() - $linger) {
                array_push($held, ...array_column($group, 'id'));
            }
        }

        return $held;
    }

    /**
     * One batch call for leases of one consumer and lane; each lease is completed on its own,
     * and the push counts once for the consumer's pause state.
     *
     * @param non-empty-list<Lease> $leases
     */
    private function processBatch(array $leases, DeliveryReport $report, string $lane = DeliveryLane::LIVE): void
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
            $outcomes = CurrentDelivery::duringBatch(
                array_map(static fn (array $r) => $r[0]->deliveryId, $ready),
                static fn () => $lane === DeliveryLane::HISTORY && $subscriber instanceof LaneSubscriberInterface
                    ? $subscriber->handleHistoryBatch(array_column($ready, 1))
                    : $subscriber->handleBatch(array_column($ready, 1)),
            );
        } catch (\Throwable $e) {
            $failure = self::failure($e);
        }

        $completed = [];

        foreach ($ready as [$lease, $view]) {
            $outcome = $failure ?? $outcomes[$view->event->event_id] ?? null;
            $outcome = $outcome instanceof DeliveryOutcome ? $outcome : DeliveryOutcome::retry('The subscriber returned no outcome for the event.');
            $free = $this->freeWait($lease, $outcome, Carbon::now());
            $status = $this->settle($lease, $outcome, false, $free);
            $report->record($status);

            if ($status !== self::FENCED) {
                $completed[] = [$lease, $outcome, $free];
            }
        }

        $this->countPush($completed, $lane);
    }

    /**
     * The pause bookkeeping of one push, from the completions that were not fenced. Any durable
     * receipt counts as a success, and deferred deliveries next to it slow down the push's lane
     * (a live push: the whole consumer) by their longest Retry-After instead of pausing the
     * consumer. A push without one counts as one wait; a wait past its delivery's wait limit does not count.
     *
     * @param list<array{0: Lease, 1: DeliveryOutcome, 2: bool}> $completed with whether the wait was free
     */
    private function countPush(array $completed, string $lane): void
    {
        if ($completed === []) {
            return;
        }

        $consumerId = $completed[0][0]->consumerId;
        $db = $this->db();
        $now = Carbon::now();
        $succeeded = array_filter($completed, static fn (array $c) => $c[1]->kind === DeliveryOutcome::SUCCEEDED);
        $waits = array_values(array_filter($completed, static fn (array $c) => $c[2]));
        $deferred = array_values(array_filter($waits, static fn (array $c) => $c[1]->code === DeliveryOutcome::DEFERRED));
        $logs = [];

        if ($succeeded !== []) {
            if ($this->pauses->tracks($consumerId)) {
                $logs = $db->transaction(fn () => $this->pauses->succeeded($db, $consumerId, ConsumerPauses::VIA_DELIVERY, $now), 3);
            }

            $retryAfter = array_filter(array_map(static fn (array $c) => $c[1]->retryAfterSeconds, $deferred), static fn ($s) => $s !== null);

            if ($retryAfter !== []) {
                $seconds = $this->backoff->delay(1, max($retryAfter));
                // Live never waits for history: a history push holds back only the history lane.
                $lane === DeliveryLane::HISTORY
                    ? $this->history->holdHistory($consumerId, $seconds, $now)
                    : $this->history->slowDown($consumerId, $seconds, $now);
            }
        } elseif ($waits !== []) {
            $wait = $waits[0];

            foreach ([DeliveryOutcome::DEFERRED, DeliveryOutcome::INACTIVE] as $code) {
                foreach ($waits as $candidate) {
                    if ($candidate[1]->code === $code) {
                        $wait = $candidate;
                        break;
                    }
                }
            }
            $logs = $db->transaction(fn () => $this->pauses->waited($db, $wait[0], $wait[1], $now, count($deferred)), 3);
        }

        $this->pauses->log($logs);
    }

    private static function failure(\Throwable $e): DeliveryOutcome
    {
        return match (true) {
            // Before its parent class: a service outage waits and pauses instead of using up attempts.
            $e instanceof ServiceUnavailableException => DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, self::describe($e), $e->retryAfterSeconds),
            $e instanceof PermanentIntegrationException => DeliveryOutcome::permanent(self::describe($e), $e->remedy),
            $e instanceof RetryableIntegrationException => DeliveryOutcome::retry(self::describe($e), $e->retryAfterSeconds),
            default => DeliveryOutcome::retry(self::describe($e)),
        };
    }

    /**
     * Records an outcome if the lease is still current. A wait outcome within the delivery's wait
     * limit gives the attempt back and is due again after its hint, or one probe interval without one.
     *
     * @return string the new status, or self::FENCED when the lease was taken over
     */
    public function complete(Lease $lease, DeliveryOutcome $outcome): string
    {
        return $this->settle($lease, $outcome, true);
    }

    /**
     * @param bool $count update the consumer's pause state here; a batch does it once per push
     * @param bool|null $free whether a wait costs no attempt (freeWait()); null works it out
     */
    private function settle(Lease $lease, DeliveryOutcome $outcome, bool $count, ?bool $free = null): string
    {
        $now = Carbon::now();

        // A condition that already holds at the park, such as an order closed while the subscriber ran.
        if ($outcome->kind === DeliveryOutcome::PARKED && $outcome->release !== null
            && $this->releasedBy($outcome->release) !== null
            && ($released = $this->release($lease, $outcome->release, [
                'park_code' => $outcome->code,
                'park_reason' => SecretMask::redact($outcome->error, 500),
                'wake_on' => self::wakeOnJson($outcome),
            ] + EventTime::columns('parked_at', $lease->parkedAt ?? $now, EventTime::LATER))) !== null) {
            return $released;
        }

        $free ??= $this->freeWait($lease, $outcome, $now);
        // Only a dead-on-arrival or parked outcome keeps a remedy; any other outcome replaces the last one.
        $values = Lease::NONE + ['updated_at' => $now, 'remedy' => null, 'answer' => DeliveryAnswer::of($outcome),
            'wake_pending_at' => null, 'wake_held_at' => null];
        $values += self::counted($outcome) ? ['waits' => $lease->waits + 1, 'first_wait_at' => $lease->firstWaitAt ?? $now] : [];
        $code = $outcome->code;
        $runAgain = null;
        $wakeable = false;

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
            $values = [
                'completed_at' => $now,
                'last_error' => ErrorCode::redact($outcome->error, $outcome->code),
                'remedy' => Remedy::store($outcome->remedy),
            ] + $values;
            $code = $code === '' ? DeliveryOutcome::PERMANENT : $code;
        } elseif ($outcome->kind === DeliveryOutcome::PARKED) {
            $base = $values;
            [$status, $values, $code] = $this->park($lease, $outcome, $base, $now);

            if ($status === DeliveryStatus::DEAD) {
                // Woken during a run that began before the deadline: one more run, which begins after it.
                $wakeable = $lease->claimedAt !== null && $lease->claimedAt < $values['parked_until'];
                $runAgain = $this->park($lease, $outcome, $base, $now, false);

                if ($wakeable && $this->wokenSince($lease, $outcome)) {
                    [$status, $values, $code] = $runAgain;
                    $runAgain = null;
                }
            }
        } elseif ($free) {
            $status = DeliveryStatus::RETRY;
            $values += [
                'attempts' => max(0, $lease->attempts - 1),
                'next_at' => $now->copy()->addSeconds($outcome->retryAfterSeconds === null
                    ? $this->pauses->probeSeconds()
                    : $this->backoff->delay($lease->attempts, $outcome->retryAfterSeconds)),
                'last_error' => SecretMask::redact($outcome->error),
            ];
        } elseif ($this->backoff->exhausted($lease->attempts)) {
            $status = DeliveryStatus::DEAD;
            $waited = $outcome->waits ? ' and ' . ($lease->waits + 1) . ' waits' : '';
            $values += [
                'completed_at' => $now,
                'last_error' => SecretMask::redact("{$outcome->error} Gave up after {$lease->attempts} attempts{$waited}."),
            ];
            $code = $outcome->waits ? 'waits_exhausted' : 'attempts_exhausted';
        } else {
            $status = DeliveryStatus::RETRY;
            $values += [
                'next_at' => $now->copy()->addSeconds($this->backoff->delay($lease->attempts, $outcome->retryAfterSeconds)),
                'last_error' => SecretMask::redact($outcome->error),
            ];
        }

        $values['error_code'] ??= ErrorCode::of($values['last_error'] ?? null);
        // Leaving a park: its columns go, except on a dead parked_expired, which shows what it waited for.
        $values += $lease->parkedAt !== null && $outcome->kind !== DeliveryOutcome::PARKED ? Parking::RESET : [];
        $db = $this->db();
        $held = static fn () => $db->table('afina_deliveries')
            ->where('id', $lease->deliveryId)
            ->where('lease_token', $lease->token)
            ->where('status', DeliveryStatus::RUNNING);
        // A wake that found this lease running (wake_pending_at, cleared at each claim) makes its park due now. Two
        // statements, not one CASE: MySQL evaluates SET left to right with values already assigned.
        $update = match (true) {
            // Buried only if no wake that earns another run is marked, checked in the statement that buries it.
            $runAgain !== null => static function () use ($held, $now, $runAgain, $wakeable, &$status, &$values, &$code) {
                $updated = $held()->whereNull('wake_held_at')->when($wakeable, static fn (Builder $q) => $q->whereNull('wake_pending_at'))
                    ->update(['status' => $status] + $values);

                if ($updated === 0 && ($updated = $held()->update(['status' => $runAgain[0], 'next_at' => $now] + $runAgain[1])) > 0) {
                    [$status, $values, $code] = $runAgain;
                }

                return $updated;
            },
            $status === DeliveryStatus::PARKED => static fn () => $held()->whereNull('wake_pending_at')->update(['status' => $status] + $values)
                ?: $held()->update(['status' => $status, 'next_at' => $now] + $values),
            default => static fn () => $held()->update(['status' => $status] + $values),
        };
        $logs = [];
        $probe = $lease->deliveryId === $this->probing;
        // The service answered the probe with something other than a free wait, such as an error of this one event: it is back.
        // A park says nothing about the service: the subscriber may have decided it without calling it.
        $lifts = $probe && $this->probeSent && !$free && $outcome->kind !== DeliveryOutcome::PARKED;

        if ($count && ($free || $lifts || ($status === DeliveryStatus::SUCCEEDED && $this->pauses->tracks($lease->consumerId)))) {
            // Same transaction, delivery row first: pause state changes only with a completion that was not fenced.
            $updated = $db->transaction(function () use ($db, $update, $lease, $outcome, $now, $free, $probe, &$logs) {
                $logs = [];
                $updated = $update();

                if ($updated === 1) {
                    $logs = $free
                        ? $this->pauses->waited($db, $lease, $outcome, $now)
                        : $this->pauses->succeeded($db, $lease->consumerId, $probe ? ConsumerPauses::VIA_PROBE : ConsumerPauses::VIA_DELIVERY, $now);
                }

                return $updated;
            }, 3);
        } else {
            $updated = $update();
        }

        if ($updated !== 1) {
            $this->settleCancelled($lease, $status, $values);

            return self::FENCED;
        }

        if ($outcome->kind === DeliveryOutcome::PARKED || $lease->parkedAt !== null) {
            $this->boundedWakeSync($db, $lease->deliveryId, $status, $now, fn () => $this->syncWakes($db, $lease, $status, $now));
        }

        if ($lease->deliveryId === $this->probing) {
            $this->probeCode = $code;
        }

        if ($free) {
            $this->runStats['waiting']++;
        }

        if ($status === DeliveryStatus::DEAD) {
            $logs[] = self::deadLog($lease->consumerId, $lease->deliveryId, $lease->eventId, $code, $lease->attempts);
        }

        $this->pauses->log($logs);

        return $status;
    }

    /**
     * At most hourly, deletes wake signals older than a lease plus a day: only a park under a lease claimed
     * before a signal looks for it, and a run that outlasts that falls back to the safety recheck. A backlog
     * larger than one run's batches is pruned further at the next run().
     */
    private function pruneSignals(): void
    {
        $now = Carbon::now();

        if ($this->signalsPrunedAt !== null && $now->getTimestamp() - $this->signalsPrunedAt < self::SIGNAL_PRUNE_SECONDS) {
            return;
        }

        $before = $now->copy()->subSeconds($this->leaseSeconds + self::SIGNAL_RETENTION_SECONDS);

        for ($batch = 0; $batch < self::SIGNAL_PRUNE_BATCHES; $batch++) {
            if (Parking::pruneSignals($this->db(), $before, self::SIGNAL_PRUNE_BATCH) < self::SIGNAL_PRUNE_BATCH) {
                $this->signalsPrunedAt = $now->getTimestamp();

                return;
            }
        }

        $this->signalsPrunedAt = null;
    }

    /** Whether a wait outcome still costs no attempt: an outage always, a wait of one delivery within its limit. */
    private function freeWait(Lease $lease, DeliveryOutcome $outcome, Carbon $now): bool
    {
        if (!$outcome->waits || $outcome->code === DeliveryOutcome::INACTIVE) {
            return $outcome->waits;
        }

        if ($this->maxWaits > 0 && $lease->waits >= $this->maxWaits) {
            return false;
        }

        return $this->maxWaitSeconds === 0 || $lease->firstWaitAt === null
            || $lease->firstWaitAt->getTimestamp() > $now->getTimestamp() - $this->maxWaitSeconds;
    }

    /** A wait that counts for the delivery's wait limit: the service is up but holds back this delivery. */
    private static function counted(DeliveryOutcome $outcome): bool
    {
        return $outcome->waits && $outcome->code !== DeliveryOutcome::INACTIVE;
    }

    /**
     * The status and columns of a park outcome: parked until its next recheck (never past the deadline),
     * or dead with `parked_expired` once the deadline has come. The attempt is given back either way.
     *
     * @param array<string, mixed> $values
     * @param bool $expires false: parked past the deadline too, due now, for the run a wake has earned
     * @return array{0: string, 1: array<string, mixed>, 2: string} status, values, log code
     */
    private function park(Lease $lease, DeliveryOutcome $outcome, array $values, Carbon $now, bool $expires = true): array
    {
        $parkedAt = $lease->parkedAt === null ? $now->copy() : Carbon::instance($lease->parkedAt);
        // Never later than the deadline of an earlier park, so a subscriber that parks again with a later $until cannot move it.
        $deadline = $this->parking->deadline($lease->consumerId, $parkedAt, $outcome->until);
        $deadline = $lease->parkedUntil !== null && $deadline->greaterThan($lease->parkedUntil) ? Carbon::instance($lease->parkedUntil) : $deadline;
        // Columns in local time take their text as it is, and the consumer may have named the time in another zone.
        $deadline = $deadline->copy()->setTimezone($now->getTimezone());
        $reason = SecretMask::redact($outcome->error, 500);
        $park = [
            'attempts' => max(0, $lease->attempts - 1),
            'park_code' => $outcome->code,
            'park_reason' => $reason,
            'wake_on' => self::wakeOnJson($outcome),
            'park_release' => $outcome->release === null ? null : json_encode($outcome->release->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ] + EventTime::columns('parked_at', $parkedAt, EventTime::LATER) + EventTime::columns('parked_until', $deadline, EventTime::LATER);

        if ($expires && $deadline->lessThanOrEqualTo($now)) {
            return [DeliveryStatus::DEAD, [
                'completed_at' => $now,
                'last_error' => SecretMask::redact("PARKED_EXPIRED: parked as {$outcome->code} since {$parkedAt->copy()->utc()->format('Y-m-d H:i')} UTC"
                    . " until {$deadline->copy()->utc()->format('Y-m-d H:i')} UTC: {$reason}"),
                'error_code' => 'PARKED_EXPIRED',
                'remedy' => Remedy::store('aFina::global.remedy_parked_expired'),
            ] + $park + $values, 'parked_expired'];
        }

        // A wake time replaces the safety recheck; a past one would run the delivery again at once, so it is ignored.
        $wakeAt = $outcome->wakeAt !== null && $outcome->wakeAt > $now ? Carbon::instance($outcome->wakeAt)->setTimezone($now->getTimezone()) : null;
        $recheck = $wakeAt ?? $now->copy()->addSeconds($this->parking->recheckSeconds($lease->parkChecks));

        return [DeliveryStatus::PARKED, $park + [
            'park_checks' => $wakeAt === null ? $lease->parkChecks + 1 : $lease->parkChecks,
            'next_at' => $recheck->lessThan($deadline) ? $recheck : $deadline->copy(),
            'last_error' => ErrorCode::redact("{$outcome->code}: {$reason}", $outcome->code),
            'error_code' => $outcome->code,
            'remedy' => Remedy::store($outcome->remedy),
        ] + $values, $outcome->code];
    }

    /**
     * Whether an event or a wake signal of a subject of this park came after the claim. Waits first, as syncWakes()
     * does, for publishers and wakers still in their transaction; a wait that gives up counts as woken, which costs
     * one more run at most.
     */
    private function wokenSince(Lease $lease, DeliveryOutcome $outcome): bool
    {
        $db = $this->db();
        $subjects = $outcome->wakeOn;

        if ($subjects === []) {
            return false;
        }

        try {
            return Parking::withLockWait($db, Parking::SYNC_LOCK_WAIT_SECONDS, fn () => $this->wokenAfterClaim($db, $lease, $subjects));
        } catch (QueryException $e) {
            if (!$this->causedByConcurrencyError($e) && !Parking::lockWaitGaveUp($e)) {
                throw $e;
            }

            return true;
        }
    }

    /**
     * Whether one of the subjects had an event, or a wake signal for this consumer, after the claim. Call it with a
     * bounded lock wait (Parking::withLockWait()).
     *
     * @param list<Subject> $subjects
     */
    private function wokenAfterClaim(DbConnection $db, Lease $lease, array $subjects): bool
    {
        // Waits until publishers and wakers in flight have committed, in their lock order.
        foreach ([OutboxPublisher::STREAM => $lease->streamSeq, Parking::SIGNALS => $lease->signalSeq] as $counter => $seq) {
            if ($seq !== null) {
                $db->table('afina_sequences')->where('name', $counter)->sharedLock()->value('value');
            }
        }

        return ($lease->streamSeq !== null && Parking::publishedAfter($db, $subjects, $lease->streamSeq))
            || ($lease->signalSeq !== null && Parking::signalledAfter($db, $subjects, $lease->consumerId, $lease->signalSeq,
                CurrentDelivery::ownSignals($lease->deliveryId)));
    }

    private static function wakeOnJson(DeliveryOutcome $outcome): string
    {
        return (string) json_encode(array_map(static fn (Subject $s) => $s->toArray(), $outcome->wakeOn), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The latest event of the release's subject and types, when its payload meets the release condition. */
    private function releasedBy(ParkRelease $release): ?object
    {
        $event = $this->db()->table('afina_events')
            ->where('source', $release->subject->source)
            ->where('source_entity_type', $release->subject->entityType)
            ->where('source_entity_id', $release->subject->entityId)
            ->whereIn('event_type', $release->eventTypes)
            ->orderByDesc('stream_seq')
            ->first(['event_id', 'event_type', 'payload']);

        return $event !== null && $release->matches(json_decode((string) $event->payload, true)) ? $event : null;
    }

    /**
     * Ends a park as done without running the subscriber: succeeded, but not held by the consumer
     * (DeliveryAnswer::NOT_HELD), with the release and its event in remote_receipt. The park code and
     * reason stay to show what it waited for; its wake rows go. No pause bookkeeping: the service was not called.
     *
     * The condition is checked again while holding the stream counter row, which a publisher holds from its
     * first statement to its commit: an event of the subject (such as a reopened order) cannot commit between
     * the check and the update, so a release never rests on a state that is no longer the latest. Null when the
     * condition no longer holds or that lock wait gave up; the caller then goes on as if there were no release.
     *
     * @param array<string, mixed> $park park columns of a first park that is released at once
     */
    private function release(Lease $lease, ParkRelease $release, array $park = []): ?string
    {
        $now = Carbon::now();
        $db = $this->db();
        $values = [];

        try {
            $updated = Parking::withLockWait($db, Parking::SYNC_LOCK_WAIT_SECONDS, fn () => $db->transaction(function () use ($db, $lease, $release, $park, $now, &$values) {
                $db->table('afina_sequences')->where('name', OutboxPublisher::STREAM)->sharedLock()->value('value');

                if (($event = $this->releasedBy($release)) === null) {
                    return null;
                }

                $values = $this->releaseValues($lease, $release, $event, $park, $now);

                return $db->table('afina_deliveries')
                    ->where('id', $lease->deliveryId)
                    ->where('lease_token', $lease->token)
                    ->where('status', DeliveryStatus::RUNNING)
                    ->update(['status' => DeliveryStatus::SUCCEEDED] + $values);
            }));
        } catch (QueryException $e) {
            if (!$this->causedByConcurrencyError($e) && !Parking::lockWaitGaveUp($e)) {
                throw $e;
            }

            return null;
        }

        if ($updated === null) {
            return null;
        }

        if ($updated !== 1) {
            $this->settleCancelled($lease, DeliveryStatus::SUCCEEDED, $values);

            return self::FENCED;
        }

        $this->boundedWakeSync($db, $lease->deliveryId, DeliveryStatus::SUCCEEDED, $now, fn () => Parking::forget($db, $lease->deliveryId));

        return DeliveryStatus::SUCCEEDED;
    }

    /**
     * @param array<string, mixed> $park
     * @return array<string, mixed>
     */
    private function releaseValues(Lease $lease, ParkRelease $release, object $event, array $park, Carbon $now): array
    {
        return Lease::NONE + [
            'updated_at' => $now,
            'completed_at' => $now,
            'attempts' => max(0, $lease->attempts - 1),
            'answer' => DeliveryAnswer::NOT_HELD,
            'last_error' => null,
            'error_code' => null,
            'remedy' => null,
            'remote_receipt' => json_encode(['released' => ['code' => $release->code, 'event_id' => (string) $event->event_id,
                'event_type' => (string) $event->event_type]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'park_release' => json_encode($release->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'wake_pending_at' => null,
            'wake_held_at' => null,
        ] + $park;
    }

    /**
     * Runs a wake index write after the delivery row is written, with a bounded lock wait. A wait that gave
     * up must not fail the completion: a park that may have missed a wake runs again at once, and a stale
     * wake row is harmless.
     */
    private function boundedWakeSync(DbConnection $db, string $deliveryId, string $status, Carbon $now, \Closure $sync): void
    {
        try {
            Parking::withLockWait($db, Parking::SYNC_LOCK_WAIT_SECONDS, $sync);
        } catch (QueryException $e) {
            if (!$this->causedByConcurrencyError($e) && !Parking::lockWaitGaveUp($e)) {
                throw $e;
            }

            if ($status === DeliveryStatus::PARKED) {
                $db->table('afina_deliveries')->where('id', $deliveryId)->where('status', DeliveryStatus::PARKED)
                    ->update(['next_at' => $now]);
            }
        }
    }

    /**
     * The wake index after a completion that parked the delivery or ended its park. It is made to match
     * the delivery's wake_on as stored now, not this outcome: another worker may have claimed and completed
     * the delivery since. The row is read again after the write and the sync repeats if wake_on changed, so
     * the last write follows the last completion. It never locks the delivery row while it writes wake rows,
     * which a publisher locks in the other order. A stale row is harmless: a wake touches only parked deliveries.
     *
     * A park whose subject had an event since the claim is due at once: that event found the delivery
     * running, so its wake missed it. The check first waits on the stream counter row, which a publisher
     * holds from its first statement to its commit, so one that read the wake rows before they were written
     * has committed by then and its event is visible.
     *
     * A non-event wake (Parking::wakeKey()) is caught the same way by its signal: a waker numbers its signal under
     * the signal counter row and holds it to its commit, and reads the wake rows only after that. Either its read
     * comes after the wake rows here were committed, and it wakes this parked delivery itself, or it holds the
     * counter row when this check waits on it, and its signal is committed and visible once the wait ends. Both
     * are waits on existing rows, so they hold under READ COMMITTED on PostgreSQL too, where a locking read does
     * not wait for a row another transaction inserted and has not committed.
     */
    private function syncWakes(DbConnection $db, Lease $lease, string $status, Carbon $now): void
    {
        $read = static fn () => $db->table('afina_deliveries')->where('id', $lease->deliveryId)->first(['status', 'wake_on']);
        $row = $read();

        for ($round = 0; $row !== null && $round < 5; $round++) {
            Parking::remember($db, $lease->deliveryId, Parking::subjectsOf($row->wake_on));
            $synced = $row;
            $row = $read();

            if ($row?->wake_on === $synced->wake_on) {
                break;
            }
        }

        $subjects = Parking::subjectsOf($row?->wake_on);

        if ($status !== DeliveryStatus::PARKED || $row?->status !== DeliveryStatus::PARKED || $subjects === []
            || ($lease->streamSeq === null && $lease->signalSeq === null)) {
            return;
        }

        // An older position than a newer claim's only wakes a delivery that need not have been woken.
        if ($this->wokenAfterClaim($db, $lease, $subjects)) {
            $db->table('afina_deliveries')->where('id', $lease->deliveryId)->where('status', DeliveryStatus::PARKED)
                ->update(['next_at' => $now]);
        }
    }

    /**
     * The late completion of a delivery cancelled under this lease: records the answer, the
     * receipt of a success and the error, and releases the lease; status and completed_at stay.
     *
     * @param array<string, mixed> $values what settle() would have written
     */
    private function settleCancelled(Lease $lease, string $status, array $values): void
    {
        $keep = ['answer', 'last_error', 'error_code', ...array_keys(Lease::NONE), 'updated_at'];

        if ($status === DeliveryStatus::SUCCEEDED) {
            array_push($keep, 'remote_receipt', 'ledger_index', 'entry_hash');
        }

        $this->db()->table('afina_deliveries')
            ->where('id', $lease->deliveryId)
            ->where('lease_token', $lease->token)
            ->where('status', DeliveryStatus::CANCELLED)
            ->update(array_intersect_key($values, array_flip($keep)));
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} */
    private static function deadLog(string $consumerId, string $deliveryId, string $eventId, string $code, int $attempts): array
    {
        return [LogLevel::WARNING, 'aFina delivery dead', [
            'consumer_id' => $consumerId,
            'delivery_id' => $deliveryId,
            'event_id' => $eventId,
            'code' => $code,
            'attempts' => $attempts,
        ]];
    }

    /**
     * Due deliveries of one lane of registered subscribers, in stream order. Live ones are left
     * out while an earlier live delivery of their aggregate is unsettled; history ones never wait.
     *
     * @param list<string> $exclude delivery ids
     * @param list<string> $consumers consumer ids to take deliveries of
     * @return list<object{id: string, consumer_id: string, ready: Carbon}>
     */
    private function candidates(int $limit, array $exclude, array $consumers, string $lane): array
    {
        if ($consumers === [] || $limit < 1) {
            return [];
        }

        $now = Carbon::now();
        $query = $this->db()->table('afina_deliveries as d')
            ->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
            ->whereIn('d.consumer_id', $consumers)
            ->where('d.lane', $lane)
            ->where(static fn (Builder $q) => $q
                ->where(static fn (Builder $q) => $q
                    ->whereIn('d.status', DeliveryStatus::DUE)
                    ->where(static fn (Builder $q) => $q->whereNull('d.next_at')->orWhere('d.next_at', '<=', $now)))
                ->orWhere(static fn (Builder $q) => $q
                    ->where('d.status', DeliveryStatus::RUNNING)
                    ->where(static fn (Builder $q) => EventTime::maybePassed($q, 'd.lease_until', $now))));

        if ($lane === DeliveryLane::LIVE) {
            $query->whereNotExists(static fn (Builder $q) => $q
                ->selectRaw('1')
                ->from('afina_deliveries as p')
                ->join('afina_events as pe', 'pe.event_id', '=', 'p.event_id')
                ->whereColumn('p.consumer_id', 'd.consumer_id')
                ->where('p.lane', DeliveryLane::LIVE)
                ->whereColumn('pe.source', 'e.source')
                ->whereColumn('pe.source_entity_type', 'e.source_entity_type')
                ->whereColumn('pe.source_entity_id', 'e.source_entity_id')
                ->whereColumn('pe.aggregate_seq', '<', 'e.aggregate_seq')
                ->whereNotIn('p.status', DeliveryStatus::SETTLED));
        }

        if ($exclude !== []) {
            $query->whereNotIn('d.id', $exclude);
        }

        return $query->orderBy('e.stream_seq')->orderBy('d.consumer_id')->limit($limit)
            ->get(['d.id', 'd.consumer_id', 'd.next_at', 'd.created_at'])
            ->map(static fn (object $row) => (object) [
                'id' => (string) $row->id,
                'consumer_id' => (string) $row->consumer_id,
                'ready' => Carbon::parse($row->next_at ?? $row->created_at ?? $now),
            ])->all();
    }

    /** @param bool $probe the caller holds the consumer's probe slot, so a pause does not stop the claim */
    private function claim(string $id, ?DeliveryReport $report = null, bool $probe = false): ?Lease
    {
        $db = $this->db();

        try {
            return $db->transaction(fn () => $this->claimLocked($db, $id, Carbon::now(), $report, $probe));
        } catch (QueryException $e) {
            // A lock wait or deadlock against another claimer: that worker has it.
            if ($this->causedByConcurrencyError($e)) {
                return null;
            }

            throw $e;
        }
    }

    private function claimLocked(DbConnection $db, string $id, Carbon $now, ?DeliveryReport $report, bool $probe): ?Lease
    {
        // A row held elsewhere (Parking::hold(), another worker) is left for a later pass where the server can skip it.
        $this->claimLock ??= RowLocks::skippingHeld($db);
        $row = $db->table('afina_deliveries')->where('id', $id)->lock($this->claimLock)->first();
        $lane = $row === null ? DeliveryLane::LIVE : (string) $row->lane;

        // History rows never wait for an earlier event of their aggregate.
        if ($row === null || !self::due($row, $now) || ($lane === DeliveryLane::LIVE && $this->blocked($db, $row))) {
            return null;
        }

        $attempts = (int) $row->attempts;
        $guard = $db->table('afina_deliveries')->where('id', $id)->where('status', $row->status)->where('attempts', $attempts);
        $row->lease_token === null ? $guard->whereNull('lease_token') : $guard->where('lease_token', $row->lease_token);

        // The last attempt lost its lease, most likely by killing the worker: do not run it again.
        if ($row->status === DeliveryStatus::RUNNING && $this->backoff->exhausted($attempts)) {
            $updated = $guard->update(Lease::NONE + [
                'status' => DeliveryStatus::DEAD,
                'completed_at' => $now,
                'last_error' => "The lease expired during attempt {$attempts} of {$this->backoff->maxAttempts}; the subscriber may have stopped the worker.",
                'remedy' => null,
                'error_code' => null,
                'wake_pending_at' => null,
                'wake_held_at' => null,
                'updated_at' => $now,
            ]);

            if ($updated === 1) {
                if ($report !== null) {
                    $report->dead++;
                }

                $this->pauses->log([self::deadLog((string) $row->consumer_id, $id, (string) $row->event_id, 'lease_expired', $attempts)]);
            }

            return null;
        }

        // Candidates are read before a pause may begin; this check is the one that counts. A bury above calls no service.
        if (!$probe && $this->pauses->isPaused($db, (string) $row->consumer_id)) {
            return null;
        }

        if ($lane === DeliveryLane::HISTORY && $this->history->isPaused($db, (string) $row->consumer_id)) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        $until = $now->copy()->addSeconds($this->leaseSeconds);
        $streamSeq = $db->table('afina_sequences')->where('name', OutboxPublisher::STREAM)->value('value');
        $signalSeq = $db->table('afina_sequences')->where('name', Parking::SIGNALS)->value('value');
        $updated = $guard->update(EventTime::columns('lease_until', $until, EventTime::LATER) + [
            'status' => DeliveryStatus::RUNNING,
            'lease_token' => $token,
            'attempts' => $attempts + 1,
            'sends' => $db->raw('sends + 1'),
            'answer' => DeliveryAnswer::UNKNOWN,
            // A wake before this claim is seen by this run already.
            'wake_pending_at' => null,
            'wake_held_at' => null,
            'updated_at' => $now,
        ]);

        return $updated === 1
            ? new Lease($id, (string) $row->event_id, (string) $row->consumer_id, $token, $attempts + 1, $until, $lane, (int) $row->waits,
                $row->first_wait_at === null ? null : Carbon::parse($row->first_wait_at),
                self::local($row, 'parked_at'), self::local($row, 'parked_until'),
                (int) $row->park_checks, $streamSeq === null ? null : (int) $streamSeq, ParkRelease::fromStored($row->park_release ?? null),
                $signalSeq === null ? null : (int) $signalSeq, $now)
            : null;
    }

    private static function due(object $row, Carbon $now): bool
    {
        if (in_array($row->status, DeliveryStatus::DUE, true)) {
            return $row->next_at === null || Carbon::parse($row->next_at)->lessThanOrEqualTo($now);
        }

        $until = EventTime::read($row, 'lease_until', EventTime::LATER);

        return $row->status === DeliveryStatus::RUNNING && ($until === null || $until < $now);
    }

    /** The start or deadline of a park, in the application's time zone. */
    private static function local(object $row, string $column): ?Carbon
    {
        $at = EventTime::fixed($row, $column, EventTime::LATER);

        return $at === null ? null : Carbon::instance($at)->setTimezone(date_default_timezone_get());
    }

    /**
     * Whether an earlier event of the aggregate is still unsettled in this consumer's live lane.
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

        // Read apart, not in a subquery: InnoDB locks every row a locking read examines, and a scan of the consumer's
        // deliveries would wait for one that is held (Parking::hold()). Earlier events of an aggregate never change.
        $earlier = $db->table('afina_events')
            ->where('source', $event->source)
            ->where('source_entity_type', $event->source_entity_type)
            ->where('source_entity_id', $event->source_entity_id)
            ->where('aggregate_seq', '<', $event->aggregate_seq)
            ->pluck('event_id')
            ->all();

        // Status is checked here, not in SQL, so settled rows are locked too (READ COMMITTED unlocks non-matching rows).
        foreach (array_chunk($earlier, 500) as $chunk) {
            $statuses = $db->table('afina_deliveries')
                ->whereIn('event_id', $chunk)
                ->where('consumer_id', $row->consumer_id)
                ->where('lane', DeliveryLane::LIVE)
                ->sharedLock()
                ->pluck('status')
                ->all();

            if (array_diff($statuses, DeliveryStatus::SETTLED) !== []) {
                return true;
            }
        }

        return false;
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
