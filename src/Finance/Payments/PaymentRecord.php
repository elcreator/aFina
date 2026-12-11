<?php

namespace Elcreator\aFina\Finance\Payments;

/** One payment as PaymentQueries reads it; amounts in minor units. */
final readonly class PaymentRecord
{
    /**
     * @param string $id the payment's public uuid, the `source_entity_id` of its PaymentCaptured events
     * @param string $status a PaymentStatus value
     * @param string|null $remotePaymentId the provider's id of the payment, once the kernel knows it
     */
    public function __construct(
        public string $id,
        public string $connectionId,
        public string $provider,
        public string $environment,
        public string $commerceSource,
        public string $orderLocalType,
        public string $orderLocalId,
        public int $amountMinor,
        public string $currency,
        public string $status,
        public int $capturedMinor,
        public int $refundedMinor,
        public ?\DateTimeImmutable $createdAt,
        public ?string $remotePaymentId = null,
    ) {
    }
}
