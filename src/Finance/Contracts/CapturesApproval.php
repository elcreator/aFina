<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\ApprovalCaptureRequest;
use Elcreator\aFina\Finance\Data\ApprovalCaptureResult;

/**
 * Optional for a payment provider whose payer approves at the provider and whose merchant server must then capture
 * (e.g. a PayPal order approved by the buyer). Such a provider reports the approval with a FactKind::APPROVED fact,
 * and its return route may call Payments\ApprovalCaptures::captureReturned(); aFina then calls captureApproval() once
 * per payment through the OperationRunner (financial write, query recovery). A provider without it keeps working.
 */
interface CapturesApproval
{
    /**
     * Captures the approved payment $request->remotePaymentId. Pass $request->idempotencyKey on as the provider's
     * idempotency key. Answer:
     * - captured(): the capture went through; give the facts the answer proves (CAPTURE, PENDING or FAILURE of this
     *   payment) with the same providerFactId the provider's later notification of it carries (e.g. the capture id),
     *   so aFina records the money once. A payment the provider says is captured already is captured() as well, with
     *   the facts of that capture; captured() without facts throws, so answer unknown() while they are not known;
     * - notApproved(): the payer has not approved (yet), nothing happened; aFina tries again later;
     * - rejected(): the provider refused the capture for good (e.g. a declined funding source); the payment fails;
     * - unknown(): the outcome is unclear (a timeout after sending); aFina asks findApprovalCapture() later.
     */
    public function captureApproval(ApprovalCaptureRequest $request): ApprovalCaptureResult;

    /**
     * Only reads: what became of a capture whose outcome is unknown. captured() and rejected() as above; absent() only
     * when the provider proves nothing was captured and no capture sent at $request->operationLastDispatchedAt (else
     * operationCreatedAt) can still be in flight, so aFina captures again with the same idempotency key; null or
     * unknown() when it cannot tell, so the capture stays unknown and is asked again later.
     */
    public function findApprovalCapture(ApprovalCaptureRequest $request): ?ApprovalCaptureResult;
}
