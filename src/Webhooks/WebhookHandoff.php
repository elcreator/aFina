<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/**
 * Seam between the durable receipt and the processing. The default runs it inline;
 * QueuedWebhookHandoff (`webhooks.handoff = queued`) runs it on the task queue and needs
 * `webhooks.store_body`, as the body must outlive the request.
 */
interface WebhookHandoff
{
    /**
     * @return string the receipt state this handoff left: `processed` or `quarantined` when settled, `received`
     *                while queued, `failed` when processing crashed (the intake then answers 503 so the sender retries)
     */
    public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): string;
}
