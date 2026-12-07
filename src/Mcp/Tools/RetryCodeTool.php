<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('afina.deliveries.retry')]
#[Description('Retry every delivery that failed or waits with one error or park code (such as UNMAPPED_PRODUCT, AWAITING_PAYMENT_RECORD, PARKED_EXPIRED): dead ones are queued again with a fresh attempt budget, retrying and parked ones run at the next worker pass. Closed (ignored) deliveries are left alone. Fix the cause first. Idempotent; answers how many changed. Recorded with the manager, reason and filters.')]
#[IsDestructive(false)]
class RetryCodeTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveriesRetry($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('Error or park code from afina.deliveries, such as UNMAPPED_PRODUCT')->required(),
            'consumer' => $schema->string()->description('Only this consumer id (from afina.consumers)'),
            'environment' => $schema->string()->description('Only consumers of this environment, such as live or test'),
            'subject' => $schema->string()->description('Only deliveries of this subject, as source:entity_type:entity_id, such as scommerce:order:42'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
