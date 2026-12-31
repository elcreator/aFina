<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.review.list')]
#[Description('Read-only. The operator review inbox: cases that packages (an invoicing or refund package, say) hand over because a person must look, grouped by source, oldest first, at most 50 per source and page. Each has a stable code (such as POSSIBLE_DUPLICATE_REFUND), what it is about as an id, when it was created, a title, what to do about it and a few safe facts, and the decisions it offers (`actions`; `closable_by` actions_only means only one of them closes it). `open` counts the source\'s open reviews, `open_total` all of them. With `source` and `case` (a review id) it reads one review instead: the values of both sides, its `table` of rows, its `details` a page at a time and what happened before; a review with `has_case` offers it, and `details_total` says that the list leaves details out. `open_ledgers` names the ledgers whose periods a person counts as open while the accounting system tells nothing; only a person gives or withdraws that, in the manager. With `source` shop_manual_money, `earlier_captures` lists payments that were counted from a paid status alone and that nobody checked yet; `next` is the `captures_after` of its next page. Only a person confirms or reverses one, in the manager. No customer data. Resolving or dismissing is done by the owner in the manager; a decision can be taken with afina.review.act, except one with `people_only`.')]
#[IsReadOnly]
class ReviewsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return ($args['case'] ?? '') === '' ? $operations->reviewsForAgent($args) : $operations->reviewCaseForAgent($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Only this review source, such as fakturoid'),
            'code' => $schema->string()->description('Only reviews with this code, such as REFUND_NO_INVOICE'),
            'page' => $schema->integer()->min(1)->description('Page, from 1'),
            'case' => $schema->string()->description('Read only this review: its id exactly as listed, together with source'),
            'captures_after' => $schema->integer()->min(0)->description('With source shop_manual_money: the next value of the page of earlier_captures before'),
            'details_page' => $schema->integer()->min(1)->description('With case: page of its details, from 1, 50 each'),
        ];
    }
}
