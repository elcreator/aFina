<?php

namespace Elcreator\aFina\Finance\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Subscriptions\SubscriptionEvents;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Subscription invoices and the order each paid period is allocated to (afina_subscription_invoices).
 *
 * A provider charges a renewal on its own, so its money arrives by notification only, before any order of
 * the period exists. PaymentJournal opens one payment per paid invoice (a CAPTURE fact carrying
 * ProviderFact::$invoice), journals the capture and publishes SubscriptionInvoicePaid at once, but holds the
 * capture's PaymentCaptured: its journal row already names the event id. allocate() then writes the order onto
 * the payment and publishes that PaymentCaptured with the allocation, so a refund of the period is a refund of
 * that order through PaymentRefunder, and the shop ledger records it like any other payment.
 *
 * - An allocation is idempotent by the provider invoice id: the same order again is a duplicate, another order
 *   an AllocationConflictException. It is never moved.
 * - An allocation made before the invoice is paid is reserved; the capture then publishes PaymentCaptured at once.
 * - Without a shop, allocateToSubscriptions() allocates to `commerce_source = subscriptions`.
 * - A refund fact for a held payment (e.g. a refund made in the provider's dashboard) first allocates it to
 *   `subscriptions` / `subscription_invoice` / the invoice id, so PaymentCaptured always precedes PaymentRefunded.
 * - held() lists paid invoices that wait for an allocation; nothing allocates them by a timer.
 *
 * Every path locks the invoice row before its payment, so an allocation and the first paid notification serialize
 * on that row: either the capture sees the reserved order or the allocation sees the payment.
 *
 * A failed attempt (a FAILURE fact carrying the invoice) publishes SubscriptionInvoiceFailed once per attempt
 * number, in any order, and touches no payment; after the invoice is paid, late failures are ignored.
 */
final class SubscriptionInvoices
{
    public const COMMERCE_SOURCE = 'subscriptions';
    /** Order type of an allocation to the invoice itself (allocateToSubscriptions() without a period, refund fallback). */
    public const INVOICE_TYPE = 'subscription_invoice';
    /** Order type of an allocation to a period record a package keeps without a shop. */
    public const PERIOD_TYPE = 'subscription_period';

    /** Prefix of afina_payments.create_operation_key of an invoice payment. */
    public const KEY = 'afina.subscription.invoice:';

    private const TABLE = 'afina_subscription_invoices';
    private const FAILURES = 'afina_subscription_invoice_failures';

    public function __construct(private EventPublisher $publisher)
    {
    }

    /**
     * Allocates the paid period of a provider invoice to an order created after the charge, or reserves the
     * order until the invoice is paid. Joins the caller's transaction, or runs its own.
     *
     * @param string $connectionId the payment connection the invoice came through (the envelope's connection_id)
     * @param string $invoiceRef the provider's invoice id (SubscriptionInvoicePaid `invoice_id`)
     * @param string $commerceSource the shop the order belongs to, e.g. `scommerce`
     * @param string $orderLocalType the order's type within that shop, e.g. `order`
     * @param string $orderLocalId the order id, at most 64 bytes
     * @throws AllocationConflictException when the invoice is allocated to another order
     * @throws FinanceException for an invalid order reference
     */
    public function allocate(string $connectionId, string $invoiceRef, string $commerceSource, string $orderLocalType, string $orderLocalId): InvoiceAllocation
    {
        if ($invoiceRef === '' || strlen($invoiceRef) > SubscriptionContract::MAX_REF || $connectionId === '' || strlen($connectionId) > 36) {
            throw new FinanceException('An allocation names a connection and an invoice id of 1 to ' . SubscriptionContract::MAX_REF . ' bytes.');
        }

        if (!preg_match('/^[a-z][a-z0-9_.-]{1,63}$/D', $commerceSource) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $orderLocalType)
            || $orderLocalId === '' || strlen($orderLocalId) > 64 || $orderLocalId !== trim($orderLocalId)) {
            throw new FinanceException('An allocation names a lowercase commerce source and order type and an order id of 1 to 64 bytes.');
        }

        return DB::transaction(function () use ($connectionId, $invoiceRef, $commerceSource, $orderLocalType, $orderLocalId) {
            $row = $this->row($connectionId, $invoiceRef);
            $payment = $this->lockedPayment($connectionId, $invoiceRef);

            if ($row->allocated_at !== null) {
                if ([$row->commerce_source, $row->order_local_type, $row->order_local_id] !== [$commerceSource, $orderLocalType, $orderLocalId]) {
                    throw new AllocationConflictException($invoiceRef, $row->commerce_source, $row->order_local_type, $row->order_local_id);
                }

                // A paid invoice whose payment never got the reserved order still holds PaymentCaptured: applied now.
                if ($payment === null || !self::waits($payment)) {
                    return new InvoiceAllocation(InvoiceAllocation::DUPLICATE, $invoiceRef, $payment?->uuid);
                }
            }

            $events = $this->link($row, $payment, $commerceSource, $orderLocalType, $orderLocalId);

            return new InvoiceAllocation($payment === null ? InvoiceAllocation::RESERVED : InvoiceAllocation::APPLIED, $invoiceRef, $payment?->uuid, $events);
        });
    }

    /**
     * The allocation for a site without a shop: `commerce_source = subscriptions`, to the package's own period
     * record (`subscription_period`) or, without one, to the invoice itself (`subscription_invoice`).
     */
    public function allocateToSubscriptions(string $connectionId, string $invoiceRef, ?string $periodId = null): InvoiceAllocation
    {
        return $periodId === null
            ? $this->allocate($connectionId, $invoiceRef, self::COMMERCE_SOURCE, self::INVOICE_TYPE, self::invoiceOrderId($invoiceRef))
            : $this->allocate($connectionId, $invoiceRef, self::COMMERCE_SOURCE, self::PERIOD_TYPE, $periodId);
    }

    /**
     * Paid invoices whose PaymentCaptured waits for an allocation, oldest first.
     *
     * @return list<array{connection_id: string, invoice_ref: string, subscription_ref: string, payment_id: string, environment: string,
     *         amount_minor: int, currency: string, paid_since: string}>
     */
    public function held(int $limit = 100): array
    {
        return DB::table(self::TABLE . ' as i')
            ->join('afina_payments as p', 'p.id', '=', 'i.payment_id')
            ->where('p.commerce_source', '')
            ->orderBy('i.id')
            ->limit(max(1, min(500, $limit)))
            ->get(['i.connection_id', 'i.invoice_ref', 'i.subscription_ref', 'p.uuid', 'p.environment', 'p.captured_minor', 'p.currency', 'p.created_at'])
            ->map(static fn (object $r) => [
                'connection_id' => (string) $r->connection_id,
                'invoice_ref' => (string) $r->invoice_ref,
                'subscription_ref' => (string) $r->subscription_ref,
                'payment_id' => (string) $r->uuid,
                'environment' => (string) $r->environment,
                'amount_minor' => (int) $r->captured_minor,
                'currency' => (string) $r->currency,
                'paid_since' => Timestamp::format(Carbon::parse((string) $r->created_at)),
            ])->values()->all();
    }

    /** Whether the payment pays a subscription invoice and has no order yet, so its PaymentCaptured is held. */
    public static function isHeld(int $paymentId): bool
    {
        return DB::table(self::TABLE . ' as i')->join('afina_payments as p', 'p.id', '=', 'i.payment_id')
            ->where('i.payment_id', $paymentId)->where('p.commerce_source', '')->exists();
    }

    /** afina_payments.create_operation_key of the payment of an invoice. */
    public static function key(string $connectionId, string $invoiceRef): string
    {
        return self::KEY . $connectionId . ':' . hash('sha256', $invoiceRef);
    }

    /**
     * @internal For PaymentJournal, inside its transaction. The payment of the fact's invoice, locked; for a
     * capture it is opened when there is none yet, carrying the order reserved for the invoice, if any.
     */
    public function payment(ConnectionInterface $connection, ProviderFact $fact): ?object
    {
        $invoice = $fact->invoice ?? throw new FinanceException('The fact settles no subscription invoice.');
        $key = self::key($connection->id(), $invoice->invoiceRef);
        $capture = $fact->kind === FactKind::CAPTURE;
        $row = $capture ? $this->row($connection->id(), $invoice->invoiceRef, $invoice->subscriptionRef)
            : $this->lockedRow($connection->id(), $invoice->invoiceRef);
        $payment = $this->lockedPayment($connection->id(), $invoice->invoiceRef);

        if ($payment !== null || !$capture) {
            return $payment;
        }

        $allocated = $row->allocated_at !== null;
        $now = Carbon::now();
        $context = new ExecutionContext($connection->environment(), $connection->id(), $connection->accountKey(), IntegrationEvent::newId());

        DB::table('afina_payments')->insert([
            'uuid' => (string) Str::uuid(),
            'connection_id' => $connection->id(),
            'provider' => $connection->provider(),
            'account_key' => $connection->accountKey(),
            'environment' => $connection->environment(),
            'collection_owner' => $context->collectionOwner,
            'commerce_source' => $allocated ? $row->commerce_source : '',
            'order_local_type' => $allocated ? $row->order_local_type : '',
            'order_local_id' => $allocated ? $row->order_local_id : '',
            'context' => Jcs::encode($context->toArray()),
            'amount_minor' => $fact->money->amount_minor,
            'currency' => $fact->money->currency,
            'ledger_kind' => 'final',
            'method_code' => $fact->methodCode,
            'status' => PaymentStatus::CREATED,
            'remote_payment_id' => $fact->remotePaymentId,
            'create_operation_key' => $key,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $payment = DB::table('afina_payments')->where('create_operation_key', $key)->lockForUpdate()->first();
        DB::table(self::TABLE)->where('id', $row->id)->update(['payment_id' => $payment->id, 'subscription_ref' => $invoice->subscriptionRef, 'updated_at' => $now]);

        return $payment;
    }

    /** @internal Whether PaymentJournal holds the payment's PaymentCaptured: it pays an invoice and has no order yet. */
    public function holds(object $payment): bool
    {
        return self::waits($payment) && DB::table(self::TABLE)->where('payment_id', $payment->id)->exists();
    }

    /**
     * @internal For PaymentJournal, before it locks a payment it found by a provider reference: locks the
     * invoice row of an invoice payment first, in the order allocate() locks them.
     */
    public function lockFor(object $payment): void
    {
        if (str_starts_with((string) $payment->create_operation_key, self::KEY)) {
            DB::table(self::TABLE)->where('payment_id', $payment->id)->lockForUpdate()->first();
        }
    }

    /**
     * @internal For PaymentJournal: the first capture of an invoice payment was journaled; publishes SubscriptionInvoicePaid.
     * @throws QuarantineException when the fact does not make a valid event
     */
    public function paid(ConnectionInterface $connection, object $payment, ProviderFact $fact, string $factId, ExecutionContext $context): void
    {
        $invoice = $fact->invoice;
        $empty = static fn (string $v): ?string => $v === '' ? null : $v;

        try {
            $event = SubscriptionEvents::event(SubscriptionContract::INVOICE_PAID, [
                'invoice_id' => $invoice->invoiceRef,
                'subscription_id' => $invoice->subscriptionRef,
                'provider' => $payment->provider,
                'provider_account' => $payment->account_key,
                'environment' => $payment->environment,
                'payment_id' => $payment->uuid,
                'fact_id' => $factId,
                'amount_minor' => $fact->money->amount_minor,
                'currency' => $fact->money->currency,
                'paid_at' => $fact->occurredAt,
                'billing_reason' => $invoice->billingReason,
                'period_start' => $invoice->periodStart,
                'period_end' => $invoice->periodEnd,
                'plan_ref' => $empty($invoice->planRef),
                'price_ref' => $empty($invoice->priceRef),
                'local_ref' => $invoice->localRef,
            ], PaymentCaptured::SOURCE, $connection->id(), $fact->occurredAt, correlationId: $context->correlationId, causationId: $context->causationId);
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event');
        }

        $this->publisher->publish($event);
    }

    /**
     * @internal For PaymentJournal: a failed attempt of an invoice. One SubscriptionInvoiceFailed per attempt
     * number; none once the invoice is paid.
     */
    public function failed(ConnectionInterface $connection, ProviderFact $fact, string $causationId): string
    {
        $invoice = $fact->invoice ?? throw new FinanceException('The fact settles no subscription invoice.');
        $row = $this->row($connection->id(), $invoice->invoiceRef, $invoice->subscriptionRef);

        if ($row->payment_id !== null) {
            return PaymentJournal::UNCHANGED;
        }

        $attempt = DB::table(self::FAILURES)->where('invoice_id', $row->id)->where('attempt', $invoice->attempt);

        if ($attempt->exists()) {
            return PaymentJournal::DUPLICATE;
        }

        $empty = static fn (string $v): ?string => $v === '' ? null : $v;

        try {
            $event = SubscriptionEvents::event(SubscriptionContract::INVOICE_FAILED, [
                'invoice_id' => $invoice->invoiceRef,
                'subscription_id' => $invoice->subscriptionRef,
                'provider' => $connection->provider(),
                'provider_account' => $connection->accountKey(),
                'environment' => $connection->environment(),
                'amount_minor' => $fact->money?->amount_minor,
                'currency' => $fact->money?->currency,
                'failed_at' => $fact->occurredAt,
                'attempt' => $invoice->attempt,
                'next_attempt_at' => $invoice->nextAttemptAt,
                'reason' => $fact->reason !== '' ? $fact->reason : $fact->kind->defaultReason(),
                'billing_reason' => $invoice->billingReason,
                'period_start' => $invoice->periodStart,
                'period_end' => $invoice->periodEnd,
                'plan_ref' => $empty($invoice->planRef),
                'price_ref' => $empty($invoice->priceRef),
                'local_ref' => $invoice->localRef,
            ], PaymentCaptured::SOURCE, $connection->id(), $fact->occurredAt, causationId: substr($causationId, 0, 64));
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event');
        }

        $now = Carbon::now();
        DB::table(self::FAILURES)->insert(['invoice_id' => $row->id, 'attempt' => $invoice->attempt, 'created_at' => $now]);
        DB::table(self::TABLE)->where('id', $row->id)->update(['subscription_ref' => $invoice->subscriptionRef, 'updated_at' => $now]);
        $this->publisher->publish($event);

        return PaymentJournal::APPLIED;
    }

    /**
     * @internal For PaymentJournal, before a refund of a held payment: applies the order reserved for the invoice
     * or, without one, allocates it to the invoice under `subscriptions`, and publishes its PaymentCaptured.
     * Returns the payment row as it is now, locked.
     */
    public function releaseHeld(object $payment): object
    {
        $row = DB::table(self::TABLE)->where('payment_id', $payment->id)->lockForUpdate()->first();

        if ($row === null || !self::waits($payment)) {
            return $payment;
        }

        $row->allocated_at !== null
            ? $this->link($row, $payment, (string) $row->commerce_source, (string) $row->order_local_type, (string) $row->order_local_id)
            : $this->link($row, $payment, self::COMMERCE_SOURCE, self::INVOICE_TYPE, self::invoiceOrderId((string) $row->invoice_ref));

        return DB::table('afina_payments')->where('id', $payment->id)->lockForUpdate()->first();
    }

    /** The invoice row, locked, or null. */
    private function lockedRow(string $connectionId, string $invoiceRef): ?object
    {
        return DB::table(self::TABLE)->where('connection_id', $connectionId)->where('invoice_ref', $invoiceRef)->lockForUpdate()->first();
    }

    /** The invoice's payment, locked, or null; lock its invoice row first. */
    private function lockedPayment(string $connectionId, string $invoiceRef): ?object
    {
        return DB::table('afina_payments')->where('create_operation_key', self::key($connectionId, $invoiceRef))->lockForUpdate()->first();
    }

    /** Whether an invoice payment has no order yet. */
    private static function waits(object $payment): bool
    {
        return (string) $payment->commerce_source === '';
    }

    /** The invoice row, created when missing, locked. */
    private function row(string $connectionId, string $invoiceRef, string $subscriptionRef = ''): object
    {
        // Insert only when missing: an ignored duplicate insert may leave a shared lock (InnoDB) that deadlocks two lockers.
        if (($row = $this->lockedRow($connectionId, $invoiceRef)) !== null) {
            return $row;
        }

        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore(['connection_id' => $connectionId, 'invoice_ref' => $invoiceRef, 'subscription_ref' => $subscriptionRef,
            'created_at' => $now, 'updated_at' => $now]);

        return DB::table(self::TABLE)->where('connection_id', $connectionId)->where('invoice_ref', $invoiceRef)->lockForUpdate()->first();
    }

    /**
     * Records the order on the invoice and, when it is paid, on its payment, then publishes the payment's held
     * PaymentCaptured events. @return list<string> their event ids
     */
    private function link(object $row, ?object $payment, string $commerceSource, string $orderLocalType, string $orderLocalId): array
    {
        $now = Carbon::now();
        $order = ['commerce_source' => $commerceSource, 'order_local_type' => $orderLocalType, 'order_local_id' => $orderLocalId];
        DB::table(self::TABLE)->where('id', $row->id)->update($order + ['allocated_at' => $row->allocated_at ?? $now, 'updated_at' => $now]);

        if ($payment === null) {
            return [];
        }

        DB::table('afina_payments')->where('id', $payment->id)->update($order + ['version' => (int) $payment->version + 1, 'updated_at' => $now]);
        $payment = DB::table('afina_payments')->where('id', $payment->id)->first();
        $context = ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR));
        $events = [];

        foreach (DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', FactKind::CAPTURE->value)->orderBy('id')->get() as $capture) {
            $metadata = json_decode((string) $capture->metadata, true) ?: [];
            $capturedAt = Timestamp::format(Carbon::parse((string) $capture->occurred_at, 'UTC'));
            $transaction = (object) [
                'uuid' => $capture->uuid,
                'fact_id' => $capture->fact_id,
                'provider_fact_id' => $capture->provider_fact_id,
                'amount_minor' => (int) $capture->amount_minor,
                'currency' => $capture->currency,
                'method_code' => (string) ($metadata['method_code'] ?? $payment->method_code),
            ];
            $fees = array_map(static fn ($fee) => PaymentFee::fromArray($fee), array_values((array) ($metadata['fees'] ?? [])));
            // The id the journal row named when the capture was recorded, so the event and the row agree.
            $event = PaymentCaptured::event($payment, $transaction, $context->withCausation((string) ($capture->causation_id ?? 'allocation')),
                (string) $capture->event_id, $capturedAt, max($capturedAt, Timestamp::format($now)), $fees);
            $this->publisher->publish($event);
            $events[] = $event->event_id;
        }

        return $events;
    }

    /** The order id of an allocation to the invoice itself; a long invoice id is hashed to fit 64 bytes. */
    private static function invoiceOrderId(string $invoiceRef): string
    {
        return strlen($invoiceRef) <= 64 ? $invoiceRef : 'sha256:' . substr(hash('sha256', $invoiceRef), 0, 57);
    }
}
