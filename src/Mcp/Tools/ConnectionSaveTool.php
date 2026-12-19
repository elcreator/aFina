<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('afina.connection.save')]
#[Description('Create or change a connection to an external service. action: create (provider, environment, account, config from the provider\'s fields in afina.connection.list), update (expected_revision = config_revision; config names only the settings to change, null removes one), credentials, disable, enable, delete. Settings and secrets follow the provider\'s field schema; secret fields never go into config. After a change the connection is checked; the answer has its status, the check message and checks (the connector\'s details, such as the webhook address to enter at the service), missing lists what is still required. Secrets (credentials) only when the owner turned on mcp.connection_secrets, and then as a destructive call with confirm=true; otherwise the answer says where the owner enters them. DESTRUCTIVE: delete removes the connection and its secrets for good, only with the owner\'s consent and confirm=true; it is refused while deliveries, operations, payments or external references still use it or a poller is at work (disable instead). Connections managed in config are read-only.')]
class ConnectionSaveTool extends AfinaTool implements WritesSite
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->connectionAdmin()->save($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('create, update, credentials, disable, enable or delete')->required(),
            'connection' => $schema->string()->description('Connection id from afina.connection.list (all actions but create)'),
            'provider' => $schema->string()->description('Provider id from afina.connection.list providers (create)'),
            'type' => $schema->string()->description('Connection type; the provider\'s own by default (create)'),
            'environment' => $schema->string()->description('live or test, as the provider offers (create; live by default)'),
            'account' => $schema->string()->description('Account key at the provider (create)'),
            'config' => $schema->object()->description('Public settings by field key (create, update)'),
            'credentials' => $schema->object()->description('Secrets by field key; only with mcp.connection_secrets on and confirm=true'),
            'expected_revision' => $schema->integer()->description('config_revision from afina.connection.list (update; optional for disable, enable, delete)'),
            'credentials_revision' => $schema->integer()->description('credentials_revision from afina.connection.list (credentials, optional)'),
            'reason' => $schema->string()->description('Why, in the owner\'s words; kept in the audit log; for disable also shown as the status reason')->required(),
            'confirm' => $schema->boolean()->description('Must be true for delete and secrets, set only after the owner agreed to exactly this'),
        ];
    }
}
