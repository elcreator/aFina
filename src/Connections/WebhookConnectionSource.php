<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Webhooks\WebhookEndpoint;

/**
 * A {@see ConnectionSource} whose connections receive webhooks on a route of its own. Optional: a provider registered
 * with `Webhooks\WebhookRegistry` needs none, aFina knows its route.
 */
interface WebhookConnectionSource extends ConnectionSource
{
    /** Null when the connection's provider takes no webhooks. Computed from what is stored: never call the service here. */
    public function webhookEndpoint(Connection $connection): ?WebhookEndpoint;
}
