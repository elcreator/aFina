<?php

namespace Elcreator\aFina\Admin;

/** Input rules shared by the admin operations. */
final class Input
{
    /** A revision is a whole number from 0 (digits only) or absent; anything else is refused, never read as 0. */
    public static function revision(array $a, string $key): ?int
    {
        $value = $a[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (!(is_int($value) && $value >= 0) && !(is_string($value) && ctype_digit($value))) {
            throw AdminFailure::invalid($key, "{$key} is a number.");
        }

        return (int) $value;
    }
}
