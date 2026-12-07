<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.mapping.save')]
#[Description('Create or replace one mapping of a connection, such as a product SKU to an ERP product id. Replacing needs expected_revision from afina.mappings. A connector may check the value first: an invalid one is not saved (error afina.mapping_invalid, often with suggested_value to confirm with the owner), and one it cannot check is not saved either (afina.mapping_unchecked; reason unavailable, permission_denied or failed). Connectors redeliver their dead deliveries that failed on this key by themselves; the answer says how many were requeued.')]
class MappingSaveTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->mappingSave($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id from afina.connections')->required(),
            'domain' => $schema->string()->description('Mapping domain, such as product_sku')->required(),
            'key' => $schema->string()->description('Source key, such as the SKU')->required(),
            'value' => $schema->string()->description('Target value, usually an id or code in the connected service; JSON text when json=true')->required(),
            'json' => $schema->boolean()->description('Treat value as JSON text (object, array, number)'),
            'source' => $schema->string()->description('Source scope (default none)'),
            'expected_revision' => $schema->integer()->description('Current revision when replacing an existing mapping'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
