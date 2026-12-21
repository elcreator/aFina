<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.setting.plan')]
#[Description('Plan a change of settings for a future business date: exactly as previewed with afina.setting.preview for the same date and time_zone. Nothing changes before that day begins in time_zone; on it the plan is checked again and applied by the scheduler, or goes to afina.review.list if something changed meanwhile. A setting has one plan at a time. A hidden value cannot wait for a date. By default show the owner the preview (old and new values, who is affected, the date) and ask before calling; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent". Needs the afina_manage permission.')]
class SettingPlanTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->settingAdmin()->apply($args, true);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'settings' => $schema->array()->items($schema->object())->description('The settings to change, at most 20. One of: {connection, config, replace?} the public settings of a connection (config names only what changes, null removes one; replace=true makes it the whole); {connection, domain, key, source?, value, json?} or the same with remove=true for a mapping; {kind, id, environment?, connection_id?, value} or with remove=true for a setting of a package. Secrets are no settings: they never go here'),
            'effective_on' => $schema->string()->description('Business date the change starts on, 2027-01-31; the first moment of that day in time_zone. Omit to change at once'),
            'time_zone' => $schema->string()->description('IANA time zone of the business, such as Europe/Bratislava; required with effective_on, never guessed'),
            'token' => $schema->string()->description('token from afina.setting.preview of exactly this change, with the same settings and date')->required(),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations')->required(),
        ];
    }
}
