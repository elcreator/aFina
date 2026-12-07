<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.consumers')]
#[Description('Read-only. Every delivery consumer: subscribed event types, environment, whether this site runs it, outage pause (reason, since, next probe; only a service that reports itself down pauses), live deliveries waiting to retry after errors, history lane state, the owner\'s history decision for the remote service, delivery counts by status and recent operator actions.')]
#[IsReadOnly]
class ConsumersTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->consumers($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
