<?php

namespace Elcreator\aFina\Tax;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Elcreator\aFina\Events\Money;

/**
 * Exact tax arithmetic for connectors, in minor units of any currency and without floats: to check what a source
 * reported, to split a price that contains its taxes, and to spread a document's tax over its lines. Halves round
 * away from zero. aFina itself fills in no tax with it.
 */
final class TaxMath
{
    /** Each line's tax is rounded and the document's tax is their sum. */
    public const LINE = 'line';
    /** The document's tax is rounded once from the summed bases; allocate() gives the lines their shares. */
    public const DOCUMENT = 'document';
    public const LEVELS = [self::LINE, self::DOCUMENT];

    /** @param string $rate percent as a decimal string */
    public static function tax(Money $basis, string $rate): Money
    {
        return new Money(self::round(self::fraction($rate)->multipliedBy($basis->amount_minor)), $basis->currency);
    }

    /**
     * Reported amount less the one its basis and rate give; null when one of them is unknown or the tax has no rate.
     * On a TaxTotals::merge() sum this is what rounding by line made of it, at most half a minor unit per line and
     * half for the sum.
     */
    public static function difference(TaxComponent $component): ?Money
    {
        if ($component->basis === null || $component->amount === null || $component->rate === null || $component->rate === TaxComponent::NO_RATE) {
            return null;
        }

        return $component->amount->subtract(self::tax($component->basis, $component->rate));
    }

    /**
     * Splits a price that contains its taxes. The net is rounded once and the taxes share the rest by allocate(), so
     * net and taxes always add up to the price.
     *
     * @param list<array{rate: string, on_tax?: bool}> $rates in the order they apply; `on_tax` for one calculated on the price plus the taxes before it
     * @return array{net: Money, taxes: list<Money>} a tax per rate, in the same order
     */
    public static function split(Money $gross, array $rates): array
    {
        $sum = BigRational::zero();
        $parts = [];

        foreach ($rates as $rate) {
            $part = self::fraction($rate['rate']);
            $part = ($rate['on_tax'] ?? false) ? $part->multipliedBy($sum->plus(1)) : $part;
            $sum = $sum->plus($part);
            $parts[] = $part;
        }

        $net = new Money(self::round(BigRational::of($gross->amount_minor)->dividedBy($sum->plus(1))), $gross->currency);
        $tax = $gross->subtract($net);

        if ($sum->isZero()) {
            return ['net' => $net, 'taxes' => array_map(static fn () => $tax, $parts)];
        }

        return ['net' => $net, 'taxes' => self::share($tax, $parts)];
    }

    /**
     * Spreads an amount over lines in proportion to their weights, usually their bases. The shares add up to it
     * exactly: each is rounded down and the minor units left go to the largest remainders, the earlier line first. A
     * negative amount is spread as its positive twin, and a line with the opposite sign gets a share of the opposite sign.
     *
     * @param list<int> $weights signed minor units whose sum is not zero
     * @return list<Money>
     */
    public static function allocate(Money $total, array $weights): array
    {
        return self::share($total, array_map(static fn (int $w) => BigRational::of($w), array_values($weights)));
    }

    /**
     * @param list<BigRational> $weights
     * @return list<Money>
     */
    private static function share(Money $total, array $weights): array
    {
        $sum = array_reduce($weights, static fn (BigRational $a, BigRational $b) => $a->plus($b), BigRational::zero());

        if ($sum->isZero()) {
            throw new \InvalidArgumentException('An amount cannot be spread over weights that add up to zero.');
        }

        $sign = $total->amount_minor < 0 ? -1 : 1;
        $left = abs($total->amount_minor);
        $shares = $rests = [];

        foreach ($weights as $i => $weight) {
            $exact = $weight->multipliedBy(abs($total->amount_minor))->dividedBy($sum);
            $shares[$i] = self::floor($exact->getNumerator(), $exact->getDenominator());
            $rests[$i] = $exact->minus($shares[$i]);
            $left -= $shares[$i];
        }

        $order = array_keys($rests);
        usort($order, static fn (int $a, int $b) => $rests[$b]->compareTo($rests[$a]) ?: $a <=> $b);

        foreach (array_slice($order, 0, $left) as $i) {
            $shares[$i]++;
        }

        return array_map(static fn (int $share) => new Money($sign * $share, $total->currency), $shares);
    }

    private static function fraction(string $rate): BigRational
    {
        if (preg_match(TaxComponent::RATE, $rate) !== 1) {
            throw new \InvalidArgumentException('A tax rate is a percent as a decimal string, such as 9.975.');
        }

        return BigRational::of($rate)->dividedBy(100);
    }

    private static function round(BigRational $value): int
    {
        $half = self::floor($value->getNumerator()->abs()->multipliedBy(2)->plus($value->getDenominator()), $value->getDenominator()->multipliedBy(2));

        return $value->isNegative() ? -$half : $half;
    }

    /** @param BigInteger $den more than zero */
    private static function floor(BigInteger $num, BigInteger $den): int
    {
        [$quotient, $rest] = $num->quotientAndRemainder($den);

        return ($rest->isNegative() ? $quotient->minus(1) : $quotient)->toInt();
    }
}
