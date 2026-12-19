<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Illuminate\Console\Command;

/**
 * Shows which service issues the documents of one order, or gives the order to another one with --to. Recorded in
 * afina_document_issuer_actions with --actor and --reason.
 */
class DocumentIssuerCommand extends Command
{
    protected $signature = 'afina:documents:issuer
        {order : The order id in the shop}
        {--to= : The service that issues from now on, such as fakturoid, or nobody; without it the command only shows}
        {--environment=live : live or test}
        {--source=scommerce : The shop the order belongs to}
        {--type=order : The order type in that shop}
        {--actor= : Who decides (recorded in the audit)}
        {--reason= : Why (recorded in the audit)}
        {--against-duty : Take the order from a service that has to issue by law, after you read why}';

    protected $description = 'Show or change the service that issues the invoices of an order.';

    public function handle(DocumentIssuers $issuers, OrderSources $sources): int
    {
        try {
            $source = trim((string) $this->option('source'));

            // A mistyped shop would record a decision about an order that does not exist.
            if ($sources->names() !== [] && !$sources->has($source)) {
                throw new \InvalidArgumentException('Unknown --source; known: ' . implode(', ', $sources->names()) . '.');
            }

            $order = new OrderIdentity(trim((string) $this->option('environment')), $source, trim((string) $this->argument('order')), trim((string) $this->option('type')));
            $to = trim((string) $this->option('to'));

            if ($to === '') {
                $assignment = $issuers->assignment($order);
            } else {
                if (trim((string) $this->option('actor')) === '' || trim((string) $this->option('reason')) === '') {
                    throw new \InvalidArgumentException('--to needs --actor and --reason.');
                }

                $present = $issuers->assignment($order);
                $duty = $present?->provider === $to ? '' : (string) $present?->duty();

                if ($duty !== '') {
                    $this->warn("[afina:documents:issuer] {$present->provider} has to issue for this order by law: {$duty}");

                    if (!$this->option('against-duty')) {
                        $this->error('Nothing was changed. Ask your accountant; add --against-duty to give the order away all the same.');

                        return self::FAILURE;
                    }
                }

                $assignment = $issuers->assign($order, $to, (string) $this->option('actor'), (string) $this->option('reason'), againstDuty: $duty !== '');
            }
        } catch (\InvalidArgumentException|IssuerException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('[afina:documents:issuer] ' . match (true) {
            $assignment === null => 'no service asked to issue for this order yet.',
            $assignment->isAssigned() => "{$assignment->provider} ({$assignment->rule}), since {$assignment->assignedAt?->toDateTimeString()} by {$assignment->assignedBy}."
                . ($assignment->reason === '' ? '' : " It has to issue by law: {$assignment->reason}"),
            default => "not decided: {$assignment->code}. {$assignment->reason}",
        });

        return self::SUCCESS;
    }
}
