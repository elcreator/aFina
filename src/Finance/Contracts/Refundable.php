<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;

/**
 * A payment provider that returns captured money (manifest capability `refund`; limit flag
 * `partial_refund` for less than the capture). Finance calls refund() at most once per
 * idempotency key, through the OperationRunner, after the amount is reserved; it never retries
 * it. Pass the request's idempotencyKey on as the provider's idempotency key and refundId as
 * metadata, so the refund's notifications carry it back as ProviderFact::$refundRef.
 */
interface Refundable
{
    /**
     * CONFIRMED (money returned: providerRefundId and refundedAt), PENDING (accepted, the outcome
     * follows as a REFUND or REFUND_FAILED fact), REJECTED (refused without effect, a safe error code)
     * or UNKNOWN. A timeout after sending is UNKNOWN or an exception, never REJECTED.
     */
    public function refund(RefundRequest $request): RefundResult;

    /**
     * Read only: what became of a refund() whose outcome is unknown, looked up by the same
     * idempotency key or refund id. Null only when the provider certainly never received the
     * request; throw (or answer UNKNOWN) when it cannot tell. A lookup that finds nothing proves that only
     * once a request sent at $request->operationLastDispatchedAt (else $request->operationCreatedAt) can no
     * longer be in flight; before that, or with both null, it is UNKNOWN. operationLastDispatchedAt is null
     * only for an operation the runner never dispatched: one left unfinished by the upgrade that added it
     * carries the upgrade time instead, as its real dispatch may have been later than its creation.
     * When the only refund found is one listed in $request->recordedRefundRefs, answer
     * RefundResult::recordedElsewhere() with its id: "not this refund", final.
     */
    public function findRefund(RefundRequest $request): ?RefundResult;
}
