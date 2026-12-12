<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.subject.review.row')]
#[Description('Personal data, opt-in. Read the stored content of one needs_review row of one person (location and id from afina.subject.review), to decide whether it is that person\'s data. The answer IS personal data and goes to the AI provider; only listed rows can be read. A row marked truncated (cut) or masked (secret-like keys or opaque tokens hidden) has no version: it is decided in the console. Off unless the owner enabled mcp.subject_tools.')]
#[IsReadOnly]
class SubjectReviewRowTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    /** Listed only when the owner turned on personal data tools. */
    public function shouldRegister(): bool
    {
        return Operations::subjectToolsEnabled();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->subjectReviewRow($args);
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
            'location' => $schema->string()->description('Location of the row, as listed by afina.subject.review')->required(),
            'id' => $schema->string()->description('Row id, as listed by afina.subject.review')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
