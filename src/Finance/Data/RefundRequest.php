<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentLine;
use Elcreator\aFina\Events\Timestamp;

/**
 * What a provider gets to return captured money. Pass idempotencyKey on as the provider's
 * idempotency key and refundId as metadata, so notifications of the refund link back.
 */
final readonly class RefundRequest
{
    /**
     * @param string $refundId aFina refund uuid
     * @param string $paymentId aFina payment uuid
     * @param string $remotePaymentId the provider's payment id
     * @param string $captureRef providerFactId of the capture being returned (e.g. the charge id)
     * @param string $reason manager-entered, at most 255 characters; may be empty
     * @param \DateTimeImmutable|null $operationCreatedAt when the refund operation was first recorded (OperationContext::$createdAt)
     * @param \DateTimeImmutable|null $operationLastDispatchedAt when refund() was last called for it (OperationContext::$lastDispatchedAt;
     *        in refund() itself, now). findRefund() counts the time a request may still be in flight from this one, or from
     *        $operationCreatedAt when it is null (never dispatched; an operation left unfinished by the upgrade that
     *        added it carries the upgrade time); with both null it cannot conclude "never received". Both may be up
     *        to a second early (stored precision), so keep a clock margin.
     * @param list<string> $recordedRefundRefs provider refund ids aFina already holds for the other refunds of this payment
     *        (requested, pending, unknown or confirmed; never failed ones, never this refund), e.g. a dashboard refund
     *        recorded from a notification. A refund the provider made outside aFina and that is not listed here is not
     *        recorded yet; one listed here must never be returned as this refund (aFina would record nothing for it and
     *        leave it `unknown`, see RefundResult::recordedElsewhere()).
     * @param list<PaymentLine> $lines the order lines the refund names (RefundInstruction::$lines), for a provider that itemizes refunds;
     *        empty when it names none
     */
    public function __construct(
        public string $refundId,
        public string $paymentId,
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public string $operationId,
        public string $idempotencyKey,
        public string $remotePaymentId,
        public string $captureRef,
        public Money $money,
        public string $reason,
        public ScopedCredentials $credentials,
        public ?\DateTimeImmutable $operationCreatedAt = null,
        public ?\DateTimeImmutable $operationLastDispatchedAt = null,
        public array $recordedRefundRefs = [],
        public array $lines = [],
    ) {
    }

    /** Serializable view; credentials are never part of it. */
    public function toArray(): array
    {
        return [
            'refund_id' => $this->refundId,
            'payment_id' => $this->paymentId,
            'connection_id' => $this->connection->id(),
            'context' => $this->context->toArray(),
            'operation_id' => $this->operationId,
            'idempotency_key' => $this->idempotencyKey,
            'remote_payment_id' => $this->remotePaymentId,
            'capture_ref' => $this->captureRef,
            'money' => $this->money->toArray(),
            'reason' => $this->reason,
            'operation_created_at' => $this->operationCreatedAt === null ? null : Timestamp::format($this->operationCreatedAt),
            'operation_last_dispatched_at' => $this->operationLastDispatchedAt === null ? null : Timestamp::format($this->operationLastDispatchedAt),
            'recorded_refund_refs' => $this->recordedRefundRefs,
            'lines' => array_map(static fn (PaymentLine $l) => $l->toArray(), $this->lines),
        ];
    }
}
