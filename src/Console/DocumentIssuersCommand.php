<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Illuminate\Console\Command;

/**
 * Shows which services issue documents and checks `documents.issuers.rules`. Scheduled every minute: when the rules or
 * the services changed, the orders that wait for a decision are decided again. Safe to run by hand.
 */
class DocumentIssuersCommand extends Command
{
    protected $signature = 'afina:documents:issuers';

    protected $description = 'Check the rules for who issues the invoices of an order, and decide waiting orders again after a change.';

    public function handle(DocumentIssuers $issuers, IssuerRegistry $registry): int
    {
        if ($registry->all() === []) {
            $this->info('[afina:documents:issuers] no package that issues documents is installed.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach (['live', 'test'] as $environment) {
            try {
                $issuing = array_keys($issuers->issuing($environment));
                $changed = $issuers->refresh($environment);
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("[afina:documents:issuers] {$environment}: the services could not be read (" . $e::class . ').');

                continue;
            }

            $this->info("[afina:documents:issuers] {$environment}: " . ($issuing === [] ? 'no service issues documents' : implode(', ', $issuing))
                . ($changed ? '; changed, waiting orders are decided again.' : '.'));

            foreach ($issuers->ruleErrors($environment) as $error) {
                $failed = true;
                $this->error("[afina:documents:issuers] {$environment}: {$error}.");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
