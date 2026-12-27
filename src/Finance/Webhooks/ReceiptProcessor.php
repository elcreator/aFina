<?php

namespace Elcreator\aFina\Finance\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\BestEffortLog;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\ReceiptTimes;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Settles stored webhook receipts: lease, normalize, apply facts and mark done
 * in one transaction. The done write is fenced on the lease token, so a worker
 * that lost its lease rolls back instead of applying facts twice. Receipt
 * deduplication (provider event id) and fact deduplication (provider fact id)
 * are independent, so provider retries and worker retries never double a fact.
 * Subscription states the notification reports are applied in the same transaction (SubscriptionStates).
 *
 * A receipt that cannot be applied safely, or that ran out of attempts, goes into quarantine: it waits for an
 * operator (ReceiptQuarantine: replay or dismiss) and `afina.FinanceReceiptQuarantined` is fired once.
 */
final class ReceiptProcessor
{
    public const RECEIVED = 'received';
    public const PROCESSING = 'processing';
    public const DONE = 'done';
    public const RETRY = 'retry';
    public const QUARANTINED = 'quarantined';
    /** Closed by an operator without processing; the receipt and its payload stay. */
    public const DISMISSED = 'dismissed';

    public const TABLE = 'afina_finance_webhook_receipts';
    /** The columns of a receipt nobody processes; noLease() where the receipt may never have been claimed. */
    private const NO_LEASE = ['lease_token' => null, 'lease_until' => null, 'lease_until_ts' => null];
    private const MAX_ATTEMPTS = 10;

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentJournal $journal,
        private Crypt $crypt,
        private int $leaseSeconds = 120,
        private ?SubscriptionStates $subscriptions = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Processes at most $limit due receipts in id order; returns how many were claimed. */
    public function processDue(int $limit = 50): int
    {
        $now = Carbon::now();
        $claimed = 0;
        $after = 0;

        // A receipt that cannot be claimed after all does not count, so it never holds up the later ones.
        while ($claimed < $limit && ($ids = self::due($now, $after, $limit - $claimed)) !== []) {
            foreach ($ids as $id) {
                $claimed += $this->process($id) === null ? 0 : 1;
                $after = $id;
            }
        }

        return $claimed;
    }

