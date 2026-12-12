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
     * @throws MalformedWebhookException when the body cannot be read (answered 400; anything else thrown answers 503)
     */
    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook;
}
