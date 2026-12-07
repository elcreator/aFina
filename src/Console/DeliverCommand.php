<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Delivery\DeliveryReport;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Illuminate\Console\Command;

/**
 * Drains due deliveries in a bounded run, for cron or a supervisor. Leases are
 * stored in the database, so stopping between runs loses no work.
 */
class DeliverCommand extends Command
{
    protected $signature = 'afina:deliver
        {--limit=100 : Most deliveries to attempt in this run}
        {--max-seconds=0 : Keep polling for new work this long; 0 makes a single pass}';

    protected $description = 'Deliver queued aFina integration events to their subscribers, with retry and dead-lettering.';

    public function handle(DeliveryWorker $worker): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $maxSeconds = max(0, (int) $this->option('max-seconds'));
        $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : null;
        $stop = $deadline === null ? null : static fn () => microtime(true) >= $deadline;
        $total = new DeliveryReport();

        do {
            // Lingering: partial live batches wait for more events up to `transport.linger_seconds`.
            $pass = $worker->run($limit - $total->claimed, $stop, true);
            $total->add($pass);

            if ($deadline === null || $total->claimed >= $limit) {
                break;
            }

            if ($pass->claimed === 0) {
                $this->pause();
            }
        } while (microtime(true) < $deadline);

        $this->info(sprintf(
            '[afina:deliver] claimed %d, succeeded %d, retried %d, dead %d, fenced %d.',
            $total->claimed,
            $total->succeeded,
            $total->retried,
            $total->dead,
            $total->fenced,
        ));

        return self::SUCCESS;
    }

    /** Idle wait between polls. */
    protected function pause(): void
    {
        sleep(1);
    }
}
