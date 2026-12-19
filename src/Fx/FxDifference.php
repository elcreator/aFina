<?php

namespace Elcreator\aFina\Fx;

use Brick\Math\BigInteger;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;

/**
 * The realized exchange difference of one payment or settlement against the entry it settles. Gains are positive.
 * Fees are never part of it, and the cents the source's own rounding left are told apart.
 *
 * A partial settlement releases its share of the carrying value; the shares are cut from the running total, so
 * together they are exactly the whole value. Money that goes the other way, such as a refund, takes its share back.
 */
final readonly class FxDifference
{
    /**
     * @param Money $carrying the settled entry's value that this part releases or, the other way, takes back
     * @param Money $value what this part is worth, before fees
     * @param Money $total value against carrying, signed by the direction: exchange plus rounding
     * @param Money $exchange the part the rates explain
     * @param Money $rounding the rest: the source's value against its own rate; zero when it told no rate
     * @param Money|null $charged fees, null when unknown
     * @param Money|null $returned fees given back, null when unknown
     * @param Money|null $reported the difference the source calculated
     * @param array<string, mixed> $inputs see inputs()
     */
    private function __construct(
        public Money $carrying,
        public Money $value,
        public Money $total,
        public Money $exchange,
        public Money $rounding,
        public ?Money $charged,
        public ?Money $returned,
        public ?Money $net,
        public ?Money $reported,
        public ?string $by,
        private bool $ready,
        private array $inputs,
    ) {
    }

    /**
     * @param int $before what earlier parts settled of the target's original amount, in minor units, see FxQueries::before()
     * @return self|null null while one of the values is unknown
     * @internal use FxQueries::difference()
     */
    public static function between(FxRecord $part, FxRecord $target, int $before): ?self
    {
        $value = $part->valued();
        $whole = $target->valued();

        if ($value === null || $whole === null || $value->currency !== $whole->currency || $part->applied->currency !== $target->original->currency) {
            return null;
        }

        // Below zero while a refund is known before its payment: the payment then brings the total back.
        $limit = $target->original->amount_minor;
        $released = static fn (int $settled): int => ExchangeRate::round(
            BigInteger::of(max(-$limit, min($settled, $limit))),
            BigInteger::of($whole->amount_minor),
            BigInteger::of($limit),
        );
        $sign = $part->direction === FxEntry::OUT ? -1 : 1;
        $carrying = new Money($sign * ($released($before + $sign * $part->applied->amount_minor) - $released($before)), $whole->currency);
        $signed = static fn (Money $money): Money => $part->direction === FxEntry::OUT ? $money->negate() : $money;
        $total = $signed($value->subtract($carrying));
        $rounding = $part->rate === null ? new Money(0, $value->currency) : $signed($value->subtract($part->rate->convert($part->original)));

        return new self($carrying, $value, $total, $total->subtract($rounding), $rounding,
            self::fees($part, PaymentFee::CHARGED), self::fees($part, PaymentFee::RETURNED), $part->net, $part->difference, $part->differenceBy,
            $part->ready() && $target->ready(), [
                'settled_original' => $target->original->toArray(),
                'settled_value' => $whole->toArray(),
                'settled_rate' => $target->rate?->toArray(),
                'settled_before' => (new Money($target->settledBy() === FxEntry::OUT ? -$before : $before, $target->original->currency))->toArray(),
                'applied' => $part->applied->toArray(),
                'original' => $part->original->toArray(),
                'value' => $value->toArray(),
                'rate' => $part->rate?->toArray(),
                'direction' => $part->direction,
            ]);
    }

    /**
     * What the connector has to post: exchange and rounding apart, or null when there is nothing for it to post.
     * That is so unless the entry says BY_CONNECTOR: an ERP that calculates the difference posts it itself, and
     * with an unknown owner nobody posts. Null too while either entry is under review.
     *
     * @return array{exchange: Money, rounding: Money}|null
     */
    public function postable(): ?array
    {
        return $this->by === FxEntry::BY_CONNECTOR && $this->ready && ($this->exchange->amount_minor !== 0 || $this->rounding->amount_minor !== 0)
            ? ['exchange' => $this->exchange, 'rounding' => $this->rounding] : null;
    }

    /**
     * What an accounting system needs to calculate the difference itself: the settled entry's original amount, value
     * and rate, what was settled before, and this part's amounts, rate and direction. What was settled before is less
     * what was taken back, so negative when a refund is known before its payment.
     *
     * @return array<string, mixed>
     */
    public function inputs(): array
    {
        return $this->inputs;
    }

    private static function fees(FxRecord $part, string $direction): ?Money
    {
        if ($part->fees === null) {
            return null;
        }

        return array_reduce($part->fees, static fn (Money $sum, PaymentFee $fee) => $fee->direction === $direction ? $sum->add($fee->money) : $sum,
            new Money(0, $part->currency));
    }
}
