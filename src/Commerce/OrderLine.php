<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Money;

final readonly class OrderLine
{
    /** Keys added in K22; the fingerprint of earlier snapshots is computed without them. */
    public const TAX_KEYS = ['tax_rate', 'tax_code', 'tax_amount', 'prices_include_tax', 'discount_amount'];

    /**
     * @param string $quantity decimal string
     * @param string|null $taxRate percent as a decimal string ("21", "8.5"); null when the source gave none
     * @param Money|null $taxAmount tax of the whole line
     * @param Money|null $discountAmount discount of the whole line, when the source keeps one per line
     */
    public function __construct(
        public string $lineKey,
        public int $productId,
        public int $optionId,
        public string $sku,
        public string $productSku,
        public string $name,
        public string $quantity,
        public Money $unitPrice,
        public Money $lineTotal,
        public bool $requiresShipping,
        public bool $tracksInventory,
        public ?string $taxRate = null,
        public ?string $taxCode = null,
        public ?Money $taxAmount = null,
        public ?bool $pricesIncludeTax = null,
        public ?Money $discountAmount = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'line_key' => $this->lineKey,
            'product_id' => $this->productId,
            'option_id' => $this->optionId,
            'sku' => $this->sku,
            'product_sku' => $this->productSku,
            'name' => $this->name,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice->toArray(),
            'line_total' => $this->lineTotal->toArray(),
            'requires_shipping' => $this->requiresShipping,
            'tracks_inventory' => $this->tracksInventory,
            'tax_rate' => $this->taxRate,
            'tax_code' => $this->taxCode,
            'tax_amount' => $this->taxAmount?->toArray(),
            'prices_include_tax' => $this->pricesIncludeTax,
            'discount_amount' => $this->discountAmount?->toArray(),
        ];
    }
}
