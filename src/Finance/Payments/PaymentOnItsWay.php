<?php

namespace Elcreator\aFina\Finance\Payments;

/** A submitted payment and the part of it that has not been captured, in minor units. */
final readonly class PaymentOnItsWay
{
    /** @param string $paymentId the payment's public uuid */
    public function __construct(public string $paymentId, public int $amountMinor, public string $currency)
    {
    }
}
