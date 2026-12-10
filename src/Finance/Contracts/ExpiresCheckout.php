<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\CheckoutExpiryRequest;
use Elcreator\aFina\Finance\Data\SubscriptionCheckout;

/**
 * Optional capability of a RecurringProvider: closing a hosted checkout before its own expiry (e.g. Stripe
 * `checkout.sessions.expire`), so a site can open a new one at once. A provider without it keeps working;
 * RecurringPayments::expireCheckout() refuses for it and the caller waits for SubscriptionCheckout::$expiresAt.
 */
interface ExpiresCheckout extends RecurringProvider
{
    /**
     * Closes the checkout $request->checkoutRef. CONFIRMED when it is closed now or was already expired, REJECTED
     * without effect when the customer finished it (`checkout_completed`) or it is unknown (`resource_missing`),
     * UNKNOWN when the answer is unclear. Nothing is charged or refunded.
     */
    public function expireCheckout(CheckoutExpiryRequest $request): SubscriptionCheckout;
}
