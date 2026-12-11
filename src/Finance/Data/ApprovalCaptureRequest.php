<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;

/** What a CapturesApproval provider gets to capture an approved payment. */
final readonly class ApprovalCaptureRequest
{
    /**
     * @param string $paymentId aFina payment uuid (the reference create() sent along)
     * @param string $remotePaymentId the provider's payment id, e.g. the approved order
     * @param Money $money the payment's amount
     * @param \DateTimeImmutable|null $operationCreatedAt when the capture operation was first recorded
     * @param \DateTimeImmutable|null $operationLastDispatchedAt when captureApproval() was last called for it (in
     *        captureApproval() itself: now); null when never. Both may be up to a second early: keep a clock margin.
     */
    public function __construct(
        public string $paymentId,
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public string $operationId,
        public string $idempotencyKey,
        public string $remotePaymentId,
        public Money $money,
        public string $methodCode,
        public ScopedCredentials $credentials,
        public ?\DateTimeImmutable $operationCreatedAt = null,
        public ?\DateTimeImmutable $operationLastDispatchedAt = null,
    ) {
    }

    /** Serializable view; credentials are never part of it. */
    public function toArray(): array
    {
        return [
            'payment_id' => $this->paymentId,
            'connection_id' => $this->connection->id(),
            'context' => $this->context->toArray(),
            'operation_id' => $this->operationId,
            'idempotency_key' => $this->idempotencyKey,
            'remote_payment_id' => $this->remotePaymentId,
            'money' => $this->money->toArray(),
            'method_code' => $this->methodCode,
            'operation_created_at' => $this->operationCreatedAt === null ? null : Timestamp::format($this->operationCreatedAt),
            'operation_last_dispatched_at' => $this->operationLastDispatchedAt === null ? null : Timestamp::format($this->operationLastDispatchedAt),
        ];
    }
}
