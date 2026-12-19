<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Addresses\AddressReviews;
use Elcreator\aFina\Addresses\AddressRule;
use Illuminate\Console\Command;

/** Shows whether every order needs the payer's address, and switches the rule on. Nothing switches it off. */
class OrderAddressRuleCommand extends Command
{
    protected $signature = 'afina:orders:address-rule
        {--on : Require the address from now on; check first that the checkout sends it}
        {--actor= : Who decides (recorded)}
        {--reason= : Why (recorded)}';

    protected $description = "Show whether every order needs the payer's complete address, or switch it on.";

    public function handle(AddressRule $rule, AddressReviews $reviews): int
    {
        if ($rule->row() === null) {
            $this->error('[afina:orders:address-rule] run the aFina migrations first.');

            return self::FAILURE;
        }

        if ($this->option('on')) {
            if (trim((string) $this->option('actor')) === '') {
                $this->error('[afina:orders:address-rule] --on needs --actor.');

                return self::FAILURE;
            }

            if ($rule->switchOn((string) $this->option('actor'), (string) $this->option('reason'))) {
                $rule->note();
            }
        }

        $row = $rule->row();
        $this->info('[afina:orders:address-rule] ' . ($row->enforced_at === null
            ? 'off: orders without an address are still taken.'
            : "on since {$row->enforced_at}, by {$row->enforced_by}."));

        foreach ($reviews->sample() as $key => $value) {
            $this->line('  ' . str_replace('_', ' ', $key) . ": {$value}");
        }

        return self::SUCCESS;
    }
}
