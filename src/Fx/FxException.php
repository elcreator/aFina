<?php

namespace Elcreator\aFina\Fx;

/** An exchange-rate record or conversion that rests on a wrong assumption. Nothing was stored. */
final class FxException extends \RuntimeException
{
    /** The rate reads the wrong way round: the amounts match its inverse. */
    public const INVERTED = 'inverted';
    /** The currencies do not fit the rate, the target or the ledger. */
    public const CURRENCY = 'currency';
    /** A linked entry or document is not recorded. */
    public const UNKNOWN = 'unknown';
    /** The entry is already linked to something else. */
    public const CONFLICT = 'conflict';
    /** The rate has no exact form in the wanted direction. */
    public const INEXACT = 'inexact';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
