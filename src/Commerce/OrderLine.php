<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Money;

final readonly class OrderLine
{
    /** @param string $quantity decimal string */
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
        ];
    }
}
