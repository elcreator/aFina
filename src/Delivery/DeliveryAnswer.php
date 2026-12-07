<?php

namespace Elcreator\aFina\Delivery;

/**
 * Values of afina_deliveries.answer: what the last send of a delivery was answered, kept
 * also when the delivery was cancelled meanwhile. Null: never sent.
 */
final class DeliveryAnswer
{
    /** The consumer took the event for good (a succeeded outcome). */
    public const HELD = 'held';

    /** The consumer answered without taking it (rejected, deferred, parked), or nothing was sent (inactive). */
    public const NOT_HELD = 'not_held';

    /** Sent or being sent without a conclusive answer: in flight, a thrown push, no receipt, or a lost worker. */
    public const UNKNOWN = 'unknown';

    public static function of(DeliveryOutcome $outcome): string
    {
        return match (true) {
            $outcome->kind === DeliveryOutcome::SUCCEEDED => self::HELD,
            $outcome->kind === DeliveryOutcome::PERMANENT, $outcome->kind === DeliveryOutcome::PARKED => self::NOT_HELD,
            $outcome->waits && $outcome->code !== DeliveryOutcome::NO_RECEIPT => self::NOT_HELD,
            default => self::UNKNOWN,
        };
    }
}
