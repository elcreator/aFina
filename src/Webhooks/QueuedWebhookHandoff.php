<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\PrincipalReference;
use Elcreator\aFina\Jobs\TaskQueue;

/**
 * Hands a verified webhook to the task queue; WebhookJobHandler processes it on `afina:jobs:drain`.
 * The job carries the receipt id and what the verifier vouched for, and reads the body from the
 * receipt, so it needs `webhooks.store_body`. Without it this refuses to be built (fail closed).
 * Redeliveries of a receipt still `received` or `failed` fold into its one active job, or start a new
 * one once that job is dead. The sender is answered 2xx: the queue owns the retries.
 */
final class QueuedWebhookHandoff implements ReportingWebhookHandoff
{
    public function __construct(private TaskQueue $queue, bool $storeBody)
    {
        if (!$storeBody) {
            throw new \LogicException('The queued webhook handoff needs cms.settings.aFina.webhooks.store_body = true: the job reads the body from the receipt. Enable it or use the synchronous handoff.');
        }
    }

    public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $this->handoffReporting($receiptId, $connection, $webhook, $rawBody);
    }

    public function handoffReporting(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): string
    {
        $this->queue->enqueue(new JobRequest(
            WebhookJobHandler::TYPE,
            1,
            [
                'receipt_id' => $receiptId,
                'event_id' => $webhook->eventId,
                'signed_at' => $webhook->signedAt?->format(DATE_RFC3339_EXTENDED),
                'natural_key' => $webhook->naturalKey,
            ],
            new ExecutionContext('webhook', $connection->id(), $connection->environment()),
            'receipt:' . $receiptId,
            principal: PrincipalReference::system('webhook'),
        ));

        // Queued, whatever the stored state: a `failed` receipt with a retry pending must not answer 503.
        return WebhookReceipts::RECEIVED;
    }
}
