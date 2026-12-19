<?php

namespace Elcreator\aFina\Commerce;

/** One recorded change of an order. Null means not known. */
final readonly class OrderStatusChange
{
    /**
     * @param int|null $before null also for the first change aFina recorded of the order, and after a subject erasure
     * @param int|null $after null also after a subject erasure
     * @param \DateTimeImmutable|null $at when aFina recorded the change, in UTC
     * @param string|null $eventId the event that reported the change
     * @param int|null $revision the order's revision the change made, as in OrderSnapshot::$revision
     */
    public function __construct(
        public ?int $before = null,
        public ?int $after = null,
        public ?\DateTimeImmutable $at = null,
        public ?string $eventId = null,
        public ?string $environment = null,
        public ?int $revision = null,
    ) {
    }

    /**
     * Whether this change took the order from a status outside the list into it; null when that is not known.
     *
     * @param list<int> $statuses
     */
    public function entered(array $statuses): ?bool
    {
        $from = $this->before === null ? null : !in_array($this->before, $statuses, true);
        $to = $this->after === null ? null : in_array($this->after, $statuses, true);

        // One side can rule the entry out even when the other is unknown.
        return match (true) {
            $from === false, $to === false => false,
            $from === null, $to === null => null,
            default => true,
        };
    }
}
