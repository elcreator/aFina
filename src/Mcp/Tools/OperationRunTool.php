<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.operation.run')]
#[Description('Run one registered connector operation by name, if this site can run it on request. Class decides who may: read and normal writes need Manage aFina; refunds need afina_refund, captures afina_capture; irreversible operations and money moves that do not declare refund or capture are refused. A money operation is a destructive call (eMCP must allow destructive tools for this caller: security.enable_destructive_tools and the mcp:destructive scope) and needs confirm=true: called without it, the answer says exactly what would run; tell the owner and call again only after they agreed.')]
class OperationRunTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->operationRun($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connector' => $schema->string()->description('Connector id from afina.operations (empty for a package operation)'),
            'operation' => $schema->string()->description('Operation name from afina.operations')->required(),
            'scope' => $schema->string()->description('Scope, when the operation has several'),
            'arguments' => $schema->object()->description('Operation arguments'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'confirm' => $schema->boolean()->description('Required true for a money operation, set only after the owner agreed to exactly what the unconfirmed call described'),
        ];
    }
}
