<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Contracts\CapturesApproval;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Asks providers with ReportsPaymentStatus what became of their pending payments and applies the facts they
 * prove through the PaymentJournal, so a lookup and a notification of one state record it once. The provider is
 * called outside any transaction; its answer is then applied in one transaction under the payment's row lock, which
 * re-checks the state. A payment whose lookup changed nothing is asked again after 1 minute, then 2, 4 and so on up to
 * $maxMinutes; never before it is $firstAfterMinutes old.
 */
final class PendingPayments
{
    /**
     * Fact kinds a status lookup may report; refund and invoice facts come only from their own paths. APPROVED only from
     * a provider with CapturesApproval, CAPTURE_REVERSED only for a partially captured payment and naming its capture.
     */
    private const KINDS = [FactKind::CAPTURE, FactKind::PENDING, FactKind::APPROVED, FactKind::FAILURE, FactKind::EXPIRED,
        FactKind::CANCELED, FactKind::CAPTURE_REVERSED];

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentJournal $journal,
        private int $firstAfterMinutes = 10,
        private int $maxMinutes = 360,
        private ?LoggerInterface $logger = null,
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
            // The first lookup waits until the payment is old enough; a scheduled one (a backoff, or a resolved capture
            // error asking again now) is due at its time.
            ->where(fn ($q) => $q->where(fn ($q) => RowTimes::until($q->whereNull('poll_next_at'), 'afina_payments', 'created_at', $now->copy()->subMinutes($this->firstAfterMinutes)))
                ->orWhere('poll_next_at', '<=', $now))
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

    /** Whether its provider was asked within the last $seconds, so refresh() with them would not ask. */
    public function askedWithin(object $payment, int $seconds): bool
    {
        return $this->askedSince($payment, Carbon::now()->subSeconds($seconds));
    }

    /** When it was last asked follows from the pause schedule() set: poll_next_at less that pause. */
    private function askedSince(object $row, Carbon $since): bool
    {
        if (($row->poll_next_at ?? null) === null) {
            return false;
        }

        $attempts = (int) ($row->poll_attempts ?? 0);

        $asked = Carbon::parse((string) $row->poll_next_at)->subMinutes($this->pause($attempts, (string) $row->provider));

        // A time in the future is impossible: the pause was shortened since this lookup was scheduled, so ask.
        return !$asked->isFuture() && $asked->gte($since);
    }

    /** The longest pause is the smaller of the global one and the provider's manifest limit poll_max_minutes. */
    private function pause(int $attempts, string $provider): int
    {
        $max = $this->maxMinutes;

        try {
            $declared = $this->providers->manifest($provider)->limits[ProviderManifest::LIMIT_POLL_MAX_MINUTES] ?? null;
        } catch (\Throwable) {
            $declared = null; // unknown provider or broken manifest: the global value
        }

        if (is_int($declared) && $declared >= 1) {
            $max = min($max, $declared);
        }

        return $attempts === 0 ? 1 : min($max, 2 ** min($attempts - 1, 20));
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
            $this->schedule($row->id, 0, (string) $row->provider);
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
            ->update($this->next((int) ($row->poll_attempts ?? 0) + 1, (string) $row->provider)) === 1;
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
        // An approval is only queued for a capture the provider can make (as FactKind::APPROVED promises).
        $approves = $provider instanceof CapturesApproval;

        // Reversals go last, so a capture they reverse that the same answer reports is journaled before them.
        $ordered = array_merge(
            array_filter($facts->facts, static fn (ProviderFact $f) => $f->kind !== FactKind::CAPTURE_REVERSED),
            array_filter($facts->facts, static fn (ProviderFact $f) => $f->kind === FactKind::CAPTURE_REVERSED),
        );

        // One transaction for the whole answer, so a capture never commits without the reversals reported with it.
        try {
            return DB::transaction(function () use ($ordered, $row, $approves, $connection) {
                $changed = false;
                $reversalHeld = false;

                // Before any read, so a capture a notification commits meanwhile is seen before its reversal is skipped.
                if (in_array(FactKind::CAPTURE_REVERSED, array_map(static fn (ProviderFact $f) => $f->kind, $ordered), true)) {
                    $this->journal->lock($row);
                }

                foreach ($ordered as $fact) {
                    if (!self::belongs($fact, $row) || ($fact->kind === FactKind::APPROVED && !$approves)
                        || ($fact->kind === FactKind::CAPTURE_REVERSED && !self::captured($row, (string) $fact->captureRef))) {
                        continue; // a lookup speaks only for the payment it was asked about
                    }

                    try {
                        // A savepoint: a quarantined fact leaves no partial writes behind.
                        $result = DB::transaction(fn () => $this->journal->apply($connection, $fact, 'payment-status:' . $row->uuid, true));
                    } catch (QuarantineException $e) {
                        // No receipt to quarantine: the provider still holds the state, asked again later. A capture id
                        // that names other money is kept for an operator, as ApprovalCaptures does, unless the payment
                        // moved on since it was read: a webhook or capture worker may have settled it or scheduled a
                        // capture meanwhile.
                        if (in_array($e->reason, PaymentJournal::CAPTURE_CONFLICTS, true)) {
                            CaptureErrors::store(DB::table('afina_payments')->where('id', $row->id)
                                ->where('status', $row->status)
                                ->where('captured_minor', $row->captured_minor)
                                ->where('capture_due_at', $row->capture_due_at), $e->reason);
                        }

                        if ($fact->kind === FactKind::CAPTURE_REVERSED) {
                            $reversalHeld = true;
                            $this->logger?->warning('aFina: a lookup reported a capture reversal that cannot be applied.', [
                                'payment' => $row->uuid, 'provider' => $row->provider, 'reason' => $e->reason]);
                        }

                        continue;
                    }

                    $changed = $changed || $result === PaymentJournal::APPLIED;
                }

                // A payment that is no longer polled would never be asked about the reversal again: keep the answer
                // unapplied, so the payment stays polled and the capture and its reversal are retried together.
                if ($reversalHeld && !in_array(DB::table('afina_payments')->where('id', $row->id)->value('status'),
                    [PaymentStatus::PENDING, PaymentStatus::PARTIALLY_CAPTURED], true)) {
                    throw new ReversalHeld();
                }

                return $changed;
            }, 3);
        } catch (ReversalHeld) {
            return false;
        }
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

        // A reversal proves itself only against a recorded capture it names (checked when it is applied).
        if ($fact->kind === FactKind::CAPTURE_REVERSED && $fact->captureRef === null) {
            return false;
        }

        if ($fact->paymentRef !== null) {
            return $fact->paymentRef === $row->uuid;
        }

        return $row->remote_payment_id !== null && $fact->remotePaymentId === $row->remote_payment_id;
    }

    /** Whether the payment has the capture recorded now, including one journaled earlier in this lookup (a locking read: not an older snapshot). */
    private static function captured(object $row, string $captureRef): bool
    {
        return DB::table('afina_transactions')->where('payment_id', $row->id)->where('type', FactKind::CAPTURE->value)
            ->where('provider_fact_id', $captureRef)->sharedLock()->value('id') !== null;
    }

    /** A change starts the backoff over; a lookup that changed nothing waits longer each time. */
    private function schedule(int|string $id, int $attempts, string $provider): void
    {
        DB::table('afina_payments')->where('id', $id)->update($this->next($attempts, $provider));
    }

    /** @return array{poll_attempts: int, poll_next_at: Carbon} */
    private function next(int $attempts, string $provider): array
    {
        return ['poll_attempts' => $attempts, 'poll_next_at' => Carbon::now()->addMinutes($this->pause($attempts, $provider))];
    }
}

