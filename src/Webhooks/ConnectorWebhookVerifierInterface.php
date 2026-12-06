<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

interface ConnectorWebhookVerifierInterface
{
    /**
     * Authenticates the raw body (never a re-encoded one) with this connection's own secret and
     * binds the result to its provider and environment.
     *
     * @throws WebhookRejectedException when the signature or binding does not hold
     */
    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook;
}
