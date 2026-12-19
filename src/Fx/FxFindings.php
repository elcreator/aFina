<?php

namespace Elcreator\aFina\Fx;

use Brick\Math\BigInteger;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;

/**
 * What does not add up in an entry: code => the numbers a person needs. Empty when everything is explained. The most
 * basic problem comes first and names the review.
 *
 * @internal for FxRegistry
 */
final class FxFindings
{
    public const RATE_MISSING = 'FX_RATE_MISSING';
    public const RATE_CHANGED = 'FX_RATE_CHANGED';
    public const VALUE_VARIANCE = 'FX_VALUE_VARIANCE';
    public const CORRECTION_RATE = 'FX_CORRECTION_RATE';
    public const RATE_SUSPECT = 'FX_RATE_SUSPECT';
    public const OVERSETTLED = 'FX_OVERSETTLED';
    public const SETTLED_CURRENCY = 'FX_SETTLED_CURRENCY';
    public const NET_VARIANCE = 'FX_NET_VARIANCE';
    public const DIFFERENCE_VARIANCE = 'FX_DIFFERENCE_VARIANCE';
    public const CODES = [self::RATE_MISSING, self::RATE_CHANGED, self::VALUE_VARIANCE, self::CORRECTION_RATE, self::RATE_SUSPECT,
        self::OVERSETTLED, self::SETTLED_CURRENCY, self::NET_VARIANCE, self::DIFFERENCE_VARIANCE];

    /**
     * @param int $tolerance minor units a conversion may be off without a review; it still shows as rounding
     * @param int $maxDrift percent a settled value may move against the carrying value; 0: no limit
     */
    public function __construct(public readonly int $tolerance = 1, public readonly int $maxDrift = 15)
    {
    }

    /**
     * @param FxRecord|null $target what the entry settles or corrects
     * @param int $before what earlier parts settled of the target, see FxQueries::before()
     * @param int $open how much this part may settle or take back
     * @return array<string, array<string, string>>
     */
    public function of(FxRecord $entry, ?FxRecord $target, int $before = 0, int $open = 0): array
    {
        $out = [];
        $value = $entry->valued();

        if ($entry->rateMissing()) {
            $out[self::RATE_MISSING] = ['original' => self::text($entry->original), 'currency' => $entry->currency];
        }

        if ($entry->value !== null && $entry->rate !== null) {
            $converted = $entry->rate->convert($entry->original);
            $gap = $entry->value->subtract($converted)->subtract($entry->rounding ?? new Money(0, $entry->currency));

            if (abs($gap->amount_minor) > $this->tolerance) {
                $out[self::VALUE_VARIANCE] = ['value' => self::text($entry->value), 'converted' => self::text($converted), 'rate' => $entry->rate->text(), 'unexplained' => self::text($gap)];
            }
        }

        if ($target !== null && $entry->corrects !== null) {
            $out += $this->correction($entry, $target);
        }

        if ($target !== null && $entry->settles !== null) {
            $out += $this->settlement($entry, $target, $before, $open);
        }

        if ($entry->net !== null && $value !== null) {
            $fees = new Money(0, $entry->currency);

            foreach ($entry->fees ?? [] as $fee) {
                $fees = $fee->direction === PaymentFee::RETURNED ? $fees->subtract($fee->money) : $fees->add($fee->money);
            }

            // A fee makes less of the money that arrives and more of the money that leaves.
            $expected = $entry->direction === FxEntry::OUT ? $value->add($fees) : $value->subtract($fees);
            $gap = $entry->net->subtract($expected);

            // Every cent the source told counts; only aFina's own conversion may be off by its rounding. Unknown fees
            // explain nothing, not even a net equal to the value.
            if ($entry->fees === null || abs($gap->amount_minor) > ($entry->computed() ? $this->tolerance : 0)) {
                $out[self::NET_VARIANCE] = ['value' => self::text($value), 'net' => self::text($entry->net),
                    'fees' => $entry->fees === null ? 'unknown' : self::text($fees), 'unexplained' => self::text($gap)];
            }
        }

        $difference = $target !== null && $entry->settles !== null && $entry->difference !== null ? FxDifference::between($entry, $target, $before) : null;

        if ($difference !== null && abs($difference->total->subtract($entry->difference)->amount_minor) > $this->tolerance) {
            $out[self::DIFFERENCE_VARIANCE] = ['reported' => self::text($entry->difference), 'calculated' => self::text($difference->total),
                'unexplained' => self::text($entry->difference->subtract($difference->total))];
        }

        return $out;
    }

