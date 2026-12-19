<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Payments\PendingPayment;

/** What a ReportsRefunds provider gets to list the refunds of one captured payment. */
final readonly class RefundScanRequest
{
    /**
     * @param PendingPayment $payment the payment's identity and amount; here it is captured, at least in part
     * @param list<string> $captureRefs providerFactId of every capture recorded for the payment, oldest first
     */
    public function __construct(
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public ScopedCredentials $credentials,
        public PendingPayment $payment,
        public array $captureRefs,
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
            'capture_refs' => $this->captureRefs,
        ];
    }
}
