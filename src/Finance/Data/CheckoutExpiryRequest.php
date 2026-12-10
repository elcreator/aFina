<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;

/** What an ExpiresCheckout provider gets to close a hosted checkout. Pass idempotencyKey on as the provider's idempotency key. */
final readonly class CheckoutExpiryRequest
{
    /** @param string $checkoutRef SubscriptionCheckout::$checkoutRef of the checkout to close */
    public function __construct(
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public string $operationId,
        public string $idempotencyKey,
        public ScopedCredentials $credentials,
        public string $checkoutRef,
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
            'checkout_ref' => $this->checkoutRef,
        ];
    }
}
