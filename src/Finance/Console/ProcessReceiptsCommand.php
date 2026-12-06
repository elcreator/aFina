<?php

namespace Elcreator\aFina\Finance\Console;

use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Illuminate\Console\Command;

/** Settles stored Finance webhook receipts that are due or whose lease ran out. */
class ProcessReceiptsCommand extends Command
{
    protected $signature = 'afina:finance-receipts {--limit=50 : Most receipts to process in this run}';

    protected $description = 'Process stored aFina Finance webhook receipts into payment facts.';

    public function handle(ReceiptProcessor $processor): int
    {
        $claimed = $processor->processDue(max(1, (int) $this->option('limit')));
        $this->info("[afina:finance-receipts] processed {$claimed}.");

        return self::SUCCESS;
    }
}
