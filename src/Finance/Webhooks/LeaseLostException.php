<?php

namespace Elcreator\aFina\Finance\Webhooks;

use Elcreator\aFina\Finance\FinanceException;

/** Another worker took the receipt over; this one's writes are rolled back. */
final class LeaseLostException extends FinanceException
{
}
