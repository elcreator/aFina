<?php

namespace Elcreator\aFina\Tax;

use Elcreator\aFina\Events\Money;

/**
 * The amounts of a line or a document kept apart: `net` (without the added taxes), `taxes` (added, whether or not the
 * price contained them), `gross`, `withheld` and `payable` (gross less withheld). Added up from what the source
 * stated; an amount that depends on an unknown fact is null, never zero. The taxable base belongs to each tax
 * (TaxComponent::$basis): two taxes on one line both have it, and it may differ from `net`.
 */
final readonly class TaxTotals
{
    private function __construct(
        public ?Money $net,
        public ?Money $taxes,
        public ?Money $gross,
        public ?Money $withheld,
        public ?Money $payable,
    ) {
    }

    /**
     * @param Money $price the amount the components belong to, after its discounts, in the source's price mode
     * @param list<TaxComponent>|null $components null when the source told nothing about taxes
     */
    public static function of(Money $price, ?array $components): self
    {
        TaxComponent::assertList($components, $price->currency);

        if ($components === null) {
            return new self(null, null, null, null, null);
        }

        $zero = new Money(0, $price->currency);
        $taxes = $withheld = $inside = $outside = $zero;

        foreach ($components as $c) {
            $add = static fn (?Money $sum) => $sum === null || $c->amount === null ? null : $sum->add($c->amount);

            if ($c->direction === TaxComponent::WITHHELD) {
                $withheld = $add($withheld);

                continue;
            }

            $taxes = $c->direction === TaxComponent::ADDED ? $add($taxes) : null;
            $withheld = $c->direction === TaxComponent::ADDED ? $withheld : null;

            // Whether a zero is in the price makes no difference.
            if ($c->direction === TaxComponent::ADDED && $c->amount?->amount_minor === 0) {
                continue;
            }

            $placed = $c->direction === TaxComponent::ADDED ? $c->included : null;
            $inside = $placed === false ? $inside : ($placed === true ? $add($inside) : null);
            $outside = $placed === true ? $outside : ($placed === false ? $add($outside) : null);
        }

        $gross = $outside === null ? null : $price->add($outside);

        return new self($inside === null ? null : $price->subtract($inside), $taxes, $gross, $withheld,
            $gross === null || $withheld === null ? null : $gross->subtract($withheld));
    }

    /**
     * The components summed per tax, in the order they first appear; nothing is dropped. Only components that are
     * surely the same tax are summed: identified() and of one identity(). Each other one stays an entry of its own. A
     * sum with an unknown part is unknown. The signed originals stay in the lists given.
     *
     * @param list<TaxComponent> ...$lists such as the components of every line, then of the shipping
     * @return list<TaxComponent>
     */
    public static function merge(array ...$lists): array
    {
        $components = array_merge(...array_values($lists));
        TaxComponent::assertList($components);
        $sums = [];

        foreach ($components as $i => $c) {
            $key = $c->identity() . ($c->identified() ? '' : '#' . $i);
            $sum = $sums[$key] ?? null;
            $sums[$key] = $sum === null ? $c : $sum->with(
                $sum->basis === null || $c->basis === null ? null : $sum->basis->add($c->basis),
                $sum->amount === null || $c->amount === null ? null : $sum->amount->add($c->amount),
            );
        }

        return array_values($sums);
    }
}
