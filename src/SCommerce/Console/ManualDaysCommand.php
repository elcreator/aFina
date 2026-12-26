<?php

namespace Elcreator\aFina\SCommerce\Console;

use Elcreator\aFina\SCommerce\Payments\ManualMoney;
use Illuminate\Console\Command;

/** Lists money recorded by hand that Finance counted on another day than the person told. Read-only: a person corrects it. */
class ManualDaysCommand extends Command
{
    protected $signature = 'afina:scommerce:manual-days {--limit=50 : Most payments to list, up to 200} {--after=0 : Cursor the previous page printed}
        {--json : Print the page as JSON: rows and the next cursor}';

    protected $description = 'List payments recorded by hand in sCommerce that are counted on another day than the one entered.';

    public function handle(): int
    {
        $page = $this->laravel?->bound(ManualMoney::class)
            ? $this->laravel->make(ManualMoney::class)->misdated((int) $this->option('limit'), max(0, (int) $this->option('after')))
            : null;

        if ($this->option('json')) {
            $this->line(json_encode($page ?? ['rows' => [], 'next' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($page === null) {
            $this->info('[afina:scommerce:manual-days] Shop payments are not set up.');

            return self::SUCCESS;
        }

        if ($page['rows'] !== []) {
            $this->table(['Payment', 'Order', 'Environment', 'Ledger row', 'Amount', 'Method', 'Entered day', 'Counted on', 'Time (UTC)', 'Time zone', 'Zone is', 'Event'],
                array_map('array_values', $page['rows']));
        }

        $this->info('[afina:scommerce:manual-days] ' . count($page['rows']) . ' listed.' . ($page['next'] !== null ? " Next page: --after={$page['next']}" : ''));

        return self::SUCCESS;
    }
}
