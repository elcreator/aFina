<?php

namespace Elcreator\aFina\Console;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\DeliveryReport;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Settings\SettingChanges;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Drains due deliveries in a bounded run, for cron or a supervisor. Leases are
 * stored in the database, so stopping between runs loses no work.
 */
class DeliverCommand extends Command
{
    protected $signature = 'afina:deliver
        {--limit=100 : Most deliveries to attempt in this run}
        {--max-seconds=0 : Keep polling for new work this long; 0 makes a single pass}';

    /** Most dead deliveries listed after a run. */
    private const DEAD_LINES = 10;

    protected $description = 'Deliver queued aFina integration events to their subscribers, with retry and dead-lettering.';

    public function handle(DeliveryWorker $worker, ?SettingChanges $settings = null): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $maxSeconds = max(0, (int) $this->option('max-seconds'));
        $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : null;
        $stop = $deadline === null ? null : static fn () => microtime(true) >= $deadline;
        $total = new DeliveryReport();
        $startedAt = Carbon::now();
        $reported = [];

        do {
            // Settings planned for today count before today's work runs.
            $settings?->activateDue();
            // One that is due and not applied yet holds every delivery: which of them depend on it is not known here.
            // SettingChanges leaves it to a person after a while, and the deliveries go on.
            $held = $settings?->overdue() ?? [];

            if ($held !== [] && $held !== $reported) {
                $this->warn(sprintf('[afina:deliver] no deliveries in this pass: the planned change %s of settings is due and could not be applied yet. It is tried again for up to %d minutes, then it appears under Reviews and deliveries go on.',
                    implode(', ', $held), intdiv(SettingChanges::HOLD_SECONDS, 60)));
            }

            $reported = $held;
            // Lingering: partial live batches wait for more events up to `transport.linger_seconds`.
            // A limit of 0 claims nothing but keeps the heartbeat, as the worker is running.
            $pass = $worker->run($held === [] ? $limit - $total->claimed : 0, $stop, true);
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

        if ($total->dead > 0) {
            $this->reportDead($startedAt);
        }

        return self::SUCCESS;
    }

    /** The deliveries that went dead in this run, with the remedy in the operator's language. */
    private function reportDead(Carbon $since): void
    {
        $rows = DB::table('afina_deliveries')->where('status', DeliveryStatus::DEAD)->where('completed_at', '>=', $since)
            ->orderBy('completed_at')->limit(self::DEAD_LINES)->get(['id', 'consumer_id', 'last_error', 'remedy']);

        foreach ($rows as $row) {
            $failure = Remedy::fromRow($row->last_error, $row->remedy);
            $this->warn(sprintf('[afina:deliver] dead %s (%s): %s', $row->id, $row->consumer_id, $failure['error']));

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
