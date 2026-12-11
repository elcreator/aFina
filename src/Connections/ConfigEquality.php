<?php

namespace Elcreator\aFina\Connections;

/**
 * Settings equality that ignores key order of objects at any depth (a database may store JSON objects
 * with reordered keys) but keeps the order of lists and compares scalars strictly.
 */
final class ConfigEquality
{
    public static function same(mixed $a, mixed $b): bool
    {
        if (!is_array($a) || !is_array($b)) {
            return $a === $b;
        }

        if (count($a) !== count($b) || array_is_list($a) !== array_is_list($b)) {
            return false;
        }

        if (array_is_list($a)) {
            foreach ($a as $i => $value) {
                if (!self::same($value, $b[$i])) {
                    return false;
                }
            }

            return true;
        }

        foreach ($a as $key => $value) {
            if (!array_key_exists($key, $b) || !self::same($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }
}
