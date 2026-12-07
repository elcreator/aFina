<?php

namespace Elcreator\aFina\Commerce;

/** @internal shape check of an opaque page cursor */
final class Cursor
{
    public const MAX_LENGTH = 512;

    public static function assert(?string $cursor): void
    {
        if ($cursor !== null && ($cursor === '' || strlen($cursor) > self::MAX_LENGTH)) {
            throw new \InvalidArgumentException('A cursor is a non-empty string of at most ' . self::MAX_LENGTH . ' bytes.');
        }
    }
}
