<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\Recovery;

/**
 * Optional for a payment provider: it can tell what became of a create() whose
 * outcome is unknown (a timeout after sending), so a retry adopts the remote
 * payment instead of staying unknown. Providers without it keep unknown creates
 * for an operator.
 */
interface RecoversCreate
{
    /**
     * The OperationRunner recovery callback for this request. It must only read the remote.
     * Recovery::found() carries PaymentResult::toArray() of the remote payment;
     * absent() lets the kernel send create() again with the same idempotency key.
     *
     * @return \Closure(OperationContext): Recovery
     */
    public function recovery(PaymentRequest $request): \Closure;
}
