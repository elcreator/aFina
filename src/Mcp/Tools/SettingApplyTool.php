<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.setting.apply')]
#[Description('Change settings at once, exactly as previewed with afina.setting.preview (pass the same settings and its token). Makes a new version of each setting and rewrites no document; it queues, retries and wakes no work: work that waited for a setting runs when it is next tried. Refused as stale when anything moved since the preview. To save one mapping and let its stopped deliveries run again, use afina.mapping.save. By default show the owner the preview (old and new values, who is affected, the date) and ask before calling; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent". Needs the afina_manage permission.')]
class SettingApplyTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->settingAdmin()->apply($args, false);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'settings' => $schema->array()->items($schema->object())->description('The settings to change, at most 20. One of: {connection, config, replace?} the public settings of a connection (config names only what changes, null removes one; replace=true makes it the whole); {connection, domain, key, source?, value, json?} or the same with remove=true for a mapping; {kind, id, environment?, connection_id?, value} or with remove=true for a setting of a package. Secrets are no settings: they never go here'),
            'token' => $schema->string()->description('token from afina.setting.preview of exactly this change, with the same settings and date')->required(),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations')->required(),
        ];
    }
}
