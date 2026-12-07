<?php

namespace Elcreator\aFina\Minimisation;

/**
 * Finds card data (OSS-R12): string values holding 13 to 19 digits (single spaces or
 * hyphens between digits) that pass the Luhn check, and keys named like card fields.
 * Brand, last 4 digits, expiry and PSP tokens are not matched.
 */
final class PanScanner
{
    private const KEY_NAMES = ['cvv', 'cvv2', 'cvc', 'cvc2', 'card_number', 'cardnumber', 'pan'];

    /** @return string|null JSON Pointer of the first hit, in key order */
    public static function find(mixed $value, string $pointer = ''): ?string
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if (is_string($value)) {
            return self::hasPan($value) ? ($pointer === '' ? '/' : $pointer) : null;
        }

        if (!is_array($value)) {
            return null;
        }

        foreach ($value as $key => $child) {
            $at = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key);

            if (is_string($key) && in_array(str_replace('-', '_', strtolower($key)), self::KEY_NAMES, true)) {
                return $at;
            }

            $hit = self::find($child, $at);

            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    public static function hasPan(string $text): bool
    {
        // Hyphenated UUID segments pass Luhn about once in a thousand; digits glued to letters are ids or hashes.
        $text = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', ' ', $text) ?? $text;

        if (preg_match_all('/(?<![0-9A-Za-z])\d(?:[ -]?\d){12,18}(?![0-9A-Za-z])/', $text, $m) < 1) {
            return false;
        }

        foreach ($m[0] as $candidate) {
            if (self::luhn(preg_replace('/\D/', '', $candidate))) {
                return true;
            }
        }

        return false;
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $i => $d) {
            $n = (int) $d;

            if ($i % 2 === 1 && ($n *= 2) > 9) {
                $n -= 9;
            }

            $sum += $n;
        }

        return $sum % 10 === 0;
    }
}
