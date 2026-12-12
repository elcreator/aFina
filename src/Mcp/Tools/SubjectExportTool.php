<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.subject.export')]
#[Description('Personal data, opt-in. Export everything aFina holds about one person, for a data subject request. The answer IS personal data and goes to the AI provider; off unless the owner enabled mcp.subject_tools. Only on the owner\'s explicit request.')]
#[IsReadOnly]
class SubjectExportTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    /** Listed only when the owner turned on personal data tools. */
    public function shouldRegister(): bool
    {
        return Operations::subjectToolsEnabled();
    }

    protected function run(Operations $operations, array $args): array
    {
        return $operations->subjectExport($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'local' => $schema->array()->items($schema->string())->description('Local identities as type:id, such as customer:42'),
            'external' => $schema->array()->items($schema->string())->description('External ids, such as a provider customer id'),
            'email' => $schema->string()->description('Email address: matched as an external id, and names the Evolution CMS users holding it unless an evo_user local is given'),
            'provider' => $schema->string()->description('Limit external references to this provider'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit trail')->required(),
        ];
    }
}
