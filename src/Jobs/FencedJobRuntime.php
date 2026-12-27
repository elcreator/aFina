<?php

namespace Elcreator\aFina\Jobs;

use Carbon\Carbon;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;

/** Runtime of a fallback job: every write matches the lease token, so a superseded worker can change nothing. */
final class FencedJobRuntime implements JobRuntime
{
    /** @var (\Closure(JobId, string, ?int): void)|null */
    private ?\Closure $reporter;

    /** @param (callable(JobId, string, ?int): void)|null $reporter */
    public function __construct(
        private JobLease $lease,
        private int $leaseSeconds,
        ?callable $reporter = null,
        private ?string $connection = null,
    ) {
        $this->reporter = $reporter === null ? null : \Closure::fromCallable($reporter);
    }

    public function jobId(): JobId
    {
        return $this->lease->id;
    }

    public function attempt(): int
    {
        return $this->lease->attempts;
    }

    public function cancellationRequested(): bool
    {
        $row = DB::connection($this->connection)->table(JobTable::TABLE)->where('id', $this->lease->id->value)
            ->first(['status', 'lease_token', 'cancel_requested_at']);

        return $row === null || $row->status !== JobStatus::RUNNING || $row->lease_token !== $this->lease->token
            || $row->cancel_requested_at !== null;
    }

    public function heartbeat(): bool
    {
        $now = Carbon::now();
        $held = fn () => DB::connection($this->connection)->table(JobTable::TABLE)
            ->where('id', $this->lease->id->value)
            ->where('lease_token', $this->lease->token)
            ->where('status', JobStatus::RUNNING);

        // MySQL counts changed rows, not matched ones: a renewal within the same second changes nothing yet still holds.
        // The confirmation is a locking (current) read: a plain one sees the transaction snapshot, which may predate a takeover.
        return $held()->update(EventTime::columns('lease_until', $now->copy()->addSeconds($this->leaseSeconds), EventTime::LATER) + ['updated_at' => $now]) === 1
            || $held()->lockForUpdate()->first(['id']) !== null;
    }

    public function progress(string $message, ?int $percent = null): bool
    {
        if ($this->reporter !== null) {
            ($this->reporter)($this->lease->id, $message, $percent === null ? null : max(0, min(100, $percent)));
        }

        return $this->heartbeat();
    }
}
