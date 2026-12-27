<?php

namespace Elcreator\aFina\Finance\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Support\ReceiptTimes;
use Elcreator\aFina\Finance\BestEffortLog;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Finance payment webhook intake, separate from the kernel connector webhooks.
 *
 * The route token selects a connection; it is not authentication. The provider
 * verifies the exact raw body, then the verified notification is stored as a
 * durable receipt and committed before success is acknowledged. Anything that
 * fails verification is rejected with no durable effect; a storage failure
 * answers with a retryable status so the provider sends it again.
 */
final class WebhookReceiver
{
    public const MAX_BODY_BYTES = 262144;

    /** The route's URI template, as `afina.WebhookRejected` names it. */
    public const ROUTE = 'afina/finance/webhooks/{connection}';

    /** Encrypted payload has to fit comfortably in the receipt row. */
    private const MAX_NOTIFICATION_BYTES = 65536;

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private Crypt $crypt,
        private ReceiptProcessor $processor,
        private bool $processInline = true,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @param string|null $clientIp the route passes `request()->ip()`; it reaches the provider only, never the receipt
     */
    public function receive(string $publicId, string $rawBody, array $headers, ?string $clientIp = null): WebhookResponse
    {
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return self::rejected(new WebhookResponse(413, 'too_large'), null, $publicId, 'too_large');
        }

        try {
            $connection = $this->connections->getByPublicId($publicId);
        } catch (ConnectionException) {
            return self::rejected(new WebhookResponse(404, 'not_found'), null, $publicId, 'unknown_connection');
        }

        $provider = $connection->status() === 'disabled' ? null : $this->providers->webhookProvider($connection->provider());

        if ($provider === null) {
            return self::rejected(new WebhookResponse(404, 'not_found'), $connection->provider(), $publicId, 'unknown_connection');
        }

        $request = new WebhookRequest(
            $connection,
            $rawBody,
            self::headers($headers),
            Carbon::now()->toDateTimeImmutable(),
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            $clientIp === '' ? null : $clientIp,
        );

        try {
            $notification = $provider->verify($request);
        } catch (WebhookVerificationException) {
            // A stale signed timestamp fails here too: providers do not tell it apart from a bad signature.
            return self::rejected(new WebhookResponse(401, 'unverified'), $connection->provider(), $publicId, 'signature');
        } catch (\Throwable $e) {
            // Could not check (e.g. the secret was unreadable): not a rejection, so the provider retries.
            BestEffortLog::warning($this->logger, 'aFina could not verify a finance webhook; the provider is asked to retry.',
                ['connection_id' => $connection->id(), 'exception' => $e::class]);

            return new WebhookResponse(503, 'retry_later');
        }

        if (!hash_equals(VerifiedNotification::hashBody($rawBody), $notification->bodyHash)) {
            return self::rejected(new WebhookResponse(401, 'unverified'), $connection->provider(), $publicId, 'signature');
        }

        try {
            [$receiptId, $outcome] = $this->store($connection, $notification);
        } catch (\Throwable $e) {
            BestEffortLog::warning($this->logger, 'aFina could not store a verified finance webhook; the provider is asked to retry.',
                ['connection_id' => $connection->id(), 'exception' => $e::class]);

            return new WebhookResponse(503, 'retry_later');
        }

        if ($outcome === ReceiptProcessor::RECEIVED && $this->processInline) {
            // TODO(K09): hand the receipt to the TaskQueue instead of processing in the request.
            try {
                $this->processor->process($receiptId);
            } catch (\Throwable) {
                // The receipt is durable; the receipts worker picks it up again.
            }
        }

