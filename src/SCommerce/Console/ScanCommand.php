<?php

namespace Elcreator\aFina\SCommerce\Console;

use Elcreator\aFina\SCommerce\OrderScanner;
use Elcreator\aFina\SCommerce\Payments\ShopPayments;
use Illuminate\Console\Command;

/**
 * Runs the order recovery scan: orders written by query builder or bulk paths, and changes an observer
 * missed, reach the outbox, then payments the shop took itself. Registered and scheduled every minute only while the sCommerce adapter is.
 */
class ScanCommand extends Command
{
    protected $signature = 'afina:scommerce:scan {--limit=200 : Most orders to read in this run}';

    protected $description = 'Publish sCommerce order changes that no observer, hook or domain event reported.';

    public function handle(OrderScanner $scanner): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $published = $scanner->scan($limit);
        // Bound only with Finance and the payment methods of sCommerce; injected, it would fail the order scan without them.
        $payments = $this->laravel?->bound(ShopPayments::class) ? $this->laravel->make(ShopPayments::class)->scan($limit) : 0;
        $this->info("[afina:scommerce:scan] published {$published}" . ($payments > 0 ? ", payments {$payments}" : '') . '.');

        return self::SUCCESS;
    }
}
