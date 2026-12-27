<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Events\PaymentFailed;
use Elcreator\aFina\Finance\Events\PaymentRefunded;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundClaims;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies verified provider facts to a payment: links the aggregate, appends the
 * journal and publishes the canonical event through the outbox, all inside the
 * caller's transaction, so the fact and its event commit or vanish together.
 *
 * Deduplication is by the scoped provider fact identity and kind, not by the
 * notification, so repeated, replayed or differently-worded notifications of
 * one capture give exactly one journal row and one PaymentCaptured.
 *
 * A failure fact (failure, expired, canceled) fails a pending payment once, records
 * its reason on the payment and publishes one PaymentFailed; it writes no journal
 * row, because no money moved. A capture after it still records the money.
 *
 * A refund fact appends one `refund` row linked to its capture, raises refunded_minor,
 * confirms its afina_refunds row (found by the echoed refund uuid or the provider refund id;
 * a refund made in the provider's dashboard gets a row of its own) and publishes one
 * PaymentRefunded. Whether it comes from the refund() answer, a webhook, a recovery lookup or
 * the dashboard, the provider refund id deduplicates it. It never takes a capture or the
 * payment below zero: such a fact is quarantined. A refund failure fact fails its row and so
 * releases the reservation; it writes no journal row. A pending refund fact reserves its amount
 * on a `pending` row without a journal row or an event.
 *
 * A provider refund id belongs to one refund row (RefundClaims): a refund fact that names one
 * refund row for a provider refund another row holds links nothing and is quarantined as
 * `refund_mismatch`, with QuarantineException::$claimedBy naming the holder.
 *
 * An approved fact is recorded as a pending one and queues the payment's capture (capture_due_at). A capture
 * reversal is recorded as a refund made outside aFina, with effect `reversed`.
 *
 * A fact that carries a subscription invoice (ProviderFact::$invoice) needs no payment opened before: a capture
 * opens one payment per invoice and publishes SubscriptionInvoicePaid, and its PaymentCaptured waits until the
 * invoice is allocated to an order (see SubscriptionInvoices); a failure publishes SubscriptionInvoiceFailed and
 * touches no payment.
 */
final class PaymentJournal
{
    public const APPLIED = 'applied';
    public const DUPLICATE = 'duplicate';
    public const UNCHANGED = 'unchanged';
    /** Quarantine codes of a capture id journaled for another payment or for other money. */
    public const CAPTURE_CONFLICTS = ['capture_fact_conflict', 'capture_mismatch'];

    private SubscriptionInvoices $invoices;

    /** @param ProviderRegistry|null $providers tells which providers settle an unknown create by recovery; null: all do */
    public function __construct(private EventPublisher $publisher, ?SubscriptionInvoices $invoices = null, private ?ProviderRegistry $providers = null)
    {
        $this->invoices = $invoices ?? new SubscriptionInvoices($publisher);
    }

    /**
     * @param string $causationId what led to the fact, e.g. the receipt; at most 64 bytes
     * @param bool $lookup the fact reads the remote state (ReportsPaymentStatus) instead of announcing an event: an
     *                     APPROVED one leaves a payment already queued for its capture, or not collected by aFina, unqueued
     * @throws QuarantineException when the fact cannot be linked or applied safely
     */
    public function apply(ConnectionInterface $connection, ProviderFact $fact, string $causationId, bool $lookup = false): string
    {
        if (DB::transactionLevel() === 0) {
            throw new FinanceException('Facts are applied inside the transaction that settles their receipt.');
        }

        if ($fact->invoice !== null && $fact->kind === FactKind::FAILURE) {
            return $this->invoices->failed($connection, $fact, $causationId);
        }

        $payment = $this->lockPayment($connection, $fact);

        // TODO(K12): also record the fact through the kernel CanonicalFactRegistry once it exists.
        return match ($fact->kind) {
            // A failure the provider proved is final: a late or replayed pending notice does not revive it.
            FactKind::PENDING => $payment->failure_fact_id !== null ? self::UNCHANGED : $this->advance($payment, PaymentStatus::PENDING, $fact, self::processing($payment)),
            // A lookup repeats the approval on every ask: only a notification is a new one that makes a queued capture due.
            FactKind::APPROVED => $payment->failure_fact_id !== null ? self::UNCHANGED : $this->advance($payment, PaymentStatus::PENDING, $fact,
                self::processing($payment) + ($lookup && (($payment->capture_due_at ?? null) !== null || $payment->collection_owner !== 'afina') ? [] : self::captureDue($payment))),
            FactKind::CAPTURE => $this->capture($payment, $connection, $fact, $causationId),
            FactKind::FAILURE, FactKind::EXPIRED, FactKind::CANCELED => $this->fail($payment, $fact, $causationId),
            FactKind::REFUND => $this->refund($payment, $connection, $fact, $causationId),
            FactKind::REFUND_FAILED => $this->refundFailed($payment, $connection, $fact),
            FactKind::REFUND_PENDING => $this->refundPending($payment, $connection, $fact),
            FactKind::CAPTURE_REVERSED => $this->refund($payment, $connection, self::reversalAsRefund($fact), $causationId, true),
        };
    }

    /**
     * @internal For the kernel's own transactions that apply several facts to one payment: locks it as apply() does, in the
     * same order (OrderMoneyLock), so what is read next includes every fact a concurrent notification committed for it.
     */
    public function lock(object $payment): void
    {
        $this->invoices->lockFor($payment);
        DB::table('afina_payments')->where('id', $payment->id)->lockForUpdate()->first();
    }

    /**
     * @internal For a transaction that applies facts of several payments: locks the money of their orders first, in one
     * order, since the first published event holds the outbox counter until the commit.
     *
     * @param list<ProviderFact> $facts
     */
    public function lockOrders(ConnectionInterface $connection, array $facts): void
    {
        $payments = [];

        foreach ($facts as $fact) {
            $payment = $this->peek($connection, $fact);

            if ($payment !== null) {
                $payments[OrderMoneyLock::key((string) $payment->environment, (string) $payment->commerce_source,
                    (string) $payment->order_local_type, (string) $payment->order_local_id)] = $payment;
            }
        }

        ksort($payments, SORT_STRING);
        array_map(OrderMoneyLock::ofPayment(...), $payments);
    }

    /** The payment a fact names, read without a lock. */
    private function peek(ConnectionInterface $connection, ProviderFact $fact): ?object
    {
        $query = static fn () => DB::table('afina_payments')->where('connection_id', $connection->id());

        return $query()->where('remote_payment_id', $fact->remotePaymentId)->first()
            ?? ($fact->paymentRef === null ? null : $query()->where('uuid', $fact->paymentRef)->first());
    }

    /**
     * Links by the remote payment id, which must agree with the fact's own payment
     * reference when it has one. When no payment of this connection has that remote
     * id, the reference alone links it, so another remote object of the same payment
     * (e.g. a PaymentIntent of a Checkout Session) still reaches it. Never by amount
     * or customer data. A fact of a subscription invoice links by the invoice, and a capture of one opens the
     * invoice's payment; a payment reference it echoes must not name another payment.
     */
    private function lockPayment(ConnectionInterface $connection, ProviderFact $fact): object
    {
        $payment = $fact->invoice !== null ? $this->invoices->payment($connection, $fact) : null;

        if ($payment !== null && $fact->paymentRef !== null && $fact->paymentRef !== $payment->uuid
            && DB::table('afina_payments')->where('connection_id', $connection->id())->where('uuid', $fact->paymentRef)->exists()) {
            throw new QuarantineException('invoice_payment_mismatch');
        }

        if ($payment === null) {
            $query = static fn () => DB::table('afina_payments')->where('connection_id', $connection->id());
            $peek = $this->peek($connection, $fact);

            if ($peek !== null) {
                $this->invoices->lockFor($peek);
            }

            $byRef = $fact->paymentRef === null ? null : $query()->where('uuid', $fact->paymentRef)->lockForUpdate()->first();

            if ($fact->paymentRef !== null && $byRef === null) {
                throw new QuarantineException('unknown_payment');
            }

            $payment = $query()->where('remote_payment_id', $fact->remotePaymentId)->lockForUpdate()->first() ?? $byRef;

            if ($payment === null) {
                throw new QuarantineException('unknown_payment');
            }

            if ($byRef !== null && (int) $byRef->id !== (int) $payment->id) {
                throw new QuarantineException('remote_payment_mismatch');
            }
        }

        if ($payment->environment !== $connection->environment() || $payment->account_key !== $connection->accountKey()) {
            throw new QuarantineException('environment_mismatch');
        }

        return $payment;
    }

    /** @param list<string> $captures fact ids of the captures journaled with this change */
    private function advance(object $payment, string $status, ProviderFact $fact, array $extra = [], array $captures = []): string
    {
        $next = PaymentStatus::advance($payment->status, $status);
        $remote = $payment->remote_payment_id ?? $fact->remotePaymentId;

        if ($next === $payment->status && $remote === $payment->remote_payment_id && $extra === []) {
            return self::UNCHANGED;
        }

        DB::table('afina_payments')->where('id', $payment->id)->update([
            'status' => $next,
            'remote_payment_id' => $remote,
            'version' => (int) $payment->version + 1,
            'updated_at' => Carbon::now(),
        ] + $extra);
        OrderMoneyLock::note($payment, $captures);

        return self::APPLIED;
    }

    /**
     * A pending fact means the customer finished on the provider's side (e.g. submitted a SEPA mandate).
     * Only a payment that stays pending records it; a replay finds it recorded and changes nothing.
     */
    private static function processing(object $payment): array
    {
        return PaymentStatus::advance($payment->status, PaymentStatus::PENDING) === PaymentStatus::PENDING
            && ($payment->pending_stage ?? null) !== PaymentStatus::PROCESSING ? ['pending_stage' => PaymentStatus::PROCESSING] : [];
    }

    /**
     * An approved payment that stays pending owes one capture: queued for ApprovalCaptures now. A payment already
     * queued is due now and restarts its not-approved count, so neither the backoff of an earlier not-approved answer
     * delays the capture nor a try in flight that answers not approved drops this approval.
     * One whose capture answer could not be recorded (capture_error, for an operator) is left as it is.
     */
    private static function captureDue(object $payment): array
    {
        if (PaymentStatus::advance($payment->status, PaymentStatus::PENDING) !== PaymentStatus::PENDING || ($payment->capture_error ?? null) !== null) {
            return [];
        }

        $approvals = (int) ($payment->capture_approvals ?? 0) + 1;

        if (($payment->capture_due_at ?? null) !== null) {
            return ['capture_due_at' => Carbon::now(), 'capture_not_approved' => 0, 'capture_approvals' => $approvals];
        }

        return ['capture_due_at' => Carbon::now(), 'capture_attempts' => 0, 'capture_not_approved' => 0, 'capture_approvals' => $approvals];
    }

    /** A reversal is journaled as a refund made outside aFina, under the reversal's own provider id. */
    private static function reversalAsRefund(ProviderFact $fact): ProviderFact
    {
        return new ProviderFact(FactKind::REFUND, $fact->providerFactId, $fact->remotePaymentId, $fact->paymentRef, $fact->money,
            $fact->occurredAt, $fact->methodCode, $fact->evidence, $fact->reason !== '' ? $fact->reason : FactKind::CAPTURE_REVERSED->value,
            null, $fact->captureRef, $fact->fees);
    }

    private function fail(object $payment, ProviderFact $fact, string $causationId): string
    {
        if ($payment->failure_fact_id !== null) {
            return self::DUPLICATE;
        }

        // A created payment named by reference has its create in flight: its answer must not revive the payment.
        $byReference = $fact->paymentRef === $payment->uuid
            && ($payment->status === PaymentStatus::CREATED || !$this->recoversCreate((string) $payment->provider));

        if (PaymentStatus::fail($payment->status, $byReference) === $payment->status) {
            return self::UNCHANGED;
        }

        $now = Carbon::now();
        $reason = $fact->reason !== '' ? $fact->reason : $fact->kind->defaultReason();
        $context = ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR))->withCausation($causationId);

        try {
            $event = PaymentFailed::event($payment, $fact, $reason, $context, IntegrationEvent::newId(), Timestamp::format($now));
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event');
        }

        DB::table('afina_payments')->where('id', $payment->id)->update([
            'status' => PaymentStatus::FAILED,
            'remote_payment_id' => $payment->remote_payment_id ?? $fact->remotePaymentId,
            'failure_code' => $reason,
            'failure_outcome' => $fact->kind->value,
            'failure_fact_id' => $fact->providerFactId,
            'failed_at' => Timestamp::parse($fact->occurredAt)->format('Y-m-d H:i:s.v'),
            'capture_due_at' => null, // a failed payment owes no capture
            'version' => (int) $payment->version + 1,
            'updated_at' => $now,
        ]);

        $this->publisher->publish($event);

        return self::APPLIED;
    }

    private function capture(object $payment, ConnectionInterface $connection, ProviderFact $fact, string $causationId): string
    {
        $money = $fact->money;

        $journal = TransactionJournal::findFor($payment, $fact->providerFactId, FactKind::CAPTURE);

        // A known capture id is a replay only of the same money of the same payment.
        if ($journal !== null) {
            if ((int) $journal->payment_id !== (int) $payment->id) {
                throw new QuarantineException('capture_fact_conflict');
            }

            if ((int) $journal->amount_minor !== $money->amount_minor || $journal->currency !== $money->currency) {
                throw new QuarantineException('capture_mismatch');
            }

            return self::DUPLICATE;
        }

        if ($money->currency !== $payment->currency) {
            throw new QuarantineException('currency_mismatch');
        }

        $captured = (int) $payment->captured_minor + $money->amount_minor;
        $held = $this->invoices->holds($payment);

        if ($captured > (int) $payment->amount_minor) {
            throw new QuarantineException('over_capture');
        }

        $now = Carbon::now();
        $context = ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR))->withCausation($causationId);
        $transaction = (object) [
            'uuid' => (string) Str::uuid(),
            'fact_id' => IntegrationEvent::newId(),
            'provider_fact_id' => $fact->providerFactId,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'method_code' => $fact->methodCode !== '' ? $fact->methodCode : $payment->method_code,
        ];
        $eventId = IntegrationEvent::newId();

        try {
            $event = PaymentCaptured::event($payment, $transaction, $context, $eventId, $fact->occurredAt, Timestamp::format($now), $fact->fees);
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event'); // e.g. provider time far ahead of ours
        }

        TransactionJournal::insert($payment, $connection->id(), FactKind::CAPTURE, [
            'uuid' => $transaction->uuid,
            'fact_id' => $transaction->fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'provider_fact_id' => $fact->providerFactId,
            'parent_fact_id' => null,
            'effect_code' => 'captured',
            'occurred_at' => Timestamp::parse($fact->occurredAt)->format('Y-m-d H:i:s.v'),
            'recorded_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.v'),
            'evidence_hash' => Jcs::hash($fact->evidence === [] ? new \stdClass() : $fact->evidence),
            'metadata' => Jcs::encode(['method_code' => $transaction->method_code] + self::fees($fact)),
            'correlation_id' => $context->correlationId,
            'causation_id' => $causationId,
            'event_id' => $eventId,
        ]);

        $extra = ['captured_minor' => $captured] + ($captured >= (int) $payment->amount_minor ? ['capture_due_at' => null] : []);

        // The failure stays recorded once a first partial capture moved the status on, so each later capture is reported too;
        // a failure stored before failure_outcome existed has only failure_code, or only the late capture stamp.
        if ($payment->status === PaymentStatus::FAILED || ($payment->failure_outcome ?? null) !== null
            || ($payment->failure_code ?? null) !== null || ($payment->late_captured_at ?? null) !== null) {
            self::capturedAfterFailure($payment);
            // Opens (again) its LateCaptures review; clearing the stamp, not comparing times, so a capture in the second of a decision reopens it.
            $extra += RowTimes::at('afina_payments', 'late_captured_at', $now) + RowTimes::at('afina_payments', 'late_capture_reviewed_at', null);
        }

        $this->advance(
            $payment,
            $captured >= (int) $payment->amount_minor ? PaymentStatus::CAPTURED : PaymentStatus::PARTIALLY_CAPTURED,
            $fact,
            $extra,
            [$transaction->fact_id],
        );

        if ($fact->invoice !== null) {
            $this->invoices->paid($connection, $payment, $fact, $transaction->fact_id, $context);
        }

        // An invoice not allocated yet: the journal row names the event, SubscriptionInvoices publishes it on allocation.
        if (!$held) {
            $this->publisher->publish($event);
        }

        return self::APPLIED;
    }

    /** A provider with RecoversCreate settles an unknown create by its lookup on the next attempt, never by a failure fact. */
    private function recoversCreate(string $provider): bool
    {
        if ($this->providers === null) {
            return true;
        }

        try {
            return $this->providers->provider($provider) instanceof RecoversCreate;
        } catch (ProviderException) {
            return true; // uninstalled package: leave the create for an operator
        }
    }

    /**
     * Money for a payment that had failed (expired, canceled or replaced) is recorded like any capture; the order may now be
     * paid twice, so it is reported once committed, naming whether a newer attempt of its intent exists. The durable
     * review is LateCaptures, from `late_captured_at`.
     */
    private static function capturedAfterFailure(object $payment): void
    {
        $replaced = LateCaptures::replaced($payment);
        $fire = static fn () => SoftEvents::paymentCapturedAfterFailure((string) $payment->uuid, (string) $payment->connection_id,
            (string) $payment->provider, (string) $payment->environment, (string) $payment->commerce_source, (string) $payment->order_local_id,
            (string) $payment->failure_outcome, $replaced);

        try {
            DB::afterCommit($fire);
        } catch (\RuntimeException) {
            $fire(); // no transactions manager to wait for the commit
        }
    }

    private function refund(object $payment, ConnectionInterface $connection, ProviderFact $fact, string $causationId, bool $reversal = false): string
    {
        $money = $fact->money;

        if ($money->currency !== $payment->currency) {
            throw new QuarantineException('currency_mismatch');
        }

        $row = $this->refundRow($payment, $connection, $fact);
        $this->matches($row, $fact);

        $now = Carbon::now();
        $existing = TransactionJournal::findFor($payment, $fact->providerFactId, FactKind::REFUND);

        if ($existing !== null) {
            if ((int) $existing->payment_id !== (int) $payment->id) {
                throw new QuarantineException('refund_mismatch'); // the money was journaled for another payment
            }

            if ($row === null) {
                return self::DUPLICATE;
            }

            // Recorded under another refund: never relinked to this one.
            $owner = json_decode((string) $existing->metadata, true)['refund_id'] ?? null;

            if (is_string($owner) && $owner !== $row->uuid) {
                throw new QuarantineException('refund_mismatch', $owner);
            }

            $this->claim($connection, $payment, $fact, $row->uuid);

            // The journal has it under this row; a row that missed its link (a crash, a second path) is linked now.
            if ($row->status !== RefundStatus::CONFIRMED) {
                DB::table('afina_refunds')->where('id', $row->id)->update(['status' => RefundStatus::CONFIRMED,
                    'provider_refund_id' => $fact->providerFactId, 'fact_id' => $existing->fact_id, 'error_code' => null, 'updated_at' => $now] + RefundStatus::RECOVER_RESET);
            }

            return self::DUPLICATE;
        }

        // Its capture is announced first, allocated to the invoice, so PaymentRefunded never precedes PaymentCaptured.
        if ($this->invoices->holds($payment)) {
            $payment = $this->invoices->releaseHeld($payment);
        }

        $capture = $this->parentCapture($payment, $row, $fact);
        $ofCapture = (int) DB::table('afina_transactions')->where('payment_id', $payment->id)
            ->where('type', FactKind::REFUND->value)->where('parent_fact_id', $capture->fact_id)->sum('amount_minor');

        // Money facts are truth, but never more back than came in: an operator looks at it.
        if ($ofCapture + $money->amount_minor > (int) $capture->amount_minor
            || (int) $payment->refunded_minor + $money->amount_minor > (int) $payment->captured_minor) {
            throw new QuarantineException('over_refund');
        }

        $context = ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR))
            ->withCausation($causationId)->withActor($row?->actor);
        $refundId = $row?->uuid ?? (string) Str::uuid();
        $this->claim($connection, $payment, $fact, $refundId);
        $transaction = (object) [
            'uuid' => (string) Str::uuid(),
            'fact_id' => IntegrationEvent::newId(),
            'parent_fact_id' => $capture->fact_id,
            'provider_fact_id' => $fact->providerFactId,
            'parent_provider_ref' => $capture->provider_fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'method_code' => $payment->method_code,
            'refund_id' => $refundId,
            'reason' => $row !== null ? (string) $row->reason : $fact->reason,
            'invoice_ref' => DB::table('afina_subscription_invoices')->where('payment_id', $payment->id)->value('invoice_ref'),
        ];
        $eventId = IntegrationEvent::newId();

        try {
            $event = PaymentRefunded::event($payment, $transaction, $context, $eventId, $fact->occurredAt, Timestamp::format($now), $fact->fees,
                $row === null ? [] : PaymentRefunder::lines($row));
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event');
        }

        TransactionJournal::insert($payment, $connection->id(), FactKind::REFUND, [
            'uuid' => $transaction->uuid,
            'fact_id' => $transaction->fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'provider_fact_id' => $fact->providerFactId,
            'parent_fact_id' => $capture->fact_id,
            'effect_code' => $reversal ? 'reversed' : 'refunded',
            'occurred_at' => Timestamp::parse($fact->occurredAt)->format('Y-m-d H:i:s.v'),
            'recorded_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.v'),
            'evidence_hash' => Jcs::hash($fact->evidence === [] ? new \stdClass() : $fact->evidence),
            'metadata' => Jcs::encode(['refund_id' => $refundId] + self::fees($fact)),
            'correlation_id' => $context->correlationId,
            'causation_id' => $causationId,
            'event_id' => $eventId,
        ]);

        DB::table('afina_payments')->where('id', $payment->id)->update([
            'refunded_minor' => (int) $payment->refunded_minor + $money->amount_minor,
            'version' => (int) $payment->version + 1,
            'updated_at' => $now,
        ]);

        $confirmed = ['status' => RefundStatus::CONFIRMED, 'provider_refund_id' => $fact->providerFactId, 'fact_id' => $transaction->fact_id,
            'error_code' => null, 'updated_at' => $now];

        if ($row !== null) {
            DB::table('afina_refunds')->where('id', $row->id)->update($confirmed + RefundStatus::RECOVER_RESET);
        } else {
            DB::table('afina_refunds')->insert($confirmed + [
                'uuid' => $refundId,
                'payment_id' => $payment->id,
                'parent_fact_id' => $capture->fact_id,
                'amount_minor' => $money->amount_minor,
                'currency' => $money->currency,
                'reason' => $fact->reason,
            ] + RowTimes::at('afina_refunds', 'created_at', $now, true));
        }

        $this->publisher->publish($event);

        return self::APPLIED;
    }

    /**
     * Fails the refund row the fact names, after checking that it names the same provider refund: a mismatch changes
     * nothing. Without a row the failure is kept as a tombstone on the claim, so a pending notice arriving after it
     * reserves nothing.
     */
    private function refundFailed(object $payment, ConnectionInterface $connection, ProviderFact $fact): string
    {
        $row = $this->refundRow($payment, $connection, $fact);
        $code = $fact->reason !== '' ? $fact->reason : $fact->kind->defaultReason();

        if ($row === null) {
            if (RefundClaims::holder($connection->id(), $fact->providerFactId) !== null) {
                return self::DUPLICATE; // its tombstone is there already
            }

            RefundClaims::fail($connection->id(), (int) $payment->id, $fact->providerFactId, '', $code);

            return self::APPLIED;
        }

        if ($row->provider_refund_id !== null && $row->provider_refund_id !== $fact->providerFactId) {
            throw new QuarantineException('refund_mismatch');
        }

        $this->claim($connection, $payment, $fact, $row->uuid);

        if ($row->status === RefundStatus::FAILED) {
            return self::DUPLICATE;
        }

        if ($row->status === RefundStatus::CONFIRMED) {
            // Money that went back and came back again needs a compensating entry an operator decides on.
            throw new QuarantineException('refund_reversed');
        }

        RefundClaims::fail($connection->id(), (int) $payment->id, $fact->providerFactId, $row->uuid, $code);
        DB::table('afina_refunds')->where('id', $row->id)->update([
            'status' => RefundStatus::FAILED,
            'provider_refund_id' => $fact->providerFactId,
            'error_code' => $code,
            'updated_at' => Carbon::now(),
        ] + RefundStatus::RECOVER_RESET);

        return self::APPLIED;
    }

    /**
     * A refund the provider holds as pending: the row the fact names moves to `pending` with the provider refund id,
     * and one the dashboard started gets a `pending` row of its own that reserves its amount. No money is journaled.
     * A refund already reported failed (a tombstone) reserves nothing: the row the fact names fails with that code.
     */
    private function refundPending(object $payment, ConnectionInterface $connection, ProviderFact $fact): string
    {
        $money = $fact->money;

        if ($money->currency !== $payment->currency) {
            throw new QuarantineException('currency_mismatch');
        }

        $row = $this->refundRow($payment, $connection, $fact);
        $this->matches($row, $fact);
        $now = Carbon::now();
        $tombstone = RefundClaims::holder($connection->id(), $fact->providerFactId);
        $tombstone = RefundClaims::isTombstone($tombstone) ? $tombstone : null;

        if ($row !== null) {
            // Final, or a provider refund past its pending life that waits for an operator or its outcome.
            if (RefundStatus::isFinal($row->status) || ($row->idempotency_key === null && $row->status === RefundStatus::UNKNOWN)) {
                return self::UNCHANGED;
            }

            $this->claim($connection, $payment, $fact, $row->uuid);

            if ($tombstone !== null) {
                DB::table('afina_refunds')->where('id', $row->id)->update(['status' => RefundStatus::FAILED,
                    'provider_refund_id' => $fact->providerFactId, 'error_code' => $tombstone->error_code ?? FactKind::REFUND_FAILED->defaultReason(),
                    'updated_at' => $now] + RefundStatus::RECOVER_RESET);

                return self::APPLIED;
            }

            if ($row->status === RefundStatus::PENDING && $row->provider_refund_id === $fact->providerFactId) {
                return self::DUPLICATE;
            }

            DB::table('afina_refunds')->where('id', $row->id)->update(['status' => RefundStatus::PENDING,
                'provider_refund_id' => $fact->providerFactId, 'error_code' => null, 'updated_at' => $now] + RefundStatus::RECOVER_RESET);

            return self::APPLIED;
        }

        $journaled = TransactionJournal::findFor($payment, $fact->providerFactId, FactKind::REFUND);

        if ($journaled !== null) {
            if ((int) $journaled->payment_id !== (int) $payment->id) {
                throw new QuarantineException('refund_mismatch'); // the money was journaled for another payment
            }

            return self::DUPLICATE; // a late pending notice of a refund recorded already
        }

        if ($tombstone !== null) {
            return self::DUPLICATE; // a late pending notice of a refund that failed already
        }

        // Claims are per connection; another binding of the same provider account may hold this pending refund unjournaled.
        $claimedElsewhere = DB::table('afina_refund_claims as c')->join('afina_payments as p', 'p.id', '=', 'c.payment_id')
            ->where('c.provider_refund_id', $fact->providerFactId)->where('c.connection_id', '!=', $connection->id())
            ->where('p.provider', $payment->provider)->where('p.account_key', $payment->account_key)->where('p.environment', $payment->environment)
            ->where('c.payment_id', '!=', $payment->id)->exists();

        if ($claimedElsewhere) {
            throw new QuarantineException('refund_mismatch');
        }

        $capture = $this->parentCapture($payment, null, $fact);
        $reserving = DB::table('afina_refunds')->where('payment_id', $payment->id)->whereIn('status', RefundStatus::RESERVING);
        $ofCapture = (int) (clone $reserving)->where('parent_fact_id', $capture->fact_id)->sum('amount_minor');
        $ofPayment = (int) (clone $reserving)->sum('amount_minor');

        // Reserved refunds count as PaymentRefunder counts them: never more held back than came in.
        if ($ofCapture + $money->amount_minor > (int) $capture->amount_minor || $ofPayment + $money->amount_minor > (int) $payment->captured_minor) {
            throw new QuarantineException('over_refund');
        }

        $uuid = (string) Str::uuid();
        $this->claim($connection, $payment, $fact, $uuid);
        DB::table('afina_refunds')->insert([
            'uuid' => $uuid,
            'payment_id' => $payment->id,
            'parent_fact_id' => $capture->fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'status' => RefundStatus::PENDING,
            'provider_refund_id' => $fact->providerFactId,
            'reason' => $fact->reason,
            'updated_at' => $now,
        ] + RowTimes::at('afina_refunds', 'created_at', $now, true));

        return self::APPLIED;
    }

    /**
     * The refund row the fact names by the echoed refund uuid, else the one holding its provider refund id; locked.
     * A provider refund id held by a refund of another payment is a mismatch.
     */
    private function refundRow(object $payment, ConnectionInterface $connection, ProviderFact $fact): ?object
    {
        if ($fact->refundRef !== null) {
            $row = DB::table('afina_refunds')->where('uuid', $fact->refundRef)->lockForUpdate()->first();

            if ($row === null || (int) $row->payment_id !== (int) $payment->id) {
                throw new QuarantineException('unknown_refund');
            }

            return $row;
        }

        $claim = RefundClaims::holder($connection->id(), $fact->providerFactId);

        if ($claim !== null) {
            if ((int) $claim->payment_id !== (int) $payment->id) {
                throw new QuarantineException('refund_mismatch', (string) $claim->refund_uuid);
            }

            $row = RefundClaims::isTombstone($claim) ? null : DB::table('afina_refunds')->where('uuid', $claim->refund_uuid)->lockForUpdate()->first();

            if ($row !== null) {
                return $row;
            }
        }

        return DB::table('afina_refunds')->where('payment_id', $payment->id)->where('provider_refund_id', $fact->providerFactId)->lockForUpdate()->first();
    }

    /** A row the fact names must be for the same amount and, once it has one, the same provider refund id. */
    private function matches(?object $row, ProviderFact $fact): void
    {
        if ($row !== null && ((int) $row->amount_minor !== $fact->money->amount_minor
            || ($row->provider_refund_id !== null && $row->provider_refund_id !== $fact->providerFactId))) {
            throw new QuarantineException('refund_mismatch');
        }
    }

    /** Links the fact's provider refund id to $refundUuid, or quarantines it when another refund holds it already. */
    private function claim(ConnectionInterface $connection, object $payment, ProviderFact $fact, string $refundUuid): void
    {
        $holder = RefundClaims::claim($connection->id(), (int) $payment->id, $fact->providerFactId, $refundUuid);

        if ($holder === '') {
            throw new QuarantineException('refund_mismatch'); // reported failed for another payment
        }

        if ($holder !== $refundUuid) {
            throw new QuarantineException('refund_mismatch', $holder);
        }
    }

    /** The capture a refund returns: its row's, the one the provider names, or the payment's only capture. */
    private function parentCapture(object $payment, ?object $row, ProviderFact $fact): object
    {
        $captures = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', FactKind::CAPTURE->value);
        $capture = match (true) {
            $row !== null => (clone $captures)->where('fact_id', $row->parent_fact_id)->first(),
            $fact->captureRef !== null => (clone $captures)->where('provider_fact_id', $fact->captureRef)->first(),
            default => (clone $captures)->count() === 1 ? (clone $captures)->first() : null,
        };

        return $capture ?? throw new QuarantineException('refund_parent_unknown');
    }

    /** @return array{fees?: list<array{amount_minor: int, currency: string, kind: string, direction?: string}>} journal metadata of the reported fees */
    private static function fees(ProviderFact $fact): array
    {
        return $fact->fees === [] ? [] : ['fees' => array_map(static fn ($fee) => $fee->toArray(), $fact->fees)];
    }
}
