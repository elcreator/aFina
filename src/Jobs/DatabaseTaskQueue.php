<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Remedy;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fallback backend: jobs live in afina_jobs and run on `afina:jobs:drain` (JobWorker).
 *
 * Deduplication: while a job is queued, running or in retry it holds `active_key`, a hash of
 * type, source, connection, environment, principal and deduplication key (unique column). An
 * enqueue that hits it folds into that row instead of adding one; see TaskQueue::enqueue().
 */
final class DatabaseTaskQueue implements TaskQueue
{
    use DetectsConcurrencyErrors;

    /** Rounds of optimistic retry when a concurrent change invalidated what was read. */
    private const ROUNDS = 10;

    public function __construct(private JobHandlerRegistry $registry, private ?string $connection = null)
    {
    }

    public function enqueue(JobRequest $request): JobId
    {
        $handler = $this->registry->validate($request);
        $activeKey = JobTable::activeKey($request);
        $db = $this->db();

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $id = $this->round(function () use ($db, $request, $activeKey, $handler) {
                $row = $activeKey === null ? null
                    : $db->table(JobTable::TABLE)->where('active_key', $activeKey)->lockForUpdate()->first();

                if ($row === null) {
                    return $this->insert($db, $request, $activeKey);
                }

                return $this->fold($db, $row, $request, $handler);
            });

            if ($id !== null) {
                return new JobId($id);
            }
        }

