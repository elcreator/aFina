<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.reviews')]
#[Description('Read-only. The operator review inbox: cases that packages (an invoicing or refund package, say) hand over because a person must look, grouped by source, oldest first, at most 50 per source and page. Each has a stable code (such as POSSIBLE_DUPLICATE_REFUND), what it is about as an id, when it was created, a title, what to do about it and a few safe facts, and the decisions it offers (`actions`; `closable_by` actions_only means only one of them closes it). `open` counts the source\'s open reviews, `open_total` all of them. No customer data. Resolving or dismissing is done by the owner in the manager; a decision can be taken with afina.review.act.')]
#[IsReadOnly]
class ReviewsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->reviewsForAgent($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Only this review source, such as fakturoid'),
            'code' => $schema->string()->description('Only reviews with this code, such as REFUND_NO_INVOICE'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
        ];
    }
}
