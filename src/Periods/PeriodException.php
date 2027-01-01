<?php

namespace Elcreator\aFina\Periods;

/** A report about a period or a posting that contradicts what is recorded. Nothing was stored. */
final class PeriodException extends \RuntimeException
{
    /** A source date differs from the recorded one. */
    public const DATES_CHANGED = 'dates_changed';
    /** The posting or document is not recorded. */
    public const UNKNOWN = 'unknown';
    /** The posting does not take this report in its state. */
    public const STATE = 'state';
    /** Posted or linked twice, under two references. */
    public const DUPLICATE = 'duplicate';
    /** An agent, or nobody known, asked for what only a person decides. */
    public const PEOPLE_ONLY = 'people_only';

    /** @param list<string> $fields the dates that differ, for DATES_CHANGED */
    public function __construct(public readonly string $reason, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}
