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
    public const ACTIVE = [self::QUEUED, self::RUNNING, self::CANCELLING];

    /** Ids read per query while counting. */
    private const COUNT_CHUNK = 1000;

    private const DEDUPLICATION_KEY = 'scommerce-order-backfill';

    public function __construct(
        private SCommerceAdapter $adapter,
        private OrderIngest $ingest,
        private OrderScanner $scanner,
        private CheckpointRepository $checkpoints,
        private TaskQueue $queue,
        private SubscriptionRegistry $subscriptions,
        private ?string $connection = null,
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

        return ['orders' => $this->count($filter, $upper), 'upper_id' => $upper, 'baseline' => $this->scanner->baseline(), 'consumers' => $this->consumers()];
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
    public function start(OrderBackfillFilter $filter, string $actor, string $reason = ''): array
    {
        $upper = $this->upperId();
        $total = $this->count($filter, $upper);
        $consumers = array_column($this->consumers(), 'consumer');

        $checkpoint = $this->checkpoints->locked($this->scope(), function (Checkpoint $current) use ($filter, $actor, $reason, $upper, $total, $consumers) {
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
                'cancel_reason' => '', 'error' => null,
            ];
        });

        return self::view($checkpoint->cursor);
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

        if ($state['status'] === self::CANCELLING) {
            $this->finish(self::CANCELLED);

            return true;
        }

        $rows = $this->orders(OrderBackfillFilter::fromArray((array) $state['filter']), (int) $state['upper_id'])
            ->where('id', '>', (int) $state['after_id'])->orderBy('id')->limit(max(1, $limit))->get();
        $known = $this->known($rows->map(static fn ($order) => (int) $order->getKey())->all());
        $done = $published = $errors = 0;

        foreach ($rows as $order) {
            if (isset($known[(string) $order->getKey()])) {
                continue;
            }

            $done++;

            try {
                $published += $this->ingest->ingest($order->getAttributes(), true) === null ? 0 : 1;
            } catch (\Throwable) {
                // Left without a revision, so the next run picks it up again.
                $errors++;
            }
        }

        $over = $rows->count() < max(1, $limit);
        $lastId = $rows->isEmpty() ? (int) $state['after_id'] : (int) $rows->last()->getKey();

        $this->checkpoints->locked($this->scope(), static function (Checkpoint $current) use ($done, $published, $errors, $over, $lastId) {
            $state = $current->cursor;

            // Closed meanwhile (reconciled after a dead or cancelled job): never reopen it.
            if (!in_array($state['status'] ?? null, self::ACTIVE, true)) {
                return null;
            }

            $status = $state['status'] === self::CANCELLING ? self::CANCELLING : ($over ? self::DONE : self::RUNNING);

            return ['status' => $status, 'after_id' => $lastId, 'done' => (int) $state['done'] + $done, 'published' => (int) $state['published'] + $published,
                'errors' => (int) $state['errors'] + $errors, 'finished_at' => $status === self::DONE ? self::now() : null] + $state;
        });

        return $over;
    }

    /** Closes the active run as cancelled or failed (the job's own stop). */
    public function finish(string $status, ?string $error = null): void
    {
        $this->checkpoints->locked($this->scope(), static fn (Checkpoint $current) => in_array($current->cursor['status'] ?? null, self::ACTIVE, true)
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

    private function count(OrderBackfillFilter $filter, int $upper): int
    {
        $count = 0;
        $after = 0;

        do {
            $ids = $this->orders($filter, $upper)->where('id', '>', $after)->orderBy('id')->limit(self::COUNT_CHUNK)->pluck('id')
                ->map(static fn ($id) => (int) $id)->all();

            if ($ids === []) {
                break;
            }

            $count += count($ids) - count($this->known($ids));
            $after = (int) end($ids);
        } while (count($ids) === self::COUNT_CHUNK);

        return $count;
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

    /** @return list<array{consumer: string, environment: string}> consumers subscribed to OrderCreated */
    private function consumers(): array
    {
        $out = [];

        foreach ($this->subscriptions->consumers() as $id) {
            $types = $this->subscriptions->get($id)['event_types'] ?? [];

            if (in_array(SubscriptionRegistry::ALL, $types, true) || in_array('OrderCreated', $types, true)) {
                $out[] = ['consumer' => $id, 'environment' => $this->subscriptions->environment($id)];
            }
        }

        return $out;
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
            'percent' => $status === self::DONE ? 100 : ($total > 0 ? min(100, intdiv(100 * $done, $total)) : 0),
            'consumers' => array_values(array_map('strval', (array) ($state['consumers'] ?? []))),
            'started_at' => $state['started_at'] ?? null,
            'started_by' => $state['started_by'] ?? null,
            'reason' => (string) ($state['reason'] ?? ''),
            'finished_at' => $state['finished_at'] ?? null,
            'cancelled_by' => $state['cancelled_by'] ?? null,
            'cancel_reason' => (string) ($state['cancel_reason'] ?? ''),
            'error' => $state['error'] ?? null,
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
