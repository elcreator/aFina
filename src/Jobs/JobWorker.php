<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Drains fallback jobs of the types registered in this process (`afina:jobs:drain`).
 *
 * Same claim protocol as DeliveryWorker: candidates are read plainly, then each is claimed in a
 * short transaction with a conditional UPDATE on the status, attempts, generation and token it
 * just read, so exactly one worker gets it. The handler runs outside any transaction. A running
 * job whose lease ran out is claimed again (attempts + 1), unless a cancel was requested or that
 * was the last attempt; then it settles cancelled or dead instead of running again.
 */
final class JobWorker
{
    use DetectsConcurrencyErrors;

    public const WORKER = 'jobs';

    /** A completion the lease token no longer matches. */
    public const FENCED = 'fenced';

    private const ROUNDS = 10;

    /** Seconds a job without a registered handler waits before it is looked at again. */
    private const NO_HANDLER_WAIT = 300;

    /** @var (\Closure(int, int): int)|null */
    private ?\Closure $random;

    /** @param (callable(int, int): int)|null $random backoff jitter source, random_int by default */
    public function __construct(
        private JobHandlerRegistry $registry,
        private Heartbeat $heartbeat,
        private int $leaseSeconds = 300,
        private int $batchSize = 50,
        ?callable $random = null,
        private ?string $connection = null,
    ) {
        if ($leaseSeconds < 1 || $batchSize < 1) {
            throw new \InvalidArgumentException('Lease seconds and batch size are positive.');
        }

        $this->random = $random === null ? null : \Closure::fromCallable($random);
    }

    /**
     * One bounded pass: attempts each due job at most once, at most $limit of them.
     *
     * @param (callable(): bool)|null $shouldStop checked between jobs
     * @param (callable(JobId, string, ?int): void)|null $reporter receives handler progress
     */
    public function run(int $limit = 100, ?callable $shouldStop = null, ?callable $reporter = null): JobReport
    {
        $report = new JobReport();
        $seen = [];
        $this->heartbeat->beat(self::WORKER, $report->toArray());

        while (count($seen) < $limit) {
            $ids = $this->candidates(min($this->batchSize, $limit - count($seen)), $seen);
            $claimedAny = false;

            foreach ($ids as $id) {
                if ($shouldStop !== null && $shouldStop()) {
                    break 2;
                }

                $seen[] = $id;
                $lease = $this->claim($id, $report);

                if ($lease !== null) {
                    $claimedAny = true;
                    $report->claimed++;
                    $report->record($this->process($lease, $reporter, $report));
                }
            }

            $this->heartbeat->beat(self::WORKER, $report->toArray());

            if (!$claimedAny) {
                break;
            }
        }

        $this->heartbeat->beat(self::WORKER, $report->toArray());

        return $report;
    }

    /** Claims the next due job without running it. */
    public function claimNext(): ?JobLease
    {
        foreach ($this->candidates(1) as $id) {
            return $this->claim($id);
        }

        return null;
    }

    /**
     * Runs the handler of a claimed job and records the outcome.
     *
     * @param (callable(JobId, string, ?int): void)|null $reporter
     */
    public function process(JobLease $lease, ?callable $reporter = null, ?JobReport $report = null): string
    {
        $handler = $this->registry->handler($lease->request->type);

        if ($handler === null) {
            // A type without a handler (its package is off) waits untouched: no attempt is spent.
            return $this->complete($lease, JobOutcome::deferred("No handler for job type {$lease->request->type} is registered.", self::NO_HANDLER_WAIT), $report);
        }

        try {
            $outcome = $handler->execute($lease->request, new FencedJobRuntime($lease, $this->leaseSeconds, $reporter, $this->connection));
        } catch (PermanentIntegrationException $e) {
            $outcome = JobOutcome::permanent(self::describe($e), $e->remedy);
        } catch (RetryableIntegrationException $e) {
            $outcome = JobOutcome::retry(self::describe($e), $e->retryAfterSeconds);
        } catch (\Throwable $e) {
            $outcome = JobOutcome::retry(self::describe($e));
        }

        return $this->complete($lease, $outcome, $report);
    }

