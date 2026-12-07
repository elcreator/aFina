<?php

namespace Elcreator\aFina\Operations;

/** What a recovery callback learned from the remote about an operation of unknown outcome. */
final readonly class Recovery
{
    public const FOUND = 'found';
    public const FAILED = 'failed';
    public const ABSENT = 'absent';
    public const INCONCLUSIVE = 'inconclusive';

    private function __construct(public string $kind, public mixed $result = null, public string $reason = '')
    {
    }

    /** The remote applied the effect; $result is stored as if the effect had returned it. */
    public static function found(mixed $result = null): self
    {
        return new self(self::FOUND, $result);
    }

    /** The remote definitely rejected the request without effect. */
    public static function failed(string $reason): self
    {
        return new self(self::FAILED, reason: $reason);
    }

    /** The remote proves the effect never happened, so the effect may run again. */
    public static function absent(): self
    {
        return new self(self::ABSENT);
    }

    /** Nothing could be proven either way: the operation stays unknown. */
    public static function inconclusive(string $reason): self
    {
        return new self(self::INCONCLUSIVE, reason: $reason);
    }
}
