<?php

namespace Elcreator\aFina\Finance\Internal;

use Elcreator\aFina\Finance\FinanceException;

/** Another treatment of this capture is in force already; consumers may have booked it, so it stays. Nothing was recorded. */
final class TreatmentAlreadyDecided extends FinanceException
{
    public function __construct(public readonly CaptureTreatment $treatment)
    {
        parent::__construct("The voucher treatment of this payment is {$treatment->voucherTreatment} already and does not change any more.");
    }
}