    /**
     * Records an outcome if the lease is still current. A cancel requested meanwhile turns any
     * outcome but success into `cancelled`.
     *
     * @return string the status the generation ended in (or `retry`), or self::FENCED
     */
    public function complete(JobLease $lease, JobOutcome $outcome, ?JobReport $report = null): string
    {
        $db = $this->db();

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $result = $this->round($db, function () use ($db, $lease, $outcome, $report) {
                $row = $db->table(JobTable::TABLE)->where('id', $lease->id->value)->lockForUpdate()->first();

                if ($row === null || $row->status !== JobStatus::RUNNING || $row->lease_token !== $lease->token) {
                    return self::FENCED;
                }

                $now = Carbon::now();
                [$status, $values] = $this->outcomeValues($row, $lease, $outcome, $now);

                // A hint asked for an earlier retry while the job ran (DatabaseTaskQueue::sooner()).
                if ($status === JobStatus::RETRY && $row->bring_forward_at !== null) {
                    $wanted = Carbon::parse($row->bring_forward_at)->max($values['retry_floor_at']);
                    $values['available_at'] = $wanted->min($values['available_at']);
                }
                $values = $status === JobStatus::RETRY
                    ? $values + ['status' => JobStatus::RETRY, 'updated_at' => $now] + JobTable::NO_LEASE
                    : JobTable::settle($row, $status, $values, $now);

                // A hint or a cancel that landed after the read forces another round.
                $updated = JobTable::guard($db->table(JobTable::TABLE), $row, ['status', 'lease_token', 'pending_generation', 'cancel_requested_at'])
                    ->update($values);

                if ($updated !== 1) {
                    return null;
                }

                if ($report !== null && $status !== JobStatus::RETRY && JobTable::hasPending($row)) {
                    $report->requeued++;
                }

                return $status;
            });

            if ($result !== null) {
                return $result;
            }
        }

        // Still running under this lease: it runs again after the lease expires.
        return self::FENCED;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function outcomeValues(object $row, JobLease $lease, JobOutcome $outcome, Carbon $now): array
    {
        if ($outcome->kind === JobOutcome::SUCCEEDED) {
            return [JobStatus::SUCCEEDED, [
                'last_error' => null,
                'remedy' => null,
                'result' => $outcome->result === null ? null
                    : (json_encode($outcome->result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES) ?: null),
            ]];
        }

        $error = $outcome->error;

        if ($row->cancel_requested_at !== null) {
            return [JobStatus::CANCELLED, ['last_error' => self::error("Cancelled during attempt {$lease->attempts}. {$error}"), 'remedy' => null]];
        }

        if ($outcome->kind === JobOutcome::DEFERRED) {
            $until = $now->copy()->addSeconds((int) $outcome->retryAfterSeconds);

            return [JobStatus::RETRY, [
                'attempts' => max(0, $lease->attempts - 1),
                'available_at' => $until,
                'retry_floor_at' => $until,
                'last_error' => self::error($error),
                'remedy' => null,
            ]];
        }

        $backoff = $lease->request->retryPolicy->backoff($this->random);

        // Only a permanent failure keeps a remedy, stored apart and translated when shown (Remedy).
        if ($outcome->kind === JobOutcome::PERMANENT) {
            return [JobStatus::DEAD, ['last_error' => self::error($error), 'remedy' => Remedy::store($outcome->remedy)]];
        }

        if ($backoff->exhausted($lease->attempts)) {
            return [JobStatus::DEAD, ['last_error' => self::error("{$error} Gave up after {$lease->attempts} attempts."), 'remedy' => null]];
        }

        $next = $now->copy()->addSeconds($backoff->delay($lease->attempts, $outcome->retryAfterSeconds));

        return [JobStatus::RETRY, [
            'available_at' => $next,
            // Our own backoff may be cut short by a hint; a time the service asked for may not.
            'retry_floor_at' => $outcome->retryAfterSeconds === null ? $now : $next,
            'last_error' => self::error($error),
            'remedy' => null,
        ]];
    }

