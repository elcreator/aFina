<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * What a RecurringProvider gets to change or read one subscription. Pass idempotencyKey on as the provider's
 * idempotency key. $priceRef is the new price of a price change; $atPeriodEnd tells a cancel when to end.
 * A read has no operation: its operationId and idempotencyKey are empty.
 */
final readonly class SubscriptionRequest
{
    public function __construct(
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public string $operationId,
        public string $idempotencyKey,
        public ScopedCredentials $credentials,
        public string $subscriptionRef,
        public ?string $priceRef = null,
        public bool $atPeriodEnd = false,
    ) {
    }

    /** Serializable view; credentials are never part of it. */
    public function toArray(): array
    {
        return [
            'connection_id' => $this->connection->id(),
            'context' => $this->context->toArray(),
            'operation_id' => $this->operationId,
            'idempotency_key' => $this->idempotencyKey,
            'subscription_ref' => $this->subscriptionRef,
            'price_ref' => $this->priceRef,
            'at_period_end' => $this->atPeriodEnd,
        ];
    }
}
