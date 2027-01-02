<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Connections\CheckScrubber;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRejectedException;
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
        $scrubber = (new CheckScrubber())->add($connection->hasCredentials() ? $this->connections->credentials($connection->id()) : []);
        // As the provider gave it: the account and environment are compared with this one, not with the stored copy.
        $answer = null;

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
            function (OperationContext $op) use ($provider, $connection, $scrubber, &$answer): array {
                // The runner stores what is returned and thrown here, so both are cleaned first.
                try {
                    $answer = $provider->health($connection);
                } catch (\Throwable $e) {
                    throw self::clean($e, $scrubber->addStored($this->connections, $connection->id()));
                }

                $scrubber->addStored($this->connections, $connection->id());
                $stored = $answer->toArray();
                $stored['message'] = $scrubber->text($answer->message);
                $stored['checks'] = $scrubber->checks($answer->checks);

                foreach (['environment', 'account_key'] as $key) {
                    $stored[$key] = $stored[$key] === null ? null : $scrubber->identifier((string) $stored[$key]);
                }

                return $stored;
            },
        );

        if (!$operation->succeeded()) {
            return new ProviderHealth(false, checks: ['reachable' => false], message: (string) $operation->error);
        }

        $health = ProviderHealth::fromArray($operation->result);

        if ($answer->environment !== null && $answer->environment !== $connection->environment()) {
            return $health->failed('environment', 'The provider reports a different environment than the connection.');
        }

        // A provisional key stands in for the account the provider reports until its package binds it.
        if ($answer->accountKey !== null && $connection->accountKey() !== '' && !$connection->accountKeyProvisional() && $answer->accountKey !== $connection->accountKey()) {
            return $health->failed('account', 'The provider reports a different account than the connection.');
        }

        return $health;
    }

    /** The same kind of failure for the runner, without the secrets its message may hold. */
    private static function clean(\Throwable $e, CheckScrubber $scrubber): \Throwable
    {
        $message = $scrubber->text($e->getMessage());

        return match (true) {
            $message === $e->getMessage() => $e,
            $e instanceof OperationNotSentException => new OperationNotSentException($message),
            $e instanceof OperationRejectedException => new OperationRejectedException($message),
            default => new \RuntimeException((new \ReflectionClass($e))->getShortName() . ': ' . $message),
        };
    }
}
