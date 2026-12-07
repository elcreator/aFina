<?php

namespace Elcreator\aFina\Commerce;

/** Result of a SKU lookup; `productId` is null when nothing matched. */
final readonly class ProductMatch
{
    public const PRODUCT = 'product';
    public const VARIANT = 'variant';

    public function __construct(
        public string $sku,
        public ?string $productId = null,
        public ?string $matchedOn = null,
        public ?string $productSku = null,
    ) {
    }

    public function found(): bool
    {
        return $this->productId !== null;
    }
}
