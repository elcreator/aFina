<?php

namespace Elcreator\aFina\SCommerce;

/** A backfill filter input that is not valid; `field` names the input (from, to, status, ids). */
final class InvalidOrderBackfillFilter extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
