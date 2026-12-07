<?php

namespace Elcreator\aFina\SCommerce;

/** A backfill request the current state does not allow; the message says why. */
final class OrderBackfillException extends \RuntimeException
{
    public const RUNNING = 'running';
    public const NOT_RUNNING = 'not_running';
    public const NOTHING = 'nothing';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
