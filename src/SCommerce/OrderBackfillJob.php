<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;

/**
 * Runs the active OrderBackfill batch by batch, reporting progress and checking for a cancel
 * between batches. After $maxSeconds it queues its own next generation and returns, so one
 * `afina:jobs:drain` run is not held for the whole history; the next run continues where the
 * stored state ends.
 */
final class OrderBackfillJob implements JobHandlerInterface
{
    public function __construct(private OrderBackfill $backfill, private int $maxSeconds = 50)
    {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $deadline = microtime(true) + max(0, $this->maxSeconds);

        do {
            if ($runtime->cancellationRequested()) {
                return $this->stopped($runtime);
            }

            $over = $this->backfill->step();
            $state = $this->backfill->status() ?? [];

            if (!$runtime->progress(sprintf('%d of %d orders, %d published', $state['done'] ?? 0, $state['total'] ?? 0, $state['published'] ?? 0), $state['percent'] ?? null)) {
                return JobOutcome::retry('The job lease was lost.');
            }

            if ($over) {
                // A non-success settles as cancelled only while the queue holds the cancel; without it, it would be dead.
                return ($state['status'] ?? '') === OrderBackfill::CANCELLED && $runtime->cancellationRequested()
                    ? JobOutcome::permanent('Cancelled.')
                    : JobOutcome::succeeded(['published' => (int) ($state['published'] ?? 0), 'errors' => (int) ($state['errors'] ?? 0)]
                        + (($state['status'] ?? '') === OrderBackfill::CANCELLED ? ['cancelled' => true] : []));
            }
        } while (microtime(true) < $deadline);

        if ($runtime->cancellationRequested()) {
            return $this->stopped($runtime);
        }

        $this->backfill->continueLater();

        return JobOutcome::succeeded(['continued' => true]);
    }

    private function stopped(JobRuntime $runtime): JobOutcome
    {
        // cancellationRequested() is also true once the lease is lost; only a live lease means a real cancel.
        if (!$runtime->heartbeat()) {
            return JobOutcome::retry('The job lease was lost.');
        }

        $this->backfill->finish(OrderBackfill::CANCELLED, null, $runtime->jobId()->value);

        return JobOutcome::permanent('Cancelled.');
    }
}