    /** The amounts match the inverse of the rate and not the rate: it was read the wrong way round. */
    public function inverted(Money $original, Money $value, ExchangeRate $rate, ?Money $rounding = null): bool
    {
        $declared = $rounding->amount_minor ?? 0;
        $inverse = $rate->convertInverted($original);

        return abs($value->amount_minor - $rate->convert($original)->amount_minor - $declared) > $this->tolerance
            && $inverse !== null && abs($value->amount_minor - $inverse->amount_minor - $declared) <= $this->tolerance;
    }

    public static function text(Money $money): string
    {
        return $money->toDecimalString() . ' ' . $money->currency;
    }

    /** @return array<string, array<string, string>> */
    private function correction(FxRecord $entry, FxRecord $corrected): array
    {
        if ($entry->rate !== null && $corrected->rate !== null) {
            return $entry->rate->sameRate($corrected->rate) ? []
                : [self::CORRECTION_RATE => ['rate' => $entry->rate->text(), 'corrected_rate' => $corrected->rate->text()]];
        }

        $value = $entry->valued();
        $share = self::share($entry->original, $corrected);

        return $value === null || $share === null || abs($value->subtract($share)->amount_minor) <= $this->tolerance ? []
            : [self::CORRECTION_RATE => ['value' => self::text($value), 'at_corrected_rate' => self::text($share)]];
    }

    /** What $original is worth at the corrected entry's own valuation, null when that is unknown. */
    public static function share(Money $original, FxRecord $corrected): ?Money
    {
        $whole = $corrected->valued();

        if ($whole === null || $original->currency !== $corrected->original->currency) {
            return null;
        }

        return $corrected->rate !== null ? $corrected->rate->convert($original) : new Money(ExchangeRate::round(BigInteger::of($whole->amount_minor),
            BigInteger::of($original->amount_minor), BigInteger::of($corrected->original->amount_minor)), $whole->currency);
    }

    /** @return array<string, array<string, string>> */
    private function settlement(FxRecord $entry, FxRecord $target, int $before, int $open): array
    {
        $out = [];
        $value = $entry->valued();
        $whole = $target->valued();

        if ($entry->applied->currency !== $target->original->currency) {
            // The target was changed to another currency: what this part covers of it is not known any more.
            return [self::SETTLED_CURRENCY => ['applied' => self::text($entry->applied), 'settled_for' => self::text($target->original)]];
        }

        // Per unit of the settled amount, against the carrying value: |v/a - V/O| > drift% of V/O, without a division.
        if ($this->maxDrift > 0 && $value !== null && $whole !== null && $whole->currency === $value->currency) {
            $new = BigInteger::of($value->amount_minor)->multipliedBy($target->original->amount_minor);
            $old = BigInteger::of($whole->amount_minor)->multipliedBy($entry->applied->amount_minor);
            // One minor unit either way is rounding, which is much of a tiny amount.
            $slack = BigInteger::of($this->tolerance)->multipliedBy($target->original->amount_minor)->multipliedBy(100);

            if ($new->minus($old)->abs()->multipliedBy(100)->isGreaterThan($old->multipliedBy($this->maxDrift)->plus($slack))) {
                $out[self::RATE_SUSPECT] = ['value' => self::text($value), 'for' => self::text($entry->applied),
                    'settled_value' => self::text($whole), 'settled_for' => self::text($target->original), 'limit_percent' => (string) $this->maxDrift];
            }
        }

        $limit = $target->original->amount_minor;
        $after = $before + ($entry->direction === FxEntry::OUT ? -1 : 1) * $entry->applied->amount_minor;

        // Beyond the whole amount the carrying value is cut off, so the part that brings the total back is in question too.
        if ($entry->applied->amount_minor > $open || abs($before) > $limit || abs($after) > $limit) {
            $out[self::OVERSETTLED] = ['applied' => self::text($entry->applied), 'open_before' => self::text(new Money(max(0, $open), $target->original->currency)),
                'settled_for' => self::text($target->original), 'balance_before' => self::text(new Money($before, $target->original->currency))];
        }

        return $out;
    }
}
