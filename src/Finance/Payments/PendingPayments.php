<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\ProviderRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Asks providers with ReportsPaymentStatus what became of their pending payments and applies the facts they
 * prove through the PaymentJournal, so a lookup and a notification of one state record it once. The provider is
 * called outside any transaction; each fact is then applied under the payment's row lock, which re-checks the
 * state. A payment whose lookup changed nothing is asked again after 1 minute, then 2, 4 and so on up to
 * $maxMinutes; never before it is $firstAfterMinutes old.
 */
final class PendingPayments
{
    /** Fact kinds a status lookup may report; refund and invoice facts come only from their own paths. */
    private const KINDS = [FactKind::CAPTURE, FactKind::PENDING, FactKind::FAILURE, FactKind::EXPIRED, FactKind::CANCELED];

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentJournal $journal,
        private int $firstAfterMinutes = 10,
        private int $maxMinutes = 360,
    ) {
        if ($firstAfterMinutes < 0 || $maxMinutes < 1) {
            throw new \InvalidArgumentException('The first lookup waits 0 minutes or more and the longest pause is at least a minute.');
        }
    }

    /** A provider that cannot be resolved (broken package) is skipped, so it never stops the others' lookups. */
    private function reports(string $id): bool
    {
        try {
            return $this->providers->provider($id) instanceof ReportsPaymentStatus;
        } catch (\Throwable) {
            return false;
        }
    }

    public function firstAfterMinutes(): int
    {
        return $this->firstAfterMinutes;
    }

    /**
     * Looks up at most $limit due pending payments, and partially captured ones until the rest is captured (a
     * reported expiry or cancel leaves them partially captured, asked ever more rarely): those never asked first,
     * then those due longest.
     *
     * @return int payments that changed
     */
    public function poll(int $limit = 50): int
    {
        $providers = array_values(array_filter(
            array_map(static fn ($manifest) => $manifest->id, $this->providers->all()),
            fn (string $id) => $this->reports($id),
        ));

        if ($providers === [] || $limit < 1) {
            return 0;
        }

        $now = Carbon::now();
        $rows = DB::table('afina_payments')
            // Partially captured ones too, even after a failure: the rest may be reported only by a lookup.
            ->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::PARTIALLY_CAPTURED])
            ->whereIn('provider', $providers)
            ->where('created_at', '<=', $now->copy()->subMinutes($this->firstAfterMinutes))
            ->where(static fn ($q) => $q->whereNull('poll_next_at')->orWhere('poll_next_at', '<=', $now))
            ->orderByRaw('CASE WHEN poll_next_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('poll_next_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
        $changed = 0;

        foreach ($rows as $row) {
            if ($this->ask($row)) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Asks the provider about one pending payment now, whatever its pause, and applies what it proves; not when it
     * was asked within the last $notWithinSeconds. False when nothing changed, the payment is not pending, a concurrent
     * caller is asking about it, or its provider or connection cannot be asked.
     */
    public function refresh(string $paymentUuid, int $notWithinSeconds = 0): bool
    {
        $row = DB::table('afina_payments')->where('uuid', $paymentUuid)->first();

        return $row !== null && $row->status === PaymentStatus::PENDING
            && ($notWithinSeconds <= 0 || !$this->askedSince($row, Carbon::now()->subSeconds($notWithinSeconds))) && $this->ask($row);
    }

    /** When it was last asked follows from the pause schedule() set: poll_next_at less that pause. */
    private function askedSince(object $row, Carbon $since): bool
    {
        if (($row->poll_next_at ?? null) === null) {
            return false;
        }

        $attempts = (int) ($row->poll_attempts ?? 0);

        return Carbon::parse((string) $row->poll_next_at)->subMinutes(self::pause($attempts, $this->maxMinutes))->gte($since);
    }

    private static function pause(int $attempts, int $maxMinutes): int
    {
        return $attempts === 0 ? 1 : min($maxMinutes, 2 ** min($attempts - 1, 20));
    }

    private function ask(object $row): bool
    {
        try {
            $provider = $this->providers->provider((string) $row->provider);
        } catch (\Throwable) {
            $provider = null;
        }

        if (!$provider instanceof ReportsPaymentStatus) {
            return false; // nothing to ask, so no lookup is scheduled either
        }

        if (!$this->claim($row)) {
            return false; // a concurrent poll or checkout retry asks it now
        }

        try {
            $changed = $this->lookup($row, $provider);
        } catch (\Throwable) {
            $changed = false; // asked again after the pause
        }

        if ($changed) {
            $this->schedule($row->id, 0);
        }

        return $changed;
    }

    /**
     * Schedules the next lookup as if this one changes nothing, but only while the row is as it was read, so of
     * concurrent callers that read the same row only one calls the provider.
     */
    private function claim(object $row): bool
    {
        return DB::table('afina_payments')->where('id', $row->id)
            ->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::PARTIALLY_CAPTURED])
            ->where('poll_attempts', $row->poll_attempts ?? null)
            ->where('poll_next_at', $row->poll_next_at ?? null)
            ->update($this->next((int) ($row->poll_attempts ?? 0) + 1)) === 1;
    }

    private function lookup(object $row, ReportsPaymentStatus $provider): bool
    {
        $connection = $this->connection($row);

        if ($connection === null) {
            return false;
        }

        $context = ExecutionContext::fromArray(json_decode($row->context, true, 512, JSON_THROW_ON_ERROR));
        $facts = $provider->paymentStatus(new PaymentStatusRequest(
            $connection,
            $context,
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())),
            PendingPayment::fromRow($row),
        ));
        $changed = false;

        foreach ($facts->facts as $fact) {
            if (!self::belongs($fact, $row)) {
                continue; // a lookup speaks only for the payment it was asked about
            }

            try {
                $result = DB::transaction(fn () => $this->journal->apply($connection, $fact, 'payment-status:' . $row->uuid), 3);
            } catch (QuarantineException $e) {
                // No receipt to quarantine: the provider still holds the state, asked again later. A capture id that
                // names other money is kept for an operator, as ApprovalCaptures does, unless the payment moved on since
                // it was read: a webhook or capture worker may have settled it or scheduled a capture meanwhile.
                if (in_array($e->reason, PaymentJournal::CAPTURE_CONFLICTS, true)) {
                    DB::transaction(static function () use ($row, $e): void {
                        $unchanged = DB::table('afina_payments')->where('id', $row->id)
                            ->where('status', $row->status)
                            ->where('captured_minor', $row->captured_minor)
                            ->where('capture_due_at', $row->capture_due_at)
                            ->lockForUpdate()->exists();

                        if ($unchanged) {
                            CaptureErrors::opened($row->id, $e->reason);
                            DB::table('afina_payments')->where('id', $row->id)->update(['capture_due_at' => null, 'capture_error' => $e->reason, 'updated_at' => Carbon::now()]);
                        }
                    }, 3);
                }

                continue;
            }

            $changed = $changed || $result === PaymentJournal::APPLIED;
        }

        return $changed;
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
        if ($fact->invoice !== null || !in_array($fact->kind, self::KINDS, true)) {
            return false;
        }

        if ($fact->paymentRef !== null) {
            return $fact->paymentRef === $row->uuid;
        }

        return $row->remote_payment_id !== null && $fact->remotePaymentId === $row->remote_payment_id;
    }

    /** A change starts the backoff over; a lookup that changed nothing waits longer each time. */
    private function schedule(int|string $id, int $attempts): void
    {
        DB::table('afina_payments')->where('id', $id)->update($this->next($attempts));
    }

    /** @return array{poll_attempts: int, poll_next_at: Carbon} */
    private function next(int $attempts): array
    {
        return ['poll_attempts' => $attempts, 'poll_next_at' => Carbon::now()->addMinutes(self::pause($attempts, $this->maxMinutes))];
    }
}
