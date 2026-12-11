<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\PaymentCancelResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;

/**
 * Optional for a payment provider: it can close a payment still open at the provider (an unpaid checkout, an order
 * the payer never approved), for an operator who wants the customer to pay another way. aFina calls it only on an
 * operator's request (Payments\PaymentCancels), never when a checkout opens a new attempt, once per payment through
 * the OperationRunner (financial write, query recovery). An unclear outcome is looked up with paymentStatus() when the
 * provider also implements ReportsPaymentStatus; otherwise it stays unknown and the payment pending.
 */
interface CancelsPayment
{
    /**
     * Cancels $request->payment at the provider. Pass $idempotencyKey on as the provider's idempotency key. Answer:
     * - canceled(): the payment can no longer be paid; give the CANCELED (or EXPIRED) fact with the providerFactId the
     *   provider's notification of it carries, so it is recorded once; without facts aFina records its own;
     * - alreadyFinal(): the provider refused because the payment is final already; give the facts that state proves
     *   (CAPTURE for money taken, FAILURE, EXPIRED or CANCELED) with the providerFactIds of their notifications;
     * - unknown(): the outcome is unclear (a timeout after sending, or a state the provider cannot cancel now).
     * Throw on a transport failure before sending; the outcome is then unknown too.
     */
    public function cancelPayment(PaymentStatusRequest $request, string $idempotencyKey): PaymentCancelResult;
}
