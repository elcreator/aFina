<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\RefundScanRequest;

/**
 * Optional for a payment provider: it can list the refunds a captured payment has at the provider (an authenticated
 * lookup), so a refund made in its dashboard whose notification was lost is still recorded. Finance asks it from
 * `afina:finance:recover` with a backoff, for a limited time after the capture. Providers without it record such a
 * refund only from a notification.
 */
interface ReportsRefunds
{
    /**
     * Only reads the remote. Returns one fact per refund of $request->payment the provider holds now, however it was
     * started: REFUND for money returned, REFUND_PENDING while it is on its way, REFUND_FAILED for one that failed or
     * was canceled. A refund is what a notification reports as one of these kinds: not a dispute, a chargeback or a
     * capture reversal.
     *
     * Each fact has the same providerFactId a notification of that refund would carry, so one reported both ways is
     * recorded once, and the refundRef of a refund aFina sent (from its metadata): without it aFina takes the refund
     * for one made outside. Each names $request->payment by remote id or payment reference, and its captureRef,
     * one of $request->captureRefs, when the payment has several captures. Report every refund on every call, recorded
     * or not. No facts: none, or the answer was unclear. Throw on a transport failure; the payment is asked again later.
     */
    public function refundsOf(RefundScanRequest $request): ProviderFacts;
}
