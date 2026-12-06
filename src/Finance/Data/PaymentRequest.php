<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Events\Money;

/**
 * What a provider gets to open a remote payment. Pass idempotencyKey on as the
 * provider's idempotency key, and paymentId as metadata so notifications link back.
 */
final readonly class PaymentRequest
{
    /** @param array<string, scalar> $metadata bounded, no secrets or card data */
    public function __construct(
        public string $paymentId,
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public string $operationId,
        public string $idempotencyKey,
        public Money $money,
        public string $commerceSource,
        public string $orderLocalType,
        public string $orderLocalId,
        public string $ledgerKind,
        public string $methodCode,
        public ScopedCredentials $credentials,
        public array $metadata = [],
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
            'money' => $this->money->toArray(),
            'order' => ['commerce_source' => $this->commerceSource, 'local_type' => $this->orderLocalType, 'local_id' => $this->orderLocalId],
            'ledger_kind' => $this->ledgerKind,
            'method_code' => $this->methodCode,
            'metadata' => $this->metadata,
        ];
    }
}
