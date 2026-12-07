<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.mappings')]
#[Description('Read-only. Mappings of one connection (domain, key, value, revision) and the keys deliveries failed on because a mapping is missing, with how many deliveries wait for each and sample delivery ids. Use before afina.mapping.save.')]
#[IsReadOnly]
class MappingsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->mappings($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id from afina.connections')->required(),
        ];
    }
}
