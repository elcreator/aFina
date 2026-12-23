<?php

namespace Elcreator\aFina\Delivery;

/**
 * The delivery DeliveryWorker is handing to a subscriber in this process, so a kernel service the subscriber calls
 * can remember which delivery asked. Null outside a delivery and in a batch, where one call serves several
 * (handling() knows those too).
 */
final class CurrentDelivery
{
    private static ?string $id = null;
    /** @var list<string> the deliveries of the batch call in progress */
    private static array $batch = [];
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

    /** Whether the subscriber is running for this delivery now, alone or as one of a batch. */
    public static function handling(string $deliveryId): bool
    {
        return self::$id === $deliveryId || in_array($deliveryId, self::$batch, true);
    }

    /**
     * @template T
     * @param list<string> $deliveryIds
     * @param \Closure(): T $work
     * @return T
     */
    public static function duringBatch(array $deliveryIds, \Closure $work): mixed
    {
        $outer = self::$batch;
        self::$batch = [...$outer, ...$deliveryIds];

        try {
            return $work();
        } finally {
            self::$batch = $outer;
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
