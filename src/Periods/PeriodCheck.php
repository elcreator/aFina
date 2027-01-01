<?php

namespace Elcreator\aFina\Periods;

/** Whether a day could be posted to a ledger, and what that answer rests on. */
final readonly class PeriodCheck
{
    /** Nothing was reported for the ledger. */
    public const NO_REPORT = 'no_report';
    /** The report says nothing about the day, or says unknown. */
    public const NOT_COVERED = 'not_covered';
    /** The day was open, but too long ago to rely on. */
    public const STALE = 'stale';
    /** The day was open, or a person's standing answer counts it as open, and the accounting system has refused a posting on it. */
    public const REFUSED_SINCE = 'refused_since';
    /** The day begins or ends at another moment in the time zone of the ledger. */
    public const OTHER_ZONE = 'other_zone';

    /**
     * @param string $state Period::OPEN, LOCKED or UNKNOWN
     * @param string|null $why one of the constants, for UNKNOWN
     * @param string|null $checkedAt when the accounting system was asked, UTC; null without a report
     * @param int|null $answer the person's standing answer (StandingAnswers) that lets a posting go although the state is UNKNOWN
     */
    public function __construct(public string $state, public ?string $why = null, public ?Period $period = null, public ?string $checkedAt = null, public ?string $source = null,
        public ?int $answer = null)
    {
    }

    public function open(): bool
    {
        return $this->state === Period::OPEN;
    }

    public function locked(): bool
    {
        return $this->state === Period::LOCKED;
    }
}
