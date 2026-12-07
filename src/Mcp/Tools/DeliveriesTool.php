<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.deliveries')]
#[Description('Read-only. Deliveries of events to consumers (ERP, accounting, ledger), newest first, at most 50 per page: status, attempts, event, error code, error text and the remedy translated for the owner. Filter by order to answer "the order is paid but not in the ERP", by status=dead for what needs an operator, by status=parked for what waits for a business condition (park: code, reason, waits_for subjects, since, until), by code for one failure or park kind.')]
#[IsReadOnly]
class DeliveriesTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveries($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('Only deliveries of this order id (its order and payment events)'),
            'status' => $schema->string()->description('queued, running, retry, parked, succeeded, dead, ignored or cancelled'),
            'consumer' => $schema->string()->description('Only this consumer id (from afina.consumers)'),
            'code' => $schema->string()->description('Only this error or park code, such as UNMAPPED_PRODUCT or AWAITING_PAYMENT_RECORD'),
            'event' => $schema->string()->description('Event type such as PaymentCaptured, or one event id'),
            'lane' => $schema->string()->description('live or history'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
