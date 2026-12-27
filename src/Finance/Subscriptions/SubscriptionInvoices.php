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
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\Payments\TransactionJournal;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\RowTimes;
use Illuminate\Database\Query\Builder;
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
 * - An invoice capture whose fact id is journaled already, or whose remote payment id names a payment already,
 *   uses that payment instead of opening one, when it carries no order and pays no other invoice; otherwise it is
 *   quarantined (invoice_payment_mismatch). A payment with captures announced already, without an allocation,
 *   leaves the invoice announced without an order: allocate() conflicts. A payment found by the invoice whose
 *   remote id differs from the fact's is quarantined (remote_payment_mismatch), so every key names one payment.
 * - SubscriptionInvoicePaid is published once per invoice, for the first capture linked to it.
 *
 * Every path locks the invoice row, then the money of its order (OrderMoneyLock), before its payment, so an
 * allocation and the first paid notification serialize on that row: either the capture sees the reserved order or the
 * allocation sees the payment. Before it looks a
 * payment up by remote id or opens one, a capture also locks a row keyed by connection and remote payment id
 * (afina_payment_remote_locks), so captures of different invoices with one remote id serialize as well.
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
    private const REMOTE_LOCKS = 'afina_payment_remote_locks';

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
            // A connection's environment never changes and is that of its payments. A plain read of the payment could
            // miss it in a caller's REPEATABLE READ snapshot and so lock it ahead of its order's money (OrderMoneyLock).
            $environment = DB::table('afina_connections')->where('id', $connectionId)->value('environment')
                ?? $this->paymentQuery($row, $connectionId, $invoiceRef)->value('environment');

            if ($environment !== null) {
                OrderMoneyLock::take((string) $environment, $commerceSource, $orderLocalType, $orderLocalId);
            }

            $payment = $this->lockedPayment($row, $connectionId, $invoiceRef);

            if ($row->allocated_at !== null) {
                if ([$row->commerce_source, $row->order_local_type, $row->order_local_id] !== [$commerceSource, $orderLocalType, $orderLocalId]) {
                    throw new AllocationConflictException($invoiceRef, $row->commerce_source, $row->order_local_type, $row->order_local_id);
                }

                // A paid invoice whose payment never got the reserved order still holds PaymentCaptured: applied now.
                if ($payment === null || !self::heldBy($row, $payment)) {
                    return new InvoiceAllocation(InvoiceAllocation::DUPLICATE, $invoiceRef, $payment?->uuid);
                }
            }

            $events = $this->link($row, $payment, $commerceSource, $orderLocalType, $orderLocalId);

            return new InvoiceAllocation($payment === null ? InvoiceAllocation::RESERVED : InvoiceAllocation::APPLIED, $invoiceRef, $payment?->uuid, $events);
        }, 3); // retried on a deadlock when it is the outermost transaction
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
     * Paid invoices whose PaymentCaptured waits for an allocation, oldest first, a page at a time: pass the last
     * `id` of a page as $afterId for the next one.
     *
     * @param string|null $commerceSource only invoices whose allocation names this source: `''` for those not allocated
     *        yet (nearly every held one), a source for those reserved to it whose payment still waits; null: all
     * @return list<array{id: int, connection_id: string, invoice_ref: string, subscription_ref: string, payment_id: string, environment: string,
     *         amount_minor: int, currency: string, paid_since: string}>
     */
    public function held(int $limit = 100, ?int $afterId = null, ?string $commerceSource = null): array
    {
        return DB::table(self::TABLE . ' as i')
            ->join('afina_payments as p', 'p.id', '=', 'i.payment_id')
            ->where('p.order_local_id', '')
            ->where(static fn ($q) => $q->whereNull('i.allocated_at')->orWhere('i.order_local_id', '<>', ''))
            ->when($afterId !== null, static fn ($q) => $q->where('i.id', '>', $afterId))
            ->when($commerceSource !== null, static fn ($q) => $q->where('i.commerce_source', $commerceSource))
            ->orderBy('i.id')
            ->limit(max(1, min(500, $limit)))
            ->get(['i.id', 'i.connection_id', 'i.invoice_ref', 'i.subscription_ref', 'p.uuid', 'p.environment', 'p.captured_minor', 'p.currency', 'p.created_at',
                ...(DB::connection()->getSchemaBuilder()->hasColumns('afina_payments', ['created_ts', 'day_zone']) ? ['p.created_ts', 'p.day_zone'] : [])])
            ->map(static fn (object $r) => [
                'id' => (int) $r->id,
                'connection_id' => (string) $r->connection_id,
                'invoice_ref' => (string) $r->invoice_ref,
                'subscription_ref' => (string) $r->subscription_ref,
                'payment_id' => (string) $r->uuid,
                'environment' => (string) $r->environment,
                'amount_minor' => (int) $r->captured_minor,
                'currency' => (string) $r->currency,
                'paid_since' => Timestamp::format(EventTime::told($r, 'created_at')),
            ])->values()->all();
    }

    /** Whether the payment pays a subscription invoice and has no order yet, so its PaymentCaptured is held. */
    public static function isHeld(int $paymentId): bool
    {
        return DB::table(self::TABLE . ' as i')->join('afina_payments as p', 'p.id', '=', 'i.payment_id')
            ->where('i.payment_id', $paymentId)->where('p.order_local_id', '')
            ->where(static fn ($q) => $q->whereNull('i.allocated_at')->orWhere('i.order_local_id', '<>', ''))->exists();
    }

    /** afina_payments.create_operation_key of the payment of an invoice. */
    public static function key(string $connectionId, string $invoiceRef): string
    {
        return self::KEY . $connectionId . ':' . hash('sha256', $invoiceRef);
    }

    /**
     * @internal For PaymentJournal, inside its transaction. The payment of the fact's invoice, locked; for a
     * capture it is opened when there is none yet, carrying the order reserved for the invoice, if any, unless
     * the capture is journaled already or its remote payment id names a payment: then that payment is linked to
     * the invoice (see adopt()).
     * @throws QuarantineException when that payment belongs to another invoice or to an order, or the invoice's
     *         payment has another remote id
     */
    public function payment(ConnectionInterface $connection, ProviderFact $fact): ?object
    {
        $invoice = $fact->invoice ?? throw new FinanceException('The fact settles no subscription invoice.');
        $key = self::key($connection->id(), $invoice->invoiceRef);
        $capture = $fact->kind === FactKind::CAPTURE;
        $row = $capture ? $this->row($connection->id(), $invoice->invoiceRef, $invoice->subscriptionRef)
            : $this->lockedRow($connection->id(), $invoice->invoiceRef);

        if ($row !== null) {
            OrderMoneyLock::take($connection->environment(), (string) $row->commerce_source, (string) $row->order_local_type, (string) $row->order_local_id);
        }

        $payment = $this->lockedPayment($row, $connection->id(), $invoice->invoiceRef);

        if ($payment !== null && $payment->remote_payment_id !== null && $payment->remote_payment_id !== $fact->remotePaymentId) {
            throw new QuarantineException('remote_payment_mismatch');
        }

        if ($payment !== null || !$capture) {
            return $payment;
        }

        $this->lockRemote($connection->id(), $fact->remotePaymentId);

        // The journal's own lookup, so a capture journaled already links the payment holding it instead of opening one.
        $journaled = TransactionJournal::find($connection->provider(), $connection->accountKey(), $connection->environment(), $fact->providerFactId, FactKind::CAPTURE);

        $existing = $journaled !== null
            ? DB::table('afina_payments')->where('id', $journaled->payment_id)->lockForUpdate()->first()
            : DB::table('afina_payments')->where('connection_id', $connection->id())->where('remote_payment_id', $fact->remotePaymentId)->lockForUpdate()->first();

        if ($existing !== null || $journaled !== null) {
            return $this->adopt($connection, $row, $existing, $fact, $journaled);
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
            'updated_at' => $now,
        ] + RowTimes::at('afina_payments', 'created_at', $now, true));

        $payment = DB::table('afina_payments')->where('create_operation_key', $key)->lockForUpdate()->first();
        DB::table(self::TABLE)->where('id', $row->id)->update(['payment_id' => $payment->id, 'subscription_ref' => $invoice->subscriptionRef, 'updated_at' => $now]);

        return $payment;
    }

    /** @internal Whether PaymentJournal holds the payment's PaymentCaptured: it pays an invoice and has no order yet. */
    public function holds(object $payment): bool
    {
        $row = DB::table(self::TABLE)->where('payment_id', $payment->id)->first();

        return $row !== null && self::heldBy($row, $payment);
    }

    /**
     * @internal For PaymentJournal, before it locks a payment it found by a provider reference: locks the
     * invoice row of the payment, if it pays one, then the money of its order, in the order allocate() locks them.
     */
    public function lockFor(object $payment): void
    {
        $row = DB::table(self::TABLE)->where('payment_id', $payment->id)->lockForUpdate()->first();
        // A held payment gets the order reserved for its invoice, if any, when a refund releases it.
        $order = (string) $payment->order_local_id === '' && $row !== null ? $row : $payment;

        OrderMoneyLock::take((string) $payment->environment, (string) $order->commerce_source, (string) $order->order_local_type, (string) $order->order_local_id);
    }

    /**
     * @internal For PaymentJournal: a capture of an invoice was journaled; publishes SubscriptionInvoicePaid for
     * the first one linked to the invoice.
     * @throws QuarantineException when the fact does not make a valid event
     */
    public function paid(ConnectionInterface $connection, object $payment, ProviderFact $fact, string $factId, ExecutionContext $context): void
    {
        $invoice = $fact->invoice;
        $row = $this->lockedRow($connection->id(), $invoice->invoiceRef);

        if ($row === null || $row->paid_fact_id !== null) {
            return;
        }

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
                'service_periods' => ServicePeriod::arrays($invoice->servicePeriods),
            ], PaymentCaptured::SOURCE, $connection->id(), $fact->occurredAt, correlationId: $context->correlationId, causationId: $context->causationId);
        } catch (InvalidEventException) {
            throw new QuarantineException('invalid_event');
        }

        DB::table(self::TABLE)->where('id', $row->id)->update(['paid_fact_id' => $factId, 'updated_at' => Carbon::now()]);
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

        if ($row === null || !self::heldBy($row, $payment)) {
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
    private function lockedPayment(?object $row, string $connectionId, string $invoiceRef): ?object
    {
        return $this->paymentQuery($row, $connectionId, $invoiceRef)->lockForUpdate()->first();
    }

    private function paymentQuery(?object $row, string $connectionId, string $invoiceRef): Builder
    {
        $payments = DB::table('afina_payments');

        return $row?->payment_id !== null ? $payments->where('id', $row->payment_id) : $payments->where('create_operation_key', self::key($connectionId, $invoiceRef));
    }

    /**
     * Whether the PaymentCaptured of an invoice payment waits for an order: the payment has none, and the invoice
     * was not linked to a capture already announced without one (adopt()).
     */
    private static function heldBy(object $row, object $payment): bool
    {
        return (string) $payment->order_local_id === '' && ($row->allocated_at === null || (string) $row->order_local_id !== '');
    }

    /**
     * Links the invoice to a payment the capture already names: the one it was journaled against, or the one
     * with its remote payment id. That payment must carry no order and pay no other invoice. When it has
     * captures announced already, without an allocation, the invoice is announced without an order, so no
     * order may be reserved for it; otherwise a reserved order is written onto the payment.
     * @throws QuarantineException otherwise
     */
    private function adopt(ConnectionInterface $connection, object $row, ?object $payment, ProviderFact $fact, ?object $journaled): object
    {
        $announced = $payment !== null && DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', FactKind::CAPTURE->value)->exists();

        if ($payment === null || $payment->connection_id !== $connection->id() || (string) $payment->order_local_id !== ''
            || ($announced && $row->allocated_at !== null)
            || ($payment->remote_payment_id !== null && $payment->remote_payment_id !== $fact->remotePaymentId)
            || ($journaled !== null && ((int) $journaled->amount_minor !== $fact->money->amount_minor || $journaled->currency !== $fact->money->currency))
            || DB::table(self::TABLE)->where('payment_id', $payment->id)->where('id', '<>', $row->id)->exists()) {
            throw new QuarantineException('invoice_payment_mismatch');
        }

        $now = Carbon::now();
        $link = ['payment_id' => $payment->id, 'subscription_ref' => $fact->invoice->subscriptionRef, 'updated_at' => $now];

        if ($announced) {
            $link += ['commerce_source' => '', 'order_local_type' => '', 'order_local_id' => '', 'allocated_at' => $now];
        } elseif ($row->allocated_at !== null) {
            DB::table('afina_payments')->where('id', $payment->id)->update(['commerce_source' => $row->commerce_source,
                'order_local_type' => $row->order_local_type, 'order_local_id' => $row->order_local_id, 'version' => (int) $payment->version + 1, 'updated_at' => $now]);
        }

        DB::table(self::TABLE)->where('id', $row->id)->update($link);
        $payment = DB::table('afina_payments')->where('id', $payment->id)->lockForUpdate()->first();

        // The journal skips a capture it has, so its SubscriptionInvoicePaid is published here.
        if ($journaled !== null) {
            $context = ExecutionContext::fromArray(json_decode($payment->context, true, 512, JSON_THROW_ON_ERROR))
                ->withCausation((string) ($journaled->causation_id ?? 'invoice'));
            $this->paid($connection, $payment, $fact, (string) $journaled->fact_id, $context);
        }

        return $payment;
    }

    /** Locks the row of a connection's remote payment id, created when missing; after the invoice row, before the payment. */
    private function lockRemote(string $connectionId, string $remotePaymentId): void
    {
        if ($remotePaymentId === '') {
            return;
        }

        // Insert first, as row() does: a locking read of a missing key would take a gap lock.
        DB::table(self::REMOTE_LOCKS)->insertOrIgnore(['connection_id' => $connectionId, 'remote_payment_id' => $remotePaymentId, 'created_at' => Carbon::now()]);
        DB::table(self::REMOTE_LOCKS)->where('connection_id', $connectionId)->where('remote_payment_id', $remotePaymentId)->lockForUpdate()->first();
    }

    /** The invoice row, created when missing, locked. */
    private function row(string $connectionId, string $invoiceRef, string $subscriptionRef = ''): object
    {
        // Insert first, then lock the row by its unique key: a locking read of a missing key would take an InnoDB gap
        // lock. An ignored duplicate insert takes a shared lock on the existing row, which FOR UPDATE then upgrades.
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
        $captures = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', FactKind::CAPTURE->value)->orderBy('id')->get();
        OrderMoneyLock::note($payment, $captures->map(static fn (object $c) => (string) $c->fact_id)->all());

        foreach ($captures as $capture) {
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
