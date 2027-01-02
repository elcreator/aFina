<?php

namespace Elcreator\aFina\Mcp\Tools;

use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Admin\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('afina.connection.list')]
#[Description('Read-only. Connections to external services: id, provider, type, environment (test or live), account, status with the reason and time of its last change by the connector, throttled_until while the provider rate-limits it, sync mode, whether credentials are stored (yes or no), config_revision and the last check (status, message and checks: the connector\'s details of the check, such as the webhook address to enter at the service); tests: the last test by hand or automatic with its result, when it last worked, the next automatic test, and a warning once it failed often enough; plus the providers a connection can be created for, with their fields (afina.connection.save). Never returns credentials, webhook secrets or settings. Use for "webhooks do not arrive" or a provider that stopped working.')]
#[IsReadOnly]
class ConnectionsTool extends AfinaTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->connections($args);
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'provider' => $schema->string()->description('Only this provider id'),
            'status' => $schema->string()->description('Only this status, such as active or needs_reauth'),
        ];
    }
}
