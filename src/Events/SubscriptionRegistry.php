<?php

namespace Elcreator\aFina\Events;

use Elcreator\aFina\Delivery\EventSubscriberInterface;

/**
 * Durable consumers and the event types they take. The registrations present at
 * publish time decide the fan-out: each matching consumer gets its own delivery row.
 *
 * Events whose payload carries `environment` fan out by it, failing closed: a
 * consumer that declared no environment counts as live, so a test or sandbox
 * event reaches only consumers that declared that same environment, or that
 * explicitly declared self::ALL to take every environment.
 */
final class SubscriptionRegistry
{
    public const ALL = '*';
    public const LIVE = 'live';

    /** @var array<string, array{connection_id: string, event_types: list<string>}> */
    private array $subscriptions = [];

    /** @var array<string, EventSubscriberInterface> handlers `afina:deliver` runs in this process */
    private array $handlers = [];

    /** @var array<string, string> declared environment per consumer id; absent means live */
    private array $environments = [];

    /** Subscribes the handler under its own id and event types, so fan-out and delivery cannot drift apart. */
    public function register(EventSubscriberInterface $subscriber, string $connectionId = '', string $environment = ''): void
    {
        $this->subscribe($subscriber->id(), $subscriber->eventTypes(), $connectionId, $environment);
        $this->handlers[$subscriber->id()] = $subscriber;
    }

    public function subscriber(string $consumerId): ?EventSubscriberInterface
    {
        return $this->handlers[$consumerId] ?? null;
    }

    /** @return list<string> consumer ids with a handler here; others are delivered elsewhere */
    public function handledConsumers(): array
    {
        $ids = array_map('strval', array_keys($this->handlers));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * Idempotent per consumer id; a repeated call replaces the earlier binding.
     *
     * @param string $consumerId durable id: package + connection + handler version, never a process id
     * @param list<string> $eventTypes event types, or self::ALL
     * @param string $environment the only `payload.environment` this consumer takes; '' means live,
     *        self::ALL takes every environment
     */
    public function subscribe(string $consumerId, array $eventTypes, string $connectionId = '', string $environment = ''): void
    {
        if ($consumerId === '' || strlen($consumerId) > 128) {
            throw new \InvalidArgumentException('A consumer id is 1 to 128 bytes.');
        }

        unset($this->handlers[$consumerId], $this->environments[$consumerId]);

        if ($environment !== '' && $environment !== self::LIVE) {
            $this->environments[$consumerId] = $environment;
        }

        $this->subscriptions[$consumerId] = [
            'connection_id' => $connectionId,
            'event_types' => array_values(array_unique($eventTypes)),
        ];
    }

    public function unsubscribe(string $consumerId): void
    {
        unset($this->subscriptions[$consumerId], $this->handlers[$consumerId], $this->environments[$consumerId]);
    }

    /** The environment the consumer takes; live unless it declared another, self::ALL for every one. */
    public function environment(string $consumerId): string
    {
        return $this->environments[$consumerId] ?? self::LIVE;
    }

    /** @return list<string> consumer ids in a stable order */
    public function consumersFor(IntegrationEvent $event): array
    {
        $environment = $event->payload['environment'] ?? null;

        return $this->consumersOf($event->event_type, $environment === null ? null : (string) $environment);
    }

    /**
     * The consumers an event of this type would reach, by the same rules as consumersFor().
     *
     * @param string|null $environment the event's `payload.environment`; null for an event without one
     * @return list<string> consumer ids in a stable order
     */
    public function consumersOf(string $eventType, ?string $environment): array
    {
        $ids = [];

        foreach ($this->subscriptions as $id => $subscription) {
            $types = $subscription['event_types'];

            $declared = $this->environment((string) $id);

            if ($environment !== null && $declared !== self::ALL && $environment !== $declared) {
                continue;
            }

            if (in_array(self::ALL, $types, true) || in_array($eventType, $types, true)) {
                $ids[] = (string) $id;
            }
        }

        sort($ids, SORT_STRING);

        return $ids;
    }

    /** @return list<string> every subscribed consumer id, handled here or not, in a stable order */
    public function consumers(): array
    {
        $ids = array_map('strval', array_keys($this->subscriptions));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** @return array{connection_id: string, event_types: list<string>}|null */
    public function get(string $consumerId): ?array
    {
        return $this->subscriptions[$consumerId] ?? null;
    }
}
