<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Tax\TaxComponent;
use Elcreator\aFina\Tax\TaxMath;

/**
 * Order totals as the source stored them; aFina computes none. Amounts are in the order
 * currency, minor units; a rate is a percent as a decimal string ("21", "8.5"). Null: not given.
 */
final readonly class OrderTotals
{
    /** Keys added in K51; see OrderSnapshot::priorFingerprints(). */
    public const K51_KEYS = ['discount_net'];

    /** Present in toArray() only when the source gave them, so totals without them keep their hash. */
    public const COMPONENT_KEYS = ['tax_components', 'shipping_tax_components', 'withheld_total', 'payable_total', 'tax_rounding'];

    /**
     * `discountGross` and `discountNet` are the order-level discount, positive. Whether it is already inside the
     * lines' prices is the source's: when it is, `subtotalGross - discountGross` does not equal the grand total
     * less shipping, and a consumer must not subtract it again. `discountNet` null: the source did not give it.
     *
     * `taxTotal` and `grandTotal` are before anything withheld; `payableTotal` is what the customer pays after it.
     *
     * @param list<TaxComponent>|null $taxComponents the taxes of the whole order, lines and shipping included, summed per
     *        tax by the source: never to be added to those of the lines. A tax withheld from the whole order is only here
     * @param list<TaxComponent>|null $shippingTaxComponents
     * @param string|null $taxRounding TaxMath::LINE or DOCUMENT as the source says it rounds; null when it does not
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
        public ?array $taxComponents = null,
        public ?array $shippingTaxComponents = null,
        public ?Money $withheldTotal = null,
        public ?Money $payableTotal = null,
        public ?string $taxRounding = null,
    ) {
        $this->assertCurrency();

        if ($taxRounding !== null && !in_array($taxRounding, TaxMath::LEVELS, true)) {
            throw new \InvalidArgumentException('The tax rounding is line or document.');
        }
    }

    /** One currency for the tax facts. Totals without them stay as accepted before: a source may have stored them wrong. */
    private function assertCurrency(): void
    {
        $lists = [$this->taxComponents, $this->shippingTaxComponents];
        $currency = null;

        if ($this->withheldTotal !== null || $this->payableTotal !== null || array_filter($lists) !== []) {
            $totals = array_filter([$this->grandTotal, $this->taxTotal, $this->subtotalNet, $this->subtotalGross, $this->shippingNet, $this->shippingGross,
                $this->discountGross, $this->discountNet, $this->withheldTotal, $this->payableTotal]);
            $components = array_filter(array_map(static fn (TaxComponent $tax) => $tax->amount ?? $tax->basis, array_merge(...array_filter($lists, is_array(...)))));
            $currencies = array_unique(array_map(static fn (Money $money) => $money->currency, [...array_values($totals), ...array_values($components)]));

            if (count($currencies) > 1) {
                throw new \InvalidArgumentException('The totals and taxes of an order are in one currency.');
            }

            $currency = array_values($currencies)[0] ?? null;
        }

        foreach ($lists as $list) {
            TaxComponent::assertList($list, $currency);
        }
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
        ] + array_filter([
            'tax_components' => TaxComponent::arrays($this->taxComponents),
            'shipping_tax_components' => TaxComponent::arrays($this->shippingTaxComponents),
            'withheld_total' => $this->withheldTotal?->toArray(),
            'payable_total' => $this->payableTotal?->toArray(),
            'tax_rounding' => $this->taxRounding,
        ], static fn ($v) => $v !== null);
    }
}
