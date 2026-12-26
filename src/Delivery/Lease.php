<?php

namespace Elcreator\aFina\Delivery;

/** One claim of a delivery. Only the holder of the current token can complete it. */
final readonly class Lease
{
    /** The lease columns of a delivery nobody runs. */
    public const NONE = ['lease_token' => null, 'lease_until' => null, 'lease_until_ts' => null];

    public function __construct(
        public string $deliveryId,
        public string $eventId,
        public string $consumerId,
        public string $token,
        public int $attempts,
        public \DateTimeInterface $until,
        public string $lane = DeliveryLane::LIVE,
        /** Counted waits of the delivery before this send and the time of the first, for its wait limit. */
        public int $waits = 0,
        public ?\DateTimeInterface $firstWaitAt = null,
        /** When the delivery was first parked since it was last queued, its park deadline and its safety rechecks so far. */
        public ?\DateTimeInterface $parkedAt = null,
        public ?\DateTimeInterface $parkedUntil = null,
        public int $parkChecks = 0,
        /** The last committed stream position when claimed: a later event of a wake subject wakes a new park at once. */
        public ?int $streamSeq = null,
        /** The condition that ends the current park as done, checked before the subscriber runs. */
        public ?ParkRelease $parkRelease = null,
        /** The last committed wake signal number when claimed: a later signal of a wake subject wakes a new park at once. */
        public ?int $signalSeq = null,
        /** When it was claimed: only a run that began before its park deadline may be woken past it. */
        public ?\DateTimeInterface $claimedAt = null,
    ) {
    }
}
