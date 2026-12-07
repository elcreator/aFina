<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.operations')]
#[Description('Read-only. Operations connectors registered (connector, operation, scope, class), the manager permission an agent run needs, whether this site can run it on request and whether the current manager may.')]
#[IsReadOnly]
class OperationsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->operations($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
