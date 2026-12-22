<?php

namespace Elcreator\aFina\Profiles;

/** Why a settings profile call was refused. Nothing was stored then. */
final class ProfileException extends \RuntimeException
{
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    /** The version is not in the state the call needs, such as approving one that is no draft. */
    public const STATE = 'state';
    /** What was previewed or reviewed changed since. */
    public const STALE = 'stale';
    /** The approval was flagged, has ended or does not cover now: a new version has to be approved. */
    public const NEEDS_REVIEW = 'needs_review';

    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
