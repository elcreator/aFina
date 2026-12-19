<?php

namespace Elcreator\aFina\Commerce;

/** The delivery method of an order: the source's code, a display name and a tax code, each null when not stored. */
final readonly class ShippingMethod
{
    /** Code of the method of an order with nothing to ship; see ElectronicReason. */
    public const ELECTRONIC = 'electronic';

    /** @param bool $derived the order stores no method and aFina worked it out; such a value stays out of OrderSnapshot's `shipping_method` */
    public function __construct(
        public string $code,
        public ?string $name = null,
        public ?string $taxCode = null,
        public bool $derived = false,
    ) {
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return ['code' => $this->code, 'name' => $this->name, 'tax_code' => $this->taxCode];
    }
}
