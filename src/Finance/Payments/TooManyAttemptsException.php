<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\FinanceException;

/** PaymentInitiator: the intent failed as often as allowed; no payment row is opened, no provider called. */
final class TooManyAttemptsException extends FinanceException
{
    public const CODE = 'AFINA_TOO_MANY_ATTEMPTS';
}
