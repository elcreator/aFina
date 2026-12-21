<?php

namespace Elcreator\aFina\Obligations;

/** A statement about an obligation that cannot be made: it is unknown, or changed since it was shown. */
final class ObligationException extends \RuntimeException
{
    public const UNKNOWN = 'unknown';
    public const STALE = 'stale';
    /** The duty is not one a person may mark as done: it is dealt with where it comes from. */
    public const REFUSED = 'refused';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
