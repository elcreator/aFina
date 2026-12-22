<?php

namespace Elcreator\aFina\Advice;

/** Why a record of decision evidence was refused. */
final class EvidenceException extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    /** What was confirmed is not what the preview showed now: preview again. */
    public const STALE = 'stale';
    /** The same submission was recorded already. */
    public const DUPLICATE = 'duplicate';
    public const INVALID = 'invalid';

    public function __construct(public readonly string $reason, string $message, public readonly ?int $existing = null)
    {
        parent::__construct($message);
    }
}
