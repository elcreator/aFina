<?php

namespace Elcreator\aFina\Mappings;

use RuntimeException;

final class MappingException extends RuntimeException
{
    public const INVALID = 'invalid';
    public const REVISION = 'revision';
    public const MISSING = 'missing';
    public const MANAGED = 'managed';

    public function __construct(string $message, public readonly string $reason = self::INVALID)
    {
        parent::__construct($message);
    }
}
