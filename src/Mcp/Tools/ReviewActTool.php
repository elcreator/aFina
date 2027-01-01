<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.review.act')]
#[Description('DESTRUCTIVE: take one of the decisions an open review offers (its `actions` in afina.review.list, such as "duplicate" or "both refunds are real"); the package applies it and usually closes the review, which cannot be undone. An action with `preview: true` runs only after its preview: call with preview=true and the same `inputs` first (that changes nothing and needs no confirm), show the owner what it answers, then call again with its `preview_token`. An action with `people_only: true` you never run: the owner takes it in the manager. You may preview it only if it also has `preview: true`. When the answer has a `notice`, tell it to the owner; its `link`, if any, names a screen of the aFina module in the manager for the owner to open, which you cannot. Needs the afina_manage permission. Only on the owner\'s explicit decision. By default tell them the review, the action and its warning, and ask before calling; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent".')]
class ReviewActTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    protected function run(Operations $operations, array $args): array
    {
        $preview = filter_var($args['preview'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw AdminFailure::invalid('preview', 'preview is true or false.');

        if ($preview) {
            return $operations->reviewPreviewForAgent($args);
        }

        // The person may tell the agent to skip the reason; the manager screen still requires one.
        return $operations->reviewAct($args, true);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Review source from afina.review.list, such as fakturoid')->required(),
            'id' => $schema->string()->description('Review id exactly as afina.review.list lists it')->required(),
            'action' => $schema->string()->description('Action key from the review\'s actions')->required(),
            'inputs' => $schema->object()->description('Field values by key, for an action that lists `inputs` in afina.review.list; ask the owner for each, never guess. Omit for an action without fields'),
            'preview' => $schema->boolean()->description('true: only show what the action would do with these inputs, and get its preview_token. Changes nothing'),
            'preview_token' => $schema->string()->description('For an action that lists `preview`: the token of the preview the owner agreed to, with the same inputs'),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations. Needed for everything but preview=true'),
        ];
    }
}