    /** @return list<int> receipts after an id that may be due; claim() decides */
    private static function due(Carbon $now, int $after, int $limit): array
    {
        return DB::table(self::TABLE)
            ->where('id', '>', $after)
            ->where(static fn ($q) => $q
                ->where(static fn ($q) => $q->whereIn('status', [self::RECEIVED, self::RETRY])->where('next_at', '<=', $now))
                ->orWhere(static fn ($q) => $q->where('status', self::PROCESSING)
                    ->where(static fn ($q) => EventTime::maybePassed($q, 'lease_until', $now))))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    /** @return string|null the status this call left, or null if the receipt was not claimable */
    public function process(int $id): ?string
    {
        $token = $this->claim($id);

        if ($token === null) {
            return null;
        }

        $receipt = DB::table(self::TABLE)->where('id', $id)->first();

        try {
            $connection = $this->connections->get($receipt->connection_id);
            $provider = $this->providers->webhookProvider($connection->provider());

            if ($provider === null) {
                // Uninstalled provider package: the receipt waits, its row is kept.
                return $this->retry($id, $token, (int) $receipt->attempts, 'provider_unavailable');
            }

            $notification = VerifiedNotification::fromArray(json_decode(
                $this->crypt->decrypt($receipt->payload, WebhookReceiver::context($receipt->connection_id, $receipt->provider_event_id)),
                true,
                512,
                JSON_THROW_ON_ERROR,
            ));
            self::checkBinding($connection, $notification);
            $normalized = $provider->normalize($notification);

            return DB::transaction(function () use ($id, $token, $connection, $normalized) {
                if (count($normalized->facts) > 1) {
                    $this->journal->lockOrders($connection, $normalized->facts);
                }

                foreach ($normalized->facts as $fact) {
                    $this->journal->apply($connection, $fact, 'finance-receipt:' . $id);
                }

                foreach ($normalized->subscriptions as $state) {
                    $this->subscriptions()->apply($connection, $state->withOrigin(SubscriptionState::ORIGIN_WEBHOOK), 'finance-receipt:' . $id);
                }

                if (!$this->settle($id, $token, self::DONE)) {
                    throw new LeaseLostException("Receipt {$id} lease lost.");
                }

                return self::DONE;
            }, 3); // retried on a deadlock, e.g. two captures of one invoice or remote payment id
        } catch (QuarantineException $e) {
            return $this->settle($id, $token, self::QUARANTINED, $e->reason) ? self::quarantined($receipt, $e->reason) : null;
        } catch (LeaseLostException) {
            return null;
        } catch (\Throwable $e) {
            BestEffortLog::warning($this->logger, 'aFina could not process a finance webhook receipt; it is retried.', ['receipt_id' => $id, 'exception' => $e::class]);

            return $this->retry($id, $token, (int) $receipt->attempts, 'processing_failed');
        }
    }

    /**
     * Intake compares the account only once it is bound; a receipt that waited for the binding is compared here,
     * with the real key, and nothing is applied while the key is still provisional.
     *
     * @throws QuarantineException
     */
    private static function checkBinding(Connection $connection, VerifiedNotification $notification): void
    {
        if ($connection->accountKeyProvisional()) {
            throw new QuarantineException(PrebindReceipts::AWAITING);
        }

        if ($notification->environment !== $connection->environment()
            || ($notification->accountKey !== '' && $notification->accountKey !== $connection->accountKey())) {
            throw new QuarantineException('binding_mismatch');
        }
    }

    private function subscriptions(): SubscriptionStates
    {
        return $this->subscriptions ??= Container::getInstance()->make(SubscriptionStates::class);
    }

    private function retry(int $id, string $token, int $attempts, string $code): ?string
    {
        $status = $attempts >= self::MAX_ATTEMPTS ? self::QUARANTINED : self::RETRY;

        if (!$this->settle($id, $token, $status, $code, min(3600, 30 * 2 ** max(0, $attempts - 1)))) {
            return null;
        }

        return $status === self::QUARANTINED ? self::quarantined(DB::table(self::TABLE)->where('id', $id)->first(), $code) : $status;
    }

    /** Tells listeners about a receipt that just went into quarantine; returns QUARANTINED. */
    public static function quarantined(object $receipt, string $code): string
    {
        SoftEvents::financeReceiptQuarantined((int) $receipt->id, (string) $receipt->connection_id, (string) $receipt->provider,
            (string) $receipt->environment, (string) $receipt->event_type, $code);

        return self::QUARANTINED;
    }

    private function claim(int $id): ?string
    {
        $now = Carbon::now();
        $token = Str::random(40);
        $seen = DB::table(self::TABLE)->where('id', $id)->first(['status', 'lease_token', 'lease_until', 'lease_until_ts']);

        if ($seen === null || !self::claimable($seen, $now)) {
            return null;
        }

        // Only the row as it was seen: every claim leaves another token.
        $claimed = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('status', $seen->status)
            ->where(static fn ($q) => $seen->lease_token === null ? $q->whereNull('lease_token') : $q->where('lease_token', $seen->lease_token))
            ->update([
                'status' => self::PROCESSING,
                'lease_token' => $token,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => $now,
            ] + EventTime::columns('lease_until', $now->copy()->addSeconds($this->leaseSeconds), EventTime::LATER));

        return $claimed === 1 ? $token : null;
    }

    private static function claimable(object $receipt, Carbon $now): bool
    {
        if ($receipt->status !== self::PROCESSING) {
            return in_array($receipt->status, [self::RECEIVED, self::RETRY], true);
        }

        $until = EventTime::read($receipt, 'lease_until', EventTime::LATER);

        return $until === null || $until < $now;
    }

    /**
     * The columns that end a lease, without the seconds while their migration has not run: receipts are stored and
     * quarantined then too.
     *
     * @return array<string, null>
     */
    public static function noLease(): array
    {
        return DB::getSchemaBuilder()->hasColumn(self::TABLE, 'lease_until_ts') ? self::NO_LEASE : array_diff_key(self::NO_LEASE, ['lease_until_ts' => null]);
    }

    private function settle(int $id, string $token, string $status, ?string $error = null, int $retryIn = 0): bool
    {
        $now = Carbon::now();

        return DB::table(self::TABLE)
            ->where('id', $id)
            ->where('status', self::PROCESSING)
            ->where('lease_token', $token)
            ->update([
                'status' => $status,
                'last_error_code' => $error,
                'next_at' => $status === self::RETRY ? $now->copy()->addSeconds($retryIn) : null,
                'updated_at' => $now,
            ] + self::NO_LEASE + ($status === self::QUARANTINED ? ReceiptTimes::at('quarantined_at', $now) : [])) === 1;
    }
}
