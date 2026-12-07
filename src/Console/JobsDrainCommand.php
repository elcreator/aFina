<?php

namespace Elcreator\aFina\Console;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Jobs\JobReport;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\JobWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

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

    /** Most dead jobs listed after a run. */
    private const DEAD_LINES = 10;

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
        $startedAt = Carbon::now();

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

        if ($total->dead > 0) {
            $this->reportDead($startedAt);
        }

        return self::SUCCESS;
    }

    /** The jobs that went dead in this run, with the remedy in the operator's language. */
    private function reportDead(Carbon $since): void
    {
        $rows = DB::table(JobTable::TABLE)->where('backend', JobTable::BACKEND)->where('status', JobStatus::DEAD)->where('updated_at', '>=', $since)
            ->orderBy('updated_at')->limit(self::DEAD_LINES)->get(['id', 'job_type', 'last_error', 'remedy']);

        foreach ($rows as $row) {
            $failure = Remedy::fromRow($row->last_error, $row->remedy);
            $this->warn(sprintf('[afina:jobs:drain] dead %s (%s): %s', $row->id, $row->job_type, $failure['error']));

            if ($failure['remedy'] !== '') {
                $this->line('  ' . Remedy::text($failure['remedy']));
            }
        }
    }

    /** Idle wait between polls. */
    protected function pause(): void
    {
        sleep(1);
    }
}
