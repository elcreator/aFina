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

#[Name('afina.delivery.retry_now')]
#[Description('Run one waiting delivery (queued, retry or parked) at the next worker pass instead of its scheduled time, without using an attempt; a dead one is queued again with a fresh attempt budget. Use after the cause is fixed, or when a parked delivery\'s condition is met. Idempotent: changed=false when it was due already. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class RetryNowTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveryRetryNow($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'delivery' => $schema->string()->description('Delivery id from afina.deliveries')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
