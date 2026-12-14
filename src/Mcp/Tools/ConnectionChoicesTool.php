<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.connection.choices')]
#[Description('List the values the provider offers for a connection setting that is chosen after connecting (a field with choices_after_connect in afina.connections, such as the organization of an accounting account). Read only at the service. Refused while the connection is pending_auth or disabled, or when the provider cannot be reached. A save of that setting must use one of these values.')]
#[IsReadOnly]
class ConnectionChoicesTool extends AfinaTool
{
    protected const PERMISSION = Permissions::MANAGE;

    protected function run(Operations $operations, array $args): array
    {
        return $operations->connectionAdmin()->choices($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'connection' => $schema->string()->description('Connection id from afina.connections')->required(),
            'field' => $schema->string()->description('Setting key with choices_after_connect')->required(),
        ];
    }
}
