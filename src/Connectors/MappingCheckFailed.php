<?php

namespace Elcreator\aFina\Connectors;

/**
 * Thrown by a {@see MappingValueValidator} that could not check a value. The reason picks the
 * operator message; the exception's own text stays in the connector and is never shown.
 */
final class MappingCheckFailed extends \RuntimeException
{
    /** The service did not answer; trying again later may work. */
    public const UNAVAILABLE = 'unavailable';
    /** The service refused the check: the API user lacks a right (or its key is rejected). */
    public const PERMISSION_DENIED = 'permission_denied';
    /** Anything else. */
    public const FAILED = 'failed';

    public const REASONS = [self::UNAVAILABLE, self::PERMISSION_DENIED, self::FAILED];

    public readonly string $reason;

    public function __construct(string $reason, string $message = '', ?\Throwable $previous = null)
    {
        $this->reason = in_array($reason, self::REASONS, true) ? $reason : self::FAILED;
        parent::__construct($message, 0, $previous);
    }
}
