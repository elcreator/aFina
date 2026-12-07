<?php

namespace Elcreator\aFina\Jobs;

/**
 * Runs one job type. A job can run more than once (a lost lease, a retry), so effects must be
 * idempotent. Throwing counts as a transient failure; PermanentIntegrationException and
 * RetryableIntegrationException from the Delivery namespace are honoured as there.
 */
interface JobHandlerInterface
{
    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome;
}
