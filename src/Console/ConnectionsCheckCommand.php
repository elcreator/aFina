<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\AutomaticChecks;
use Elcreator\aFina\Connections\ConnectionChecks;
use Illuminate\Console\Command;

/**
 * Tests the connections whose automatic test is due. A failed test changes no status and stops nothing. Run every five
 * minutes by the CMS scheduler; safe to run by hand or twice at once.
 */
class ConnectionsCheckCommand extends Command
{
    protected $signature = 'afina:connections:check
        {--limit=10 : Most connections to test in one run}
        {--seconds=60 : Start no further test after this many seconds}';

    protected $description = 'Test the connections whose automatic test is due (connection_checks.interval_days).';

    public function handle(ConnectionChecks $checks, AutomaticChecks $automatic): int
    {
        if (!$checks->installed()) {
            $this->warn('[afina:connections:check] run the aFina migrations first.');

            return self::SUCCESS;
        }

        if (!ConnectionChecks::enabled()) {
            $this->info('[afina:connections:check] automatic tests are switched off (connection_checks.enabled).');

            return self::SUCCESS;
        }

        $done = $automatic->run(max(1, (int) $this->option('limit')), max(1, (int) $this->option('seconds')));
        $this->info(sprintf('[afina:connections:check] tested %d, failed %d, thrown away %d, still due %d.', $done['tested'], $done['failed'], $done['dropped'], $done['waiting']));

        return self::SUCCESS;
    }
}
