<?php

namespace Elcreator\aFina\References;

/** The binding is taken and aFina never replaces it: a person decides. */
final class ReferenceConflictException extends ReferenceException
{
    /** The local identity already has a live binding with another external id. */
    public const LOCAL_IDENTITY = 'local';

    public function __construct(
        string $message,
        /** Which side is taken. */
        public readonly string $taken = self::LOCAL_IDENTITY,
    ) {
        parent::__construct($message);
    }
}
