<?php

namespace Elcreator\aFina\Events\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;

/**
 * Builds subscription events that meet contract v1 (SubscriptionContract), for Finance and for connectors
 * that keep subscription state of their own. A payload that breaks the contract throws here, before the
 * caller writes anything. Publish the result with EventPublisher::publish().
 */
final class SubscriptionEvents
{
    /**
     * @param array<string, mixed> $payload members of the type, null ones omitted
     * @throws \Elcreator\aFina\Events\InvalidEventException
     */
    public static function event(
        string $type,
        array $payload,
        string $source,
        string $connectionId,
        string $occurredAt,
        ?string $eventId = null,
        ?string $recordedAt = null,
        ?string $correlationId = null,
        ?string $causationId = null,
    ): IntegrationEvent {
        $payload = array_filter($payload, static fn ($v) => $v !== null);
        $errors = [];

        foreach (SubscriptionContract::errors($type, $payload) as $pointer => $reason) {
            $errors['/payload' . $pointer] = $reason;
        }

        if ($errors !== []) {
            throw SubscriptionContract::exception($type, $errors);
        }

        return new IntegrationEvent(
            $eventId ?? IntegrationEvent::newId(),
            $type,
            SubscriptionContract::VERSION,
            $source,
            SubscriptionContract::ENTITY,
            self::entityId($connectionId, (string) $payload['subscription_id']),
            $connectionId,
            $occurredAt,
            $recordedAt ?? max($occurredAt, Timestamp::format(Carbon::now())),
            $correlationId ?? IntegrationEvent::newId(),
            $causationId,
            $payload,
        );
    }

    /** The entity id of a subscription: its connection and the provider's subscription id. */
    public static function entityId(string $connectionId, string $subscriptionId): string
    {
        return $connectionId . ':' . $subscriptionId;
    }
}
