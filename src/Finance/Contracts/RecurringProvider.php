<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\SubscriptionCheckout;
use Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest;
use Elcreator\aFina\Finance\Data\SubscriptionRequest;
use Elcreator\aFina\Finance\Data\SubscriptionResult;
use Elcreator\aFina\Finance\Data\SubscriptionState;

/**
 * A payment provider that bills subscriptions itself (manifest capability `recurring`, which needs `webhooks`).
 * Finance calls the mutations only through the OperationRunner (Subscriptions\RecurringPayments), at most once
 * per idempotency key. Providers return DTOs and never persist or publish.
 *
 * The provider charges, renews and retries on its own. Its notifications report the subscription state
 * (a SubscriptionState in ProviderFacts) and each invoice: a paid one as a CAPTURE fact, a failed attempt as a
 * FAILURE fact, both carrying ProviderFact::$invoice.
 */
interface RecurringProvider
{
    /** Opens a hosted checkout for a new subscription to $request->priceRef; nothing is charged before the customer finishes. */
    public function checkout(SubscriptionCheckoutRequest $request): SubscriptionCheckout;

    /**
     * Moves the subscription to $request->priceRef now and invoices the prorated difference at once; the renewal
     * date stays. It also drops a scheduled change; to the current price it only drops one.
     */
    public function changePriceNow(SubscriptionRequest $request): SubscriptionResult;

    /**
     * Schedules $request->priceRef from the end of the current period. The provider applies it itself (e.g. a
     * Stripe Subscription Schedule), so the renewal is billed at the new price whatever the site does; the state
     * reports it as its pendingChange until then. It replaces a change scheduled before.
     */
    public function schedulePriceChange(SubscriptionRequest $request): SubscriptionResult;

    /** Ends the subscription at the period end ($request->atPeriodEnd) or now. No refund is made here. */
    public function cancel(SubscriptionRequest $request): SubscriptionResult;

    /** Takes back a cancel at the period end before that end. */
    public function resume(SubscriptionRequest $request): SubscriptionResult;

    /** Read only: the subscription as the provider holds it now. */
    public function subscription(SubscriptionRequest $request): SubscriptionState;
}
