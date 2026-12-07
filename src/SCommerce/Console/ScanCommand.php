<?php

namespace Elcreator\aFina\SCommerce\Console;

use Elcreator\aFina\SCommerce\OrderScanner;
use Illuminate\Console\Command;

/**
 * Runs the order recovery scan: orders written by query builder or bulk paths, and changes an observer
 * missed, reach the outbox. Registered and scheduled every minute only while the sCommerce adapter is.
 */
class ScanCommand extends Command
{
    protected $signature = 'afina:scommerce:scan {--limit=200 : Most orders to read in this run}';

    protected $description = 'Publish sCommerce order changes that no observer, hook or domain event reported.';

    public function handle(OrderScanner $scanner): int
    {
        $published = $scanner->scan(max(1, (int) $this->option('limit')));
        $this->info("[afina:scommerce:scan] published {$published}.");

        return self::SUCCESS;
    }
}
