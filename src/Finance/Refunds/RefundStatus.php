<?php

namespace Elcreator\aFina\Finance\Refunds;

/**
 * Values of afina_refunds.status. Every status but `failed` holds its amount against the capture,
 * so a concurrent refund never takes the same money twice. Only a definitive provider answer
 * (a rejection, a failure fact, or a lookup proving the request never arrived) makes it `failed`.
 */
final class RefundStatus
{
    /** Reserved and committed; the provider may not have been called yet. */
    public const REQUESTED = 'requested';
    /** The provider accepted the refund; its outcome follows as a fact. */
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const FAILED = 'failed';
    /** The provider may or may not have refunded; only a lookup or an operator moves it on. */
    public const UNKNOWN = 'unknown';

    /** Statuses whose amount counts against the refundable balance. */
    public const RESERVING = [self::REQUESTED, self::PENDING, self::UNKNOWN, self::CONFIRMED];

    /** Written with every change of status, so PaymentRefunder::recover() starts its backoff over. */
    public const RECOVER_RESET = ['recover_attempts' => 0, 'recover_next_at' => null];

    private const RANK = [self::REQUESTED => 0, self::UNKNOWN => 1, self::PENDING => 2, self::FAILED => 3, self::CONFIRMED => 3];

    /** The status to store when $next is observed while $current is stored: never back, never out of a final one. */
    public static function advance(string $current, string $next): string
    {
        if (self::isFinal($current)) {
            return $current;
        }

        return (self::RANK[$next] ?? -1) > (self::RANK[$current] ?? -1) ? $next : $current;
    }

    public static function isFinal(string $status): bool
    {
        return $status === self::CONFIRMED || $status === self::FAILED;
    }
}
