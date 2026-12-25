<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.review.propose')]
#[Description('Propose one of the decisions of an open review that only a person takes, such as how a voucher payment is treated. Only for a review with `takes_proposals: true` in afina.review.list. The proposal and its reason are shown to the person in the Reviews tab of the manager and replace an earlier proposal. Nothing is decided: the review stays open, and nothing is booked or sent. Tell the owner that they still have to decide. Needs the afina_manage permission.')]
class ReviewProposeTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->reviewPropose($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Review source from afina.review.list, such as voucher_treatment')->required(),
            'id' => $schema->string()->description('Review id exactly as afina.review.list lists it')->required(),
            'action' => $schema->string()->description('Action key from the review\'s actions')->required(),
            'reason' => $schema->string()->description('What the proposal rests on, at most 300 bytes (about 150 Cyrillic letters): the facts you found and where. No customer data')->required(),
        ];
    }
}
