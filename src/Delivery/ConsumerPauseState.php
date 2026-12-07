<?php

namespace Elcreator\aFina\Delivery;

/** Whether a consumer is paused because its service is down (ConsumerPauses), as DeliveryQueries::pause() reads it. */
final readonly class ConsumerPauseState
{
    /**
     * @param string|null $reason the wait code that paused it, such as `inactive`; null when not paused
     * @param \DateTimeImmutable|null $nextProbeAt when one probe delivery is tried next; null when not paused
     * @param int $waits waits in a row since the last success, also before a pause
     */
    public function __construct(
        public string $consumerId,
        public bool $paused,
        public ?string $reason,
        public ?\DateTimeImmutable $pausedAt,
        public ?\DateTimeImmutable $nextProbeAt,
        public int $waits,
    ) {
    }
}
