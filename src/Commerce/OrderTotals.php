<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Money;

/**
 * Order totals as the source stored them; aFina computes none. Amounts are in the order
 * currency, minor units; a rate is a percent as a decimal string ("21", "8.5"). Null: not given.
 */
final readonly class OrderTotals
{
    /** Keys added in K51; see OrderSnapshot::priorFingerprints(). */
    public const K51_KEYS = ['discount_net'];

    /**
     * `discountGross` and `discountNet` are the order-level discount, positive. Whether it is already inside the
     * lines' prices is the source's: when it is, `subtotalGross - discountGross` does not equal the grand total
     * less shipping, and a consumer must not subtract it again. `discountNet` null: the source did not give it.
     */
    public function __construct(
        public ?Money $subtotalNet = null,
        public ?Money $subtotalGross = null,
        public ?Money $shippingNet = null,
        public ?Money $shippingGross = null,
        public ?string $shippingTaxRate = null,
        public ?Money $discountGross = null,
        public ?Money $taxTotal = null,
        public ?Money $grandTotal = null,
        public ?bool $pricesIncludeTax = null,
        public ?Money $discountNet = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'subtotal_net' => $this->subtotalNet?->toArray(),
            'subtotal_gross' => $this->subtotalGross?->toArray(),
            'shipping_net' => $this->shippingNet?->toArray(),
            'shipping_gross' => $this->shippingGross?->toArray(),
            'shipping_tax_rate' => $this->shippingTaxRate,
            'discount_gross' => $this->discountGross?->toArray(),
            'tax_total' => $this->taxTotal?->toArray(),
            'grand_total' => $this->grandTotal?->toArray(),
            'prices_include_tax' => $this->pricesIncludeTax,
            'discount_net' => $this->discountNet?->toArray(),
        ];
    }
}
