<?php

namespace Elcreator\aFina\Settlement;

/**
 * How a payment package tells what moved the balance of its account at the provider. Optional: a package registers one
 * in {@see SettlementSources}; without it everything works as before.
 *
 * It only reads. Nothing here may charge, refund or pay out, and nothing it reports becomes a payment or a sale.
 */
interface SettlementSource
{
    /** The provider of its scopes, such as `stripe`. */
    public function provider(): string;

    /**
     * The next page of every movement posted in the period, from the cursor of the page before, with no kind left out. A
     * movement may be reported again, and one of another period may be too, such as one that a payout of the period carried.
     *
     * Tell apart what the provider says from what it does not: fees, net, payout membership and balances it does not give
     * stay unknown. Throw when it cannot be asked; what was read before stays, and the period counts as partial.
     */
    public function movements(SettlementRequest $request): SettlementPage;
}
