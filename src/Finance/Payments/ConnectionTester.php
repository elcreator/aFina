<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Illuminate\Support\Str;

/**
 * "Test connection": a read-only provider health check, recorded as a READ
 * operation for evidence. It changes no connection, credential, routing or
 * payment, so testing a sandbox connection never switches the site to it.
 */
final class ConnectionTester
{
    public const SCOPE = 'finance.provider.health';

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
    ) {
    }

    public function test(string $connectionId, ?string $actorId = null): ProviderHealth
    {
        $connection = $this->connections->get($connectionId);
        $provider = $this->providers->provider($connection->provider());

        $operation = $this->runner->run(
            new OperationRequest(
                // Every check is a new observation, so a fresh key; a fixed one would replay the first answer.
                idempotencyKey: 'afina.provider.health:' . $connection->id() . ':' . Str::uuid(),
                class: OperationClass::READ,
                scope: self::SCOPE,
                connectionId: $connection->id(),
                environment: $connection->environment(),
                accountKey: $connection->accountKey(),
                target: 'connection:' . $connection->id(),
                actorId: $actorId,
            ),
            static fn (OperationContext $op) => $provider->health($connection)->toArray(),
        );

        if (!$operation->succeeded()) {
            return new ProviderHealth(false, checks: ['reachable' => false], message: (string) $operation->error);
        }

        $health = ProviderHealth::fromArray($operation->result);

        if ($health->environment !== null && $health->environment !== $connection->environment()) {
            return $health->failed('environment', 'The provider reports a different environment than the connection.');
        }

        // A provisional key stands in for the account the provider reports until its package binds it.
        if ($health->accountKey !== null && $connection->accountKey() !== '' && !$connection->accountKeyProvisional() && $health->accountKey !== $connection->accountKey()) {
            return $health->failed('account', 'The provider reports a different account than the connection.');
        }

        return $health;
    }
}
