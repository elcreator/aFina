<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/**
 * Default handoff: processes inline, after the receipt is durable. An unprocessable event is
 * quarantined and answered 2xx. A crash leaves the receipt `failed` and is answered 503, as no
 * worker retries it: the sender's redelivery processes it again. The receipt is claimed first, so a concurrent
 * delivery of it is not processed twice: it reports `processing` and is answered 503 to come back later.
 */
final class SynchronousWebhookHandoff implements ReportingWebhookHandoff
{
    public function __construct(private WebhookRegistry $registry, private WebhookReceipts $receipts)
    {
    }

    public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $this->handoffReporting($receiptId, $connection, $webhook, $rawBody);
    }

    public function handoffReporting(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): string
    {
        $claim = $this->receipts->claim($receiptId);

        if ($claim === null) {
            return $this->receipts->state($receiptId) ?? WebhookReceipts::PROCESSING;
        }

        return $this->receipts->processClaimed($receiptId, $claim, $this->registry->processor($connection->provider()), $connection, $webhook, $rawBody)[0];
    }
}
