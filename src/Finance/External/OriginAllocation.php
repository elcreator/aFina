<?php

namespace Elcreator\aFina\Finance\External;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;

/** One part of a local payment aFina exports: the order it pays and how much of it, as the service applies it to an invoice. */
final readonly class OriginAllocation
{
    public function __construct(public OrderIdentity $order, public Money $money)
    {
    }
}
