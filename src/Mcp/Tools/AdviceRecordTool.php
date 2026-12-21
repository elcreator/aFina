<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('afina.advice.record')]
#[Description('Record what the owner says about professional advice on a decision from afina.setup.list: that it was asked for (answer=asked), that they were advised (answer=advised) or take a record back (answer=withdraw). It writes nothing to any service and changes no setting, no answer of a check and no document, and never authorizes a payment or a refund. The state follows from what is given: a named adviser, a day and a reference make a recorded confirmation; anything less that says what was advised is an owner report. A role alone ("my accountant") names nobody, and aFina checks no credentials. Needs afina_manage. By default ask the owner what was asked or advised, by whom, on which day and where it is written down, and tell them what is recorded before calling; if they told you to skip confirmations, act directly. Either way pass confirm=true yourself. Pass only what the owner said; if they say to skip the adviser, the reference or a note, omit it, and never invent a placeholder such as "requested by agent".')]
#[IsDestructive(false)]
class AdviceRecordTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->setupAdmin()->record($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subject' => $schema->string()->description('The setting id of the decision, exactly as afina.setup.list shows it')->required(),
            'connection' => $schema->string()->description('The connection id of that row, as listed; omit only when the row has none'),
            'answer' => $schema->string()->enum(['asked', 'advised', 'withdraw'])->description('asked: the question was put to an adviser; advised: the owner was advised; withdraw: take the latest record back')->required(),
            'on' => $schema->string()->description('The day it was asked or advised, YYYY-MM-DD; required for advised, today when asked and omitted'),
            'adviser' => $schema->string()->description('Who advised, by name, as the owner gave it. Omit when the owner gave none'),
            'evidence' => $schema->string()->description('Where it is written down, such as a document number or the date of a mail. Omit when the owner gave none'),
            'note' => $schema->string()->description('What the advice was, in the owner\'s words. Omit when the owner gave none'),
            'review_by' => $schema->string()->description('Optional: the day by which the owner wants it looked at again, YYYY-MM-DD'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations')->required(),
        ];
    }
}
