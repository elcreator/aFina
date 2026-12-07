<?php

namespace Elcreator\aFina\Events;

class InvalidEventException extends \InvalidArgumentException
{
    /** @param list<string> $pointers JSON Pointers of the offending members */
    public function __construct(public readonly array $pointers, string $message = '')
    {
        parent::__construct($message !== '' ? $message : 'Invalid event: ' . implode(', ', $pointers));
    }
}
