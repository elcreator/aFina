<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.payment.list')]
#[Description('Read-only. Payments recorded by aFina Finance, newest first, at most 50 per page: provider, environment, order link, amounts (authorized, captured, refunded, disputed in minor units), status, for a pending payment its stage (awaiting_customer: the payment page was opened; processing: the customer finished, e.g. submitted a SEPA mandate, and the money is on its way), for a failed payment the failure (reason code, source create or fact, time), for one that is not settled whether a person can cancel it (can_cancel), else why it cannot be ended (cancel_blocked: a stable code, cancel_blocked_text), whether a person can look it up or check it in the Payments tab (can_look_up, look_up_after, can_check) and about until when the customer can pay (payable_until, an assumption), the provider facts (captures, refunds and so on) and the refunds with their status (requested, pending, unknown: the provider did not answer clearly and the amount stays reserved, confirmed, failed; source provider: made in the provider dashboard; next_check_at: when an unsettled one is looked up at the provider again, null for the next run). No customer data. Read-only: refunds are started from the sCommerce order screen.')]
#[IsReadOnly]
class PaymentsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->payments($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Only payments of this order id'),
            'status' => $schema->string()->description('Only this status, such as pending, failed or captured'),
            'provider' => $schema->string()->description('Only this provider id'),
            'environment' => $schema->string()->description('test or live'),
            'connection' => $schema->string()->description('Only this connection id'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
