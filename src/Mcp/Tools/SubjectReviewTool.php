<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.subject.review')]
#[Description('Personal data, opt-in. Page through the needs_review rows of one location for one person, or those an erasure left (by erasure id; refs are gone after an erasure, so use it then), id and reason only, in id order. Pass the next cursor of the previous page as after; next is null at the end. Off unless the owner enabled mcp.subject_tools.')]
#[IsReadOnly]
class SubjectReviewTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    /** Listed only when the owner turned on personal data tools. */
    public function shouldRegister(): bool
    {
        return Operations::subjectToolsEnabled();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->subjectReview($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'local' => $schema->array()->items($schema->string())->description('Local identities as type:id, such as customer:42'),
            'external' => $schema->array()->items($schema->string())->description('External ids, such as a provider customer id'),
            'email' => $schema->string()->description('Email address: matched as an external id, and names the Evolution CMS users holding it unless an evo_user local is given'),
            'provider' => $schema->string()->description('Limit external references to this provider'),
            'erasure' => $schema->string()->description('Erasure id instead of a person: the rows that erasure left'),
            'location' => $schema->string()->description('events, webhook_receipts, facts, source_state, source_journal or documents')->required(),
            'after' => $schema->string()->description('The next cursor of the previous page'),
            'limit' => $schema->integer()->description('Rows per page, 1-500, default 200'),
            'reason' => $schema->string()->description('Why, for the audit trail'),
        ];
    }
}