        return new WebhookResponse(200, $outcome === ReceiptProcessor::RECEIVED ? 'accepted' : $outcome);
    }

    private static function rejected(WebhookResponse $response, ?string $provider, string $publicId, string $reason): WebhookResponse
    {
        SoftEvents::webhookRejected(self::ROUTE, $provider, $publicId, $reason);

        return $response;
    }

    /** @return array{int, string} receipt id and received|duplicate|quarantined */
    private function store(Connection $connection, VerifiedNotification $notification): array
    {
        $plain = json_encode($notification->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        if (strlen($plain) > self::MAX_NOTIFICATION_BYTES) {
            throw new FinanceException('The verified notification is too large to retain.');
        }

        $key = [];
        $insert = function (Connection $connection) use ($notification, $plain, &$key): array {
            // Verified, but not for this binding: kept for inspection, never applied. Before the account is bound the
            // receipt waits unprocessed (PrebindReceipts), so nothing is recorded under a provisional key; its account
            // is checked against the real key when it is processed after the binding.
            $code = match (true) {
                $notification->environment !== $connection->environment() => 'binding_mismatch',
                $connection->accountKeyProvisional() => PrebindReceipts::AWAITING,
                $notification->accountKey !== '' && $notification->accountKey !== $connection->accountKey() => 'binding_mismatch',
                default => null,
            };
            $now = Carbon::now();
            $key = [
                'provider' => $connection->provider(),
                'account_key' => $connection->accountKey(),
                'environment' => $connection->environment(),
                'provider_event_id' => $notification->providerEventId,
            ];

            $id = DB::table('afina_finance_webhook_receipts')->insertGetId($key + [
                'connection_id' => $connection->id(),
                'event_type' => mb_strcut($notification->eventType, 0, 128, 'UTF-8'),
                'body_hash' => $notification->bodyHash,
                'payload' => $this->crypt->encrypt($plain, self::context($connection->id(), $notification->providerEventId)),
                'verified_at' => $now,
                'status' => $code !== null ? ReceiptProcessor::QUARANTINED : ReceiptProcessor::RECEIVED,
                'last_error_code' => $code,
                'attempts' => 0,
                'next_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ] + ReceiptTimes::arrival($now) + ReceiptTimes::at('quarantined_at', $code !== null ? $now : null));

            return [(int) $id, $code];
        };

        try {
            // The key may be bound since the connection was loaded: read it again under the lock the binding holds,
            // so the receipt is never left under the provisional key after its rows moved. A bound key never changes.
            [$id, $code] = $connection->accountKeyProvisional()
                ? $this->connections->withLock($connection->id(), $insert)
                : $insert($connection);
        } catch (UniqueConstraintViolationException) {
            return $this->repeated($key, $notification->bodyHash);
        }

        if ($code === PrebindReceipts::AWAITING) {
            // A wait, not a problem yet: no alert until it times out.
            return [$id, ReceiptProcessor::QUARANTINED];
        }

        if ($code !== null) {
            return [$id, ReceiptProcessor::quarantined((object) (['id' => $id, 'connection_id' => $connection->id(),
                'event_type' => mb_strcut($notification->eventType, 0, 128, 'UTF-8')] + $key), $code)];
        }

        return [$id, ReceiptProcessor::RECEIVED];
    }

    /**
     * A provider retry of a stored event: no new work. The same event id with a
     * different body is quarantined; a settled receipt keeps its status and is flagged,
     * and one an operator dismissed stays as it is.
     *
     * @return array{int, string}
     */
    private function repeated(array $key, string $bodyHash): array
    {
        $table = static fn () => DB::table('afina_finance_webhook_receipts');
        $existing = $table()->where($key)->first();

        if (hash_equals($existing->body_hash, $bodyHash)) {
            return [(int) $existing->id, 'duplicate'];
        }

        $now = Carbon::now();
        $flag = ['last_error_code' => 'body_hash_mismatch', 'updated_at' => $now];
        $settled = [ReceiptProcessor::DONE, ReceiptProcessor::DISMISSED, ReceiptProcessor::QUARANTINED];
        // Only a receipt still waiting moves into quarantine, and only that move tells listeners.
        $moved = $table()->where('id', $existing->id)->whereNotIn('status', $settled)
            ->update($flag + ReceiptProcessor::noLease() + ['status' => ReceiptProcessor::QUARANTINED] + ReceiptTimes::at('quarantined_at', $now));
        // A receipt waiting for the account binding was never announced: this is its move into quarantine.
        $moved = $moved ?: $table()->where('id', $existing->id)->where('status', ReceiptProcessor::QUARANTINED)
            ->where('last_error_code', PrebindReceipts::AWAITING)->update($flag + ReceiptTimes::at('quarantined_at', $now));

        if ($moved === 1) {
            ReceiptProcessor::quarantined($existing, 'body_hash_mismatch');
        } else {
            // A code that forbids a replay (ReceiptQuarantine::NOT_REPLAYABLE) is never overwritten.
            $table()->where('id', $existing->id)->whereIn('status', [ReceiptProcessor::DONE, ReceiptProcessor::QUARANTINED])
                ->where(static fn ($q) => $q->whereNull('last_error_code')->orWhereNotIn('last_error_code', ReceiptQuarantine::NOT_REPLAYABLE))
                ->update($flag);
        }

        return [(int) $existing->id, ReceiptProcessor::QUARANTINED];
    }

    public static function context(string $connectionId, string $providerEventId): string
    {
        return 'finance-receipt:' . $connectionId . ':' . $providerEventId;
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string>
     */
    private static function headers(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
        }

        return $normalized;
    }
}
