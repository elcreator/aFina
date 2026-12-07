<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * Generic connector webhook intake. Order: size limit, connection by public id, signature over the
 * raw body, environment binding, replay window, durable receipt, handoff. Only the last two happen
 * after authentication, and the 2xx answer is returned only once the receipt is written. A handoff
 * that reports (ReportingWebhookHandoff) leaving the receipt `failed` answers 503, so the sender
 * redelivers and the redelivery retries it, even past the replay window: a stale delivery is
 * accepted only as a redelivery of an existing receipt.
 * Unknown connections, unusable states and unregistered providers all answer a bare 404.
 */
final class ConnectorWebhookIntake
{
    public function __construct(
        private ConnectionRepository $connections,
        private WebhookRegistry $registry,
        private WebhookReceipts $receipts,
        private WebhookHandoff $handoff,
        private int $maxBodyBytes = 262144,
        private int $replayToleranceSeconds = 300,
        private bool $storeBody = false,
    ) {
    }

    public function maxBodyBytes(): int
    {
        return $this->maxBodyBytes;
    }

    public function handle(string $publicId, WebhookRequest $request): WebhookResponse
    {
        if (strlen($request->rawBody) > $this->maxBodyBytes) {
            return new WebhookResponse(413, ['error' => 'payload_too_large']);
        }

        try {
            $connection = $this->connections->getByPublicId($publicId);
        } catch (ConnectionException) {
            return new WebhookResponse(404);
        }

        $verifier = $this->registry->verifier($connection->provider());

        if ($verifier === null || !in_array($connection->status(), ['active', 'degraded'], true)) {
            return new WebhookResponse(404);
        }

        try {
            $verified = $verifier->verify($request, $connection);
        } catch (WebhookRejectedException) {
            return new WebhookResponse(401, ['error' => 'invalid_signature']);
        } catch (\Throwable) {
            return new WebhookResponse(400, ['error' => 'bad_request']);
        }

        if ($verified->environment !== $connection->environment()) {
            return new WebhookResponse(401, ['error' => 'invalid_signature']);
        }

        if ($verified->signedAt !== null
            && abs($request->receivedAt->getTimestamp() - $verified->signedAt->getTimestamp()) > $this->replayToleranceSeconds) {
            // Outside the window only a redelivery of a receipt we already hold is let through, never a new event.
            $receipt = $this->receipts->existing($connection->id(), $verified, $request->rawBody);

            if ($receipt === null) {
                return new WebhookResponse(400, ['error' => 'stale']);
            }
        } else {
            $receipt = $this->receipts->record($connection->id(), $connection->provider(), $verified, $request->rawBody, $this->storeBody);
        }

        if ($receipt['duplicate']) {
            if (!$verified->naturalKey && $receipt['body_hash'] !== 'sha256:' . hash('sha256', $request->rawBody)) {
                // Same event id, different bytes: never treated as a redelivery.
                return new WebhookResponse(409, ['error' => 'conflict']);
            }

            // A redelivery of something unprocessed or failed completes it; anything settled is just acknowledged.
            if (in_array($receipt['state'], ['received', 'failed'], true)
                && $this->handOff($receipt['id'], $connection, $verified, $request->rawBody) === 'failed') {
                return self::retryLater();
            }

            return new WebhookResponse(200, ['status' => 'duplicate']);
        }

        if ($this->handOff($receipt['id'], $connection, $verified, $request->rawBody) === 'failed') {
            return self::retryLater();
        }

        return new WebhookResponse(200, ['status' => 'accepted']);
    }

    /** The state the handoff left, or null when it does not report one (answered 2xx, as before). */
    private function handOff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): ?string
    {
        if ($this->handoff instanceof ReportingWebhookHandoff) {
            return $this->handoff->handoffReporting($receiptId, $connection, $webhook, $rawBody);
        }

        $this->handoff->handoff($receiptId, $connection, $webhook, $rawBody);

        return null;
    }

    private static function retryLater(): WebhookResponse
    {
        return new WebhookResponse(503, ['error' => 'processing_failed']);
    }
}
