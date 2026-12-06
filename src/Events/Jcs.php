<?php

namespace Elcreator\aFina\Events;

/**
 * RFC 8785 JSON Canonicalization Scheme.
 *
 * PHP mapping: a list array is a JSON array, any other array and every stdClass
 * is an object. An empty PHP array is `[]`; use `new \stdClass` for `{}`.
 * Integers must fit the IEEE-754 safe range, because JCS numbers are doubles.
 */
final class Jcs
{
    public const MAX_SAFE_INT = 9007199254740991;
    private const MAX_DEPTH = 512;

    public static function encode(mixed $value): string
    {
        return self::write($value, 0);
    }

    public static function hash(mixed $value): string
    {
        return 'sha256:' . hash('sha256', self::encode($value));
    }

    /**
     * Strict decode that keeps the empty-object/empty-array distinction:
     * objects become arrays, except those that would turn into a list
     * (empty or keyed "0".."n-1"), which stay stdClass.
     */
    public static function decode(string $json): mixed
    {
        try {
            return self::lift(json_decode($json, false, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR));
        } catch (\JsonException $e) {
            throw new JcsException('Invalid JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    private static function lift(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map(self::lift(...), $v);
        }

        if ($v instanceof \stdClass) {
            $out = [];

            foreach ($v as $k => $item) {
                $out[$k] = self::lift($item);
            }

            return $out === [] || array_is_list($out) ? self::asObject($out) : $out;
        }

        return $v;
    }

    private static function asObject(array $a): \stdClass
    {
        $o = new \stdClass();

        foreach ($a as $k => $item) {
            $o->{(string) $k} = $item;
        }

        return $o;
    }

    private static function write(mixed $v, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new JcsException('Nesting too deep.');
        }

        return match (true) {
            $v === null => 'null',
            $v === true => 'true',
            $v === false => 'false',
            is_int($v) => self::int($v),
            is_float($v) => self::float($v),
            is_string($v) => self::string($v),
            is_array($v) => array_is_list($v)
                ? '[' . implode(',', array_map(fn ($i) => self::write($i, $depth + 1), $v)) . ']'
                : self::object($v, $depth),
            $v instanceof \stdClass => self::object(get_object_vars($v), $depth),
            default => throw new JcsException('Value of type ' . get_debug_type($v) . ' is not JSON.'),
        };
    }

    private static function object(array $members, int $depth): string
    {
        $byKey = [];

        foreach ($members as $k => $item) {
            $byKey[(string) $k] = $item;
        }

        $keys = array_keys($byKey);
        $units = [];

        foreach ($keys as $k) {
            self::assertUtf8($k);
            // Fixed-width big-endian units compare bytewise as UTF-16 code units.
            $units[$k] = mb_convert_encoding($k, 'UTF-16BE', 'UTF-8');
        }

        usort($keys, static fn ($a, $b) => strcmp($units[$a], $units[$b]));

        $parts = [];

        foreach ($keys as $k) {
            $parts[] = self::string($k) . ':' . self::write($byKey[$k], $depth + 1);
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function int(int $v): string
    {
        if (abs($v) > self::MAX_SAFE_INT) {
            throw new JcsException('Integer outside the exact IEEE-754 range.');
        }

        return (string) $v;
    }

    private static function assertUtf8(string $s): void
    {
        if (!preg_match('//u', $s)) {
            throw new JcsException('String is not valid UTF-8.');
        }
    }

    private static function string(string $s): string
    {
        self::assertUtf8($s);

        $out = preg_replace_callback(
            '/["\\\\\x00-\x1f]/',
            static fn (array $m) => match ($m[0]) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\x08" => '\\b',
                "\x09" => '\\t',
                "\x0a" => '\\n',
                "\x0c" => '\\f',
                "\x0d" => '\\r',
                default => sprintf('\\u%04x', ord($m[0])),
            },
            $s,
        );

        return '"' . $out . '"';
    }

    /** ECMAScript Number::toString on the shortest round-trip digits. */
    private static function float(float $f): string
    {
        if (is_nan($f) || is_infinite($f)) {
            throw new JcsException('NaN and Infinity are not JSON.');
        }

        if ($f == 0.0) {
            return '0';
        }

        $previous = ini_set('serialize_precision', '-1');
        $repr = json_encode(abs($f));
        ini_set('serialize_precision', $previous === false ? '-1' : $previous);

        preg_match('/^(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?$/', (string) $repr, $m);
        $digits = $m[1] . ($m[2] ?? '');
        $n = strlen($m[1]) + (int) ($m[3] ?? 0);
        $trimmed = ltrim($digits, '0');
        $n -= strlen($digits) - strlen($trimmed);
        $digits = rtrim($trimmed, '0');
        $k = strlen($digits);

        if ($k <= $n && $n <= 21) {
            $body = $digits . str_repeat('0', $n - $k);
        } elseif (0 < $n && $n <= 21) {
            $body = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif (-6 < $n && $n <= 0) {
            $body = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $body = $digits[0] . ($k > 1 ? '.' . substr($digits, 1) : '')
                . 'e' . ($e < 0 ? '-' : '+') . abs($e);
        }

        return ($f < 0 ? '-' : '') . $body;
    }
}
