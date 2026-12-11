<?php

namespace Elcreator\aFina\Finance\Payments;

/**
 * Values of afina_payments.status, ranked. Status only moves to a higher rank,
 * so a late or replayed notification never overwrites newer state. The one
 * exception is a failure the provider proved: see fail().
 */
final class PaymentStatus
{
    public const CREATED = 'created';
    public const UNKNOWN = 'unknown';
    public const FAILED = 'failed';
    public const PENDING = 'pending';
    public const PARTIALLY_CAPTURED = 'partially_captured';
    public const CAPTURED = 'captured';

    /**
     * Values of afina_payments.pending_stage, meaningful only while the status is pending. Opened:
     * the customer has the payment page but has not finished it. Processing: the provider reported
     * the customer finished (e.g. a submitted SEPA mandate) and the money has not arrived yet.
     * Stored before the column existed: null.
     */
    public const AWAITING_CUSTOMER = 'awaiting_customer';
    public const PROCESSING = 'processing';

    private const RANK = [
        self::CREATED => 0,
        // Outcomes of create(); verified provider state still supersedes them.
        // A recovered unknown create may still prove failed.
        self::UNKNOWN => 1,
        self::FAILED => 2,
        self::PENDING => 3,
        self::PARTIALLY_CAPTURED => 4,
        self::CAPTURED => 5,
    ];

    /** The status to store when $next is observed while $current is stored. */
    public static function advance(string $current, string $next): string
    {
        return (self::RANK[$next] ?? -1) > (self::RANK[$current] ?? -1) ? $next : $current;
    }

    /** The pending stage to show: only a pending payment has one. */
    public static function stage(string $status, ?string $stage): ?string
    {
        return $status === self::PENDING && in_array($stage, [self::AWAITING_CUSTOMER, self::PROCESSING], true) ? $stage : null;
    }

    /**
     * The status to store when the provider proves the payment failed: a pending payment fails, and a `created` or
     * `unknown` create too when the fact names the payment by its own reference ($byReference: for `unknown`, only when
     * its provider cannot look the create up), since then the remote payment that create opened is the one that failed.
     * Captured money stays captured, and a create the fact does not name stays for its recovery.
     */
    public static function fail(string $current, bool $byReference = false): string
    {
        return $current === self::PENDING || ($byReference && ($current === self::UNKNOWN || $current === self::CREATED)) ? self::FAILED : $current;
    }
}
