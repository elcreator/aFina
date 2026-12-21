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

#[Name('afina.obligation.reopen')]
#[Description('Take back a statement that an accounting duty was done by hand: it counts as outstanding again, as its source reports it. The earlier statement stays in the record. Needs afina_manage. Pass confirm=true after the owner agreed; give their reason when they gave one, never an invented one.')]
#[IsDestructive(false)]
class ObligationReopenTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->obligationReopen($args, true);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Source from afina.obligation.list')->required(),
            'ref' => $schema->string()->description('The duty\'s ref exactly as afina.obligation.list lists it')->required(),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed')->required(),
        ];
    }
}