    /**
     * Due jobs of registered types, oldest first.
     *
     * @param list<string> $exclude
     * @return list<string>
     */
    private function candidates(int $limit, array $exclude = []): array
    {
        $types = $this->registry->types();

        if ($types === []) {
            return [];
        }

        $now = Carbon::now();
        $query = $this->db()->table(JobTable::TABLE)
            ->where('backend', JobTable::BACKEND)
            ->whereIn('job_type', $types)
            ->where(static fn (Builder $q) => $q
                ->where(static fn (Builder $q) => $q
                    ->whereIn('status', [JobStatus::QUEUED, JobStatus::RETRY])
                    ->where(static fn (Builder $q) => $q->whereNull('available_at')->orWhere('available_at', '<=', $now)))
                ->orWhere(static fn (Builder $q) => $q
                    ->where('status', JobStatus::RUNNING)
                    ->where(static fn (Builder $q) => EventTime::maybePassed($q, 'lease_until', $now))));

        if ($exclude !== []) {
            $query->whereNotIn('id', $exclude);
        }

        return $query->orderBy('available_at')->orderBy('created_at')->limit($limit)
            ->pluck('id')->map(static fn ($id) => (string) $id)->all();
    }

    /** One round in a transaction; a deadlock or lock wait against an enqueue only costs the round. */
    private function round(DbConnection $db, callable $body): mixed
    {
        try {
            return $db->transaction($body);
        } catch (QueryException $e) {
            if ($this->causedByConcurrencyError($e)) {
                return null;
            }

            throw $e;
        }
    }

    private function claim(string $id, ?JobReport $report = null): ?JobLease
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

    private function claimLocked(DbConnection $db, string $id, Carbon $now, ?JobReport $report): ?JobLease
    {
        $row = $db->table(JobTable::TABLE)->where('id', $id)->lockForUpdate()->first();

        if ($row === null || $row->backend !== JobTable::BACKEND || !self::due($row, $now)) {
            return null;
        }

        $attempts = (int) $row->attempts;
        $guard = static fn (array $more = []) => JobTable::guard($db->table(JobTable::TABLE), $row, ['status', 'attempts', 'generation', 'lease_token', ...$more]);
        $bury = static function (string $status, string $error) use ($row, $now, $guard, $report): void {
            $settled = $guard(['pending_generation', 'cancel_requested_at'])->update(JobTable::settle($row, $status, ['last_error' => $error, 'remedy' => null], $now));

            if ($settled === 1 && $report !== null) {
                $report->record($status);
                $report->requeued += JobTable::hasPending($row) ? 1 : 0;
            }
        };

        if ($row->status === JobStatus::RUNNING) {
            if ($row->cancel_requested_at !== null) {
                $bury(JobStatus::CANCELLED, "Cancelled; the lease of attempt {$attempts} expired.");

                return null;
            }

            // The last attempt lost its lease, most likely by killing the worker: do not run it again.
            if ($attempts >= (int) $row->max_attempts) {
                $bury(JobStatus::DEAD, "The lease expired during attempt {$attempts} of {$row->max_attempts}; the handler may have stopped the worker.");

                return null;
            }
        }

        try {
            $request = JobTable::request($row);
        } catch (\Throwable $e) {
            $bury(JobStatus::DEAD, self::error('The stored job cannot be read: ' . self::describe($e)));

            return null;
        }

        $token = bin2hex(random_bytes(16));
        $until = $now->copy()->addSeconds($this->leaseSeconds);
        $updated = $guard()->update([
            'status' => JobStatus::RUNNING,
            'lease_token' => $token,
            'attempts' => $attempts + 1,
            // This run sees what an earlier wish was about.
            'bring_forward_at' => null,
            'updated_at' => $now,
        ] + EventTime::columns('lease_until', $until, EventTime::LATER));

        return $updated === 1 ? new JobLease(new JobId((string) $row->id), $token, $attempts + 1, (int) $row->generation, $until, $request) : null;
    }

    private static function due(object $row, Carbon $now): bool
    {
        if (in_array($row->status, [JobStatus::QUEUED, JobStatus::RETRY], true)) {
            return $row->available_at === null || Carbon::parse($row->available_at)->lessThanOrEqualTo($now);
        }

        $until = EventTime::read($row, 'lease_until', EventTime::LATER);

        return $row->status === JobStatus::RUNNING && ($until === null || $until < $now);
    }

    /** Masked and capped at 1000 bytes. */
    private static function error(string $message): string
    {
        return SecretMask::redact($message);
    }

    /** Class and message only: traces and payloads stay out of the stored error. */
    private static function describe(\Throwable $e): string
    {
        return (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
