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
     * OperationContext::$createdAt is when the create was first recorded, unchanged across
     * attempts: search the remote from then (less a clock-skew margin), not from now.
     * It is null only for a runner that does not know it.
     *
     * A request with empty metadata (and no payer details) is a person's read-only lookup of an old create: send nothing
     * that writes, also no repeat of the create under its idempotency key, and answer inconclusive() when only that
     * could tell. What the request lacks proves nothing: never answer failed() or absent() because of it.
     * On such a lookup absent() ends the payment for good instead of sending the create again: answer it only when
     * the provider proves that the create never arrived and no longer can.
     *
     * @return \Closure(OperationContext): Recovery
     */
    public function recovery(PaymentRequest $request): \Closure;
}
