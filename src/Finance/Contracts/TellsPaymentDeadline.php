<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Payments\PendingPayment;

/**
 * Optional for a payment provider without CancelsPayment: until when a payment still open can be paid, after which it
 * ends by itself. Shown to people as "about", never used to end a payment.
 */
interface TellsPaymentDeadline
{
    /**
     * Computed from the stored payment and the connection only: it runs for every open payment on a page, so it must
     * not call the network. Null when the provider does not say.
     */
    public function payableUntil(PendingPayment $payment, ConnectionInterface $connection): ?\DateTimeInterface;
}
