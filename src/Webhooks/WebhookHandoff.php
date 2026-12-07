<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/**
 * Seam between the durable receipt and the processing. The default runs it inline;
 * QueuedWebhookHandoff (`webhooks.handoff = queued`) runs it on the task queue and needs
 * `webhooks.store_body`, as the body must outlive the request. A handoff that does not also
 * implement ReportingWebhookHandoff is always answered 2xx.
 */
interface WebhookHandoff
{
    public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void;
}
