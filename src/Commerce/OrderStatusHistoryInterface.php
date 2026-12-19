<?php

namespace Elcreator\aFina\Commerce;

use Elcreator\aFina\Events\IntegrationEvent;

/**
 * What aFina recorded about the status changes of orders, for any order source. Read-only. Statuses are the
 * source's own codes, as in OrderSnapshot::$status. Missing data is null, never an exception; only a failing
 * database throws.
 */
interface OrderStatusHistoryInterface
{
    /**
     * The order status before and after the change this event reports. Works with a minimised event: the payload is not read.
     * Always an object; all its fields are null for an event without a recorded change, such as one that is not
     * about an order.
     */
    public function change(IntegrationEvent $event): OrderStatusChange;

    /**
     * The order's latest change from a status outside `$statuses` into one of them. The order may have left them
     * again since. Null when the records do not show it, also when a change that could be a later one is unknown.
     *
     * @param string $environment the order's, as in OrderSnapshot::$environment or OrderStatusChange::$environment
     * @param list<int> $statuses the source's codes, e.g. those of a cancelled order
     */
    public function lastEntered(string $source, string $environment, string $localId, array $statuses): ?OrderStatusChange;
}
