<?php

namespace Elcreator\aFina\Events;

use Elcreator\aFina\Delivery\EventSubscriberInterface;

/**
 * Durable consumers and the event types they take. The registrations present at
 * publish time decide the fan-out: each matching consumer gets its own delivery row.
 */
final class SubscriptionRegistry
{
    public const ALL = '*';

    /** @var array<string, array{connection_id: string, event_types: list<string>}> */
    private array $subscriptions = [];

    /** @var array<string, EventSubscriberInterface> handlers `afina:deliver` runs in this process */
    private array $handlers = [];

    /** Subscribes the handler under its own id and event types, so fan-out and delivery cannot drift apart. */
    public function register(EventSubscriberInterface $subscriber, string $connectionId = ''): void
    {
        $this->subscribe($subscriber->id(), $subscriber->eventTypes(), $connectionId);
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
     */
    public function subscribe(string $consumerId, array $eventTypes, string $connectionId = ''): void
    {
        if ($consumerId === '' || strlen($consumerId) > 128) {
            throw new \InvalidArgumentException('A consumer id is 1 to 128 bytes.');
        }

        unset($this->handlers[$consumerId]);
        $this->subscriptions[$consumerId] = [
            'connection_id' => $connectionId,
            'event_types' => array_values(array_unique($eventTypes)),
        ];
    }

    public function unsubscribe(string $consumerId): void
    {
        unset($this->subscriptions[$consumerId], $this->handlers[$consumerId]);
    }

    /** @return list<string> consumer ids in a stable order */
    public function consumersFor(IntegrationEvent $event): array
    {
        $ids = [];

        foreach ($this->subscriptions as $id => $subscription) {
            $types = $subscription['event_types'];

            if (in_array(self::ALL, $types, true) || in_array($event->event_type, $types, true)) {
                $ids[] = (string) $id;
            }
        }

        sort($ids, SORT_STRING);

        return $ids;
    }

    /** @return array{connection_id: string, event_types: list<string>}|null */
    public function get(string $consumerId): ?array
    {
        return $this->subscriptions[$consumerId] ?? null;
    }
}
