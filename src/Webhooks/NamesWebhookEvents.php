<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * Optional for whatever verifies a service's webhooks (a payment provider class or a connector's
 * {@see ConnectorWebhookVerifierInterface}): the events the owner subscribes the webhook to at the service.
 * The connection page lists them below the address to enter there.
 */
interface NamesWebhookEvents
{
    /**
     * The service's own event names, such as `invoice.paid`; build them from the constant the code handles. They may
     * depend on the connection's settings. Runs when the page is shown: never call the service here.
     *
     * @return list<string>
     */
    public function webhookEvents(ConnectionInterface $connection): array;
}
