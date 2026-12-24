<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Finance\Internal\CaptureTreatment;

/** One payment as PaymentQueries reads it; amounts in minor units. */
final readonly class PaymentRecord
{
    /**
     * @param string $id the payment's public uuid, the `source_entity_id` of its PaymentCaptured events
     * @param string $status a PaymentStatus value
     * @param string|null $remotePaymentId the provider's id of the payment, once the kernel knows it
     * @param string|null $pendingStage while pending: PaymentStatus::AWAITING_CUSTOMER or PROCESSING (the customer has paid,
     *        the money is on its way); null for any other status and for payments stored before stages
     * @param string|null $methodCode the shop's code of the payment method, such as `card` or `giftcard`
     * @param CaptureTreatment|null $treatment how a payment made inside the shop is treated, its `role` included: as it was
     *        captured, or as it was decided later. Role `review`: nobody has decided yet. Null when its source gave none and for
     *        every payment of a provider
     * @param \DateTimeImmutable|null $treatmentDecidedAt when the treatment was decided after the capture; null when it was not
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
        public ?string $methodCode = null,
        public ?CaptureTreatment $treatment = null,
        public ?\DateTimeImmutable $treatmentDecidedAt = null,
    ) {
    }
}
