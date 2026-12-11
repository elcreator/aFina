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
 * `failed` and the job retries. A settled receipt is left alone, so reruns are harmless.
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

        if (!in_array($receipt->state, ['received', 'failed'], true)) {
            return JobOutcome::succeeded(['receipt' => $receipt->state]);
        }

        // The stored copy may be sanitised, so it is checked against its own hash; rows from before that column against body_hash.
        if ($receipt->body === null || 'sha256:' . hash('sha256', $receipt->body) !== ($receipt->stored_body_hash ?? $receipt->body_hash)) {
            $this->receipts->mark($receiptId, 'quarantined', 'body_unavailable');

            return JobOutcome::permanent('The receipt holds no intact body.',
                'Enable webhooks.store_body before switching to the queued handoff, and keep webhooks.body_retention_hours longer than the queue can stall.');
        }

        try {
            $connection = $this->connections->get((string) $receipt->connection_id);
        } catch (ConnectionException) {
            $this->receipts->mark($receiptId, 'quarantined', 'no_connection');

            return JobOutcome::succeeded(['receipt' => 'quarantined']);
        }

        $processor = $this->registry->processor($connection->provider());

        if ($processor === null) {
            $this->receipts->mark($receiptId, 'quarantined', 'no_processor');

            return JobOutcome::succeeded(['receipt' => 'quarantined']);
        }

        $signedAt = $request->payload['signed_at'] ?? null;
        $webhook = new VerifiedWebhook(
            (string) $receipt->environment,
            (string) $receipt->event_type,
            isset($request->payload['event_id']) ? (string) $request->payload['event_id'] : null,
            is_string($signedAt) ? new \DateTimeImmutable($signedAt) : null,
            (bool) ($request->payload['natural_key'] ?? false),
        );

        try {
            $processor->process($connection, $webhook, $receipt->body);
            $this->receipts->mark($receiptId, 'processed');
        } catch (UnprocessableWebhookException $e) {
            $this->receipts->mark($receiptId, 'quarantined', $e->getMessage());
        } catch (\Throwable $e) {
            $this->receipts->mark($receiptId, 'failed', $e::class);

            return JobOutcome::retry((new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage());
        }

        return JobOutcome::succeeded();
    }
}
