<?php

namespace Elcreator\aFina\Reconciliation;

use RuntimeException;

final class ReconciliationException extends RuntimeException
{
    public const UNKNOWN = 'unknown';
    /** The record changed since the caller read it: read and compare again. */
    public const STALE = 'stale';
    /** An export of the entity is on its way. */
    public const BUSY = 'busy';
    /** A difference waits for a decision. */
    public const BLOCKED = 'blocked';
    /** The entity is linked to another local one. */
    public const LINKED = 'linked';
    /** The subject was erased. */
    public const ERASED = 'erased';
    public const STATE = 'state';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
