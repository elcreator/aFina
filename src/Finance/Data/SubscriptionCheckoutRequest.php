<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * What a RecurringProvider gets to open a hosted subscription checkout. Pass idempotencyKey on as the provider's
 * idempotency key and localRef as metadata of the subscription, so its notifications echo it back
 * (SubscriptionState::$localRef, SubscriptionInvoice::$localRef). No name or e-mail: the customer is created
 * by an opaque reference, or $customerRef names an existing one.
 *
 * `billingAddress` is the payer's address as the caller gave it, to prefill the page or work out tax; null: not given. It
 * is personal data: send it to the provider, never log or store it.
 */
final readonly class SubscriptionCheckoutRequest
{
    /** @param array<string, scalar> $metadata bounded, no secrets or personal data */
    public function __construct(
        public ConnectionInterface $connection,
        public ExecutionContext $context,
        public string $operationId,
        public string $idempotencyKey,
        public ScopedCredentials $credentials,
        public string $localRef,
        public string $priceRef,
        public string $successUrl,
        public string $cancelUrl,
        public ?string $customerRef = null,
        public int $quantity = 1,
        public array $metadata = [],
        public ?PostalAddress $billingAddress = null,
    ) {
    }

    /** var_dump() and dumpers show whether there is an address, never its values. */
    public function __debugInfo(): array
    {
        return $this->toArray() + ['billing_address' => $this->billingAddress === null ? null : '[redacted]'];
    }

    /** Serializable view; credentials and the address are never part of it. */
    public function toArray(): array
    {
        return [
            'connection_id' => $this->connection->id(),
            'context' => $this->context->toArray(),
            'operation_id' => $this->operationId,
            'idempotency_key' => $this->idempotencyKey,
            'local_ref' => $this->localRef,
            'price_ref' => $this->priceRef,
            'success_url' => $this->successUrl,
            'cancel_url' => $this->cancelUrl,
            'customer_ref' => $this->customerRef,
            'quantity' => $this->quantity,
            'metadata' => $this->metadata,
        ];
    }
}
