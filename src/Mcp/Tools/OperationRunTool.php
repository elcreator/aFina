<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationRegistry;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\SpendsMoney;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.operation.run')]
#[Description('Run one registered connector operation by name, if this site can run it on request. Class decides who may: read and normal writes need Manage aFina; refunds need afina_refund, captures afina_capture; irreversible operations and money moves that do not declare refund or capture are refused. A money operation is a destructive call (eMCP must allow destructive tools for this caller: security.enable_destructive_tools and the mcp:destructive scope), a refund also a call that spends money (security.enable_spend_tools and the mcp:spend scope, where eMCP has them), and needs confirm=true: called without it, the answer says exactly what would run; tell the owner and call again only after they agreed.')]
class OperationRunTool extends AfinaTool implements SpendsMoney, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    /**
     * eMCP asks before the call: a money operation costs money unless every operation of that name is a capture, which
     * receives it. The scope is not looked at, as one name may have several.
     *
     * @param array<string, mixed> $arguments
     */
    public static function spends(array $arguments): bool
    {
        $text = static fn (string $key): string => is_scalar($arguments[$key] ?? null) ? trim((string) $arguments[$key]) : '';

        foreach (Container::getInstance()->make(OperationRegistry::class)->find($text('connector'), $text('operation')) as $descriptor) {
            if ($descriptor->operationClass() === OperationClass::FINANCIAL_WRITE && $descriptor->money !== 'capture') {
                return true;
            }
        }

        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->operationRun($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connector' => $schema->string()->description('Connector id from afina.operation.list (empty for a package operation)'),
            'operation' => $schema->string()->description('Operation name from afina.operation.list')->required(),
            'scope' => $schema->string()->description('Scope, when the operation has several'),
            'arguments' => $schema->object()->description('Operation arguments'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'confirm' => $schema->boolean()->description('Required true for a money operation, set only after the owner agreed to exactly what the unconfirmed call described'),
        ];
    }
}
