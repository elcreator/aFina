<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.health')]
#[Description('Read-only. aFina at a glance: version, delivery workers and their last heartbeat, queue by status, live lag in seconds, paused consumers and history lanes, dead deliveries of the last hours by error code and consumer, whether sCommerce payment methods, Finance and the remote transport are active, and where the encryption key comes from (secret: env, file, missing, unreadable or invalid). Start every diagnosis here.')]
#[IsReadOnly]
class HealthTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->health($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'hours' => $schema->integer()->min(1)->max(168)->description('Window for recent errors in hours, 1 to 168 (default 24)'),
        ];
    }
}
