<?php

namespace Elcreator\aFina\Payments;

/**
 * An operator's cancel of a payment still open at its provider (Finance binds it when installed). The kernel's admin
 * layer reaches Finance payments only through this contract.
 */
interface PaymentCancellations
{
    /** Outcomes of cancel(). */
    public const CANCELED = 'canceled';
    /** The provider had captured it already: the money is recorded, nothing was canceled. */
    public const CAPTURED = 'captured';
    /** The provider had failed or closed it already: that failure is recorded. */
    public const FAILED = 'failed';
    /** The outcome is unclear: the payment stays pending and its status lookups decide. */
    public const UNKNOWN = 'unknown';
    /** Another call cancels it right now. */
    public const BUSY = 'busy';

    /** Whether payments of this provider can be canceled (it implements CancelsPayment). */
    public function cancellable(string $provider): bool;

    /**
     * Cancels a pending payment at its provider, once per payment: a repeated call replays the first outcome or looks
     * it up. The first request's actor and reason are kept on the payment.
     *
     * @throws PaymentCancelException
     */
    public function cancel(string $paymentId, string $actorId, string $reason): string;
}
