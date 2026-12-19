<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.mapping.delete')]
#[Description('DESTRUCTIVE: delete one mapping of a connection, such as a wrong SKU to ERP product link. Its value is gone; later deliveries that need the key fail until a new mapping is saved. Needs expected_revision from afina.mapping.list. Only with the owner\'s explicit consent: say which mapping and what follows, then call with confirm=true.')]
class MappingDeleteTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->mappingDelete($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id from afina.connection.list')->required(),
            'domain' => $schema->string()->description('Mapping domain, such as product_sku')->required(),
            'key' => $schema->string()->description('Source key, such as the SKU')->required(),
            'source' => $schema->string()->description('Source scope (default none)'),
            'expected_revision' => $schema->integer()->description('Current revision of the mapping, from afina.mapping.list')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
