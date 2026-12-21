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

#[Name('afina.obligation.fulfil')]
#[Description('Record that a person did an outstanding accounting duty by hand (the credit note was issued in the accounting service, the accountant confirmed). It writes nothing to any service, closes no review and never authorizes a refund or a document; it only keeps the duty out of the work to do until its source verifies it, and can be taken back with afina.obligation.reopen. Needs afina_manage. By default ask the owner what was done and the evidence (a document number, a link, the accountant\'s note) and tell them what is recorded before calling; if they told you to skip confirmations, act directly. Either way pass confirm=true yourself. Give their own reason and evidence when they gave them; if they say to skip one, omit it, and never invent a placeholder such as "requested by agent".')]
#[IsDestructive(false)]
class ObligationFulfilTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        // The person may tell the agent to skip the reason or the evidence; the manager screen still requires both.
        return $operations->obligationFulfil($args, true);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Source from afina.obligation.list')->required(),
            'ref' => $schema->string()->description('The duty\'s ref exactly as afina.obligation.list lists it')->required(),
            'reason' => $schema->string()->description('Optional: why it counts as done, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'evidence' => $schema->string()->description('Optional: what shows it, such as the number of the document or a link. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations')->required(),
        ];
    }
}
