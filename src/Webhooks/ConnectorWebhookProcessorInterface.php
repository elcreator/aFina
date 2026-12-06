<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

interface ConnectorWebhookProcessorInterface
{
    /**
     * Turns a verified delivery into facts (typically via CanonicalFactRegistry). Must be idempotent:
     * a handoff may run again after a crash.
     *
     * @throws UnprocessableWebhookException for an authentic event that cannot be processed
     */
    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void;
}
