<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Reconciliation\Unavailable;

/** What the provider says one balance had in one currency right before the period began and right before it ended. */
final readonly class SettlementBalance
{
    public string $currency;

    /** @param string $balance the code its entries have, see SettlementEntry::$balance */
    public function __construct(public Money|Unavailable $opening, public Money|Unavailable $closing, string $currency, public string $balance = SettlementEntry::MAIN)
    {
        // Money refuses an unknown currency.
        $this->currency = (new Money(0, $currency))->currency;

        foreach ([$opening, $closing] as $money) {
            if ($money instanceof Money && $money->currency !== $currency) {
                throw new \InvalidArgumentException("The opening and closing balance are in {$currency}.");
            }
        }

        if (preg_match(DocumentChange::CODE, $balance) !== 1) {
            throw new \InvalidArgumentException('balance is a lowercase code.');
        }
    }
}
