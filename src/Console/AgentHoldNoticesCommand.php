<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Periods\AgentHoldNotices;
use Illuminate\Console\Command;

/** Mails that an adjustment an agent decided is held. Run every minute by the CMS scheduler; safe to run by hand. */
class AgentHoldNoticesCommand extends Command
{
    protected $signature = 'afina:periods:notices';

    protected $description = 'Mail the notices about held adjustments of agents, when an address for them is set.';

    public function handle(AgentHoldNotices $notices): int
    {
        $report = $notices->run();
        $this->info("[afina:periods:notices] sent {$report['sent']}, failed {$report['failed']}.");

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
