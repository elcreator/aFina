<?php

namespace Elcreator\aFina\Delivery;

/** What a parked delivery waits for, also kept on one that went dead as `PARKED_EXPIRED`. */
final readonly class DeliveryPark
{
    /**
     * @param string $code the park code, such as `AWAITING_PAYMENT_RECORD`
     * @param string $reason what it waits for, redacted
     * @param list<Subject> $waitsFor subjects whose new events wake it
     * @param int $rechecks safety rechecks so far
     */
    public function __construct(
        public string $code,
        public string $reason,
        public array $waitsFor,
        public ?\DateTimeImmutable $since,
        public ?\DateTimeImmutable $until,
        public int $rechecks,
    ) {
    }
}
