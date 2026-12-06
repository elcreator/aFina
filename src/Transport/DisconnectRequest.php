<?php

namespace Elcreator\aFina\Transport;

final readonly class DisconnectRequest
{
    /** @param list<string> $connectionIds connections to hand back to direct mode; empty means all */
    public function __construct(public string $reason, public array $connectionIds = [])
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A disconnect needs a reason.');
        }
    }
}
