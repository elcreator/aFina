<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\SecretMask;

/** Writes observed values in one normal form and compares stored ones. Hidden texts are kept as keyed fingerprints only. */
final class Values
{
    private const PURPOSE = 'reconciliation';
    private const MAX_TEXT = 2000;
    private const MAX_ROWS = 2000;
    private const SHOWN_ROWS = 5;

    /** @param \Closure(): Crypt $crypt asked only when a text is to be hidden */
    public function __construct(private \Closure $crypt)
    {
    }

    /**
     * @param bool $reveal keeps a hidden text as `p` beside its fingerprint; such a snapshot is only shown, never stored
     * @throws \InvalidArgumentException for a field the schema does not have, or a value that does not fit its type
     */
    public function snapshot(EntitySchema $schema, Observation $observation, bool $reveal = false): Snapshot
    {
        $unknown = array_diff_key($observation->fields, $schema->fields);

        if ($unknown !== []) {
            throw new \InvalidArgumentException('The schema has no field ' . implode(', ', array_keys($unknown)) . '.');
        }

        $values = [];

        foreach ($observation->state === Observation::PRESENT ? $schema->fields : [] as $key => $field) {
            $values[$field->storageKey] = $this->stored($field, array_key_exists($key, $observation->fields) ? $observation->fields[$key] : new Unavailable(), $reveal);
        }

        return new Snapshot($observation->state, $values);
    }

    /** @return array<string, mixed> */
    private function stored(FieldSpec $field, mixed $value, bool $reveal): array
    {
        if ($value instanceof Unavailable) {
            return ['u' => $value->reason];
        }

        if ($field->type === FieldSpec::ROWS) {
            return ['r' => $this->rows($field, $value ?? [], $reveal)];
        }

        $text = self::normal($field, $value);

        if ($text === null) {
            return ['v' => null];
        }

        // What looks like a credential or is too long to show is never kept as it is.
        return $field->clear && ($field->type !== FieldSpec::TEXT || (mb_strlen($text) <= self::MAX_TEXT && !str_contains(SecretMask::redact($text, 4 * self::MAX_TEXT + 100), SecretMask::MASK)))
            ? ['v' => $text] : ['h' => ($this->crypt)()->keyedHashes($text, self::PURPOSE)] + ($reveal ? ['p' => $text] : []);
    }