        throw new JobException('The job could not be enqueued: its active row kept changing.');
    }

    public function requestCancel(JobId $id): void
    {
        $db = $this->db();

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $done = $this->round(function () use ($db, $id) {
                $row = $db->table(JobTable::TABLE)->where('id', $id->value)->lockForUpdate()->first();

                if ($row === null) {
                    throw new JobException("Job {$id} does not exist.");
                }

                if (!in_array($row->status, JobStatus::ACTIVE, true)) {
                    return true;
                }

                $now = Carbon::now();
                // Hints known now are part of what is being cancelled.
                $values = ['pending_generation' => 0, 'pending_payload' => null, 'cancel_requested_at' => $row->cancel_requested_at ?? $now, 'updated_at' => $now];

                if ($row->status !== JobStatus::RUNNING) {
                    $values = ['status' => JobStatus::CANCELLED, 'active_key' => null, 'last_error' => 'Cancelled before it ran.', 'remedy' => null] + $values;
                }

                return JobTable::guard($db->table(JobTable::TABLE), $row, ['status', 'generation', 'pending_generation', 'lease_token'])
                    ->update($values) === 1;
            });

            if ($done) {
                return;
            }
        }

        throw new JobException("Job {$id} could not be cancelled: it kept changing.");
    }

    public function status(JobId $id): JobStatus
    {
        $row = $this->db()->table(JobTable::TABLE)->where('id', $id->value)->first();

        if ($row === null) {
            throw new JobException("Job {$id} does not exist.");
        }

        $failure = Remedy::fromRow($row->last_error, $row->remedy ?? null);

        return new JobStatus(
            $id,
            (string) $row->job_type,
            (string) $row->status,
            (int) $row->generation,
            JobTable::hasPending($row),
            (int) $row->attempts,
            (int) $row->max_attempts,
            $row->cancel_requested_at !== null,
            $row->available_at === null ? null : Carbon::parse($row->available_at),
            $row->last_error === null ? null : $failure['error'],
            $row->result === null ? null : JobTable::decode($row->result),
            (string) $row->backend,
            $failure['remedy'] === '' ? null : $failure['remedy'],
        );
    }

    /** @return string|null the new id, or null when another enqueue took the active key first */
    private function insert(DbConnection $db, JobRequest $request, ?string $activeKey): ?string
    {
        $id = (string) Str::uuid();
        $now = Carbon::now();

        $row = [
            'id' => $id,
            'job_type' => $request->type,
            'schema_version' => $request->schemaVersion,
            'payload' => JobRequest::encodePayload($request->payload),
            'context' => json_encode($request->context->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'principal' => (string) $request->principal,
            'retry_policy' => json_encode($request->retryPolicy->toArray(), JSON_THROW_ON_ERROR),
            'deduplication_key' => $request->deduplicationKey,
            'active_key' => $activeKey,
            'generation' => 1,
            'pending_generation' => 0,
            'backend' => JobTable::BACKEND,
            'status' => JobStatus::QUEUED,
            'attempts' => 0,
            'max_attempts' => $request->retryPolicy->maxAttempts,
            'available_at' => $request->availableAt(),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        // A savepoint keeps a lost race from aborting the caller's transaction on PostgreSQL;
        // not insertOrIgnore, which on MySQL also hides data errors such as out-of-range values.
        try {
            $db->transaction(static fn () => $db->table(JobTable::TABLE)->insert($row));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $id;
    }

    /**
     * Folds a request into the active job of its scope.
     *
     * @return string|null the job id, or null when the row changed since it was read
     */
    private function fold(DbConnection $db, object $row, JobRequest $request, JobHandlerInterface $handler): ?string
    {
        $merge = static fn (array $older, array $newer): array => $handler instanceof MergesPendingPayload
            ? $handler->mergePending($older, $newer) : $newer;
        $now = Carbon::now();

        if ((int) $row->schema_version !== $request->schemaVersion) {
            throw new JobException("Job {$row->id} is unfinished under schema version {$row->schema_version}; a version {$request->schemaVersion} request cannot join it. Enqueue it again once that job has settled.");
        }

        // Not started yet: nothing has seen its request, so it can still take the newer payload.
        if ($row->status === JobStatus::QUEUED) {
            $older = JobTable::decode($row->payload);
            $merged = $merge($older, $request->payload);
            $availableAt = Carbon::parse($row->available_at)->min($request->availableAt());

            // `==`: the database may have reordered the JSON keys.
            if ($merged == $older && $availableAt->equalTo(Carbon::parse($row->available_at))) {
                return (string) $row->id;
            }

            $updated = JobTable::guard($db->table(JobTable::TABLE), $row, ['status', 'attempts', 'generation'])->update([
                'payload' => JobRequest::encodePayload($merged),
                'generation' => (int) $row->generation + 1,
                'available_at' => $availableAt,
                'updated_at' => $now,
            ]);

            return $updated === 1 ? (string) $row->id : null;
        }

        // Started (running or waiting for a retry): its request is immutable, so the hint becomes
        // the pending generation, which runs once after the current one settles.
        $pending = JobTable::hasPending($row) ? $merge(JobTable::decode($row->pending_payload), $request->payload) : $request->payload;
        $updated = JobTable::guard($db->table(JobTable::TABLE), $row, ['status', 'generation', 'pending_generation', 'lease_token'])->update([
            'pending_generation' => max((int) $row->pending_generation, (int) $row->generation) + 1,
            'pending_payload' => JobRequest::encodePayload($pending),
            'updated_at' => $now,
        ] + ($request->bringForward ? self::sooner($row, $request->availableAt()) : []));

        return $updated === 1 ? (string) $row->id : null;
    }

    /**
     * The columns that bring the retry of a started job forward to $wanted. A running one has no retry yet:
     * JobWorker::complete() applies the wish if the run ends in one.
     *
     * @return array<string, Carbon>
     */
    private static function sooner(object $row, Carbon $wanted): array
    {
        if ($row->status === JobStatus::RUNNING) {
            return ['bring_forward_at' => $row->bring_forward_at === null ? $wanted : $wanted->min(Carbon::parse($row->bring_forward_at))];
        }

        if ($row->retry_floor_at === null) {
            return [];
        }

        $at = $wanted->max(Carbon::parse($row->retry_floor_at));

        return $at->lessThan(Carbon::parse($row->available_at)) ? ['available_at' => $at] : [];
    }

    /**
     * One optimistic round in a transaction. A deadlock or lock wait (two first enqueues of a key
     * locking the same gap on InnoDB) only costs the round.
     */
    private function round(callable $body): mixed
    {
        try {
            return $this->db()->transaction($body);
        } catch (QueryException $e) {
            if ($this->causedByConcurrencyError($e)) {
                return null;
            }

            throw $e;
        }
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
