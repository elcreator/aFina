<?php

namespace Elcreator\aFina\Delivery;

/**
 * The delivery DeliveryWorker is handing to a subscriber in this process, so a kernel service the subscriber calls
 * can remember which delivery asked. Null outside a delivery and in a batch, where one call serves several.
 */
final class CurrentDelivery
{
    private static ?string $id = null;
    /** @var array<string, list<int>> wake signals a run sent about what it did itself, by delivery id */
    private static array $ownSignals = [];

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
        self::$ownSignals = $outer === null ? [] : array_diff_key(self::$ownSignals, [$deliveryId => true]);

        try {
            return $work();
        } finally {
            self::$id = $outer;
        }
    }

    /** Remembers a signal that must not wake the running delivery, which made the announced change (Parking::wakeKey()). */
    public static function sent(int $signalSeq): void
    {
        if (self::$id !== null) {
            self::$ownSignals[self::$id][] = $signalSeq;
        }
    }

    /** @return list<int> the signals the last run of the delivery sent about its own changes */
    public static function ownSignals(string $deliveryId): array
    {
        return self::$ownSignals[$deliveryId] ?? [];
    }
}
