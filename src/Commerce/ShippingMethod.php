<?php

namespace Elcreator\aFina\Commerce;

/** The delivery method of an order: the source's code, a display name and a tax code, each null when not stored. */
final readonly class ShippingMethod
{
    public function __construct(
        public string $code,
        public ?string $name = null,
        public ?string $taxCode = null,
    ) {
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return ['code' => $this->code, 'name' => $this->name, 'tax_code' => $this->taxCode];
    }
}
