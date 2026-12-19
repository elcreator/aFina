<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Events\Money;

/**
 * An amount split into net and tax, as the shop does at checkout: net = gross / (1 + rate / 100), rounded to the
 * smallest unit of the currency, halves away from zero, and the tax is the rest. Integers only. For worked examples:
 * aFina computes no tax of an order, it passes on what the shop stored.
 */
final readonly class TaxSplit
{
    /** 100 % with the four decimal places a rate may have. */
    private const WHOLE = 1_000_000;

    private function __construct(public Money $net, public Money $tax, public Money $gross)
    {
    }

    /** @param string $rate percent as a decimal string, 0 to 100, at most four places ("20", "8.5") */
    public static function inclusive(Money $gross, string $rate): self
    {
        $net = new Money(self::share($gross->amount_minor, self::WHOLE, self::WHOLE + self::scaled($rate)), $gross->currency);

        return new self($net, $gross->subtract($net), $gross);
    }

    /** @param string $rate as for inclusive() */
    public static function exclusive(Money $net, string $rate): self
    {
        $tax = new Money(self::share($net->amount_minor, self::scaled($rate), self::WHOLE), $net->currency);

        return new self($net, $tax, $net->add($tax));
    }

    /** What is left after a part was taken out: subtracted, not split again, so the parts add up to the whole. */
    public function without(self $part): self
    {
        return new self($this->net->subtract($part->net), $this->tax->subtract($part->tax), $this->gross->subtract($part->gross));
    }

    private static function scaled(string $rate): int
    {
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,4}))?$/D', $rate, $m) !== 1 || ($scaled = (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0')) > self::WHOLE) {
            throw new GuidanceException('A rate is a percentage from 0 to 100 as a decimal string.');
        }

        return $scaled;
    }

    /** round(amount * times / of); the whole multiples go first, so the product stays within an integer. */
    private static function share(int $amount, int $times, int $of): int
    {
        $abs = abs($amount);
        $part = intdiv($abs, $of) * $times + intdiv(2 * ($abs % $of) * $times + $of, 2 * $of);

        return $amount < 0 ? -$part : $part;
    }
}
