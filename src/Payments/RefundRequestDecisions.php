<?php

namespace Elcreator\aFina\Payments;

/**
 * A manager's decision on a refund request (Finance binds it when installed). The kernel's admin layer
 * reaches the Finance refund requests only through this contract.
 */
interface RefundRequestDecisions
{
    /**
     * Approves a `requested` request and refunds it through the payment refunder; on an `approved` one it only
     * repeats the refund with the stored amount, so a second approval never returns money twice.
     *
     * @param int|null $amountMinor what to refund, at most the requested amount; null: the requested amount
     * @throws RefundRequestException
     */
    public function approve(string $requestId, string $actorId, ?int $amountMinor = null, string $reason = ''): RefundRequestRecord;

    /**
     * Rejects a `requested` request; nothing is refunded. Rejecting a rejected one again changes nothing.
     *
     * @throws RefundRequestException
     */
    public function reject(string $requestId, string $actorId, string $reason): RefundRequestRecord;
}
