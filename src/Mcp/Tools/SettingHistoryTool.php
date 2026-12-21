<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.setting.history')]
#[Description('Read-only. Read the history of settings, without secrets: the latest changes (status applied, scheduled, needs_review or cancelled; actor, reason, origin, business date and time zone, what was affected), one change with the versions it made (`change`), or the versions of one setting (`connection`, with `domain` and `key` for a mapping). Origin shows how it came: decision, direct, file, remote, outside (written past aFina) or baseline. Needs the afina_manage permission.')]
#[IsReadOnly]
class SettingHistoryTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->settingAdmin()->history($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'change' => $schema->integer()->description('Number of one change: with the versions it made'),
            'connection' => $schema->string()->description('Connection id: the versions of its settings, or of one of its mappings with domain and key'),
            'domain' => $schema->string()->description('Mapping domain, with connection and key'),
            'key' => $schema->string()->description('Mapping key, with connection and domain'),
            'source' => $schema->string()->description('Mapping source scope'),
            'status' => $schema->string()->description('Only changes with this status'),
            'before' => $schema->integer()->description('next_before of the last page'),
            'limit' => $schema->integer()->description('Page size, at most 200; 25 by default'),
        ];
    }
}
