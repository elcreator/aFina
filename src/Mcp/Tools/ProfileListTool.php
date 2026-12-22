<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.profile.list')]
#[Description('Read-only. Approved settings profiles: settings of one connection that a professional reviewed, in versions with the reviewed values (secrets masked), state (draft, approved, expired, superseded, withdrawn), period, guidance and connector versions, exclusions and flags for what changed since approval (settings_changed, guidance_changed, guidance_missing, scope_changed, connector_version). A flag says what changed, not whether the new value is right: the owner asks the reviewer. Without arguments the profiles (optionally of one `connection`); `ref` (profile@version) one version with its events; `setting` (kind, id, environment, connection_id) the approvals that covered it at `at` or for a `revision`. No names of approvers. Needs the afina_manage permission.')]
#[IsReadOnly]
class ProfileListTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->profileAdmin()->read($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Only the profiles of this connection'),
            'ref' => $schema->string()->description('One version, as profile@version'),
            'setting' => $schema->object()->description('A setting as the settings history names it: kind, id, environment, connection_id'),
            'at' => $schema->string()->description('With setting: the time to ask for, ISO 8601; now by default'),
            'revision' => $schema->integer()->description('With setting: the version of the setting a transaction used'),
        ];
    }
}
