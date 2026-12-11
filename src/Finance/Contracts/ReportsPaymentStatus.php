<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFacts;

/**
 * Optional for a payment provider: it can read what became of a pending payment (an authenticated status
 * lookup), for a provider that notifies only on success, or not when a checkout expires. Finance asks it from
 * `afina:finance:recover` with a backoff, and when a checkout retries an intent whose payment still waits for
 * the customer; also about a partially captured payment until the rest is captured. Providers without it keep their
 * pending payments until a notification settles them.
 */
interface ReportsPaymentStatus
{
    /**
     * Only reads the remote. Returns the facts the remote state proves now, each with the same providerFactId
     * a notification of that state would carry, so a fact reported both ways is recorded once: CAPTURE for money
     * taken, PENDING once the customer finished and money is on its way, EXPIRED or CANCELED for a payment that
     * can no longer be paid (e.g. an abandoned checkout past its life), FAILURE for a decline; APPROVED when the
     * provider also implements CapturesApproval (else ignored), and CAPTURE_REVERSED with captureRef naming a capture
     * recorded or reported in the same answer. Each names $request->payment by remote id or payment reference.
     * No facts: still open, or the answer was unclear. Throw on a transport failure; the payment is asked again later.
     */
    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts;
}
