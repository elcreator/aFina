<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/**
 * Seam between the durable receipt and the processing. The default runs it inline; the TaskQueue
 * card replaces it with a queued implementation (which then needs `webhooks.store_body`, as the body
 * must outlive the request).
 */
interface WebhookHandoff
{
    public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void;
}
