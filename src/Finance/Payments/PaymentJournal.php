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
use Elcreator\aFina\Finance\FinanceException;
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
 */
final class PaymentJournal
{
    public const APPLIED = 'applied';
    public const DUPLICATE = 'duplicate';
    public const UNCHANGED = 'unchanged';

    public function __construct(private EventPublisher $publisher)
    {
    }

    /**
     * @param string $causationId what led to the fact, e.g. the receipt; at most 64 bytes
     * @throws QuarantineException when the fact cannot be linked or applied safely
     */
    public function apply(ConnectionInterface $connection, ProviderFact $fact, string $causationId): string
    {
        if (DB::transactionLevel() === 0) {
            throw new FinanceException('Facts are applied inside the transaction that settles their receipt.');
        }

        $payment = $this->lockPayment($connection, $fact);

        // TODO(K12): also record the fact through the kernel CanonicalFactRegistry once it exists.
        return match ($fact->kind) {
            // A failure the provider proved is final: a late or replayed pending notice does not revive it.
            FactKind::PENDING => $payment->failure_fact_id !== null ? self::UNCHANGED : $this->advance($payment, PaymentStatus::PENDING, $fact, self::processing($payment)),
            FactKind::CAPTURE => $this->capture($payment, $connection, $fact, $causationId),
            FactKind::FAILURE, FactKind::EXPIRED, FactKind::CANCELED => $this->fail($payment, $fact, $causationId),
        };
    }

    /**
     * Links by the remote payment id, which must agree with the fact's own payment
     * reference when it has one. When no payment of this connection has that remote
     * id, the reference alone links it, so another remote object of the same payment
     * (e.g. a PaymentIntent of a Checkout Session) still reaches it. Never by amount
     * or customer data.
     */
    private function lockPayment(ConnectionInterface $connection, ProviderFact $fact): object
    {
        $query = static fn () => DB::table('afina_payments')->where('connection_id', $connection->id());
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

        if ($payment->environment !== $connection->environment() || $payment->account_key !== $connection->accountKey()) {
            throw new QuarantineException('environment_mismatch');
        }

        return $payment;
    }

    private function advance(object $payment, string $status, ProviderFact $fact, array $extra = []): string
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

    private function fail(object $payment, ProviderFact $fact, string $causationId): string
    {
        if ($payment->failure_fact_id !== null) {
            return self::DUPLICATE;
        }

        if (PaymentStatus::fail($payment->status) === $payment->status) {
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
            'version' => (int) $payment->version + 1,
            'updated_at' => $now,
        ]);

        $this->publisher->publish($event);

        return self::APPLIED;
    }

    private function capture(object $payment, ConnectionInterface $connection, ProviderFact $fact, string $causationId): string
    {
        $money = $fact->money;

        if ($money->currency !== $payment->currency) {
            throw new QuarantineException('currency_mismatch');
        }

        $journal = DB::table('afina_transactions')
            ->where('provider', $payment->provider)
            ->where('account_key', $payment->account_key)
            ->where('environment', $payment->environment)
            ->where('provider_fact_id', $fact->providerFactId)
            ->where('type', FactKind::CAPTURE->value);

        if ($journal->exists()) {
            return self::DUPLICATE;
        }

        $captured = (int) $payment->captured_minor + $money->amount_minor;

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
            $event = PaymentCaptured::event($payment, $transaction, $context, $eventId, $fact->occurredAt, Timestamp::format($now));
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event'); // e.g. provider time far ahead of ours
        }

        DB::table('afina_transactions')->insert([
            'uuid' => $transaction->uuid,
            'fact_id' => $transaction->fact_id,
            'payment_id' => $payment->id,
            'connection_id' => $connection->id(),
            'provider' => $payment->provider,
            'account_key' => $payment->account_key,
            'environment' => $payment->environment,
            'type' => FactKind::CAPTURE->value,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'provider_fact_id' => $fact->providerFactId,
            'parent_fact_id' => null,
            'effect_code' => 'captured',
            'occurred_at' => Timestamp::parse($fact->occurredAt)->format('Y-m-d H:i:s.v'),
            'recorded_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.v'),
            'evidence_hash' => Jcs::hash($fact->evidence === [] ? new \stdClass() : $fact->evidence),
            'metadata' => Jcs::encode(['method_code' => $transaction->method_code]),
            'correlation_id' => $context->correlationId,
            'causation_id' => $causationId,
            'event_id' => $eventId,
        ]);

        $this->advance(
            $payment,
            $captured >= (int) $payment->amount_minor ? PaymentStatus::CAPTURED : PaymentStatus::PARTIALLY_CAPTURED,
            $fact,
            ['captured_minor' => $captured],
        );

        $this->publisher->publish($event);

        return self::APPLIED;
    }
}
