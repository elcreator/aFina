<?php

namespace Elcreator\aFina\Guidance;

/**
 * Why one version of guidance should not be relied on today, derived from packaged data and the day. None of them says
 * that the law changed: a missed review day only says that nobody has looked again.
 */
enum GuidanceFreshness: string
{
    /** It starts after today. The text may still change before it applies. */
    case FUTURE = 'future';
    /** The day by which the sources should have been read again has passed. */
    case REVIEW_OVERDUE = 'review_overdue';
    /** A later version of the same id covers days that this one covers. */
    case SUPERSEDED = 'superseded';
    /** Its package withdrew it explicitly. */
    case WITHDRAWN = 'withdrawn';
    /** A source was never compared with the official text, or no day of the check is known. */
    case UNVERIFIED = 'unverified';

    public function gap(): GuidanceGap
    {
        return match ($this) {
            self::FUTURE => GuidanceGap::FUTURE_TEXT,
            self::REVIEW_OVERDUE => GuidanceGap::REVIEW_OVERDUE,
            self::SUPERSEDED => GuidanceGap::SUPERSEDED,
            self::WITHDRAWN => GuidanceGap::WITHDRAWN,
            self::UNVERIFIED => GuidanceGap::SOURCE_UNVERIFIED,
        };
    }
}
