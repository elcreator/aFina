<?php

namespace Elcreator\aFina\Reconciliation;

/** A value, or a whole side, nobody could read. It is its own answer: not empty, not zero and not deleted. */
final readonly class Unavailable
{
    /** The service has no such field, or does not give it to this connection. */
    public const NOT_EXPOSED = 'not_exposed';
    /** The answer left the field out, such as a row of a list. */
    public const NOT_REPORTED = 'not_reported';
    public const TIMEOUT = 'timeout';
    public const OUTAGE = 'outage';
    public const RATE_LIMITED = 'rate_limited';
    /** Part of a page or of an entity is missing. */
    public const INCOMPLETE = 'incomplete';
    public const FORBIDDEN = 'forbidden';
    /** Not found while nothing proves that the connection can read there; see DeletionEvidence for the other case. */
    public const NOT_FOUND = 'not_found';
    public const INVALID_ANSWER = 'invalid_answer';
    public const ERROR = 'error';

    public const REASONS = [self::NOT_EXPOSED, self::NOT_REPORTED, self::TIMEOUT, self::OUTAGE, self::RATE_LIMITED, self::INCOMPLETE, self::FORBIDDEN, self::NOT_FOUND,
        self::INVALID_ANSWER, self::ERROR];

    /** Waiting does not help with these: a person has to look. */
    public const LASTING = [self::FORBIDDEN, self::NOT_FOUND];

    public function __construct(public string $reason = self::NOT_REPORTED)
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('An unavailable value has one of the reasons of Unavailable.');
        }
    }
}
