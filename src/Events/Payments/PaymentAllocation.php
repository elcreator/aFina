<?php

namespace Elcreator\aFina\Events\Payments;

/** The part of a money movement that pays one order. A payment for no order (a donation) has none. */
final readonly class PaymentAllocation
{
    /** @param int|null $amountMinor in the payment's currency; null when the source does not split the amount */
    public function __construct(
        public string $commerceSource,
        public string $orderLocalId,
        public ?int $amountMinor = null,
        public ?string $allocationId = null,
    ) {
        $errors = PaymentContract::allocationErrors($this->toArray());

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentAllocation', $errors);
        }
    }

    public static function fromArray(mixed $data): self
    {
        $errors = PaymentContract::allocationErrors($data);

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentAllocation', $errors);
        }

        $data = PaymentContract::object($data);

        return new self($data['commerce_source'], $data['order_local_id'], $data['amount_minor'] ?? null, $data['allocation_id'] ?? null);
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return array_filter([
            'allocation_id' => $this->allocationId,
            'commerce_source' => $this->commerceSource,
            'order_local_id' => $this->orderLocalId,
            'amount_minor' => $this->amountMinor,
        ], static fn ($v) => $v !== null);
    }
}
