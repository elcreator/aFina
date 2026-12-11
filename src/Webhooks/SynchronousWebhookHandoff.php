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
        $processor = $this->registry->processor($connection->provider());

        if (!$this->receipts->claim($receiptId)) {
            return $this->receipts->state($receiptId) ?? WebhookReceipts::PROCESSING;
        }

        if ($processor === null) {
            $this->receipts->mark($receiptId, WebhookReceipts::QUARANTINED, 'no_processor', [WebhookReceipts::PROCESSING]);

            return WebhookReceipts::QUARANTINED;
        }

        try {
            $processor->process($connection, $webhook, $rawBody);
            $this->receipts->mark($receiptId, WebhookReceipts::PROCESSED, null, [WebhookReceipts::PROCESSING]);

            return WebhookReceipts::PROCESSED;
        } catch (UnprocessableWebhookException $e) {
            $this->receipts->mark($receiptId, WebhookReceipts::QUARANTINED, $e->getMessage(), [WebhookReceipts::PROCESSING]);

            return WebhookReceipts::QUARANTINED;
        } catch (\Throwable $e) {
            $this->receipts->mark($receiptId, WebhookReceipts::FAILED, $e::class, [WebhookReceipts::PROCESSING]);

            return WebhookReceipts::FAILED;
        }
    }
}
