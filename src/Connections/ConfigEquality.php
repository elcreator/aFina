<?php

namespace Elcreator\aFina\Connections;

/**
 * Settings equality that ignores key order of objects at any depth (a database may store JSON objects
 * with reordered keys, numeric ones included) but keeps the order of lists and compares scalars strictly.
 */
final class ConfigEquality
{
    public static function same(mixed $a, mixed $b): bool
    {
        if (!is_array($a) || !is_array($b)) {
            return $a === $b;
        }

        // By key at every level: for a list the keys are its positions, so its order still counts, while an object
        // with numeric keys matches whichever order the database returns them in.
        if (count($a) !== count($b)) {
            return false;
        }

        foreach ($a as $key => $value) {
            if (!array_key_exists($key, $b) || !self::same($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }
}
