<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\BestEffortLog;
use Elcreator\aFina\Finance\Contracts\ReportsRefunds;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\RefundScanRequest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\ProviderRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Asks providers with ReportsRefunds which refunds their captured payments have and applies them through the
 * PaymentJournal, so a refund whose notification was lost is recorded, and one reported both ways is recorded once.
 * A payment is asked from $firstAfterHours after a capture until $days after its last one; a scan that found nothing
 * new waits 1 day, then 2, 4 and so on up to $maxDays. The provider is called outside any transaction.
 */
final class RefundReconciliation
{
    private const KINDS = [FactKind::REFUND, FactKind::REFUND_PENDING, FactKind::REFUND_FAILED];

    private LoggerInterface $logger;

    /** @param int $days 0 turns the scan off */
    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentJournal $journal,
        private int $days = 30,
        private int $firstAfterHours = 24,
        private int $maxDays = 3,
        ?LoggerInterface $logger = null,
    ) {
        $this->days = max(0, $days);
        $this->firstAfterHours = max(0, $firstAfterHours);
        $this->maxDays = max(1, $maxDays);
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Asks about at most $limit due payments: those never asked first, then those due longest.
     *
     * @return int refunds recorded or changed
     */
    public function scan(int $limit = 50): int
    {
        $providers = array_values(array_filter(
            array_map(static fn ($manifest) => $manifest->id, $this->providers->all()),
            fn (string $id) => $this->provider($id) !== null,
        ));

        if ($this->days === 0 || $providers === [] || $limit < 1) {
            return 0;
        }

        $now = Carbon::now();
        $since = $now->copy()->subDays($this->days);
        $rows = DB::table('afina_payments')
            ->whereIn('status', [PaymentStatus::CAPTURED, PaymentStatus::PARTIALLY_CAPTURED])
            ->whereIn('provider', $providers)
            ->whereColumn('refunded_minor', '<', 'captured_minor') // nothing is left to find on a fully refunded one
            ->whereIn('id', self::captured($since))
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('refund_scan_next_at')
                ->whereIn('id', self::captured($since, $now->copy()->subHours($this->firstAfterHours))))
                ->orWhere('refund_scan_next_at', '<=', $now))
            ->orderByRaw('CASE WHEN refund_scan_next_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('refund_scan_next_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
        $found = 0;

        foreach ($rows as $row) {
            $found += $this->ask($row);
        }

        return $found;
    }

    /** Ids of payments with a capture in the period; occurred_at is stored in UTC, whatever the site's timezone. */
    private static function captured(Carbon $since, ?Carbon $until = null): Builder
    {
        $utc = static fn (Carbon $time) => $time->copy()->utc()->format('Y-m-d H:i:s.v');

        return DB::table('afina_transactions')->select('payment_id')->where('type', FactKind::CAPTURE->value)
            ->where('occurred_at', '>=', $utc($since))
            ->when($until !== null, static fn ($q) => $q->where('occurred_at', '<=', $utc($until)));
    }

    /** Null for a provider that cannot list refunds or be resolved (broken package), so it never stops the others' scans. */
    private function provider(string $id): ?ReportsRefunds
    {
        try {
            $provider = $this->providers->provider($id);
        } catch (\Throwable) {
            return null;
        }

        return $provider instanceof ReportsRefunds ? $provider : null;
    }

    private function ask(object $row): int
    {
        $provider = $this->provider((string) $row->provider);

        if ($provider === null || !$this->claim($row)) {
            return 0; // a concurrent run asks it now
        }

        try {
            $found = $this->lookup($row, $provider);
        } catch (\Throwable $e) {
            BestEffortLog::warning($this->logger, 'aFina could not read the refunds of a payment; they are asked again later.',
                ['payment' => $row->uuid, 'provider' => $row->provider, 'exception' => $e::class]);

            return 0;
        }

        if ($found > 0) {
            DB::table('afina_payments')->where('id', $row->id)->update($this->next(0));
        }

        return $found;
    }

    /**
     * Schedules the next scan as if this one finds nothing, but only while the row is as it was read, so of
     * concurrent runs that read the same row only one calls the provider.
     */
    private function claim(object $row): bool
    {
        return DB::table('afina_payments')->where('id', $row->id)
            ->where('refund_scan_attempts', $row->refund_scan_attempts)
            ->where('refund_scan_next_at', $row->refund_scan_next_at)
            ->update($this->next((int) $row->refund_scan_attempts + 1)) === 1;
    }

    /** @return array{refund_scan_attempts: int, refund_scan_next_at: Carbon} */
    private function next(int $attempts): array
    {
        $days = min($this->maxDays, 2 ** min(max(0, $attempts - 1), 20));

        return ['refund_scan_attempts' => $attempts, 'refund_scan_next_at' => Carbon::now()->addDays($days)];
    }

    private function lookup(object $row, ReportsRefunds $provider): int
    {
        $connection = $this->connection($row);

        if ($connection === null) {
            return 0;
        }

        $answer = $provider->refundsOf(new RefundScanRequest(
            $connection,
            ExecutionContext::fromArray(json_decode($row->context, true, 512, JSON_THROW_ON_ERROR)),
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            PendingPayment::fromRow($row),
            DB::table('afina_transactions')->where('payment_id', $row->id)->where('type', FactKind::CAPTURE->value)
                ->orderBy('occurred_at')->orderBy('id')->pluck('provider_fact_id')->map(static fn ($ref) => (string) $ref)->all(),
        ));
        $facts = array_filter($answer->facts, static fn (ProviderFact $fact) => self::belongs($fact, $row));

        if ($facts === []) {
            return 0;
        }

        $held = [];
        $found = DB::transaction(function () use ($facts, $row, $connection, &$held) {
            $held = []; // a retried transaction starts over
            $found = 0;
            // Before any read, so a refund a notification commits meanwhile is seen as recorded.
            $this->journal->lock($row);

            foreach ($facts as $fact) {
                try {
                    // A savepoint: a quarantined fact leaves no partial writes behind.
                    $result = DB::transaction(fn () => $this->journal->apply($connection, $fact, 'refund-scan:' . $row->uuid, true));
                } catch (QuarantineException $e) {
                    // No receipt to quarantine: the provider still holds the refund and reports it at the next scan.
                    $held[] = [$fact->providerFactId, $e->reason];

                    continue;
                }

                $found += $result === PaymentJournal::APPLIED ? 1 : 0;
            }

            return $found;
        }, 3);

        foreach ($held as [$refund, $reason]) {
            BestEffortLog::warning($this->logger, 'aFina: the provider holds a refund that cannot be recorded.',
                ['payment' => $row->uuid, 'provider' => $row->provider, 'refund' => $refund, 'reason' => $reason]);
        }

        return $found;
    }

    /** The connection, when it still is the active one the payment was opened with. */
    private function connection(object $row): ?ConnectionInterface
    {
        try {
            $connection = $this->connections->get($row->connection_id);
        } catch (ConnectionException) {
            return null;
        }

        return $connection->status() === 'active' && $connection->environment() === $row->environment
            && $connection->accountKey() === $row->account_key ? $connection : null;
    }

    private static function belongs(ProviderFact $fact, object $row): bool
    {
        if (!in_array($fact->kind, self::KINDS, true)) {
            return false;
        }

        return $fact->paymentRef !== null ? $fact->paymentRef === $row->uuid
            : $row->remote_payment_id !== null && $fact->remotePaymentId === $row->remote_payment_id;
    }
}
