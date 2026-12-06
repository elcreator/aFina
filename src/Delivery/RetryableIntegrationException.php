<?php

namespace Elcreator\aFina\Delivery;

/** A transient failure: the delivery is retried with backoff until its attempts run out. */
class RetryableIntegrationException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $retryAfterSeconds = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
