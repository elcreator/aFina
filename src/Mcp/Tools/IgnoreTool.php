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

#[Name('afina.delivery.ignore')]
#[Description('DESTRUCTIVE: close a delivery for good without delivering it, which releases later events of the same order for that consumer. The data never reaches the service unless redelivered by hand. Only with the owner\'s explicit consent: explain what is lost, then call with confirm=true.')]
class IgnoreTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->ignore($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'delivery' => $schema->string()->description('Delivery id from afina.deliveries')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
