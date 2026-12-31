<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Contracts\CancelsPayment;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\PaymentCancelResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Payments\PaymentCancelException;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Support\Facades\DB;

/**
 * An operator's cancel of a pending payment at its provider (CancelsPayment); never called when a checkout opens a
 * new attempt. One OperationRunner key per payment, so a repeated or concurrent request reaches the provider once; an
 * unclear outcome is looked up with ReportsPaymentStatus, never sent again. What the provider proves is journaled like
 * a notification and deduplicated with it by providerFactId: a cancel fails the payment once (outcome CANCELED, one
 * PaymentFailed, the next checkout opens a new attempt); money the provider had captured already is recorded as usual.
 * A capture notified after the cancel lands in the late capture review (LateCaptures), so it is never lost.
 *
 * Refused while an approval capture (ApprovalCaptures) is queued, may be in flight (its operation running or unknown)
 * or went through without its facts recorded (succeeded on a payment still pending): the money may be taken already. A capture operation merely `pending` was never dispatched (the payer had
 * not approved), so it does not block a cancel. Each side checks the other only once its own operation is running, so
 * of a cancel and a capture dispatched together one stops. A queued capture waits while a sent cancel is unsettled
 * (running, unknown, or succeeded with its answer not applied) and settles it with settleSent(), never sending it.
 */
final class PaymentCancels implements PaymentCancellations
{
    public const SCOPE = 'finance.payment.cancel';
    /**
     * Minutes after its dispatch (well past the operation lease) when a sent cancel of unclear outcome, whose payment a
     * status lookup still shows open and approved, counts as not effective and stops holding the approval capture back.
     */
    public const NOT_EFFECTIVE_AFTER_MINUTES = 15;
    public const NOT_EFFECTIVE = 'cancel_not_effective';

