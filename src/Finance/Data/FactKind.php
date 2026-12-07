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
