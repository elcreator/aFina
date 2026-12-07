<?php

namespace Elcreator\aFina\Finance\Refunds;

/** Where a refund stands after PaymentRefunder handled a request for it. */
final readonly class RefundOutcome
{
    /**
     * @param string $status a RefundStatus value
     * @param string|null $errorCode why it failed: the provider's code, `not_received` or `not_dispatched`
     */
    public function __construct(
        public string $refundId,
        public string $status,
        public int $amountMinor,
        public string $currency,
        public ?string $providerRefundId = null,
        public ?string $errorCode = null,
        public ?string $operationId = null,
    ) {
    }

    public function confirmed(): bool
    {
        return $this->status === RefundStatus::CONFIRMED;
    }

    public function failed(): bool
    {
        return $this->status === RefundStatus::FAILED;
    }
}