    /** @return list<array<string, array<string, mixed>>> */
    private function rows(FieldSpec $field, mixed $rows, bool $reveal): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException("The field {$field->key} is a list of at most " . self::MAX_ROWS . ' rows.');
        }

        $columns = array_column($field->columns, null, 'key');
        $out = [];

        foreach ($rows as $row) {
            if (!is_array($row) || array_diff_key($row, $columns) !== []) {
                throw new \InvalidArgumentException("A row of {$field->key} has only its declared columns.");
            }

            $out[] = array_combine(
                array_column($field->columns, 'storageKey'),
                array_map(fn (FieldSpec $column) => $this->stored($column, array_key_exists($column->key, $row) ? $row[$column->key] : new Unavailable(), $reveal), $field->columns),
            );
        }

        usort($out, static fn (array $a, array $b) => Jcs::encode($a) <=> Jcs::encode($b));

        return $out;
    }

    /** null for a value known to be empty. */
    private static function normal(FieldSpec $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $number = is_int($value) ? (string) $value : $value;

        $text = match ($field->type) {
            FieldSpec::TEXT => is_string($number) && preg_match('//u', $number) === 1 ? $number : null,
            FieldSpec::DECIMAL => is_string($number) && preg_match('/^[+-]?\d{1,30}(\.\d{1,30})?$/D', $number) === 1 ? self::decimal($number) : null,
            FieldSpec::INTEGER => is_string($number) && preg_match('/^[+-]?\d{1,30}$/D', $number) === 1 ? self::decimal($number) : null,
            FieldSpec::BOOL => is_bool($value) ? ($value ? '1' : '0') : null,
            FieldSpec::DATE => is_string($value) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null,
            default => null,
        };

        // Not the value itself: it may be personal.
        return $text ?? throw new \InvalidArgumentException("The value of {$field->key} is no {$field->type}" . (is_float($value) ? ': pass a decimal string, never a float.' : '.'));
    }

    private static function decimal(string $number): string
    {
        $negative = $number[0] === '-';
        [$whole, $fraction] = explode('.', ltrim($number, '+-'), 2) + [1 => ''];
        $whole = ltrim($whole, '0');
        $fraction = rtrim($fraction, '0');
        $out = ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);

        return $negative && $out !== '0' ? '-' . $out : $out;
    }

    /**
     * @param array<string, mixed>|null $a
     * @param array<string, mixed>|null $b
     * @return array{0: bool|null, 1: list<string>} whether they are equal, null when nobody can say; and the columns
     *         of rows that could not be compared
     */
    public static function equal(FieldSpec $field, ?array $a, ?array $b): array
    {
        if ($a === null || $b === null || isset($a['u']) || isset($b['u'])) {
            return [null, []];
        }

        if ($field->type !== FieldSpec::ROWS) {
            return [self::same($a, $b), []];
        }

        $known = $unknown = [];

        foreach ($field->columns as $column) {
            $cells = array_map(static fn (array $row) => $row[$column->storageKey] ?? ['u' => Unavailable::NOT_REPORTED], [...$a['r'], ...$b['r']]);
            $keys = self::sharedKeys($cells);

            if ($keys === null) {
                $unknown[$column->key] = $column->required;
            } else {
                $known[$column->storageKey] = $keys;
            }
        }

        // Only the columns known in every row: rows that differ in those differ, whatever the others are.
        $reduce = static function (array $rows) use ($known): array {
            $out = array_map(static fn (array $row) => Jcs::encode(array_map(
                static fn (string $column, ?string $key) => isset($row[$column]['h']) ? ['h' => $row[$column]['h'][$key]] : $row[$column],
                array_keys($known),
                $known,
            )), $rows);
            sort($out, SORT_STRING);

            return $out;
        };

        return match (true) {
            $reduce($a['r']) !== $reduce($b['r']) => [false, array_keys($unknown)],
            in_array(true, $unknown, true) => [null, array_keys($unknown)],
            default => [true, array_keys($unknown)],
        };
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function same(array $a, array $b): ?bool
    {
        if (!isset($a['h'], $b['h'])) {
            // An empty value, or one hidden because it looks like a credential, is told apart without the key.
            return !isset($a['h']) && !isset($b['h']) && $a['v'] === $b['v'];
        }

        $keys = array_keys(array_intersect_key($a['h'], $b['h']));

        return $keys === [] ? null : $a['h'][$keys[0]] === $b['h'][$keys[0]];
    }

    /**
     * @param list<array<string, mixed>> $cells
     * @return string|null the key all fingerprints were made with, '' without any; null when the cells cannot be compared
     */
    private static function sharedKeys(array $cells): ?string
    {
        $shared = null;

        foreach ($cells as $cell) {
            if (isset($cell['u'])) {
                return null;
            }

            if (isset($cell['h'])) {
                $shared = $shared === null ? $cell['h'] : array_intersect_key($shared, $cell['h']);
            }
        }

        return $shared === null ? '' : (array_key_first($shared) === null ? null : (string) array_key_first($shared));
    }

    /**
     * The value to agree on: the new one, but what was known is not lost to an answer that says less.
     *
     * @param array<string, mixed>|null $new
     * @param array<string, mixed>|null $old
     * @param bool $outdated whether the old value is no longer what was agreed, as the other side changed
     * @return array<string, mixed>|null
     */
    public static function merge(FieldSpec $field, ?array $new, ?array $old, bool $outdated): ?array
    {
        if ($new === null || $old === null) {
            return $new ?? $old;
        }

        [$equal, $unverified] = self::equal($field, $new, $old);
        $partial = isset($new['u']) || $unverified !== [];

        return match (true) {
            $equal === false => $new,
            $partial && $equal === null => $outdated || isset($old['u']) ? $new : $old,
            // Equal in everything both know: the one that knows more, and else the one made with the current key.
            $partial => self::unknownCells($new) > self::unknownCells($old) ? $old : $new,
            default => $new,
        };
    }

    /** @param array<string, mixed> $value */
    private static function unknownCells(array $value): int
    {
        return array_sum(array_map(static fn (array $row) => count(array_filter($row, static fn (array $cell) => isset($cell['u']))), $value['r'] ?? []));
    }

    /**
     * For a person: a hidden text shows only that there is one.
     *
     * @param array<string, mixed>|null $value
     */
    public static function shown(?array $value): ?string
    {
        return match (true) {
            $value === null => null,
            isset($value['u']) => '(' . $value['u'] . ')',
            isset($value['h']) => $value['p'] ?? SecretMask::MASK,
            isset($value['r']) => self::shownRows($value['r']),
            default => $value['v'] ?? '',
        };
    }

    /** @param list<array<string, array<string, mixed>>> $rows */
    private static function shownRows(array $rows): string
    {
        $shown = array_map(static fn (array $row) => implode(' / ', array_map(static fn (array $cell) => (string) self::shown($cell), array_values($row))), array_slice($rows, 0, self::SHOWN_ROWS));

        return '[' . implode('; ', $shown) . (count($rows) > self::SHOWN_ROWS ? '; +' . (count($rows) - self::SHOWN_ROWS) : '') . ']';
    }
}
