<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Contracts\CancelsPayment;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Contracts\TellsPaymentDeadline;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Payments\PaymentSettlementException;
use Elcreator\aFina\Payments\PaymentSettlements;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;

/**
 * What a person can find out about a payment that is not settled. Of a pending one: the scheduled status lookup, now
 * (check()). Of a payment whose create has no known outcome (`created` or `unknown`): settle() runs the payment's own
 * create operation (PaymentInitiator::lookUp()), so its lease keeps the buyer's retry and a second person out, and it
 * never reaches the provider's create().
 *
 * Who else writes the payment meanwhile: the buyer's call (the same operation and the same record()), and a notification
 * or status lookup (PaymentJournal, under the row lock record() takes too). An interrupted lookup leaves the operation
 * unknown, or settled and not recorded; the next lookup or checkout goes on from there.
 */
final class PaymentLookups implements PaymentSettlements
{
    /** A payment this young may still be between its row and its create call in the buyer's checkout. */
    public const FRESH_MINUTES = 5;
    /** The pause between two checks, as for a checkout retry. */
    public const CHECK_SECONDS = 60;

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentInitiator $initiator,
        private PendingPayments $pending,
    ) {
    }

    public function settle(string $paymentId): string
    {
        $payment = DB::table('afina_payments')->where('uuid', $paymentId)->first()
            ?? throw new PaymentSettlementException(PaymentSettlementException::NOT_FOUND, 'No payment ' . mb_substr($paymentId, 0, 64) . '.');

        // A repeated click, or one after another person's.
        if ($payment->status === PaymentStatus::FAILED && $payment->failure_code === self::NEVER_ARRIVED) {
            return self::ENDED;
        }

        if (!self::unclear($payment)) {
            throw new PaymentSettlementException(PaymentSettlementException::NOT_UNCLEAR, 'The state of this payment is known, or aFina did not open it.');
        }

        $connection = $this->connection($payment)
            ?? throw new PaymentSettlementException(PaymentSettlementException::CONNECTION_UNAVAILABLE, 'The connection the payment was opened with is not active any more.');
        $provider = $this->provider((string) $payment->provider);
        $this->refuse(self::blocked($payment, self::operation($payment), $provider === null ? null : $provider instanceof RecoversCreate));

        try {
            [$status, $operation, $asked] = $this->initiator->lookUp($payment, $connection);
        } catch (OperationConflictException) {
            return self::UNCLEAR; // the recorded create differs from the stored payment: nothing it says is about this one
        }

        if ($status === PaymentStatus::FAILED) {
            return DB::table('afina_payments')->where('id', $payment->id)->value('failure_code') === self::NEVER_ARRIVED ? self::ENDED : self::FAILED;
        }

        if ($status !== PaymentStatus::CREATED && $status !== PaymentStatus::UNKNOWN) {
            return self::FOUND;
        }

        // The buyer's retry or another person took the operation since it was read.
        if (!$asked && in_array($operation->state, [OperationState::RUNNING, OperationState::UNKNOWN], true)) {
            $this->refuse([PaymentSettlementException::IN_PROGRESS, self::leaseEnd(self::operation($payment))]);
        }

        return self::UNCLEAR;
    }

    public function check(string $paymentId): string
    {
        $payment = DB::table('afina_payments')->where('uuid', $paymentId)->first()
            ?? throw new PaymentSettlementException(PaymentSettlementException::NOT_FOUND, 'No payment ' . mb_substr($paymentId, 0, 64) . '.');
        $refused = match (true) {
            $payment->status !== PaymentStatus::PENDING => [PaymentSettlementException::NOT_PENDING, 'Only a pending payment is checked.'],
            !$this->provider((string) $payment->provider) instanceof ReportsPaymentStatus => [PaymentSettlementException::NO_STATUS, 'The provider cannot report the state of a payment.'],
            $this->connection($payment) === null => [PaymentSettlementException::CONNECTION_UNAVAILABLE, 'The connection the payment was opened with is not active any more.'],
            $this->pending->askedWithin($payment, self::CHECK_SECONDS) => [PaymentSettlementException::JUST_ASKED, 'The provider was asked less than a minute ago.'],
            default => null,
        };

        if ($refused !== null) {
            throw new PaymentSettlementException(...$refused);
        }

        return $this->pending->refresh($paymentId, self::CHECK_SECONDS) ? self::CHANGED : self::UNCHANGED;
    }

    public function describe(array $payments): array
    {
        $payments = array_filter($payments, static fn (object $p) => in_array($p->status, [PaymentStatus::CREATED, PaymentStatus::UNKNOWN, PaymentStatus::PENDING], true));

        if ($payments === []) {
            return [];
        }

        // By the unique key of an operation: its target has no index.
        $key = static fn (object $p): string => $p->status === PaymentStatus::PENDING
            ? ApprovalCaptures::operationKey((string) $p->connection_id, (string) $p->uuid) : (string) $p->create_operation_key;
        $operations = DB::table('afina_operations')->whereIn('idempotency_key', array_values(array_map($key, $payments)))->get()->keyBy('idempotency_key');
        $connections = $out = [];

        foreach ($payments as $p) {
            $binding = implode('|', [$p->connection_id, $p->environment, $p->account_key]);
            $connections[$binding] ??= $this->connection($p) ?? false;
            $out[(string) $p->uuid] = $this->describeOne($p, $operations->get($key($p)), $connections[$binding] ?: null);
        }

        return $out;
    }

    /** @return array{blocked: ?string, look_up: bool, look_up_after: ?\DateTimeInterface, check: bool, payable_until: ?\DateTimeInterface} */
    private function describeOne(object $payment, ?object $operation, ?Connection $connection): array
    {
        $provider = $this->provider((string) $payment->provider);
        $pending = $payment->status === PaymentStatus::PENDING;
        $says = static fn (?string $blocked, bool $lookUp = false, ?\DateTimeInterface $after = null, ?\DateTimeInterface $until = null): array => [
            'blocked' => $blocked, 'look_up' => $lookUp, 'look_up_after' => $after,
            'check' => $pending && $connection !== null && $provider instanceof ReportsPaymentStatus, 'payable_until' => $until];

        if ($payment->collection_owner !== 'afina' || $payment->connection_id === '') {
            return $says(self::NOT_AFINA);
        }

        if ($connection === null) {
            return $says(self::CONNECTION_UNAVAILABLE);
        }

        if ($provider === null) {
            return $says(self::PROVIDER_MISSING);
        }

        if (!$pending) {
            $blocked = !self::unclear($payment) ? [PaymentSettlementException::NO_LOOKUP, null]
                : self::blocked($payment, $operation, $provider === null ? null : $provider instanceof RecoversCreate);

            return match ($blocked[0] ?? null) {
                null => $says(self::CREATE_UNCLEAR, true),
                PaymentSettlementException::IN_PROGRESS => $says(self::CREATE_IN_PROGRESS, after: $blocked[1]),
                default => $says(self::CREATE_NO_LOOKUP),
            };
        }

        if (PaymentCancels::captureHolds($payment, $operation?->state)) {
            return $says(self::CAPTURE_IN_PROGRESS);
        }

        if ($provider instanceof CancelsPayment) {
            return $says($payment->remote_payment_id === null ? self::CREATE_NO_LOOKUP : null); // also while the bank processes it: the provider decides
        }

        return ($payment->pending_stage ?? null) === PaymentStatus::PROCESSING ? $says(self::BANK_PROCESSING)
            : $says(self::NO_CANCEL, until: self::payableUntil($provider, $payment, $connection));
    }

    private static function payableUntil(?object $provider, object $payment, Connection $connection): ?\DateTimeInterface
    {
        try {
            return $provider instanceof TellsPaymentDeadline ? $provider->payableUntil(PendingPayment::fromRow($payment), $connection) : null;
        } catch (\Throwable) {
            return null; // a package's mistake never breaks the page
        }
    }

    /** Whether the outcome of the payment's create, sent by PaymentInitiator, is not known. */
    public static function unclear(object $payment): bool
    {
        return in_array($payment->status, [PaymentStatus::CREATED, PaymentStatus::UNKNOWN], true) && $payment->collection_owner === 'afina'
            && $payment->connection_id !== '' && str_starts_with((string) $payment->create_operation_key, PaymentInitiator::KEY);
    }

    /**
     * Why an unclear payment cannot be looked up now, and until when if that is known; null: it can.
     *
     * @param object|null $operation the payment's create operation
     * @param bool|null $recovers whether the provider has RecoversCreate; null: the provider is not installed
     * @return array{0: string, 1: ?\DateTimeInterface}|null
     */
    public static function blocked(object $payment, ?object $operation, ?bool $recovers): ?array
    {
        if ($recovers === null) {
            return [PaymentSettlementException::NO_LOOKUP, null];
        }

        // The payment knows of a create whose record is gone: no record is no proof that nothing was sent.
        if ($operation === null && ($payment->status !== PaymentStatus::CREATED || $payment->create_operation_id !== null)) {
            return [PaymentSettlementException::NO_LOOKUP, null];
        }

        if ($operation === null || $operation->state === OperationState::PENDING->value) {
            $created = EventTime::fixed($payment, 'created_at', EventTime::LATER);
            $settled = $created === null ? null : Carbon::instance($created)->addMinutes(self::FRESH_MINUTES);

            return $settled !== null && $settled->isFuture() ? [PaymentSettlementException::IN_PROGRESS, $settled] : null;
        }

        if (!in_array($operation->state, [OperationState::RUNNING->value, OperationState::UNKNOWN->value], true)) {
            return null; // settled, only not recorded on the payment
        }

        if (OperationTimes::leaseLive($operation, Carbon::now())) {
            return [PaymentSettlementException::IN_PROGRESS, self::leaseEnd($operation)];
        }

        return $recovers ? null : [PaymentSettlementException::NO_LOOKUP, null];
    }

    private static function operation(object $payment): ?object
    {
        return DB::table('afina_operations')->where('idempotency_key', $payment->create_operation_key)->first();
    }

    private static function leaseEnd(?object $operation): ?\DateTimeInterface
    {
        return $operation === null ? null : EventTime::read($operation, 'lease_until', EventTime::LATER);
    }

    /** @param array{0: string, 1: ?\DateTimeInterface}|null $blocked */
    private function refuse(?array $blocked): void
    {
        if ($blocked !== null) {
            throw new PaymentSettlementException($blocked[0], $blocked[0] === PaymentSettlementException::IN_PROGRESS
                ? 'The create of this payment is being worked on right now.' : 'The provider cannot tell what became of this create.', $blocked[1]);
        }
    }

    /** Null when its package is not installed or broken. */
    private function provider(string $provider): ?object
    {
        try {
            return $this->providers->provider($provider);
        } catch (\Throwable) {
            return null;
        }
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
}
