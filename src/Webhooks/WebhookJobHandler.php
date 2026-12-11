<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;

/**
 * Processes a webhook queued by QueuedWebhookHandoff, with the outcomes of the synchronous
 * handoff: no processor or an unprocessable event quarantines the receipt; a crash marks it
 * `failed` and the job retries. A missing body leaves it `failed` for a redelivery to restore. A settled receipt is left alone, so reruns are harmless.
 * The receipt is claimed first; one another run still holds is retried later.
 */
final class WebhookJobHandler implements JobHandlerInterface
{
    public const TYPE = 'afina.webhook';

    public function __construct(
        private WebhookRegistry $registry,
        private WebhookReceipts $receipts,
        private ConnectionRepository $connections,
    ) {
    }

    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        $receiptId = (string) ($request->payload['receipt_id'] ?? '');
        $receipt = $receiptId === '' ? null : $this->receipts->find($receiptId);

        if ($receipt === null) {
            return JobOutcome::permanent("Webhook receipt {$receiptId} is missing.");
        }

        if (in_array($receipt->state, [WebhookReceipts::PROCESSED, WebhookReceipts::QUARANTINED], true)) {
            return JobOutcome::succeeded(['receipt' => $receipt->state]);
        }

        $claim = $this->receipts->claim($receiptId);

        if ($claim === null) {
            $held = $this->receipts->find($receiptId);

            // Waiting out another claim spends no attempt, so the last one cannot die before that claim expires.
            return $held?->state === WebhookReceipts::PROCESSING
                ? JobOutcome::deferred("Webhook receipt {$receiptId} is being processed by another run.", WebhookReceipts::claimExpiresIn($held))
                : JobOutcome::succeeded(['receipt' => $held?->state]);
        }

        if ($receipt->body_hash === WebhookReceipts::erasedHash($receiptId)) {
            $this->receipts->mark($receiptId, WebhookReceipts::QUARANTINED, 'erased', $claim);

            return JobOutcome::succeeded(['receipt' => WebhookReceipts::QUARANTINED]);
        }

        if ($receipt->body === null) {
            // Left `failed`, not settled: a redelivery stores the body again and queues the receipt anew.
            $this->receipts->mark($receiptId, WebhookReceipts::FAILED, 'body_unavailable', $claim);

            return JobOutcome::permanent('The receipt holds no body.',
                'Enable webhooks.store_body before switching to the queued handoff, and keep webhooks.body_retention_hours longer than the queue can stall; a redelivery by the sender runs it again.');
        }

        // The stored copy may be sanitised, so it is checked against its own hash; rows from before that column against body_hash.
        if ('sha256:' . hash('sha256', $receipt->body) !== ($receipt->stored_body_hash ?? $receipt->body_hash)) {
            $this->receipts->mark($receiptId, WebhookReceipts::QUARANTINED, 'body_mismatch', $claim);

            return JobOutcome::permanent('The receipt holds no intact body.', 'The stored body does not match its hash; check what changed the row.');
        }

        try {
            $connection = $this->connections->get((string) $receipt->connection_id);
        } catch (ConnectionException) {
            $this->receipts->mark($receiptId, WebhookReceipts::QUARANTINED, 'no_connection', $claim);

            return JobOutcome::succeeded(['receipt' => WebhookReceipts::QUARANTINED]);
        }

        $signedAt = $request->payload['signed_at'] ?? null;
        $webhook = new VerifiedWebhook(
            (string) $receipt->environment,
            (string) $receipt->event_type,
            isset($request->payload['event_id']) ? (string) $request->payload['event_id'] : null,
            is_string($signedAt) ? new \DateTimeImmutable($signedAt) : null,
            (bool) ($request->payload['natural_key'] ?? false),
        );

        $processor = $this->registry->processor($connection->provider());
        [$state, $error] = $this->receipts->processClaimed($receiptId, $claim, $processor, $connection, $webhook, $receipt->body);

        if ($error !== null) {
            return JobOutcome::retry((new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage());
        }

        return JobOutcome::succeeded($processor === null ? ['receipt' => WebhookReceipts::QUARANTINED] : null);
    }
}
