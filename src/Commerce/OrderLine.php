<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Elcreator\aFina\Tax\TaxComponent;

final readonly class OrderLine
{
    /** Keys added in K22; the fingerprint of earlier snapshots is computed without them. */
    public const TAX_KEYS = ['tax_rate', 'tax_code', 'tax_amount', 'prices_include_tax', 'discount_amount'];

    /** Keys added in K40; see OrderSnapshot::priorFingerprints(). */
    public const K40_KEYS = ['variant_sku', 'unit_price_net', 'unit_price_gross', 'tax_net', 'tax_gross'];

    /** Keys added in K51; see OrderSnapshot::priorFingerprints(). */
    public const K51_KEYS = ['gtin'];

    /** Present in toArray() only when the source gave them, so a line without them keeps its hash. */
    public const COMPONENT_KEYS = ['tax_components', 'service_periods'];

    /**
     * Price semantics: `unitPrice` is the price of one unit before any discount, in the line's price mode
     * (`pricesIncludeTax`). `discountAmount` is positive, in the same mode, and is not yet subtracted from
     * `unitPrice` or `lineTotal`.
     *
     * @param string $quantity decimal string
     * @param string|null $taxRate percent as a decimal string ("21", "8.5"); null when the source gave none
     * @param Money|null $taxAmount tax of the whole line
     * @param Money|null $discountAmount discount of the whole line, positive, in the line's price mode; when the source keeps one per line
     * @param string|null $variantSku the effective SKU when it differs from the base product SKU
     * @param Money|null $unitPriceNet unit price without tax, as the source stored it
     * @param Money|null $unitPriceGross unit price with tax, as the source stored it
     * @param Money|null $taxNet whole line without tax, as the source stored it
     * @param Money|null $taxGross whole line with tax, as the source stored it
     * @param string|null $gtin EAN/GTIN of the item as the source stored it, digits only; null when it has none
     * @param string|null $electronicReason why the line is delivered electronically (ElectronicReason); null when it is not, or nobody knows
     * @param bool $reasonDerived the order does not store the reason and aFina worked it out; such a reason stays out of toArray()
     * @param list<TaxComponent>|null $taxComponents every tax of the whole line as the source stated it, beside the single
     *        rate above; an empty list: none applies, null: the source told nothing about them
     * @param list<ServicePeriod>|null $servicePeriods the time the line's service is supplied in; an empty list: it has none,
     *        null: the source told nothing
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
        public ?string $variantSku = null,
        public ?Money $unitPriceNet = null,
        public ?Money $unitPriceGross = null,
        public ?Money $taxNet = null,
        public ?Money $taxGross = null,
        public ?string $gtin = null,
        public ?string $electronicReason = null,
        public bool $reasonDerived = false,
        public ?array $taxComponents = null,
        public ?array $servicePeriods = null,
    ) {
        TaxComponent::assertList($taxComponents, $lineTotal->currency);
        ServicePeriod::assertList($servicePeriods, $lineTotal->currency);
    }

    public function withDerivedReason(string $reason): self
    {
        return new self(...array_replace(get_object_vars($this), ['electronicReason' => $reason, 'reasonDerived' => true]));
    }

    /**
     * Only what the order stores. `electronic_reason` is absent rather than null without a stored reason: consumers
     * hash the lines to tell a changed order, so a new key must not appear on existing ones.
     *
     * @return array<string, mixed>
     */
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
            'variant_sku' => $this->variantSku,
            'unit_price_net' => $this->unitPriceNet?->toArray(),
            'unit_price_gross' => $this->unitPriceGross?->toArray(),
            'tax_net' => $this->taxNet?->toArray(),
            'tax_gross' => $this->taxGross?->toArray(),
            'gtin' => $this->gtin,
        ] + ($this->electronicReason === null || $this->reasonDerived ? [] : ['electronic_reason' => $this->electronicReason])
            + ($this->taxComponents === null ? [] : ['tax_components' => TaxComponent::arrays($this->taxComponents)])
            + ($this->servicePeriods === null ? [] : ['service_periods' => ServicePeriod::arrays($this->servicePeriods)]);
    }
}
