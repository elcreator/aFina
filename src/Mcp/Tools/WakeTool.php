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

#[Name('afina.delivery.wake')]
#[Description('Run WAITING deliveries at the next worker pass because what they wait for has happened without a new event; failed (dead) ones are never touched, use afina.delivery.retry or afina.delivery.retry_by_code for those. Either pass subject (an order, a payment): deliveries parked on it and waiting deliveries of its own events, optionally of one consumer. Or pass consumer without subject, after a mapping or connection was fixed by hand: all its parked deliveries, optionally only those of events of one connection (or of the shop); up to 500 per call, call again while more is true. Idempotent; woken says how many. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class WakeTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->deliveryWake($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subject' => $schema->string()->description('source:entity_type:entity_id, such as scommerce:order:42 (see waits_for in afina.delivery.list); required unless consumer is given'),
            'consumer' => $schema->string()->description('Consumer id (from afina.consumer.list): narrows subject, or alone wakes all its parked deliveries'),
            'connection' => $schema->string()->description('Only with consumer and without subject: deliveries of events of this connection id (from afina.connection.list) or of no connection'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
