<?php

namespace Elcreator\aFina\Finance\Payments;

/** One payment as PaymentQueries reads it; amounts in minor units. */
final readonly class PaymentRecord
{
    /**
     * @param string $id the payment's public uuid, the `source_entity_id` of its PaymentCaptured events
     * @param string $status a PaymentStatus value
     * @param string|null $remotePaymentId the provider's id of the payment, once the kernel knows it
     * @param string|null $pendingStage while pending: PaymentStatus::AWAITING_CUSTOMER or PROCESSING (the customer has paid,
     *        the money is on its way); null for any other status and for payments stored before stages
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
        public ?string $pendingStage = null,
    ) {
    }
}
