<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/**
 * Default handoff: processes inline, after the receipt is durable. Failures never reach the sender
 * as errors: the receipt already holds the delivery, so an authentic event is answered 2xx and is
 * either quarantined (unprocessable) or left `failed` for a retry.
 */
final class SynchronousWebhookHandoff implements WebhookHandoff
{
    public function __construct(private WebhookRegistry $registry, private WebhookReceipts $receipts)
    {
    }

    public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $processor = $this->registry->processor($connection->provider());

        if ($processor === null) {
            $this->receipts->mark($receiptId, 'quarantined', 'no_processor');

            return;
        }

        try {
            $processor->process($connection, $webhook, $rawBody);
            $this->receipts->mark($receiptId, 'processed');
        } catch (UnprocessableWebhookException $e) {
            $this->receipts->mark($receiptId, 'quarantined', $e->getMessage());
        } catch (\Throwable $e) {
            $this->receipts->mark($receiptId, 'failed', $e::class);
        }
    }
}
