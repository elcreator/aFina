<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;

/**
 * Tells which captures an order source already shows in its own payments of an order. A shop adapter registers it with
 * OrderSources::registerCaptureRecords(); without it aFina cannot tell what the shop has not recorded yet.
 */
interface CaptureRecordsInterface
{
    /**
     * Called inside the transaction of the package that asks, which holds the order's locks: database reads only, on
     * the default connection. Use a plain read, so the answer agrees with the sums the caller reads itself.
     *
     * @param list<OrderCapture> $captures
     * @return list<string>|null fact ids of those recorded, whatever their state in the shop now; null: cannot tell
     */
    public function recorded(OrderIdentity $order, array $captures): ?array;
}
