<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('afina.connection.test')]
#[Description('Check a connection against its service, read-only there (no payment, no change at the provider), and record the outcome as its status: active, degraded, error (with the reason) or pending_auth when a required setting or secret is missing. The checks in the answer hold the connector\'s details, such as the webhook address to enter at the service. A disabled or paused connection keeps its status. Use after the owner entered or changed credentials, or when a provider stopped working.')]
#[IsDestructive(false)]
class ConnectionTestTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->connectionAdmin()->test($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id from afina.connections')->required(),
        ];
    }
}
