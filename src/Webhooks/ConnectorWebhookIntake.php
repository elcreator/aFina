<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * Generic connector webhook intake. Order: size limit, connection by public id, signature over the
 * raw body, replay window, environment binding, durable receipt, handoff. Only the last two happen
 * after authentication, and the 2xx answer is returned only once the receipt is written. A handoff
 * that leaves the receipt `failed` answers 503, so the sender redelivers and the redelivery retries it.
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
            return new WebhookResponse(400, ['error' => 'stale']);
        }

        $receipt = $this->receipts->record($connection->id(), $connection->provider(), $verified, $request->rawBody, $this->storeBody);

        if ($receipt['duplicate']) {
            if (!$verified->naturalKey && $receipt['body_hash'] !== 'sha256:' . hash('sha256', $request->rawBody)) {
                // Same event id, different bytes: never treated as a redelivery.
                return new WebhookResponse(409, ['error' => 'conflict']);
            }

            // A redelivery of something unprocessed or failed completes it; anything settled is just acknowledged.
            if (in_array($receipt['state'], ['received', 'failed'], true)
                && $this->handoff->handoff($receipt['id'], $connection, $verified, $request->rawBody) === 'failed') {
                return self::retryLater();
            }

            return new WebhookResponse(200, ['status' => 'duplicate']);
        }

        if ($this->handoff->handoff($receipt['id'], $connection, $verified, $request->rawBody) === 'failed') {
            return self::retryLater();
        }

        return new WebhookResponse(200, ['status' => 'accepted']);
    }

    private static function retryLater(): WebhookResponse
    {
        return new WebhookResponse(503, ['error' => 'processing_failed']);
    }
}
