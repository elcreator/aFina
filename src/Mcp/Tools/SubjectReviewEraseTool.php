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

#[Name('afina.subject.review.erase')]
#[Description('DESTRUCTIVE, personal data, opt-in: erase one needs_review row an erasure left (tombstoned as the erasure did, audited). Cannot be undone. Read the row (afina.subject.review.get) and tell the owner what it holds first, then pass its version: refused if the row changed since; confirm=true only after they agreed to erase exactly this row. Off unless the owner enabled mcp.subject_tools.')]
class SubjectReviewEraseTool extends AfinaTool implements DestructiveSite, WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    public static function reversible(): bool
    {
        return false;
    }

    /** Listed only when the owner turned on personal data tools. */
    public function shouldRegister(): bool
    {
        return Operations::subjectToolsEnabled();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->subjectReviewDecide(['decision' => 'erase'] + $args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'erasure' => $schema->string()->description('Erasure id whose review rows are decided')->required(),
            'location' => $schema->string()->description('Location of the row, as listed by afina.subject.review.list')->required(),
            'id' => $schema->string()->description('Row id, as listed by afina.subject.review.list')->required(),
            'version' => $schema->string()->description('The row\'s version from afina.subject.review.get; refused if the row changed since it was read')->required(),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept with the decision')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to erase exactly this row')->required(),
        ];
    }
}
