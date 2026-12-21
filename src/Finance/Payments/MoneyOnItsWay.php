<?php

namespace Elcreator\aFina\Finance\Payments;

use Elcreator\aFina\Commerce\OrderCapture;

/**
 * The money of an order the shop does not show yet (PaymentQueries::onItsWay()). What aFina cannot tell is unknown,
 * never zero: check known(), or take a null sum as "collect nothing now".
 */
final readonly class MoneyOnItsWay
{
    /**
     * @param list<PaymentOnItsWay> $submitted payments the customer finished whose money has not arrived
     * @param list<OrderCapture>|null $unrecorded captures the order source does not show yet, whole, whatever was refunded
     *        since; null: the order has captures and its source cannot tell which of them it recorded
     * @param list<string> $unknown ids of payments that may or may not bring money: the create has no answer or an unclear
     *        one, the payment was pending before stages were stored, or only a part of it arrived
     */
    public function __construct(public array $submitted, public ?array $unrecorded, public array $unknown = [])
    {
    }

    /** Whether the lists are the whole truth. */
    public function known(): bool
    {
        return $this->unrecorded !== null && $this->unknown === [];
    }

    /** Whether it is certain that no money is on its way. */
    public function none(): bool
    {
        return $this->known() && $this->submitted === [] && $this->unrecorded === [];
    }

    /** Everything on its way in minor units; null when a part of it is unknown or in another currency. */
    public function minor(string $currency): ?int
    {
        $submitted = $this->submittedMinor($currency);
        $unrecorded = $this->unrecordedMinor($currency);

        return $submitted === null || $unrecorded === null ? null : $submitted + $unrecorded;
    }

    /** The sum of $submitted; null when a payment is unknown or in another currency. */
    public function submittedMinor(string $currency): ?int
    {
        return $this->unknown === [] ? self::sum($this->submitted, $currency) : null;
    }

    /** The sum of $unrecorded; null when that is unknown or a capture is in another currency. */
    public function unrecordedMinor(string $currency): ?int
    {
        return $this->unrecorded === null ? null : self::sum($this->unrecorded, $currency);
    }

    /** @param list<PaymentOnItsWay|OrderCapture> $parts */
    private static function sum(array $parts, string $currency): ?int
    {
        $sum = 0;

        foreach ($parts as $part) {
            if ($part->currency !== $currency) {
                return null;
            }

            $sum += $part->amountMinor;
        }

        return $sum;
    }
}
