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

#[Name('afina.deliveries.wake')]
#[Description('Wake the deliveries of one subject (an order, a payment) so they run at the next worker pass: parked deliveries waiting on it and waiting deliveries of its own events. Use when the condition a parked delivery waits for is met without a new event. Failed deliveries are not touched (afina.deliveries.retry). Idempotent; answers how many woke. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class WakeTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveriesWake($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subject' => $schema->string()->description('source:entity_type:entity_id, such as scommerce:order:42 (see waits_for in afina.deliveries)')->required(),
            'consumer' => $schema->string()->description('Only this consumer id (from afina.consumers)'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
