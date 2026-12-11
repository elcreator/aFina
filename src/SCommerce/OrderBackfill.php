<?php

namespace Elcreator\aFina\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobException;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aFina\Jobs\TaskQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Sends orders that existed before aFina, on request only: the scan starts at its baseline and
 * never sends them. Publishes `OrderCreated` with `backfill: true` for each order up to the
 * baseline id (or, without a baseline, the highest id when the run starts) that has no revision
 * in aFina, through OrderIngest, so an order already sent is skipped and a second run sends nothing.
 *
 * Runs as one background job (`afina.scommerce.backfill`) in batches. One run at a time: its state,
 * progress and the job id live in one checkpoint row, changed under that row's lock. A run whose
 * job ended on its own (dead, cancelled) is closed when the state is next read.
 */
final class OrderBackfill
{
    public const JOB_TYPE = 'afina.scommerce.backfill';
    public const BATCH = 200;

    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const CANCELLING = 'cancelling';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';
    /** Over, but some orders still could not be sent after the automatic retry; they are listed in `failed`. */
    public const DONE_WITH_ERRORS = 'completed_with_errors';
    public const ACTIVE = [self::QUEUED, self::RUNNING, self::CANCELLING];

    /** Ids read per query while counting. */
    private const COUNT_CHUNK = 1000;

    /** Most failed order ids a run keeps; more are only counted (`failed_overflow`). */
    public const MAX_FAILED = OrderBackfillFilter::MAX_IDS;

    private const DEDUPLICATION_KEY = 'scommerce-order-backfill';

