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
use Elcreator\aFina\Finance\Events\PaymentRefunded;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\TransactionJournal;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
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
 * A treatment the source gives is kept in the journal row's metadata and published as `treatment`; without one the
 * event is as it always was. A capture whose treatment is unknown opens a question for a person; decideTreatment() answers it
 * when the source learns the treatment first.
 *
 * refund() records money of such a capture that went back to its source, or that the source took back, as a confirmed
 * afina_refunds row, a journal refund row naming the capture and a canonical `PaymentRefunded` with the gateway shape
 * and no connection, inside the caller's transaction as well. One refund per source and reference, as for captures.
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

    /**
     * Records money of an internal capture that went back to its source or that the source took back. A repeat with the
     * same arguments returns the first refund; other arguments and an unknown capture throw, more than it still holds throws
     * InternalRefundExceedsCapture.
     *
     * @throws FinanceException
     */
    public function refund(InternalRefund $refund): InternalRefundResult
    {
        if (DB::transactionLevel() === 0) {
            throw new FinanceException('An internal refund is recorded inside the transaction that returns its money.');
        }

        if (!$this->providers->hasInternalSource($refund->source)) {
            throw new FinanceException("Internal payment source {$refund->source} is not registered.");
        }

        if ($this->publisher instanceof OutboxPublisher && !$this->publisher->joins(DB::connection())) {
            throw new FinanceException('The outbox uses another database connection, so the refund could not commit with the caller.');
        }

        $key = self::refundKey($refund->source, $refund->reference);

        // A plain read first, as for a capture.
        if (DB::table('afina_refunds')->where('idempotency_key', $key)->exists()) {
            return $this->existingRefund(DB::table('afina_refunds')->where('idempotency_key', $key)->lockForUpdate()->first(), $refund);
        }

        try {
            return DB::transaction(fn () => $this->recordRefund($refund, $key));
        } catch (UniqueConstraintViolationException $e) {
            $existing = DB::table('afina_refunds')->where('idempotency_key', $key)->lockForUpdate()->first();

            return $existing !== null ? $this->existingRefund($existing, $refund) : throw $e;
        }
    }

    /**
     * The source now knows the treatment of a capture it recorded as unknown. Publishes PaymentTreatmentDecided and closes the
     * question in Reviews, in the caller's transaction; the capture itself does not change. A repeat, and a treatment a person
     * decided the same way before, returns a duplicate.
     *
     * @param string $reference the reference the capture was recorded with
     * @param string $voucherTreatment one of TreatmentDecisions::TREATMENTS
     * @param string $actor who told the source; an agent's `mcp:` id is refused, as only a person decides
     * @throws TreatmentNeedsPerson when the actor is an agent
     * @throws TreatmentAlreadyDecided when another treatment is in force
     * @throws FinanceException
     */
    public function decideTreatment(string $source, string $reference, string $voucherTreatment, string $actor = '', string $reason = ''): TreatmentDecisionResult
    {
        if (DB::transactionLevel() === 0) {
            throw new FinanceException('A treatment is decided inside the transaction in which its source records it.');
        }

        if (!$this->providers->hasInternalSource($source)) {
            throw new FinanceException("Internal payment source {$source} is not registered.");
        }

        $payment = DB::table('afina_payments')->where('create_operation_key', self::captureKey($source, $reference))->value('uuid')
            ?? throw new FinanceException("No internal capture {$source}/{$reference} is recorded.");

        return (new TreatmentDecisions($this->publisher))->decide((string) $payment, $voucherTreatment, TreatmentDecisions::SOURCE, $actor, $reason);
    }

    /** The `afina_refunds.idempotency_key` of a source's refund reference, whichever capture it refunds. */
    public static function refundKey(string $source, string $reference): string
    {
        return 'afina.internal.refund:' . $source . ':' . hash('sha256', $reference);
    }

    /** Payment intent key: source and reference only, so a reference never captures twice, whatever the environment. */
    private static function key(InternalCapture $capture): string
    {
        return self::captureKey($capture->source, $capture->reference);
    }

    private static function captureKey(string $source, string $reference): string
    {
        return 'afina.internal.capture:' . $source . ':' . hash('sha256', $reference);
    }

    /** By default the source movement caused the capture; a long reference is hashed to fit 64 bytes. */
    private static function causation(InternalCapture $capture): string
    {
        return self::causationOf($capture->source, $capture->reference);
    }

    private static function causationOf(string $source, string $reference): string
    {
        $causation = $source . ':' . $reference;

        return strlen($causation) <= 64 ? $causation : $source . ':sha256:' . substr(hash('sha256', $reference), 0, 32);
    }

    private static function methodCode(InternalCapture $capture): string
    {
        return $capture->methodCode !== '' ? $capture->methodCode : $capture->source;
    }

    /** @return array<string, string>|null sorted by key, so a database that reorders JSON keys compares equal */
    private static function treatmentOf(InternalCapture $capture): ?array
    {
        if ($capture->treatment === null) {
            return null;
        }

        $treatment = $capture->treatment->toArray();
        ksort($treatment);

        return $treatment;
    }

    /** @return array<string, mixed>|null */
    private static function storedTreatment(object $transaction): ?array
    {
        $metadata = is_string($transaction->metadata ?? null) ? json_decode($transaction->metadata, true) : null;
        $treatment = is_array($metadata) && is_array($metadata['treatment'] ?? null) ? $metadata['treatment'] : null;

        if ($treatment !== null) {
            ksort($treatment);
        }

        return $treatment;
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

        $created = RowTimes::at('afina_payments', 'created_at', $now, true);
        $zone = EventTime::zone($capture->dayZone, $capture->dayZoneAssumed ? EventTime::ASSUMED : EventTime::RECORDED);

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
            'updated_at' => $now,
        ] + (isset($created['day_zone']) ? $zone : []) + $created);

        $payment = DB::table('afina_payments')->where('create_operation_key', $key)->first();
        $transaction = (object) ([
            'uuid' => (string) Str::uuid(),
            'fact_id' => IntegrationEvent::newId(),
            'provider_fact_id' => $capture->reference,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'method_code' => $methodCode,
        ] + ($capture->treatment === null ? [] : ['treatment' => $capture->treatment->toArray()]));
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
            'metadata' => Jcs::encode(['method_code' => $methodCode] + ($capture->treatment === null ? [] : ['treatment' => $capture->treatment->toArray()])),
            'correlation_id' => $context->correlationId,
            'causation_id' => $context->causationId,
            'event_id' => $eventId,
        ], $zone);

        if ($capture->treatment?->role === CaptureTreatment::REVIEW) {
            TreatmentDecisions::ask((int) $payment->id, $now);
        }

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

        if (self::storedTreatment($transaction) !== self::treatmentOf($capture)) {
            throw new FinanceException("Internal capture {$capture->source}/{$capture->reference} was already recorded with another treatment.");
        }

        return new InternalCaptureResult(self::DUPLICATE, $payment->uuid, $transaction->uuid, $transaction->fact_id, (string) $transaction->event_id);
    }

    private function recordRefund(InternalRefund $refund, string $key): InternalRefundResult
    {
        $seen = DB::table('afina_payments')->where('create_operation_key', self::captureKey($refund->source, $refund->captureReference))->first();

        if ($seen === null || $seen->provider !== $refund->source || $seen->connection_id !== '') {
            throw new FinanceException("No internal capture {$refund->source}/{$refund->captureReference} is recorded.");
        }

        // The order's money before the payment row, as every writer of it.
        OrderMoneyLock::ofPayment($seen);
        $payment = DB::table('afina_payments')->where('id', $seen->id)->lockForUpdate()->first();
        $capture = TransactionJournal::findFor($payment, (string) $payment->remote_payment_id, FactKind::CAPTURE, true);
        $money = $refund->money;

        if ($capture === null || (int) $capture->payment_id !== (int) $payment->id) {
            throw new FinanceException("No internal capture {$refund->source}/{$refund->captureReference} is recorded.");
        }

        if ($money->currency !== $payment->currency) {
            throw new FinanceException('An internal refund is in the currency of its capture.');
        }

        // A plain read, as a locking one of no rows takes a gap lock that deadlocks two first refunds on InnoDB. The locked
        // payment row's refunded_minor is current; reservations come only from PaymentRefunder, which refuses internal payments.
        $held = DB::table('afina_refunds')->where('payment_id', $payment->id)->whereIn('status', RefundStatus::RESERVING)->get(['parent_fact_id', 'amount_minor']);
        $ofCapture = (int) $held->where('parent_fact_id', $capture->fact_id)->sum('amount_minor');

        if ($money->amount_minor > (int) $capture->amount_minor - $ofCapture || $money->amount_minor > (int) $payment->captured_minor - (int) $held->sum('amount_minor')
            || (int) $payment->refunded_minor + $money->amount_minor > (int) $payment->captured_minor) {
            // A repeat whose first refund an older snapshot (MySQL) did not show: the first, not a refusal.
            $existing = DB::table('afina_refunds')->where('idempotency_key', $key)->lockForUpdate()->first();

            return $existing !== null ? $this->existingRefund($existing, $refund)
                : throw new InternalRefundExceedsCapture("The internal refund {$refund->source}/{$refund->reference} is more than its capture still holds.");
        }

        $now = Carbon::now();
        $recordedAt = Timestamp::format($now);
        $occurredAt = $refund->occurredAt ?? $recordedAt;
        $frozen = ExecutionContext::fromArray(json_decode((string) $payment->context, true, 512, JSON_THROW_ON_ERROR));
        $context = new ExecutionContext($frozen->environment, $frozen->connectionId, $frozen->accountKey, $refund->correlationId ?? $frozen->correlationId,
            $refund->actorId, $refund->causationId ?? self::causationOf($refund->source, $refund->reference), $frozen->collectionOwner);
        $refundId = (string) Str::uuid();
        $transaction = (object) [
            'uuid' => (string) Str::uuid(),
            'fact_id' => IntegrationEvent::newId(),
            'parent_fact_id' => $capture->fact_id,
            'provider_fact_id' => $refund->reference,
            'parent_provider_ref' => $capture->provider_fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'method_code' => $payment->method_code,
            'refund_id' => $refundId,
            'reason' => $refund->reason,
        ];
        $eventId = IntegrationEvent::newId();

        try {
            $event = PaymentRefunded::event($payment, $transaction, $context, $eventId, $occurredAt, $recordedAt);
        } catch (InvalidEventException $e) {
            throw new FinanceException('The internal refund does not make a valid event, e.g. its time is far ahead: ' . $e->getMessage());
        }

        DB::table('afina_refunds')->insert([
            'uuid' => $refundId,
            'payment_id' => $payment->id,
            'parent_fact_id' => $capture->fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'status' => RefundStatus::CONFIRMED,
            'provider_refund_id' => $refund->reference,
            'fact_id' => $transaction->fact_id,
            'reason' => $refund->reason,
            'actor' => $refund->actorId,
            'idempotency_key' => $key,
            'updated_at' => $now,
        ] + RowTimes::at('afina_refunds', 'created_at', $now, true));

        TransactionJournal::insert($payment, '', FactKind::REFUND, [
            'uuid' => $transaction->uuid,
            'fact_id' => $transaction->fact_id,
            'amount_minor' => $money->amount_minor,
            'currency' => $money->currency,
            'provider_fact_id' => $refund->reference,
            'parent_fact_id' => $capture->fact_id,
            'effect_code' => 'refunded',
            'occurred_at' => Timestamp::parse($occurredAt)->format('Y-m-d H:i:s.v'),
            'recorded_at' => $now->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.v'),
            'evidence_hash' => Jcs::hash(['reference' => $refund->reference, 'source' => $refund->source]),
            'metadata' => Jcs::encode(['refund_id' => $refundId]),
            'correlation_id' => $context->correlationId,
            'causation_id' => $context->causationId,
            'event_id' => $eventId,
        ]);

        DB::table('afina_payments')->where('id', $payment->id)->update([
            'refunded_minor' => (int) $payment->refunded_minor + $money->amount_minor,
            'version' => (int) $payment->version + 1,
            'updated_at' => $now,
        ]);

        $this->publisher->publish($event);

        return new InternalRefundResult(self::APPLIED, $payment->uuid, $refundId, $transaction->uuid, $transaction->fact_id, $eventId);
    }

    private function existingRefund(object $row, InternalRefund $refund): InternalRefundResult
    {
        $payment = DB::table('afina_payments')->where('id', $row->payment_id)->first();

        if ($payment === null || $payment->create_operation_key !== self::captureKey($refund->source, $refund->captureReference)
            || (int) $row->amount_minor !== $refund->money->amount_minor || $row->currency !== $refund->money->currency) {
            throw new FinanceException("Internal refund {$refund->source}/{$refund->reference} was already recorded with different arguments.");
        }

        // A locking read, as for a repeated capture.
        $transaction = DB::table('afina_transactions')->where('fact_id', $row->fact_id)->sharedLock()->first();

        return new InternalRefundResult(self::DUPLICATE, $payment->uuid, $row->uuid, $transaction->uuid, $transaction->fact_id, (string) $transaction->event_id);
    }
}
