<?php

namespace Elcreator\aFina\Finance\Payments;

/**
 * Values of afina_payments.status, ranked. Status only moves to a higher rank,
 * so a late or replayed notification never overwrites newer state.
 */
final class PaymentStatus
{
    public const CREATED = 'created';
    public const UNKNOWN = 'unknown';
    public const FAILED = 'failed';
    public const PENDING = 'pending';
    public const PARTIALLY_CAPTURED = 'partially_captured';
    public const CAPTURED = 'captured';

    private const RANK = [
        self::CREATED => 0,
        // Outcomes of create(); verified provider state still supersedes them.
        self::UNKNOWN => 1,
        self::FAILED => 1,
        self::PENDING => 2,
        self::PARTIALLY_CAPTURED => 3,
        self::CAPTURED => 4,
    ];

    /** The status to store when $next is observed while $current is stored. */
    public static function advance(string $current, string $next): string
    {
        return (self::RANK[$next] ?? -1) > (self::RANK[$current] ?? -1) ? $next : $current;
    }
}
