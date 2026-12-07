<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Illuminate\Console\Command;

/** Resolves refunds of unknown or pending outcome by asking the provider; never sends a refund itself. */
class RecoverCommand extends Command
{
    protected $signature = 'afina:finance:recover {--limit=50 : Most refunds to look at in this run}';

    protected $description = 'Resolve aFina Finance refunds whose outcome is unknown or pending by looking them up at the provider.';

    public function handle(PaymentRefunder $refunder): int
    {
        $changed = $refunder->recover(max(1, (int) $this->option('limit')));
        $this->info("[afina:finance:recover] resolved {$changed}.");

        return self::SUCCESS;
    }
}
