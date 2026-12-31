<?php

namespace Elcreator\aFina\SCommerce\Console;

use Elcreator\aFina\SCommerce\Payments\ManualMoney;
use Illuminate\Console\Command;

/** Lists captures made from a paid status alone, before such a status waited for a decision. Read-only: a person decides in the Reviews tab. */
class PaidStatusCommand extends Command
{
    protected $signature = 'afina:scommerce:paid-status {--limit=50 : Most captures to list, up to 200} {--after=0 : Cursor the previous page printed}';

    protected $description = 'List payments counted from an order marked paid in sCommerce without a recorded receipt.';

    public function handle(): int
    {
        if (!$this->laravel?->bound(ManualMoney::class)) {
            $this->info('[afina:scommerce:paid-status] Shop payments are not set up.');

            return self::SUCCESS;
        }

        $page = $this->laravel->make(ManualMoney::class)->earlier((int) $this->option('limit'), max(0, (int) $this->option('after')));

        if ($page['rows'] !== []) {
            $this->table(['Payment', 'Order', 'Ledger row', 'Amount', 'Method', 'Counted at', 'Time zone', 'Zone from'], array_map(static fn (array $row) => array_slice(array_values($row), 0, 8), $page['rows']));
        }

        $this->info('[afina:scommerce:paid-status] ' . count($page['rows']) . ' listed.' . ($page['next'] !== null ? " Next page: --after={$page['next']}" : ''));

        return self::SUCCESS;
    }
}
