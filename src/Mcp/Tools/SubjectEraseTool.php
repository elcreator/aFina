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

#[Name('afina.subject.erase')]
#[Description('DESTRUCTIVE, personal data, opt-in: erase one person\'s data in aFina (replaced by tombstones, audited). Cannot be undone. Rows in needs_review are not erased; tell the owner to check them. Off unless the owner enabled mcp.subject_tools. Only on the owner\'s explicit request; confirm=true after they agreed.')]
class SubjectEraseTool extends AfinaTool implements DestructiveSite, WritesSite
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
        return $operations->subjectErase($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'local' => $schema->array()->items($schema->string())->description('Local identities as type:id, such as customer:42'),
            'external' => $schema->array()->items($schema->string())->description('External ids, such as a provider customer id'),
            'email' => $schema->string()->description('Email address: matched as an external id, and names the Evolution CMS user holding it unless an evo_user local is given; refused when several users share it'),
            'provider' => $schema->string()->description('Limit external references to this provider'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
            'confirm' => $schema->boolean()->description('Must be true, set only after the owner agreed to exactly this')->required(),
        ];
    }
}
