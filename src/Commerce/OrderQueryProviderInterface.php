<?php

namespace Elcreator\aFina\Commerce;

/**
 * Order enumeration for backfill and reconcile. A separate interface, so an existing
 * OrderProviderInterface implementation (only `get`) keeps working; check `instanceof` before use.
 * Cursors are opaque strings of the implementation that issued them.
 */
interface OrderQueryProviderInterface extends OrderProviderInterface
{
    /** Every order matching the filters, deleted and cancelled ones included, oldest id first. */
    public function list(OrderQuery $query): OrderPage;

    /** Orders changed after the cursor, by (updated_at, id); the page's cursor continues from its last item. */
    public function changes(ChangeQuery $query): ChangePage;

    /** Like list(), restricted to orders not paid in full that are neither cancelled nor deleted. */
    public function openOrders(OrderQuery $query): OrderPage;
}
