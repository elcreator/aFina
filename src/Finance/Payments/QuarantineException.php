<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\FinanceException;

/** A verified fact that cannot be linked or applied safely; it waits for an operator. */
final class QuarantineException extends FinanceException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Quarantined: {$reason}.");
    }
}
