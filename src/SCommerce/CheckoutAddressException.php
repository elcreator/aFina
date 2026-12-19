<?php

namespace Elcreator\aFina\SCommerce;

/** Refuses a new order; sCommerce shows its message to the buyer. Both its checkouts catch this parent class before anything is stored. */
final class CheckoutAddressException extends \InvalidArgumentException
{
}
