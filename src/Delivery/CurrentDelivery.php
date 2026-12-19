<?php

namespace Elcreator\aFina\Delivery;

/**
 * The delivery DeliveryWorker is handing to a subscriber in this process, so a kernel service the subscriber calls
 * can remember which delivery asked. Null outside a delivery and in a batch, where one call serves several.
 */
final class CurrentDelivery
{
    private static ?string $id = null;

    public static function id(): ?string
    {
        return self::$id;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function during(string $deliveryId, \Closure $work): mixed
    {
        $outer = self::$id;
        self::$id = $deliveryId;

        try {
            return $work();
        } finally {
            self::$id = $outer;
        }
    }
}
