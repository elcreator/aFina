<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\ConnectionInterface;

/** Where the webhooks of a connection arrive on this site, and the events its service should send there. */
final readonly class WebhookEndpoint
{
    public const MAX_EVENTS = 200;

    /**
     * @param string $route a URI template whose one `{…}` parameter is the connection's public id
     * @param list<string> $events empty when the package names none
     */
    public function __construct(public string $route, public array $events = [])
    {
    }

    /** With the events $handler names (NamesWebhookEvents), cleaned; a handler that fails names none, the address still holds. */
    public static function of(string $route, ?object $handler, ConnectionInterface $connection): self
    {
        try {
            $named = $handler instanceof NamesWebhookEvents ? $handler->webhookEvents($connection) : [];
        } catch (\Throwable) {
            $named = [];
        }

        $events = [];

        foreach ($named as $event) {
            if (is_string($event) && preg_match('/^[\x21-\x7e](?:[\x20-\x7e]{0,198}[\x21-\x7e])?$/D', $event) === 1 && !in_array($event, $events, true)) {
                $events[] = $event;
            }
        }

        return new self($route, array_slice($events, 0, self::MAX_EVENTS));
    }
}
