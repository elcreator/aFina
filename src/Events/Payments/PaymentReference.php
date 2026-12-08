<?php

namespace Elcreator\aFina\Events\Payments;

/** `refund_of`: the capture a refund returns, by its fact id, its provider reference or both. */
final readonly class PaymentReference
{
    public function __construct(public ?string $factId = null, public ?string $providerRef = null)
    {
        $errors = PaymentContract::referenceErrors($this->toArray());

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentReference', $errors);
        }
    }

    public static function fromArray(mixed $data): self
    {
        $errors = PaymentContract::referenceErrors($data);

        if ($errors !== []) {
            throw PaymentContract::exception('PaymentReference', $errors);
        }

        $data = PaymentContract::object($data);

        return new self($data['fact_id'] ?? null, $data['provider_ref'] ?? null);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter(['fact_id' => $this->factId, 'provider_ref' => $this->providerRef], static fn ($v) => $v !== null);
    }
}
