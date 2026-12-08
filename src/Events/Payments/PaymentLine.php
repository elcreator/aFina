<?php

namespace Elcreator\aFina\Events\Payments;

/** One order line a refund returns money for: the order's stable line key, the amount and optionally the quantity. */
final readonly class PaymentLine
{
    /** @param string|null $quantity decimal string, as order lines carry it */
    public function __construct(public string $lineKey, public int $amountMinor, public ?string $quantity = null)
    {
        $errors = PaymentContract::lineErrors($this->toArray());

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentLine', $errors);
        }
    }

    public static function fromArray(mixed $data): self
    {
        $errors = PaymentContract::lineErrors($data);

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentLine', $errors);
        }

        $data = PaymentContract::object($data);

        return new self($data['line_key'], $data['amount_minor'], $data['quantity'] ?? null);
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return array_filter(['line_key' => $this->lineKey, 'quantity' => $this->quantity, 'amount_minor' => $this->amountMinor],
            static fn ($v) => $v !== null);
    }
}
