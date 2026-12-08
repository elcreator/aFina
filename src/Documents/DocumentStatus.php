<?php

namespace Elcreator\aFina\Documents;

/**
 * Where a legal document stands, in independent dimensions, each with its own history:
 *
 * - `lifecycle`: draft, issued, cancelled. Never back to draft; cancelled is reached by a correcting
 *   or cancelling document the package records, and the original stays.
 * - `submission` to the provider and its validation: pending, accepted, rejected, failed, unknown.
 * - `delivery` to the recipient: pending, sent, delivered, failed, unknown. Delivered is not accepted.
 * - `response`, the buyer's commercial answer: pending, accepted, rejected, unknown.
 * - `reporting` to the tax authority: pending, reported, rejected, failed, unknown.
 *
 * Outside the lifecycle any value may follow any other, so a failure can be retried and an accepted
 * document can still get a reporting event. A report older than the dimension's current one is kept in
 * the history only.
 */
final class DocumentStatus
{
    public const LIFECYCLE = 'lifecycle';
    public const SUBMISSION = 'submission';
    public const DELIVERY = 'delivery';
    public const RESPONSE = 'response';
    public const REPORTING = 'reporting';

    public const DRAFT = 'draft';
    public const ISSUED = 'issued';
    public const CANCELLED = 'cancelled';
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';
    public const SENT = 'sent';
    public const DELIVERED = 'delivered';
    public const REPORTED = 'reported';

    /** Values per dimension. */
    public const VALUES = [
        self::LIFECYCLE => [self::DRAFT, self::ISSUED, self::CANCELLED],
        self::SUBMISSION => [self::PENDING, self::ACCEPTED, self::REJECTED, self::FAILED, self::UNKNOWN],
        self::DELIVERY => [self::PENDING, self::SENT, self::DELIVERED, self::FAILED, self::UNKNOWN],
        self::RESPONSE => [self::PENDING, self::ACCEPTED, self::REJECTED, self::UNKNOWN],
        self::REPORTING => [self::PENDING, self::REPORTED, self::REJECTED, self::FAILED, self::UNKNOWN],
    ];

    public const DIMENSIONS = [self::LIFECYCLE, self::SUBMISSION, self::DELIVERY, self::RESPONSE, self::REPORTING];

    /** Lifecycle moves; the other dimensions have no rule. */
    public const LIFECYCLE_NEXT = [
        self::DRAFT => [self::ISSUED, self::CANCELLED],
        self::ISSUED => [self::CANCELLED],
        self::CANCELLED => [],
    ];

    public static function valid(string $dimension, mixed $status): bool
    {
        return in_array($status, self::VALUES[$dimension] ?? [], true);
    }

    /** Whether $to may follow $from (null: the dimension has no status yet). */
    public static function allowed(string $dimension, ?string $from, string $to): bool
    {
        if (!self::valid($dimension, $to) || $from === $to) {
            return false;
        }

        if ($dimension !== self::LIFECYCLE) {
            return true;
        }

        return $from === null ? true : in_array($to, self::LIFECYCLE_NEXT[$from] ?? [], true);
    }
}
