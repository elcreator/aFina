<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Jobs\JobReport;
use Elcreator\aFina\Jobs\JobWorker;
use Illuminate\Console\Command;

/**
 * Runs due fallback jobs in a bounded run. Scheduled every minute through the CMS scheduler;
 * leases are stored in the database, so stopping between runs loses no work.
 */
class JobsDrainCommand extends Command
{
    protected $signature = 'afina:jobs:drain
        {--limit=100 : Most jobs to attempt in this run}
        {--max-seconds=0 : Keep polling for new work this long; 0 makes a single pass}';

    protected $description = 'Run queued aFina background jobs, with leases, retry and cancellation.';

    public function handle(JobWorker $worker): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $maxSeconds = max(0, (int) $this->option('max-seconds'));
        $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : null;
        $stop = $deadline === null ? null : static fn () => microtime(true) >= $deadline;
        $reporter = $this->output->isVerbose()
            ? fn ($id, string $message, ?int $percent) => $this->line("[afina:jobs:drain] {$id}" . ($percent === null ? '' : " {$percent}%") . " {$message}")
            : null;
        $total = new JobReport();

        do {
            $pass = $worker->run($limit - $total->claimed, $stop, $reporter);
            $total->add($pass);

            if ($deadline === null || $total->claimed >= $limit) {
                break;
            }

            if ($pass->claimed === 0) {
                $this->pause();
            }
        } while (microtime(true) < $deadline);

        $this->info(sprintf(
            '[afina:jobs:drain] claimed %d, succeeded %d, retried %d, dead %d, cancelled %d, fenced %d, requeued %d.',
            $total->claimed,
            $total->succeeded,
            $total->retried,
            $total->dead,
            $total->cancelled,
            $total->fenced,
            $total->requeued,
        ));

        return self::SUCCESS;
    }

    /** Idle wait between polls. */
    protected function pause(): void
    {
        sleep(1);
    }
}
