<?php

namespace Elcreator\aFina\Finance\Internal;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\TransactionJournal;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records money taken by an internal payment source (registered with
 * `ProviderRegistry::registerInternalSource()`) as a captured payment, a journal row and a
 * canonical `PaymentCaptured`, inside the caller's transaction: the source's own debit, the
 * capture and its event commit or vanish together.
 *
 * The event has the gateway shape; `provider` is the source id, `provider_ref` the source
 * reference, `provider_account` empty and the envelope has no connection. One capture per
 * source and reference: a repeat with the same arguments returns the first, other arguments throw.
 *
 * Refunds back to a source are not recorded yet: Finance has no refund event. The result's
 * fact id is the parent a future refund fact will name.
 */
final class InternalPayments
{
    public const APPLIED = 'applied';
    public const DUPLICATE = 'duplicate';

    public function __construct(private ProviderRegistry $providers, private EventPublisher $publisher)
    {
    }

    /** @throws FinanceException */
    public function capture(InternalCapture $capture): InternalCaptureResult
    {
        if (DB::transactionLevel() === 0) {
            throw new FinanceException('An internal capture is recorded inside the transaction that takes its money.');
        }

        if (!$this->providers->hasInternalSource($capture->source)) {
            throw new FinanceException("Internal payment source {$capture->source} is not registered.");
        }

        if ($this->publisher instanceof OutboxPublisher && !$this->publisher->joins(DB::connection())) {
            throw new FinanceException('The outbox uses another database connection, so the capture could not commit with the caller.');
        }

        $key = self::key($capture);

        // A plain read first: a locking read of a row not there yet takes a gap lock that deadlocks two first inserts on InnoDB.
        if (DB::table('afina_payments')->where('create_operation_key', $key)->exists()) {
            return $this->existing(DB::table('afina_payments')->where('create_operation_key', $key)->lockForUpdate()->first(), $capture);
        }

        try {
            // A savepoint: a lost race rolls back only this attempt, not the caller's transaction.
            return DB::transaction(fn () => $this->record($capture, $key));
        } catch (UniqueConstraintViolationException $e) {
            $existing = DB::table('afina_payments')->where('create_operation_key', $key)->lockForUpdate()->first();

            return $existing !== null ? $this->existing($existing, $capture) : throw $e;
        }
    }

    /** Payment intent key: source and reference only, so a reference never captures twice, whatever the environment. */
    private static function key(InternalCapture $capture): string
    {
        return 'afina.internal.capture:' . $capture->source . ':' . hash('sha256', $capture->reference);
    }

    /** By default the source movement caused the capture; a long reference is hashed to fit 64 bytes. */
    private static function causation(InternalCapture $capture): string
    {
        $causation = $capture->source . ':' . $capture->reference;

        return strlen($causation) <= 64 ? $causation : $capture->source . ':sha256:' . substr(hash('sha256', $capture->reference), 0, 32);
    }

    private static function methodCode(InternalCapture $capture): string
    {
        return $capture->methodCode !== '' ? $capture->methodCode : $capture->source;
    }

    private function record(InternalCapture $capture, string $key): InternalCaptureResult
    {
        $now = Carbon::now();
        $recordedAt = Timestamp::format($now);
        $occurredAt = $capture->occurredAt ?? $recordedAt;
        $context = new ExecutionContext($capture->environment, '', '', $capture->correlationId ?? (string) Str::uuid(), $capture->actorId,
            $capture->causationId ?? self::causation($capture));
        $money = $capture->money;
        $methodCode = self::methodCode($capture);

        if (!$capture->shopRecorded) {
            OrderMoneyLock::take($capture->environment, $capture->commerceSource, $capture->orderLocalType, $capture->orderLocalId);
        }

        DB::table('afina_payments')->insert([
            'uuid' => (string) Str::uuid(),
            'connection_id' => '',
            'provider' => $capture->source,
            'account_key' => '',
            'environment' => $capture->environment,
            'collection_owner' => $context->collectionOwner,
            'commerce_source' => $capture->commerceSource,
            'order_local_type' => $capture->orderLocalType,
            'order_local_id' => $capture->orderLocalId,
            'context' => Jcs::encode($context->toArray()),
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'ledger_kind' => $capture->ledgerKind,
            'method_code' => $methodCode,
            'status' => PaymentStatus::CAPTURED,
            'captured_minor' => $money->amount_minor,
            'remote_payment_id' => $capture->reference,
            'create_operation_key' => $key,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $payment = DB::table('afina_payments')->where('create_operation_key', $key)->first();
        $transaction = (object) [
            'uuid' => (string) Str::uuid(),
            'fact_id' => IntegrationEvent::newId(),
            'provider_fact_id' => $capture->reference,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'method_code' => $methodCode,
        ];
        $eventId = IntegrationEvent::newId();

        try {
            $event = PaymentCaptured::event($payment, $transaction, $context, $eventId, $occurredAt, $recordedAt);
        } catch (InvalidEventException $e) {
            throw new FinanceException('The internal capture does not make a valid event, e.g. its time is far ahead: ' . $e->getMessage());
        }

        TransactionJournal::insert($payment, '', FactKind::CAPTURE, [
            'uuid' => $transaction->uuid,
            'fact_id' => $transaction->fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'provider_fact_id' => $capture->reference,
            'parent_fact_id' => null,
            'effect_code' => 'captured',
            'occurred_at' => Timestamp::parse($occurredAt)->format('Y-m-d H:i:s.v'),
            'recorded_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.v'),
            'evidence_hash' => Jcs::hash(['reference' => $capture->reference, 'source' => $capture->source]),
            'metadata' => Jcs::encode(['method_code' => $methodCode]),
            'correlation_id' => $context->correlationId,
            'causation_id' => $context->causationId,
            'event_id' => $eventId,
        ]);

        if (!$capture->shopRecorded) {
            OrderMoneyLock::note($payment, [$transaction->fact_id]);
        }

        $this->publisher->publish($event);

        return new InternalCaptureResult(self::APPLIED, $payment->uuid, $transaction->uuid, $transaction->fact_id, $eventId);
    }

    private function existing(object $payment, InternalCapture $capture): InternalCaptureResult
    {
        if ((int) $payment->amount_minor !== $capture->money->amount_minor || $payment->currency !== $capture->money->currency
            || $payment->environment !== $capture->environment || $payment->ledger_kind !== $capture->ledgerKind
            || $payment->commerce_source !== $capture->commerceSource || $payment->order_local_type !== $capture->orderLocalType
            || $payment->order_local_id !== $capture->orderLocalId || $payment->method_code !== self::methodCode($capture)) {
            throw new FinanceException("Internal capture {$capture->source}/{$capture->reference} was already recorded with different arguments.");
        }

        // A locking read: after a lost race a plain read of the caller's older snapshot misses the winner's row.
        $transaction = TransactionJournal::findFor($payment, (string) $payment->remote_payment_id, FactKind::CAPTURE, true);

        return new InternalCaptureResult(self::DUPLICATE, $payment->uuid, $transaction->uuid, $transaction->fact_id, (string) $transaction->event_id);
    }
}
