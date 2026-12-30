<?php

namespace Elcreator\aFina\Finance\External;

/**
 * What counts against what an order owes in one currency, kept apart: money received, credit applied and amounts written
 * off are never added up into one paid figure. Amounts in minor units.
 */
final readonly class MoneyPosition
{
    /**
     * @param int $cashMinor captured minus refunded by every Finance payment of the order, adopted ones included, without $discountMinor
     * @param int|null $pendingMinor payments the customer submitted that are not captured yet; null when unknown
     * @param int $cashWithdrawnMinor adopted payments the service has since reversed or taken off the invoice; Finance still holds them (less what it refunded of them)
     * @param int $creditMinor credit applied in the service
     * @param int $writeOffMinor amounts written off in the service
     * @param int|null $openMinor still owed: due minus cash that still stands, credit, write-off and discount; null when the due amount is unknown
     * @param int $discountMinor captured minus refunded by the payments whose role is `discount` (promotional vouchers): no money, but a lower price
     */
    public function __construct(
        public string $currency,
        public int $cashMinor,
        public ?int $pendingMinor,
        public int $cashWithdrawnMinor,
        public int $creditMinor,
        public int $writeOffMinor,
        public ?int $openMinor,
        public int $discountMinor = 0,
    ) {
    }

    /** What the order has received or been relieved of, pending payments not included. */
    public function settledMinor(): int
    {
        return $this->cashMinor - $this->cashWithdrawnMinor + $this->creditMinor + $this->writeOffMinor + $this->discountMinor;
    }
}
