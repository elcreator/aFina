<?php

namespace Elcreator\aFina\Jobs;

/** What a running handler can ask of the backend. */
interface JobRuntime
{
    public function jobId(): JobId;

    /** 1-based attempt of the current generation. */
    public function attempt(): int;

    /** True once a cancel was requested or the lease was lost: stop at the next safe point. */
    public function cancellationRequested(): bool;

    /** Extends the lease; false when it was taken over, after which nothing more may be done. */
    public function heartbeat(): bool;

    /** Reports progress and extends the lease. */
    public function progress(string $message, ?int $percent = null): bool;
}
