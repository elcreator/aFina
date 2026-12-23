<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.external_money.report')]
#[Description('DESTRUCTIVE, money: report a payment, credit or write-off the owner saw in an accounting service that no aFina package reads, with evidence (such as the bank statement line), for one shop order. aFina counts it for that order when its references bind the order on the named connection and the amount is exactly what the order still owes; a payment then becomes one capture in Finance (source manual_evidence). Otherwise it opens the review "Money recorded in an accounting service" (afina.review.list, source external_money) for a person to decide. The same service id again changes nothing; another amount for it follows the ledger\'s rules for a changed movement. Needs afina_capture. Only on the owner\'s explicit decision: tell them the amount, kind and order, then call with confirm=true.')]
class ExternalMoneyReportTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::CAPTURE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->externalMoneyReport($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('The aFina connection of the service (id from afina.connection.list); leave out and give service when aFina has none'),
            'service' => $schema->string()->description('The service\'s name, such as efaktura.sk, when aFina has no connection to it; such money always waits for a person'),
            'organization' => $schema->string()->description('The service\'s organization or company id the money was booked in; leave out when it has none'),
            'kind' => $schema->string()->enum(['payment', 'credit', 'write_off'])->description('payment (money received), credit (a credit note or balance applied) or write_off')->required(),
            'remote_id' => $schema->string()->description('The service\'s id of the payment, credit or write-off; reporting it again changes nothing')->required(),
            'amount' => $schema->string()->description('Decimal string in the currency, such as 50.00')->required(),
            'currency' => $schema->string()->description('ISO 4217 code, such as EUR')->required(),
            'occurred_on' => $schema->string()->description('The day the service shows for it, YYYY-MM-DD')->required(),
            'evidence' => $schema->string()->description('Where the proof is, such as the bank statement and its line; at most 191 bytes')->required(),
            'reference' => $schema->string()->description('The payer\'s or bank\'s reference, such as a variable symbol; optional'),
            'order' => $schema->string()->description('The shop order id it belongs to')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; optional, kept in the audit trail'),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
