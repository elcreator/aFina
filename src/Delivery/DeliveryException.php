<?php

namespace Elcreator\aFina\Delivery;

/** An operator action that does not apply to the delivery as it stands. */
final class DeliveryException extends \RuntimeException
{
    public const MISSING = 'missing';
    public const STATE = 'state';

    public function __construct(string $message, public readonly string $reason = self::STATE)
    {
        parent::__construct($message);
    }
}