    private const CAPTURE_CONFLICT = 'capture_fact_conflict';
    private const FINAL_KINDS = [FactKind::CAPTURE, FactKind::FAILURE, FactKind::EXPIRED, FactKind::CANCELED];

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
        private PaymentJournal $journal,
    ) {
    }

    public function cancellable(string $provider): bool
    {
        try {
            return $this->providers->cancelProvider($provider) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    public function cancel(string $paymentId, string $actorId, string $reason): string
    {
        $payment = DB::table('afina_payments')->where('uuid', $paymentId)->first()
            ?? throw new PaymentCancelException(PaymentCancelException::NOT_FOUND, 'No payment ' . mb_substr($paymentId, 0, 64) . '.');
        $provider = $this->cancellable((string) $payment->provider) ? $this->providers->cancelProvider((string) $payment->provider) : null;

        if ($provider === null) {
            throw new PaymentCancelException(PaymentCancelException::UNSUPPORTED, 'The provider ' . $payment->provider . ' cannot cancel a payment.');
        }

        $own = self::operationState(self::SCOPE, $payment->uuid);
        // Only a cancel still to be sent is checked; one sent already is replayed or looked up whatever happened since.
        if ($own === null || $own === OperationState::PENDING->value) {
            self::check($payment);
        }

        $connection = $this->connection($payment)
            ?? throw new PaymentCancelException(PaymentCancelException::CONNECTION_UNAVAILABLE, 'The connection the payment was opened with is not active any more.');

        $operation = $this->runner->run(
            $this->operationRequest($payment, $connection),
            function (OperationContext $op) use ($payment, $connection, $provider, $actorId, $reason) {
                $fresh = DB::table('afina_payments')->where('id', $payment->id)->first();

                try {
                    self::check($fresh);
                } catch (PaymentCancelException $e) {
                    throw new OperationNotSentException($e->reason);
                }

                // Audit of the request that is sent; each call is logged by the caller.
                DB::table('afina_payments')->where('id', $payment->id)->whereNull('cancel_requested_at')->update(RowTimes::at('afina_payments', 'cancel_requested_at', Carbon::now()) + [
                    'cancel_requested_by' => mb_substr($actorId, 0, 191),
                    'cancel_reason' => mb_substr($reason, 0, 2000),
                ]);

                return self::answer($provider->cancelPayment($this->statusRequest($fresh, $connection), $op->idempotencyKey));
            },
            fn (OperationContext $op) => $this->recovered($provider, $payment, $connection, $op),
        );

        return $this->settle($payment, $connection, $operation);
    }

    /**
     * For the approval capture queue, which waits while a sent cancel is unsettled (running, unknown, or succeeded with
     * the payment still pending): settles it from its stored answer or a status lookup, never sending it. False when
     * aFina cannot settle it: no status lookup and NOT_EFFECTIVE_AFTER_MINUTES passed since its dispatch.
     */
    public function settleSent(object $payment): bool
    {
        $op = DB::table('afina_operations')->where('scope', self::SCOPE)->where('target', 'payment:' . $payment->uuid)->orderByDesc('id')->first();

        if ($op === null || !in_array($op->state, [OperationState::RUNNING->value, OperationState::UNKNOWN->value, OperationState::SUCCEEDED->value], true)) {
            return true;
        }

        $provider = $this->cancellable((string) $payment->provider) ? $this->providers->cancelProvider((string) $payment->provider) : null;

        if ($op->state !== OperationState::SUCCEEDED->value && !$provider instanceof ReportsPaymentStatus) {
            return !self::notEffectiveSince(OperationTimes::lastDispatchedAt($op) ?? OperationTimes::createdAt($op) ?? Carbon::now());
        }

        $connection = $this->connection($payment);

        if ($connection === null) {
            return true;
        }

        try {
            $this->settle($payment, $connection, $this->runner->run(
                $this->operationRequest($payment, $connection),
                static fn () => throw new OperationNotSentException('cancel_settle_only'),
                fn (OperationContext $c) => $this->recovered($provider, $payment, $connection, $c),
            ));
        } catch (PaymentCancelException) {
            // Only settle()'s not-sent branch throws; a cancel still to be sent is not this method's to settle.
        }

        return true;
    }

    private static function notEffectiveSince(\DateTimeInterface $dispatched): bool
    {
        return Carbon::instance($dispatched)->addMinutes(self::NOT_EFFECTIVE_AFTER_MINUTES)->lessThanOrEqualTo(Carbon::now());
    }

    /** @throws PaymentCancelException when the payment must not be canceled now */
    private static function check(?object $payment): void
    {
        if ($payment === null || $payment->status !== PaymentStatus::PENDING || $payment->collection_owner !== 'afina' || $payment->connection_id === '') {
            throw new PaymentCancelException(PaymentCancelException::NOT_PENDING, 'Only a pending payment collected by aFina can be canceled.');
        }

        if ($payment->remote_payment_id === null) {
            throw new PaymentCancelException(PaymentCancelException::UNSUPPORTED, 'The provider has not answered the payment\'s create yet.');
        }

        if (self::captureHolds($payment, self::operationState(ApprovalCaptures::SCOPE, $payment->uuid))) {
            throw new PaymentCancelException(PaymentCancelException::CAPTURE_IN_PROGRESS, 'An approval capture of this payment is queued, in flight or sent.');
        }
    }

    /** Whether an approval capture, whose operation has the state $capture, may have taken the money already. */
    public static function captureHolds(object $payment, ?string $capture): bool
    {
        // Succeeded: money taken whose facts could not be recorded yet (capture_error); the payment only looks pending.
        return ($payment->capture_due_at ?? null) !== null
            || in_array($capture, [OperationState::RUNNING->value, OperationState::UNKNOWN->value, OperationState::SUCCEEDED->value], true);
    }

    private static function operationState(string $scope, string $uuid): ?string
    {
        $state = DB::table('afina_operations')->where('scope', $scope)->where('target', 'payment:' . $uuid)->orderByDesc('id')->value('state');

        return $state === null ? null : (string) $state;
    }

    private function connection(object $payment): ?Connection
    {
        try {
            $connection = $this->connections->get($payment->connection_id);
        } catch (ConnectionException) {
            return null;
        }

        return $connection->status() === 'active' && $connection->environment() === $payment->environment
            && $connection->accountKey() === $payment->account_key ? $connection : null;
    }

    /** Built from the stored payment only: neither the operator nor the reason, so every request of the payment hashes the same. */
    private function operationRequest(object $payment, Connection $connection): OperationRequest
    {
        return new OperationRequest(
            idempotencyKey: 'afina.payment.cancel:' . $connection->id() . ':' . $payment->uuid,
            class: OperationClass::FINANCIAL_WRITE,
            body: [
                'payment_id' => $payment->uuid,
                'remote_payment_id' => $payment->remote_payment_id,
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => $payment->currency,
            ],
            scope: self::SCOPE,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'payment:' . $payment->uuid,
            correlationId: self::context($payment)->correlationId,
            causationId: 'cancel:' . $payment->uuid,
            recovery: RecoveryStrategy::QUERY,
        );
    }

    private function statusRequest(object $payment, Connection $connection): PaymentStatusRequest
    {
        return new PaymentStatusRequest($connection, self::context($payment),
            new ScopedCredentials(fn () => $this->connections->credentials($connection->id())), PendingPayment::fromRow($payment));
    }

    /** What the runner stores: a canceled or final answer; an unclear one keeps the operation unknown. */
    private static function answer(PaymentCancelResult $result): array
    {
        return $result->status === PaymentCancelResult::UNKNOWN ? throw new \RuntimeException('Provider cancel outcome unknown.') : $result->toArray();
    }

    /**
     * A lookup proves the payment final (cancel arrived, or it was captured or failed before), or nothing: a payment
     * still open does not prove the cancel was never received, so it is never sent again. Only one still open and
     * approved NOT_EFFECTIVE_AFTER_MINUTES after the dispatch ends the cancel as failed (not effective): the payer's
     * approval is captured then. Should the cancel still land, the provider serialises it with that capture on the one
     * order, so either the capture is refused (one PaymentFailed) or the cancel is; the money is never taken twice.
     */
    private function recovered(CancelsPayment $provider, object $payment, Connection $connection, OperationContext $op): Recovery
    {
        if (!$provider instanceof ReportsPaymentStatus) {
            return Recovery::inconclusive('The provider cannot report the payment status.');
        }

        $fresh = DB::table('afina_payments')->where('id', $payment->id)->first();
        $reported = array_values(array_filter($provider->paymentStatus($this->statusRequest($fresh, $connection))->facts,
            static fn (ProviderFact $f) => self::belongs($f, $fresh)));
        $facts = array_values(array_filter($reported, static fn (ProviderFact $f) => in_array($f->kind, self::FINAL_KINDS, true)));

        if ($facts === []) {
            $approved = array_filter($reported, static fn (ProviderFact $f) => $f->kind === FactKind::APPROVED) !== [];
            $dispatched = $op->lastDispatchedAt ?? $op->createdAt;

            return $approved && $dispatched !== null && self::notEffectiveSince($dispatched)
                ? Recovery::failed(self::NOT_EFFECTIVE)
                : Recovery::inconclusive('The payment is still open or its state is unclear.');
        }

        $closed = array_filter($facts, static fn (ProviderFact $f) => in_array($f->kind, [FactKind::CANCELED, FactKind::EXPIRED], true));

        return Recovery::found((count($closed) === count($facts) ? PaymentCancelResult::canceled(...$facts) : PaymentCancelResult::alreadyFinal(...$facts))->toArray());
    }

    private function settle(object $payment, Connection $connection, OperationResult $operation): string
    {
        if ($operation->state === OperationState::PENDING) {
            // Not sent: the payment changed between the first check and the dispatch; say why.
            self::check(DB::table('afina_payments')->where('id', $payment->id)->first());

            return self::UNKNOWN;
        }

        if ($operation->state === OperationState::RUNNING) {
            return self::BUSY;
        }

        if ($operation->state !== OperationState::SUCCEEDED) {
            return self::UNKNOWN; // pending stays pending; the K58 status lookups or a notification decide
        }

        $result = PaymentCancelResult::fromArray((array) $operation->result);
        $facts = array_values(array_filter($result->facts, static fn (ProviderFact $f) => self::belongs($f, $payment)));

        if ($result->status === PaymentCancelResult::CANCELED && $facts === []) {
            $facts = [new ProviderFact(FactKind::CANCELED, 'operator_cancel:' . $payment->uuid, (string) $payment->remote_payment_id, $payment->uuid,
                null, Timestamp::format(Carbon::now()), (string) $payment->method_code, reason: 'canceled_by_operator')];
        }

        try {
            $status = DB::transaction(function () use ($payment, $connection, $facts) {
                foreach ($facts as $fact) {
                    if ($fact->kind === FactKind::CAPTURE && ApprovalCaptures::capturedElsewhere($payment, $fact)) {
                        throw new QuarantineException(self::CAPTURE_CONFLICT);
                    }

                    $this->journal->apply($connection, $fact, 'cancel:' . $payment->uuid);
                }

                return DB::table('afina_payments')->where('id', $payment->id)->value('status');
            }, 3);
        } catch (QuarantineException $e) {
            if ($e->reason === self::CAPTURE_CONFLICT) {
                // Money reported under another payment's capture id: recorded nowhere, so an operator reviews it.
                CaptureErrors::store(DB::table('afina_payments')->where('id', $payment->id), self::CAPTURE_CONFLICT);
            }

            return self::UNKNOWN; // the provider still holds the state; the status lookups ask again
        }

        return match ($status) {
            PaymentStatus::CAPTURED, PaymentStatus::PARTIALLY_CAPTURED => self::CAPTURED,
            PaymentStatus::FAILED => $result->status === PaymentCancelResult::CANCELED ? self::CANCELED : self::FAILED,
            default => self::UNKNOWN,
        };
    }

    private static function belongs(ProviderFact $fact, object $payment): bool
    {
        return $fact->paymentRef !== null ? $fact->paymentRef === $payment->uuid
            : $payment->remote_payment_id !== null && $fact->remotePaymentId === $payment->remote_payment_id;
    }

    private static function context(object $payment): ExecutionContext
    {
        return ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR));
    }
}
