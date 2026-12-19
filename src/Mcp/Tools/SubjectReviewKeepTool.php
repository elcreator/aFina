<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.subject.review.keep')]
#[Description('Personal data, opt-in. Record that one needs_review row an erasure left stays: it is not the person\'s data, or must be kept. reason is mandatory and kept with the decision; the row is listed no more. Off unless the owner enabled mcp.subject_tools.')]
class SubjectReviewKeepTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    /** Listed only when the owner turned on personal data tools. */
    public function shouldRegister(): bool
    {
        return Operations::subjectToolsEnabled();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->subjectReviewDecide(['decision' => 'keep'] + $args);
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
            'version' => $schema->string()->description('Optional: the row\'s version from afina.subject.review.get; refused if the row changed since'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept with the decision')->required(),
        ];
    }
}
