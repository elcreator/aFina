<?php

namespace Elcreator\aFina\Connections;

/**
 * A change {@see ConnectionManager} refused; nothing was stored. The reason is one of the
 * constants, the field names the offending input (`provider`, `config.base_url`, ...).
 * Messages never carry secret values.
 */
final class ConnectionRefused extends ConnectionException
{
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';
    public const EXISTS = 'exists';
    public const MANAGED_IN_CONFIG = 'managed_in_config';
    public const IN_USE = 'in_use';

    /** @param list<string> $details */
    public function __construct(public readonly string $reason, string $message, public readonly string $field = '', public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $field, string $message): self
    {
        return new self(self::INVALID, $message, $field);
    }
}