    public function __construct(
        private SCommerceAdapter $adapter,
        private OrderIngest $ingest,
        private OrderScanner $scanner,
        private CheckpointRepository $checkpoints,
        private TaskQueue $queue,
        private SubscriptionRegistry $subscriptions,
        private ?string $connection = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * What a run with this filter would send now, without sending anything.
     *
     * @return array{orders: int, upper_id: int, baseline: array{at: string, id: int}|null, consumers: list<array{consumer: string, environment: string}>}
     */
    public function preview(OrderBackfillFilter $filter): array
    {
        $upper = $this->upperId();
        [$orders, $environments] = $this->count($filter, $upper);

        return ['orders' => $orders, 'upper_id' => $upper, 'baseline' => $this->scanner->baseline(), 'consumers' => $this->consumers($environments)];
    }

    /**
     * Status codes of the orders a backfill can reach, with how many orders have each.
     *
     * @return array<int, int>
     */
    public function statuses(): array
    {
        $out = [];

        foreach ($this->orders(new OrderBackfillFilter(), $this->upperId())->toBase()->select('status')->selectRaw('count(*) as n')->groupBy('status')->orderBy('status')->get() as $row) {
            $out[(int) $row->status] = (int) $row->n;
        }

        return $out;
    }

    /**
     * Queues a run.
     *
     * @return array<string, mixed> the state, as status()
     * @throws OrderBackfillException another run is active, or nothing matches
     */
    public function start(OrderBackfillFilter $filter, string $actor, string $reason = '', bool $retry = false, int $overflow = 0, array $outstanding = []): array
    {
        $upper = $this->upperId();
        [$total, $environments] = $this->count($filter, $upper);
        $consumers = array_column($this->consumers($environments), 'consumer');

        $checkpoint = $this->checkpoints->locked($this->scope(), function (Checkpoint $current) use ($filter, $actor, $reason, $upper, $total, $consumers, $retry, $overflow, $outstanding) {
            $state = $this->reconcile($current->cursor) ?? $current->cursor;

            if (in_array($state['status'] ?? null, self::ACTIVE, true)) {
                throw new OrderBackfillException(OrderBackfillException::RUNNING, sprintf(
                    'A backfill is already %s (%d of %d orders, started by %s); wait for it or cancel it.',
                    $state['status'], (int) ($state['done'] ?? 0), (int) ($state['total'] ?? 0), (string) ($state['started_by'] ?? '?'),
                ));
            }

            if ($total === 0) {
                throw new OrderBackfillException(OrderBackfillException::NOTHING, 'No existing order matches that aFina has not sent yet.');
            }

            $job = $this->queue->enqueue($this->request());

            return [
                'status' => self::QUEUED, 'job_id' => $job->value, 'filter' => $filter->toArray(), 'upper_id' => $upper,
                'after_id' => 0, 'total' => $total, 'done' => 0, 'published' => 0, 'errors' => 0, 'consumers' => $consumers,
                'started_at' => self::now(), 'started_by' => $actor, 'reason' => $reason, 'finished_at' => null, 'cancelled_by' => null,
                'cancel_reason' => '', 'error' => null, 'failed' => $retry ? $outstanding : [], 'failed_overflow' => $overflow, 'retry_of_failed' => $retry,
            ];
        });

        return self::view($checkpoint->cursor);
    }

    /**
     * Queues a run of only the orders the last run could not send (its `failed` list). Orders that
     * got a revision meanwhile are skipped, so repeating it sends nothing twice.
     *
     * @return array<string, mixed> the state, as status()
     * @throws OrderBackfillException another run is active, or no failed order is recorded
     */
    public function retryFailed(string $actor, string $reason = ''): array
    {
        [$filter, $overflow, $outstanding] = $this->retryPlan();

        // The failures that did not fit in the list stay outstanding: only a full backfill reaches them.
        // The selected ids stay recorded until each is handled, so a cancelled or failed retry loses none.
        return $this->start($filter, $actor, $reason, true, $overflow, $outstanding);
    }

    /**
     * What retryFailed() would send now, without queuing anything.
     *
     * @return array{orders: int, upper_id: int, baseline: array{at: string, id: int}|null, consumers: list<array{consumer: string, environment: string}>, ids: list<int>, failed_overflow: int}
     * @throws OrderBackfillException no failed order is recorded
     */
    public function previewRetry(): array
    {
        [$filter, $overflow] = $this->retryPlan();

        return $this->preview($filter) + ['ids' => $filter->ids, 'failed_overflow' => $overflow];
    }

    /** @return array{0: OrderBackfillFilter, 1: int, 2: array<int, string>} the filter of the recorded failed orders, the unlisted failures, the recorded failures */
    private function retryPlan(): array
    {
        $status = $this->status() ?? [];
        $ids = array_keys((array) ($status['failed'] ?? []));

        if ($ids === []) {
            throw new OrderBackfillException(OrderBackfillException::NOTHING, 'The last backfill has no failed orders recorded.'
                . ((int) ($status['failed_overflow'] ?? 0) > 0 ? ' Its other failed orders were not listed; a full backfill sends them.' : ''));
        }

        $outstanding = [];

        foreach ((array) $status['failed'] as $id => $class) {
            $outstanding[(int) $id] = (string) $class;
        }

        return [new OrderBackfillFilter(ids: array_map('intval', $ids)), (int) ($status['failed_overflow'] ?? 0), $outstanding];
    }

    /**
     * Stops the active run between two batches; a run that has not started stops at once.
     *
     * @return array<string, mixed> the state, as status()
     * @throws OrderBackfillException no run is active
     */
    public function cancel(string $actor, string $reason = ''): array
    {
        $checkpoint = $this->checkpoints->locked($this->scope(), function (Checkpoint $current) use ($actor, $reason) {
            $state = $this->reconcile($current->cursor) ?? $current->cursor;

            if (!in_array($state['status'] ?? null, self::ACTIVE, true)) {
                throw new OrderBackfillException(OrderBackfillException::NOT_RUNNING, 'No backfill is running.');
            }

            try {
                $this->queue->requestCancel(new JobId((string) $state['job_id']));
            } catch (JobException) {
                // The job is gone; the state is closed below.
            }

            $stopped = $this->jobFinished((string) $state['job_id']);

            return ['status' => $stopped ? self::CANCELLED : self::CANCELLING, 'cancelled_by' => $actor, 'cancel_reason' => $reason,
                'finished_at' => $stopped ? self::now() : null] + $state;
        });

        return self::view($checkpoint->cursor);
    }

    /**
     * The current or last run: status, filter, progress (done of total, published, errors), who
     * started and why. Null when no backfill ever ran.
     *
     * @return array<string, mixed>|null
     */
    public function status(): ?array
    {
        $state = $this->checkpoints->get($this->scope())?->cursor ?? [];

        if ($state === []) {
            return null;
        }

        if ($this->reconcile($state) !== null) {
            $state = $this->checkpoints->locked($this->scope(), fn (Checkpoint $current) => $this->reconcile($current->cursor))->cursor;
        }

        return self::view($state);
    }

    /**
     * Sends the next batch of the active run.
     *
     * @return bool true when the run is over (finished, cancelled or none active)
     */
    public function step(int $limit = self::BATCH): bool
    {
        $state = $this->checkpoints->get($this->scope())?->cursor ?? [];

        if (!in_array($state['status'] ?? null, self::ACTIVE, true)) {
            return true;
        }

        // The run this batch belongs to: a run started after this worker lost its job is not its to change.
        $job = (string) ($state['job_id'] ?? '');

        if ($state['status'] === self::CANCELLING) {
            $this->finish(self::CANCELLED, null, $job);

            return true;
        }

        if (($state['phase'] ?? null) === 'retry') {
            return $this->retryStep($state, $job, $limit);
        }

        $rows = $this->orders(OrderBackfillFilter::fromArray((array) $state['filter']), (int) $state['upper_id'])
            ->where('id', '>', (int) $state['after_id'])->orderBy('id')->limit(max(1, $limit))->get();
        $known = $this->known($rows->map(static fn ($order) => (int) $order->getKey())->all());
        $done = $published = $errors = 0;
        $lastError = null;
        $failed = [];

        foreach ($rows as $order) {
            if (isset($known[(string) $order->getKey()])) {
                continue;
            }

            $done++;

            try {
                $published += $this->ingest->ingest($order->getAttributes(), true) === null ? 0 : 1;
            } catch (\Throwable $e) {
                // Left without a revision, so the next run picks it up again.
                $errors++;
                $lastError = $e::class;
                $failed[(int) $order->getKey()] = $e::class;
                try {
                    ($this->logger ?? new NullLogger())->warning('aFina backfill could not ingest an order.', ['order' => (string) $order->getKey(), 'exception' => $e::class]);
                } catch (\Throwable) {
                    // The warning is best-effort: a failing logger must not stop the batch before its checkpoint.
                }
            }
        }

        $over = $rows->count() < max(1, $limit);
        $lastId = $rows->isEmpty() ? (int) $state['after_id'] : (int) $rows->last()->getKey();
        $prior = (array) ($state['failed'] ?? []);

        // A retry run starts with its selected ids recorded: one leaves the list once handled (sent, already known, deleted).
        if (!empty($state['retry_of_failed'])) {
            foreach (array_keys($prior) as $id) {
                if (!isset($failed[(int) $id]) && ($over || (int) $id <= $lastId)) {
                    unset($prior[$id]);
                }
            }
        }

        $recorded = $failed + $prior;
        $overflow = (int) ($state['failed_overflow'] ?? 0);

        // Re-read: a cancel that arrived during the batch must stop the automatic retry too.
        $now = $this->checkpoints->get($this->scope())?->cursor ?? [];

        // One automatic retry at the end of the run, in checkpointed batches of its own.
        $retry = $over && $recorded !== [] && ($now['status'] ?? null) !== self::CANCELLING && in_array($now['status'] ?? null, self::ACTIVE, true) && (string) ($now['job_id'] ?? '') === $job;

        if (count($recorded) > self::MAX_FAILED) {
            $overflow += count($recorded) - self::MAX_FAILED;
            $recorded = array_slice($recorded, 0, self::MAX_FAILED, true);
        }

        $superseded = false;

        $this->checkpoints->locked($this->scope(), static function (Checkpoint $current) use ($done, $published, $errors, $lastError, $over, $lastId, $job, $recorded, $overflow, $retry, &$superseded) {
            $state = $current->cursor;

            // Closed meanwhile (reconciled after a dead or cancelled job), or replaced by a newer run: never reopen or touch it.
            if (!in_array($state['status'] ?? null, self::ACTIVE, true) || (string) ($state['job_id'] ?? '') !== $job) {
                $superseded = true;

                return null;
            }

            $over = $over && !$retry;
            $status = $state['status'] === self::CANCELLING ? self::CANCELLING : ($over ? ($recorded !== [] || $overflow > 0 ? self::DONE_WITH_ERRORS : self::DONE) : self::RUNNING);

            return ['status' => $status, 'after_id' => $lastId, 'failed' => $recorded, 'failed_overflow' => $overflow, 'done' => (int) $state['done'] + $done, 'published' => (int) $state['published'] + $published,
                'errors' => (int) $state['errors'] + $errors, 'last_error' => $lastError ?? ($state['last_error'] ?? null),
                'finished_at' => in_array($status, [self::DONE, self::DONE_WITH_ERRORS], true) ? self::now() : null]
                + ($retry && $status === self::RUNNING ? ['phase' => 'retry', 'retry_ids' => array_map('intval', array_keys($recorded)), 'retry_pos' => 0] : []) + $state;
        });

        return ($over && !$retry) || $superseded;
    }

    /**
     * One batch of the automatic retry over the failed ids recorded when the scan ended.
     *
     * @param array<string, mixed> $state
     */
    private function retryStep(array $state, string $job, int $limit): bool
    {
        $ids = array_map('intval', (array) ($state['retry_ids'] ?? []));
        $pos = (int) ($state['retry_pos'] ?? 0);
        $batch = array_slice($ids, $pos, max(1, $limit));
        $failed = (array) ($state['failed'] ?? []);
        $subset = array_intersect_key($failed, array_flip($batch));
        [$still, $recovered, $lastError] = $this->retryRecorded($subset, (int) $state['upper_id'], null);
        // Every failure that left the list (sent, sent elsewhere, deleted) is no longer an error.
        $cleared = count($subset) - count($still);
        $next = $pos + count($batch);
        $over = $next >= count($ids);
        $superseded = false;

        $this->checkpoints->locked($this->scope(), static function (Checkpoint $current) use ($subset, $still, $recovered, $lastError, $cleared, $next, $over, $job, &$superseded) {
            $state = $current->cursor;

            if (!in_array($state['status'] ?? null, self::ACTIVE, true) || (string) ($state['job_id'] ?? '') !== $job) {
                $superseded = true;

                return null;
            }

            $recorded = [];

            foreach ($state['failed'] as $id => $class) {
                if (!isset($subset[$id])) {
                    $recorded[$id] = $class;
                } elseif (isset($still[$id])) {
                    $recorded[$id] = $still[$id];
                }
            }

            $closed = $over && $state['status'] !== self::CANCELLING;
            $status = $state['status'] === self::CANCELLING ? self::CANCELLING : ($over ? ($recorded !== [] || (int) ($state['failed_overflow'] ?? 0) > 0 ? self::DONE_WITH_ERRORS : self::DONE) : self::RUNNING);

            return ['status' => $status, 'failed' => $recorded, 'published' => (int) $state['published'] + $recovered, 'errors' => (int) $state['errors'] - $cleared,
                'last_error' => $lastError ?? ($state['last_error'] ?? null), 'retry_pos' => $next,
                'finished_at' => $closed ? self::now() : null] + ($closed ? ['phase' => null, 'retry_ids' => []] : []) + $state;
        });

        return $over || $superseded;
    }

    /**
     * Ingests the recorded failed orders once more.
     *
     * @param array<int, string> $failed order id => class of the last error
     * @return array{0: array<int, string>, 1: int, 2: ?string} what still fails, how many were sent now, the last error class
     */
    private function retryRecorded(array $failed, int $upper, ?string $lastError): array
    {
        $ids = array_map('intval', array_keys($failed));
        $known = $this->known($ids);
        $recovered = 0;
        $present = [];

        foreach ($this->orders(new OrderBackfillFilter(), $upper)->whereIn('id', $ids)->orderBy('id')->get() as $order) {
            $id = (int) $order->getKey();
            $present[$id] = true;

            if (isset($known[(string) $id])) {
                unset($failed[$id]);

                continue;
            }

            try {
                $sent = $this->ingest->ingest($order->getAttributes(), true) !== null;
                unset($failed[$id]);
                $recovered += $sent ? 1 : 0;
            } catch (\Throwable $e) {
                $failed[$id] = $e::class;
                $lastError = $e::class;
                try {
                    ($this->logger ?? new NullLogger())->warning('aFina backfill could not ingest an order on retry.', ['order' => (string) $id, 'exception' => $e::class]);
                } catch (\Throwable) {
                    // Best-effort, like the warning in the main batch.
                }
            }
        }

        // An order deleted since has nothing left to send.
        return [array_intersect_key($failed, $present), $recovered, $lastError];
    }

    /** Closes the active run as cancelled or failed (the job's own stop); with $jobId, only while that job's run is the active one. */
    public function finish(string $status, ?string $error = null, ?string $jobId = null): void
    {
        $this->checkpoints->locked($this->scope(), static fn (Checkpoint $current) => in_array($current->cursor['status'] ?? null, self::ACTIVE, true)
            && ($jobId === null || (string) ($current->cursor['job_id'] ?? '') === $jobId)
            ? ['status' => $status, 'finished_at' => self::now(), 'error' => $error] + $current->cursor
            : null);
    }

    /** Asks the queue to run the active job once more, after the current attempt. */
    public function continueLater(): void
    {
        $this->queue->enqueue($this->request());
    }

    /**
     * The closed state when the run is active but its job already ended; null when nothing changes.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>|null
     */
    private function reconcile(array $state): ?array
    {
        if (!in_array($state['status'] ?? null, self::ACTIVE, true)) {
            return null;
        }

        try {
            $job = $this->queue->status(new JobId((string) ($state['job_id'] ?? '')));
        } catch (JobException) {
            return ['status' => self::FAILED, 'finished_at' => self::now(), 'error' => 'The background job of this backfill is gone.'] + $state;
        }

        if (!$job->isFinished()) {
            return null;
        }

        // A cancel that met the job between two generations can leave it succeeded: still a cancel.
        if ($job->state === JobStatus::CANCELLED || $state['status'] === self::CANCELLING) {
            return ['status' => self::CANCELLED, 'finished_at' => self::now()] + $state;
        }

        return ['status' => self::FAILED, 'finished_at' => self::now(),
            'error' => $job->lastError ?? 'The background job ended before the backfill finished.'] + $state;
    }

    private function jobFinished(string $id): bool
    {
        try {
            return $this->queue->status(new JobId($id))->isFinished();
        } catch (JobException) {
            return true;
        }
    }

    private function request(): JobRequest
    {
        // A fixed principal: a second manager's start must reach the same job scope, not a second job.
        return new JobRequest(self::JOB_TYPE, 1, [], new ExecutionContext(OrderMapper::SOURCE), self::DEDUPLICATION_KEY, '',
            principal: PrincipalReference::system());
    }

    private function upperId(): int
    {
        return $this->scanner->baseline()['id'] ?? (int) $this->adapter->orders()->max('id');
    }

    /** Orders up to $upper that match, soft-deleted ones left out. */
    private function orders(OrderBackfillFilter $filter, int $upper): \Illuminate\Database\Eloquent\Builder
    {
        $query = $this->adapter->orders()->where('id', '<=', $upper);
        $model = $query->getModel();

        if (method_exists($model, 'getQualifiedDeletedAtColumn')) {
            $query->whereNull($model->getQualifiedDeletedAtColumn());
        }

        $filter->apply($query);

        return $query;
    }

    /**
     * How many matching orders a run would send, and the environments of those orders.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function count(OrderBackfillFilter $filter, int $upper): array
    {
        $count = 0;
        $after = 0;
        $environments = [];

        do {
            $ids = $this->orders($filter, $upper)->where('id', '>', $after)->orderBy('id')->limit(self::COUNT_CHUNK)->pluck('id')
                ->map(static fn ($id) => (int) $id)->all();

            if ($ids === []) {
                break;
            }

            $unsent = array_values(array_diff($ids, array_map('intval', array_keys($this->known($ids)))));
            $count += count($unsent);
            $after = (int) end($ids);

            // Whole rows, read only while an environment is still unseen: the mapper derives it from them.
            if ($unsent !== [] && array_diff(['live', 'test'], $environments) !== []) {
                foreach ($this->adapter->orders()->whereIn('id', $unsent)->get() as $order) {
                    $environments[OrderMapper::environmentOf($order->getAttributes())] = true;
                }
            }
        } while (count($ids) === self::COUNT_CHUNK);

        return [$count, array_keys($environments)];
    }

    /**
     * The orders among $ids aFina already holds a revision of, in any environment.
     *
     * @param list<int> $ids
     * @return array<string, true>
     */
    private function known(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // Compared in PHP: local_id is a string column, s_orders.id a number, possibly on another connection.
        $found = $this->db()->table('afina_source_state')->where('source', OrderMapper::SOURCE)->where('local_type', OrderIngest::TYPE)
            ->whereIn('local_id', array_map('strval', $ids))->pluck('local_id')->all();

        return array_fill_keys(array_map('strval', $found), true);
    }

    /**
     * The consumers the publisher routes an `OrderCreated` of any of these environments to.
     *
     * @param list<string> $environments
     * @return list<array{consumer: string, environment: string}>
     */
    private function consumers(array $environments): array
    {
        $ids = [];

        foreach ($environments as $environment) {
            $ids = [...$ids, ...$this->subscriptions->consumersOf('OrderCreated', $environment)];
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return array_map(fn (string $id) => ['consumer' => $id, 'environment' => $this->subscriptions->environment($id)], $ids);
    }

    private function scope(): CheckpointScope
    {
        return new CheckpointScope('scommerce.order-backfill', 'backfill', source: OrderMapper::SOURCE);
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function view(array $state): array
    {
        $total = (int) ($state['total'] ?? 0);
        $done = (int) ($state['done'] ?? 0);
        $status = (string) ($state['status'] ?? '');

        return [
            'status' => $status,
            'active' => in_array($status, self::ACTIVE, true),
            'job_id' => $state['job_id'] ?? null,
            'filter' => OrderBackfillFilter::fromArray((array) ($state['filter'] ?? []))->toArray(),
            'upper_id' => (int) ($state['upper_id'] ?? 0),
            'total' => $total,
            'done' => $done,
            'published' => (int) ($state['published'] ?? 0),
            'errors' => (int) ($state['errors'] ?? 0),
            'percent' => in_array($status, [self::DONE, self::DONE_WITH_ERRORS], true) ? 100 : ($total > 0 ? min(100, intdiv(100 * $done, $total)) : 0),
            'consumers' => array_values(array_map('strval', (array) ($state['consumers'] ?? []))),
            'started_at' => $state['started_at'] ?? null,
            'started_by' => $state['started_by'] ?? null,
            'reason' => (string) ($state['reason'] ?? ''),
            'finished_at' => $state['finished_at'] ?? null,
            'cancelled_by' => $state['cancelled_by'] ?? null,
            'cancel_reason' => (string) ($state['cancel_reason'] ?? ''),
            'error' => $state['error'] ?? null,
            'last_error' => $state['last_error'] ?? null,
            'failed' => array_map('strval', (array) ($state['failed'] ?? [])),
            'failed_overflow' => (int) ($state['failed_overflow'] ?? 0),
            'retry_of_failed' => (bool) ($state['retry_of_failed'] ?? false),
        ];
    }

    private static function now(): string
    {
        return Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
