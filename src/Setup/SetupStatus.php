<?php

namespace Elcreator\aFina\Setup;

/** What a setup check found. Only PASSED is good; UNKNOWN never counts as passed. */
enum SetupStatus: string
{
    /** The check ran and found nothing to do. It says nothing about any law. */
    case PASSED = 'passed';
    /** Something is missing or ambiguous; the affected work goes on, perhaps by hand. */
    case ATTENTION = 'attention';
    /** The affected work waits until somebody acts. */
    case BLOCKED = 'blocked';
    /** The check could not be completed, or its answer is too old. */
    case UNKNOWN = 'unknown';
    /** Nothing to check here; left out of the progress. */
    case INAPPLICABLE = 'inapplicable';

    /** The most urgent first. */
    public function rank(): int
    {
        return match ($this) {
            self::BLOCKED => 0,
            self::ATTENTION => 1,
            self::UNKNOWN => 2,
            self::PASSED => 3,
            self::INAPPLICABLE => 4,
        };
    }
}
