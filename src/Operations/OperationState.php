<?php

namespace Elcreator\aFina\Operations;

/** Values of afina_operations.state: pending -> running -> succeeded|failed|unknown|cancelled. */
enum OperationState: string
{
    /** Recorded; the effect has not been started, so running it is safe. */
    case PENDING = 'pending';
    /** Claimed under a lease; the remote may already have been called. */
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    /** Definitely rejected without effect. */
    case FAILED = 'failed';
    /** The remote may or may not have applied the effect; only recovery or an operator may move on. */
    case UNKNOWN = 'unknown';
    case CANCELLED = 'cancelled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::FAILED, self::CANCELLED], true);
    }
}
