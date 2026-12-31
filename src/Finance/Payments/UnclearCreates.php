<?php

namespace Elcreator\aFina\Finance\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationTimes;
use Elcreator\aFina\Payments\PaymentSettlementException;
use Elcreator\aFina\Payments\PaymentSettlements;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Support\Facades\DB;

/**
 * A person's lookup of a payment whose create has no known outcome (`created` or `unknown`). It runs the payment's own
 * create operation (PaymentInitiator::lookUp()), so its lease keeps the buyer's retry and a second person out, and it
 * never reaches the provider's create().
 *
 * Who else writes the payment meanwhile: the buyer's call (the same operation and the same record()), and a notification
 * or status lookup (PaymentJournal, under the row lock record() takes too). An interrupted lookup leaves the operation
 * unknown, or settled and not recorded; the next lookup or checkout goes on from there.
 */
final class UnclearCreates implements PaymentSettlements
{
    /** A payment this young may still be between its row and its create call in the buyer's checkout. */
    public const FRESH_MINUTES = 5;

    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentInitiator $initiator,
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
        $this->refuse(self::blocked($payment, self::operation($payment), $this->recovers((string) $payment->provider)));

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

    private function recovers(string $provider): ?bool
    {
        try {
            return $this->providers->provider($provider) instanceof RecoversCreate;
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
