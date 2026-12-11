<?php

namespace Elcreator\aFina\Finance\Data;

/** Kinds of provider facts this Finance slice records. */
enum FactKind: string
{
    /** Money captured: one journal row and one PaymentCaptured. */
    case CAPTURE = 'capture';
    /**
     * The payer finished on the provider's side but money has not moved yet (e.g. a submitted SEPA
     * mandate): status pending with stage processing, no money. Send none for a page merely opened.
     */
    case PENDING = 'pending';
    /**
     * The payer approved the payment at the provider and the merchant must now capture it (e.g. a PayPal order
     * approved by the buyer): recorded as PENDING, and the payment is queued for one capture through
     * CapturesApproval (Payments\ApprovalCaptures). No money; a provider without CapturesApproval never sends it.
     */
    case APPROVED = 'approved';
    /** The opened payment failed for good, e.g. a declined or returned debit: pending to failed and one PaymentFailed. */
    case FAILURE = 'failure';
    /** The payer did not finish in time, e.g. an expired checkout session; handled as a failure. */
    case EXPIRED = 'expired';
    /** The opened payment was canceled before money moved; handled as a failure. */
    case CANCELED = 'canceled';
    /**
     * Money returned to the payer: one journal row, one PaymentRefunded. providerFactId is the provider's
     * refund id, money the refunded amount; refundRef echoes the aFina refund uuid when aFina asked for it.
     */
    case REFUND = 'refund';
    /** A refund the provider definitively failed before money moved: releases its reservation, no journal row. */
    case REFUND_FAILED = 'refund_failed';
    /**
     * A refund the provider holds as pending, money not returned yet (e.g. a refund started in the provider's dashboard).
     * providerFactId is the provider's refund id, money the amount. It reserves the amount on a `pending` refund row, a
     * row of its own when refundRef is null; no journal row and no PaymentRefunded. A later REFUND or REFUND_FAILED fact
     * of the same refund id confirms or fails that row.
     */
    case REFUND_PENDING = 'refund_pending';
    /**
     * The provider took back money of a recorded capture (e.g. a reversal or chargeback). providerFactId is the
     * provider's id of the reversal, money the amount, captureRef the capture's providerFactId. Recorded like a refund
     * made outside aFina: one `refund` journal row, refunded_minor and one PaymentRefunded with reason
     * `capture_reversed` (or the fact's own reason); more than the capture is quarantined as `over_refund`.
     */
    case CAPTURE_REVERSED = 'capture_reversed';

    public function isFailure(): bool
    {
        return in_array($this, [self::FAILURE, self::EXPIRED, self::CANCELED], true);
    }

    /** The reason recorded for a failure fact that names none. */
    public function defaultReason(): string
    {
        return match ($this) {
            self::FAILURE => 'payment_failed',
            self::REFUND_FAILED => 'refund_failed',
            default => $this->value,
        };
    }
}
