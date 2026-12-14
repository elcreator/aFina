<?php

namespace Elcreator\aFina\Connections;

/**
 * A change {@see ConnectionManager} refused; nothing was stored. The reason is one of the
 * constants, the field names the offending input (`provider`, `config.base_url`, ...).
 * Messages never carry secret values. The account binding reasons are translated as
 * `aFina::global.connection_refused_<reason>`.
 */
final class ConnectionRefused extends ConnectionException
{
    public const INVALID = 'invalid';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';
    public const EXISTS = 'exists';
    public const MANAGED_IN_CONFIG = 'managed_in_config';
    public const IN_USE = 'in_use';
    /** The account key is bound already, to another account. */
    public const ACCOUNT_BOUND = 'account_bound';
    /** Another connection of the provider and environment has this account. */
    public const ACCOUNT_TAKEN = 'account_taken';
    /** Only the package that answers for the provider binds its account keys. */
    public const NOT_OWNER = 'not_owner';

    /** The connection is not authorized yet (or is disabled), so the provider cannot list a field's choices. */
    public const NOT_CONNECTED = 'not_connected';
    /** The provider could not list a field's choices now. */
    public const CHOICES_UNAVAILABLE = 'choices_unavailable';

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
