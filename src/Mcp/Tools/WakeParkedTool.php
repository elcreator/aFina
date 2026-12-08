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

#[Name('afina.deliveries.wake_parked')]
#[Description('Wake the parked deliveries of one consumer so they run at the next worker pass, after a change they may wait for that is not an event: a mapping or connection fixed by hand. Optionally only those of events of one connection (or of the shop). Only parked deliveries; retries keep their backoff, failed ones are not touched (afina.deliveries.retry). Up to 500 per call: when more is true, call again. Idempotent; answers how many woke. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class WakeParkedTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveriesWakeParked($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'consumer' => $schema->string()->description('Consumer id (from afina.consumers)')->required(),
            'connection' => $schema->string()->description('Only deliveries of events of this connection id (from afina.connections) or of no connection'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
