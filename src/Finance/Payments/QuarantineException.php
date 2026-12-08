<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\FinanceException;

/** A verified fact that cannot be linked or applied safely; it waits for an operator. */
final class QuarantineException extends FinanceException
{
    /**
     * @param string|null $claimedBy for a refund fact: the uuid of the other aFina refund that holds its provider refund id
     *        (reason `refund_mismatch`); null otherwise
     */
    public function __construct(public readonly string $reason, public readonly ?string $claimedBy = null)
    {
        parent::__construct("Quarantined: {$reason}.");
    }
}
