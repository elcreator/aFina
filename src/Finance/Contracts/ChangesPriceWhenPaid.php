<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\SubscriptionRequest;
use Elcreator\aFina\Finance\Data\SubscriptionResult;

/**
 * Optional capability of a RecurringProvider: a price change now that takes effect only once its prorated top-up
 * is paid (Stripe `payment_behavior=pending_if_incomplete`). A provider without it keeps working;
 * RecurringPayments::changePriceNow(whenPaid: true) refuses for it, never falling back to an unpaid upgrade.
 */
interface ChangesPriceWhenPaid extends RecurringProvider
{
    /**
     * Invoices the prorated difference to $request->priceRef at once and moves the subscription only when that
     * invoice is paid. PENDING with a state that still bills the old price and names the unpaid invoice as its
     * SubscriptionState::$pendingUpdate; CONFIRMED with the new price when nothing was left to pay; REJECTED without
     * effect when the charge was refused (e.g. `card_declined`); UNKNOWN otherwise. Once the invoice is paid the
     * provider reports the new price by notification, as an ordinary state change.
     */
    public function changePriceWhenPaid(SubscriptionRequest $request): SubscriptionResult;
}
