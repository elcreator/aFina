<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.setup.list')]
#[Description('Read-only. Two separate answers about the accounting setup, never added up into one. `checks`: the technical checks as last stored, each with its answer (passed, attention, blocked, unknown, inapplicable), what it rests on (`basis`: local = this site\'s data only, simulation = a test service answered, service = the live service answered, null = not stated), when it ran (`ran_at`), when a service last confirmed it (`evidence_at`), whether it is out of date (`stale`: changed or old; a stale "passed" reads as unknown) and the findings with what they affect and what to do. `advice`: where professional review of each open or recorded decision stands (suggested, awaiting_response, owner_reported, confirmed, due), with its scope, the day asked or advised, the review-by day, whether an adviser was named and a reference given, and the question to take to an adviser. A confirmation records what the owner said: aFina checks no credentials and it lifts no technical block; a passed check says nothing about the advice. The adviser\'s name and the owner\'s notes are shown on the manager pages only. Reads the stored answers: it runs no check and calls no service.')]
#[IsReadOnly]
class SetupTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->setupForAgent($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'environment' => $schema->string()->description('live or test'),
            'connection' => $schema->string()->description('Only this connection id'),
            'status' => $schema->string()->description('Only checks with this answer: passed, attention, blocked, unknown or inapplicable'),
        ];
    }
}
