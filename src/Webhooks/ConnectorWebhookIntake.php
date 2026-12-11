<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Hooks\SoftEvents;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Generic connector webhook intake. Order: size limit, connection by public id, signature over the
 * raw body, environment binding, replay window, durable receipt, handoff. Only the last two happen
 * after authentication, and the 2xx answer is returned only once the receipt is written. A handoff
 * that reports (ReportingWebhookHandoff) leaving the receipt `failed`, or finding it `processing` by another
 * delivery, answers 503, so the sender redelivers and the redelivery retries it, even past the replay window: a stale delivery is
 * accepted only as a redelivery of an existing receipt.
 * Unknown connections, unusable states and unregistered providers all answer a bare 404. A body the verifier reports
 * as malformed answers 400; any other verifier crash is logged (provider and exception class only) and answers 503.
 * Size, connection, signature and replay refusals also fire `afina.WebhookRejected` (no body, no headers).
 */
final class ConnectorWebhookIntake
{
    /** The route's URI template, as `afina.WebhookRejected` names it. */
    public const ROUTE = 'afina/webhooks/{publicId}';

    public function __construct(
        private ConnectionRepository $connections,
        private WebhookRegistry $registry,
        private WebhookReceipts $receipts,
        private WebhookHandoff $handoff,
        private int $maxBodyBytes = 262144,
        private int $replayToleranceSeconds = 300,
        private bool $storeBody = false,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function maxBodyBytes(): int
    {
        return $this->maxBodyBytes;
    }

    public function handle(string $publicId, WebhookRequest $request): WebhookResponse
    {
        if (strlen($request->rawBody) > $this->maxBodyBytes) {
            return $this->tooLarge($publicId);
        }

        try {
            $connection = $this->connections->getByPublicId($publicId);
        } catch (ConnectionException) {
            return self::rejected(new WebhookResponse(404), null, $publicId, 'unknown_connection');
        }

        $verifier = $this->registry->verifier($connection->provider());

        if ($verifier === null || !in_array($connection->status(), ['active', 'degraded'], true)) {
            return self::rejected(new WebhookResponse(404), $connection->provider(), $publicId, 'unknown_connection');
        }

        try {
            $verified = $verifier->verify($request, $connection);
        } catch (WebhookRejectedException) {
            return self::rejected(new WebhookResponse(401, ['error' => 'invalid_signature']), $connection->provider(), $publicId, 'signature');
        } catch (MalformedWebhookException) {
            return new WebhookResponse(400, ['error' => 'bad_request']);
        } catch (\Throwable $e) {
            // The message may quote the payload, so only the class is logged.
            $this->logger->error('aFina webhook verification crashed.', ['provider' => $connection->provider(), 'exception' => $e::class]);

            return new WebhookResponse(503, ['error' => 'verification_failed']);
        }

        if ($verified->environment !== $connection->environment()) {
            return self::rejected(new WebhookResponse(401, ['error' => 'invalid_signature']), $connection->provider(), $publicId, 'signature');
        }

        if ($verified->signedAt !== null
            && abs($request->receivedAt->getTimestamp() - $verified->signedAt->getTimestamp()) > $this->replayToleranceSeconds) {
            // Outside the window only a redelivery of a receipt we already hold is let through, never a new event.
            $receipt = $this->receipts->existing($connection->id(), $verified, $request->rawBody);

            if ($receipt === null) {
                return self::rejected(new WebhookResponse(400, ['error' => 'stale']), $connection->provider(), $publicId, 'replay');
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
            // One still `processing` goes to the handoff too, which reclaims it only once its claim has expired.
            // The erasure check covers it as well; restoring a body would refresh its claim, so that is left out.
            $unsettled = in_array($receipt['state'], WebhookReceipts::UNSETTLED, true);

            if (($unsettled || $receipt['state'] === WebhookReceipts::PROCESSING)
                && !$this->receipts->settleIfErased($receipt['id'], $connection->id(), $receipt['body_hash'], $request->rawBody)) {
                if ($unsettled && $this->storeBody) {
                    $this->receipts->restoreBody($receipt['id'], $verified, $request->rawBody);
                }

                if (self::unfinished($this->handOff($receipt['id'], $connection, $verified, $request->rawBody))) {
                    return self::retryLater();
                }
            }

            return new WebhookResponse(200, ['status' => 'duplicate']);
        }

        if (self::unfinished($this->handOff($receipt['id'], $connection, $verified, $request->rawBody))) {
            return self::retryLater();
        }

        return new WebhookResponse(200, ['status' => 'accepted']);
    }

    /** 413 for a body over the limit, also when the controller refuses it by its declared length. */
    public function tooLarge(string $publicId): WebhookResponse
    {
        return self::rejected(new WebhookResponse(413, ['error' => 'payload_too_large']), null, $publicId, 'too_large');
    }

    private static function rejected(WebhookResponse $response, ?string $provider, string $publicId, string $reason): WebhookResponse
    {
        SoftEvents::webhookRejected(self::ROUTE, $provider, $publicId, $reason);

        return $response;
    }

    /** The state the handoff left, or null when it does not report one (answered 2xx, as before). */
    private function handOff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): ?string
    {
        // Inline and queued processors see the same bytes: the verifier's sanitised body when it gives one.
        $rawBody = WebhookReceipts::storedBody($webhook, $rawBody);

        if ($this->handoff instanceof ReportingWebhookHandoff) {
            return $this->handoff->handoffReporting($receiptId, $connection, $webhook, $rawBody);
        }

        $this->handoff->handoff($receiptId, $connection, $webhook, $rawBody);

        return null;
    }

    /** A handoff that crashed, or found the receipt claimed by another delivery still processing it. */
    private static function unfinished(?string $state): bool
    {
        return $state === WebhookReceipts::FAILED || $state === WebhookReceipts::PROCESSING;
    }

    private static function retryLater(): WebhookResponse
    {
        return new WebhookResponse(503, ['error' => 'processing_failed']);
    }
}
