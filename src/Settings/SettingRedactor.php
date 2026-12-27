<?php

namespace Elcreator\aFina\Settings;

use Elcreator\aFina\Connections\ConfigEquality;
use Elcreator\aFina\Security\SecretMask;

/**
 * Takes secrets out of a setting before it is shown or kept: values under secret-like names, values that look like a
 * credential, and the known secrets of the setting. Places are JSON pointers (`/accounts/0/id`). A place hidden once
 * stays hidden in every later version, so a replaced secret never turns up as an ordinary value.
 *
 * Only whole values are hidden, and no plain hash of them is kept: a short secret could be guessed from one. The
 * history has a hash under the site's key instead ({@see SettingRecorder::seal()}).
 */
final class SettingRedactor
{
    /** For JSON made of a setting: deeper than the 512 levels one may have itself, as a fingerprint doubles them. */
    public const DEPTH = 2048;

    /** Longer text cannot be checked and is hidden, unless it is open ({@see SettingState}). */
    private const MAX_CHECKED = 8000;

    /** The value as the database gives it back, so a stored and a new one compare. */
    public static function stored(mixed $value): mixed
    {
        return $value === null ? null : json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $secrets known secret values
     * @param list<string> $always places hidden in earlier versions
     * @param int $openText as in {@see SettingState}
     */
    public static function redact(mixed $value, array $secrets = [], array $always = [], int $openText = 0): RedactedValue
    {
        $hidden = [];
        $value = self::walk($value, '', null, $secrets, array_flip($always), $openText, $hidden);

        return new RedactedValue($value, $hidden);
    }

    /**
     * The value with its masks replaced by what $current holds in the same hidden places: a form that got a masked
     * value sends the mask back.
     *
     * @param list<string> $hidden the places hidden in $current
     * @throws SettingException HIDDEN when a mask is left, which would be stored as the value
     */
    public static function restore(mixed $value, mixed $current, array $hidden): mixed
    {
        $value = self::fill($value, $current, $hidden);

        if (($left = self::masked($value, '')) !== null) {
            throw new SettingException(SettingException::HIDDEN, 'The value of ' . ($left === '' ? 'the setting' : $left) . ' is hidden and cannot be filled in: enter it again.');
        }

        return $value;
    }

    /**
     * The value with the masks in these places replaced by what $current holds there; the other masks stay.
     *
     * @param list<string> $places
     */
    public static function fill(mixed $value, mixed $current, array $places): mixed
    {
        foreach ($places as $path) {
            if (self::at($value, $path) === [SecretMask::MASK] && ($real = self::at($current, $path)) !== null) {
                $value = self::put($value, self::segments($path), $real[0]);
            }
        }

        return $value;
    }

    /** The value with $new in one place; the parents of the place are made as needed. */
    public static function with(mixed $value, string $path, mixed $new): mixed
    {
        return self::put($value, self::segments($path), $new);
    }

    /** Whether two redacted values are the same as far as anybody can see; for hidden places see {@see SettingRecorder::moved()}. */
    public static function same(RedactedValue $a, RedactedValue $b): bool
    {
        $mask = static function (mixed $value, array $paths): mixed {
            foreach ($paths as $path) {
                if (self::at($value, $path) !== null) {
                    $value = self::put($value, self::segments($path), SecretMask::MASK);
                }
            }

            return $value;
        };

        return ConfigEquality::same($mask($a->value, $b->hidden), $mask($b->value, $a->hidden));
    }

    /**
     * What differs, place by place, with hidden values masked.
     *
     * @return list<array{path: string, change: 'added'|'removed'|'changed', old: mixed, new: mixed, hidden?: true}>
     */
    public static function diff(mixed $before, mixed $after, RedactedValue $shownBefore, RedactedValue $shownAfter): array
    {
        $out = [];
        self::compare($before === null ? null : [$before], $after === null ? null : [$after], $shownBefore->value, $shownAfter->value, '',
            array_flip([...$shownBefore->hidden, ...$shownAfter->hidden]), $out);

        return $out;
    }

    /** A hash two equal settings share, in whatever order their keys are ({@see ConfigEquality}). */
    public static function fingerprint(mixed $value): string
    {
        return hash('sha256', json_encode(self::sorted($value), JSON_THROW_ON_ERROR, self::DEPTH));
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        ksort($value, SORT_STRING);

        // Pairs, so a list and an object with the same keys encode the same, as ConfigEquality sees them.
        return array_map(static fn ($key, $item) => [(string) $key, self::sorted($item)], array_keys($value), $value);
    }

    /**
     * @param list<string> $secrets
     * @param array<string, int> $always
     * @param list<string> $hidden
     */
    private static function walk(mixed $value, string $path, ?string $name, array $secrets, array $always, int $openText, array &$hidden): mixed
    {
        if ($value === null || $value === '' || $value === [] || is_bool($value)) {
            return $value;
        }

        if (isset($always[$path]) || ($name !== null && SecretMask::isSecretName($name)) || (!is_array($value) && self::secret((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), is_string($value) ? $value : (string) $value, $secrets, $openText))) {
            $hidden[] = $path;

            return SecretMask::MASK;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::walk($item, $path . '/' . self::escape((string) $key), is_string($key) ? $key : null, $secrets, $always, $openText, $hidden);
            }
        }

        return $value;
    }

