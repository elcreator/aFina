<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.setting.revert')]
#[Description('Take back a change: gives its settings the values they had before it, as a new version; the earlier versions stay and nothing is rewritten or posted again. Preview it first with afina.setting.preview and its `revert`, then call this with the same change, the date if any and the token. A hidden value that changed since cannot be restored: it has to be entered again. By default show the owner the preview (old and new values, who is affected, the date) and ask before calling; if they already told you to skip confirmations, act directly. Either way pass confirm=true yourself. Give the owner\'s own reason when they gave one; if they say to skip it, omit `reason`, and never invent a placeholder such as "requested by agent". Needs the afina_manage permission.')]
class SettingRevertTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->settingAdmin()->revert($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'change' => $schema->integer()->description('Number of the applied change to take back, from afina.setting.history')->required(),
            'effective_on' => $schema->string()->description('Business date the change starts on, 2027-01-31; the first moment of that day in time_zone. Omit to change at once'),
            'time_zone' => $schema->string()->description('IANA time zone of the business, such as Europe/Bratislava; required with effective_on, never guessed'),
            'token' => $schema->string()->description('token from afina.setting.preview of exactly this change, with the same settings and date')->required(),
            'reason' => $schema->string()->description('Optional: why, in the owner\'s own words. Omit when the owner gave none or said to skip it; never invent text'),
            'confirm' => $schema->boolean()->description('Must be true: the explicit flag you pass after the owner agreed to exactly this, or told you to skip confirmations')->required(),
        ];
    }
}
