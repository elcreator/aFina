<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.refund_requests')]
#[Description('Read-only. Refund requests that customers (withdrawal, a trial that did not suit), the system or packages made and a manager decides, waiting ones (status requested) oldest first, at most 50 per page: payment and order, amount in minor units (full: everything left when it was made), reason code (withdrawal, trial, goodwill, other), requester and source package, the requester\'s note and evidence, the decision (who, when, approved amount, reason), the refund it became with its status, age_seconds and old for a waiting request (older than finance.refund_request_old_days: chargeback risk). `waiting` counts waiting and old ones. Decide with afina.refund_request.approve or afina.refund_request.reject.')]
#[IsReadOnly]
class RefundRequestsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->refundRequests($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['requested', 'approved', 'refunded', 'failed', 'rejected', 'cancelled'])->description('Only requests in this status'),
            'payment' => $schema->string()->description('Only requests of this payment id from afina.payments'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Items per page, at most 50 (default 20)'),
        ];
    }
}
