<?php

namespace Elcreator\aFina\Manager;

/**
 * The text a package returns from a change, kept in the manager's session over the redirect. The address only names it, so
 * nobody can put words on the page with a link. Read once.
 */
final class FlashedNotice
{
    // no dot: the core nests such a session key
    private const KEY = 'afina_flashed_notices';
    private const MAX = 5;

    /** @param array{level: string, text: string, link?: array{label: string, url: string}} $notice */
    public static function keep(array $notice): string
    {
        $id = 'n' . bin2hex(random_bytes(8)); // never all digits, which PHP would renumber as a key
        $_SESSION[self::KEY] = array_slice([...self::all(), $id => $notice], -self::MAX, null, true);

        return $id;
    }

    /** @return array{level: string, text: string, link?: array{label: string, url: string}}|null */
    public static function take(mixed $id): ?array
    {
        $all = self::all();

        if (!is_string($id) || !isset($all[$id])) {
            return null;
        }

        $_SESSION[self::KEY] = array_diff_key($all, [$id => true]);

        return $all[$id];
    }

    /** @return array<string, array{level: string, text: string, link?: array{label: string, url: string}}> */
    private static function all(): array
    {
        return is_array($_SESSION[self::KEY] ?? null) ? $_SESSION[self::KEY] : [];
    }
}
