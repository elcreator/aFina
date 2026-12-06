<?php

namespace Elcreator\aFina\Transport;

final readonly class TransportHealth
{
    public const OK = 'ok';
    public const DEGRADED = 'degraded';
    public const DOWN = 'down';
    public const DISABLED = 'disabled';

    /** @param string $detail operator-facing text, no secrets */
    public function __construct(public string $status, public string $detail = '')
    {
        if (!in_array($status, [self::OK, self::DEGRADED, self::DOWN, self::DISABLED], true)) {
            throw new \InvalidArgumentException('A transport health status is ok, degraded, down or disabled.');
        }
    }

    public static function disabled(): self
    {
        return new self(self::DISABLED, 'No remote transport is configured; local direct mode is active.');
    }

    public function healthy(): bool
    {
        return $this->status === self::OK;
    }
}
