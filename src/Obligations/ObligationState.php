<?php

namespace Elcreator\aFina\Obligations;

/**
 * Where an accounting duty stands, apart from whether an event was delivered: a delivered event can still leave an
 * invoice, a correction or a confirmation undone, and only the outcome counts here.
 *
 * - `due`: not yet at its last day;
 * - `overdue`: its last day ended;
 * - `blocked`: cannot go on until a setting, a permission or an outside step is dealt with;
 * - `skipped`: passed over without being done;
 * - `unknown`: nobody has read the outcome (a poll that failed or went stale), never read as done;
 * - `manually_fulfilled`: a person says it was done or set aside, with a reason (and the evidence they gave);
 * - `verified`: the source of the duty confirmed the outcome.
 */
final class ObligationState
{
    public const DUE = 'due';
    public const OVERDUE = 'overdue';
    public const BLOCKED = 'blocked';
    public const SKIPPED = 'skipped';
    public const UNKNOWN = 'unknown';
    public const MANUALLY_FULFILLED = 'manually_fulfilled';
    public const VERIFIED = 'verified';

    public const ALL = [self::DUE, self::OVERDUE, self::BLOCKED, self::SKIPPED, self::UNKNOWN, self::MANUALLY_FULFILLED, self::VERIFIED];

    /** What still waits for someone. Manually fulfilled and verified duties are out of every count of work to do. */
    public const OUTSTANDING = [self::DUE, self::OVERDUE, self::BLOCKED, self::SKIPPED, self::UNKNOWN];

    /** The filter value for the outstanding states together. */
    public const FILTER_OUTSTANDING = 'outstanding';

    public static function outstanding(string $state): bool
    {
        return in_array($state, self::OUTSTANDING, true);
    }
}