    /** @param list<string> $secrets */
    private static function secret(string $json, string $text, array $secrets, int $openText): bool
    {
        foreach ($secrets as $secret) {
            if (strlen($secret) >= 4 && ($text === $secret || (strlen($secret) >= 6 && (str_contains($text, $secret) || str_contains($json, $secret))))) {
                return true;
            }
        }

        if (strlen($text) <= $openText) {
            return false;
        }

        if (strlen($text) > self::MAX_CHECKED) {
            return true;
        }

        // The path of an address is not one long token.
        if (preg_match('~^(?:https?:/)?/~i', $text) === 1) {
            $text = (string) preg_replace('~(?<![:/])/(?!/)~', ' / ', $text);
        }

        return substr_count(SecretMask::redact($text, 2 * self::MAX_CHECKED), SecretMask::MASK) > 0;
    }

    /**
     * Presence is told by the one-item list around a value: a setting may hold null itself.
     *
     * @param array{0: mixed}|null $before
     * @param array{0: mixed}|null $after
     * @param array<string, int> $hidden
     * @param list<array<string, mixed>> $out
     */
    private static function compare(?array $before, ?array $after, mixed $shownBefore, mixed $shownAfter, string $path, array $hidden, array &$out): void
    {
        if ($before !== null && $after !== null && ConfigEquality::same($before[0], $after[0])) {
            return;
        }

        if ($before === null && $after === null) {
            return;
        }

        $isHidden = isset($hidden[$path]);
        $tree = static fn (?array $side): bool => $side === null || is_array($side[0]);

        if (!$isHidden && $tree($before) && $tree($after) && ($before[0] ?? []) + ($after[0] ?? []) !== []) {
            foreach (array_keys(($before[0] ?? []) + ($after[0] ?? [])) as $key) {
                $side = static fn (?array $of): ?array => $of !== null && array_key_exists($key, $of[0]) ? [$of[0][$key]] : null;
                self::compare($side($before), $side($after), is_array($shownBefore) ? ($shownBefore[$key] ?? null) : null, is_array($shownAfter) ? ($shownAfter[$key] ?? null) : null,
                    $path . '/' . self::escape((string) $key), $hidden, $out);
            }

            return;
        }

        $out[] = [
            'path' => $path,
            'change' => $before === null ? 'added' : ($after === null ? 'removed' : 'changed'),
            'old' => $before === null ? null : ($isHidden ? SecretMask::MASK : $shownBefore),
            'new' => $after === null ? null : ($isHidden ? SecretMask::MASK : $shownAfter),
        ] + ($isHidden ? ['hidden' => true] : []);
    }

    private static function masked(mixed $value, string $path): ?string
    {
        if ($value === SecretMask::MASK) {
            return $path;
        }

        foreach (is_array($value) ? $value : [] as $key => $item) {
            if (($found = self::masked($item, $path . '/' . self::escape((string) $key))) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array{0: mixed}|null the value in a place, null when there is no such place */
    public static function at(mixed $value, string $path): ?array
    {
        foreach (self::segments($path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return [$value];
    }

    /** @param list<string> $segments */
    private static function put(mixed $value, array $segments, mixed $new): mixed
    {
        if ($segments === []) {
            return $new;
        }

        $key = array_shift($segments);
        $value[$key] = self::put($value[$key] ?? null, $segments, $new);

        return $value;
    }

    /** @return list<string> */
    private static function segments(string $path): array
    {
        return $path === '' ? [] : array_map(static fn (string $s) => strtr($s, ['~1' => '/', '~0' => '~']), explode('/', substr($path, 1)));
    }

    private static function escape(string $key): string
    {
        return strtr($key, ['~' => '~0', '/' => '~1']);
    }
}
