<?php

namespace Elcreator\aFina\Delivery;

/** One claim of a delivery. Only the holder of the current token can complete it. */
final readonly class Lease
{
    public function __construct(
        public string $deliveryId,
        public string $eventId,
        public string $consumerId,
        public string $token,
        public int $attempts,
        public \DateTimeInterface $until,
        public string $lane = DeliveryLane::LIVE,
    ) {
    }
}
