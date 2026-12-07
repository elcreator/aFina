<?php

namespace Elcreator\aFina\Delivery;

/** A schema, permission or configuration failure no retry can fix: the delivery goes dead at once. */
class PermanentIntegrationException extends \RuntimeException
{
    /** @param string $remedy what an operator has to change before redelivering */
    public function __construct(string $message, public readonly string $remedy = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
