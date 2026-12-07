<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/**
 * Default handoff: processes inline, after the receipt is durable. An unprocessable event is
 * quarantined and answered 2xx. A crash leaves the receipt `failed` and is answered 503, as no
 * worker retries it: the sender's redelivery processes it again.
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

        if ($processor === null) {
            $this->receipts->mark($receiptId, 'quarantined', 'no_processor');

            return 'quarantined';
        }

        try {
            $processor->process($connection, $webhook, $rawBody);
            $this->receipts->mark($receiptId, 'processed');

            return 'processed';
        } catch (UnprocessableWebhookException $e) {
            $this->receipts->mark($receiptId, 'quarantined', $e->getMessage());

            return 'quarantined';
        } catch (\Throwable $e) {
            $this->receipts->mark($receiptId, 'failed', $e::class);

            return 'failed';
        }
    }
}
