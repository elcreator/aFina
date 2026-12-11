<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.review.act')]
#[Description('DESTRUCTIVE: take one of the decisions an open review offers (its `actions` in afina.reviews, such as "duplicate" or "both refunds are real"); the package applies it and usually closes the review, which cannot be undone. Needs the afina_manage permission and a reason. Only on the owner\'s explicit decision: tell them the review, the action and its warning (`confirm`), then call with confirm=true.')]
class ReviewActTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->reviewAct($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Review source from afina.reviews, such as fakturoid')->required(),
            'id' => $schema->string()->description('Review id exactly as afina.reviews lists it')->required(),
            'action' => $schema->string()->description('Action key from the review\'s actions')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; the package keeps it')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
