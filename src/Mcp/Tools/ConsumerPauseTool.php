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

#[Name('afina.consumer.pause')]
#[Description('Pause the history lane of a consumer (catch-up of past events) until afina.consumer.resume; live deliveries carry on. Live deliveries cannot be paused by hand: they pause by themselves while the service is down. Recorded with the manager and reason.')]
#[IsDestructive(false)]
class ConsumerPauseTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->consumerPause($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'consumer' => $schema->string()->description('Consumer id from afina.consumers')->required(),
            'lane' => $schema->string()->enum(['history'])->description('history (the only lane an operator pauses)'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
