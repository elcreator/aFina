<?php

namespace Elcreator\aFina\Finance\Internal;

use Elcreator\aFina\Finance\FinanceException;

/** InternalPayments::refund() refused a refund because it is more than its capture still holds; nothing was recorded. */
final class InternalRefundExceedsCapture extends FinanceException
{
}
