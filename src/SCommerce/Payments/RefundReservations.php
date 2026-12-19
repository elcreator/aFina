<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Seiger\sCommerce\Interfaces\PaymentRefundReservationInterface;

// sCommerce after 1.4.2 refunds a row only through a method with this interface; 1.4.2 does not have it.
if (interface_exists(PaymentRefundReservationInterface::class)) {
    interface RefundReservations extends PaymentRefundReservationInterface
    {
    }
} else {
    interface RefundReservations
    {
    }
}
