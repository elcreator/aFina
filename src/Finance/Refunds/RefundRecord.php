<?php

namespace Elcreator\aFina\Finance\Refunds;

/** One refund of a payment as RefundQueries reads it; amounts in minor units. */
final readonly class RefundRecord
{
    public const ORIGIN_AFINA = 'afina';
    public const ORIGIN_PROVIDER = 'provider';

    /**
     * @param string $uuid the aFina refund uuid, `refund_id` of its PaymentRefunded event
     * @param string|null $providerRefundId the provider's refund id, once the provider named it
     * @param string $status a RefundStatus value: requested, pending, unknown, confirmed or failed; every one but failed
     *        holds its amount against the capture
     * @param string $origin `afina` for a refund requested through PaymentRefunder, `provider` for one recorded from a
     *        provider fact alone, such as a refund made in the provider's dashboard (`pending` while the provider holds it as pending)
     * @param string|null $errorCode why a refund failed or is unclear, a lowercase code such as `refund_recorded_elsewhere`
     *        (its provider answer named a provider refund another refund of the payment holds); null when there is none
     * @param string|null $idempotencyKey the key the caller gave PaymentRefunder (RefundInstruction::$idempotencyKey), so a
     *        package finds its own refund after a crash; null for a provider refund and for one requested before K51b
     * @param string|null $invoiceRef the provider invoice the refunded payment paid, for a subscription period; null otherwise
     */
    public function __construct(
        public string $uuid,
        public ?string $providerRefundId,
        public string $status,
        public int $amountMinor,
        public string $currency,
        public string $origin,
        public ?\DateTimeImmutable $createdAt,
        public ?string $errorCode = null,
        public ?string $idempotencyKey = null,
        public ?string $invoiceRef = null,
    ) {
    }
}
