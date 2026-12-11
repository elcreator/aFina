<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Payments\PendingPayment;

/** What a ReportsPaymentStatus provider gets to look up one pending payment. */
final readonly class PaymentStatusRequest
{
    public function __construct(
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public ScopedCredentials $credentials,
        public PendingPayment $payment,
    ) {
    }

    /** Serializable view; credentials are never part of it. */
    public function toArray(): array
    {
        return [
            'connection_id' => $this->connection->id(),
            'context' => $this->context->toArray(),
            'payment_id' => $this->payment->id,
            'remote_payment_id' => $this->payment->remotePaymentId,
        ];
    }
}
