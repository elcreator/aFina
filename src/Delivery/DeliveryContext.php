<?php

namespace Elcreator\aFina\Delivery;

/** What the worker knows about the delivery it hands to a ContextAwareSubscriberInterface. */
final readonly class DeliveryContext
{
    /**
     * @param int $attempts the attempt this send is, counted from 1 (already counted at the claim)
     * @param int $waits counted waits (DeliveryOutcome::wait(), not `inactive`) before this send
     * @param \DateTimeImmutable|null $firstWaitAt when the first counted wait was answered
     * @param \DateTimeImmutable|null $parkedAt when the delivery was first parked since it was last queued
     * @param int $parkChecks safety rechecks of the current park so far
     */
    public function __construct(
        public string $deliveryId,
        public int $attempts,
        public int $waits = 0,
        public ?\DateTimeImmutable $firstWaitAt = null,
        public ?\DateTimeImmutable $parkedAt = null,
        public int $parkChecks = 0,
        public string $lane = DeliveryLane::LIVE,
    ) {
    }

    public static function of(Lease $lease): self
    {
        $at = static fn (?\DateTimeInterface $t) => $t === null ? null : \DateTimeImmutable::createFromInterface($t);

        return new self($lease->deliveryId, $lease->attempts, $lease->waits, $at($lease->firstWaitAt), $at($lease->parkedAt),
            $lease->parkChecks, $lease->lane);
    }
}
