<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.setting.preview')]
#[Description('Read-only. Show what a change of settings would do, without changing anything: the old and the new value, the scope, who manages the setting, plans of the same setting, and what is affected (new transactions, queued work, issued documents, other), each with an effect new_version, keeps_version, needs_review or unknown; unknown is not none. Hidden values are never shown. Returns a token for afina.setting.apply or afina.setting.plan. Give `settings`, or `revert` (a change number from afina.setting.history) to preview taking a change back. Needs the afina_manage permission.')]
#[IsReadOnly]
class SettingPreviewTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->settingAdmin()->preview($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'settings' => $schema->array()->items($schema->object())->description('The settings to change, at most 20. One of: {connection, config, replace?} the public settings of a connection (config names only what changes, null removes one; replace=true makes it the whole); {connection, domain, key, source?, value, json?} or the same with remove=true for a mapping; {kind, id, environment?, connection_id?, value} or with remove=true for a setting of a package. Secrets are no settings: they never go here'),
            'revert' => $schema->integer()->description('Number of an applied change to take back instead of settings: gives its settings the values before it'),
            'effective_on' => $schema->string()->description('Business date the change starts on, 2027-01-31; the first moment of that day in time_zone. Omit to change at once'),
            'time_zone' => $schema->string()->description('IANA time zone of the business, such as Europe/Bratislava; required with effective_on, never guessed'),
        ];
    }
}
