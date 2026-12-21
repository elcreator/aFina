<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Events\Jcs;

/**
 * Puts the rows of both sides, such as invoice lines, and of the agreed pair next to each other. Rows have no id and no
 * order, so equal rows belong together and the others by likeness: a help for the eye, and no finding. The comparison
 * itself is {@see Values::equal()} and does not depend on it.
 */
final class RowDiff
{
    public const SAME = 'same';
    public const CHANGED = 'changed';
    /** A value on either side could not be read. */
    public const UNKNOWN = 'unknown';
    public const ONLY_LOCAL = 'only_local';
    public const ONLY_EXTERNAL = 'only_external';
    /** It was agreed on and is on neither side now. */
    public const GONE = 'gone';

    private const SIDES = ['local', 'external', 'agreed_local', 'agreed_external'];
    /** Beyond it the rows of a side are listed by themselves. */
    private const MATCHED = 100;
    private const SHOWN = 100;

    /**
     * @param array<string, array<string, mixed>|null> $sides stored values by side, null when there is none
     * @return array{rows: list<array{status: string, cells: array<string, array{status: string, local: ?string, agreed_local: ?string, agreed_external: ?string, external: ?string}>}>, same_rows: int, more_rows: int}
     *         the rows that differ, and how many do not or are too many to show
     */
    public static function of(FieldSpec $field, array $sides): array
    {
        $groups = [];

        foreach (self::SIDES as $side) {
            $groups = self::place($field, $groups, $side, $sides[$side]['r'] ?? []);
        }

        $known = array_map(static fn (string $side) => isset($sides[$side]['r']), ['local' => 'local', 'external' => 'external']);
        $rows = array_map(static fn (array $group) => self::row($field, $group, $known), $groups);
        $different = array_values(array_filter($rows, static fn (array $row) => $row['status'] !== self::SAME));

        return ['rows' => array_slice($different, 0, self::SHOWN), 'same_rows' => count($rows) - count($different), 'more_rows' => max(0, count($different) - self::SHOWN)];
    }

    /**
     * @param list<array<string, array<string, mixed>>> $groups rows that belong together, by side
     * @param list<array<string, mixed>> $rows of $side
     * @return list<array<string, array<string, mixed>>>
     */
    private static function place(FieldSpec $field, array $groups, string $side, array $rows): array
    {
        $equal = $scores = [];

        foreach ($groups as $index => $group) {
            foreach (array_unique(array_map(self::key(...), $group)) as $key) {
                $equal[$key][] = $index;
            }
        }

        foreach ($rows as $number => $row) {
            $key = self::key($row);

            while (($equal[$key] ?? []) !== []) {
                $index = array_pop($equal[$key]);

                if (!isset($groups[$index][$side])) {
                    $groups[$index][$side] = $row;
                    unset($rows[$number]);
                    break;
                }
            }
        }

        $open = array_slice(array_filter($groups, static fn (array $group) => !isset($group[$side])), 0, self::MATCHED, true);

        foreach (array_slice($rows, 0, self::MATCHED, true) as $number => $row) {
            foreach ($open as $index => $group) {
                $score = max(array_map(static fn (array $member) => self::likeness($field, $row, $member), $group));

                if ($score >= 0.5) {
                    $scores[] = [$score, $number, $index];
                }
            }
        }

        usort($scores, static fn (array $a, array $b) => [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]);

        foreach ($scores as [, $number, $index]) {
            if (isset($rows[$number]) && !isset($groups[$index][$side])) {
                $groups[$index][$side] = $rows[$number];
                unset($rows[$number]);
            }
        }

        foreach ($rows as $row) {
            $groups[] = [$side => $row];
        }

        return $groups;
    }

    /** The share of the columns both rows know that are equal. */
    private static function likeness(FieldSpec $field, array $a, array $b): float
    {
        $known = $equal = 0;

        foreach ($field->columns as $column) {
            $same = Values::equal($column, $a[$column->storageKey] ?? null, $b[$column->storageKey] ?? null)[0];
            $known += $same === null ? 0 : 1;
            $equal += $same === true ? 1 : 0;
        }

        return $known === 0 ? 0.0 : $equal / $known;
    }

    /**
     * @param array<string, array<string, mixed>> $group
     * @param array<string, bool> $known whether the rows of a side could be read at all
     */
    private static function row(FieldSpec $field, array $group, array $known): array
    {
        $cells = [];

        foreach ($field->columns as $column) {
            $values = array_map(static fn (string $side) => $group[$side][$column->storageKey] ?? null, array_combine(self::SIDES, self::SIDES));
            $equal = Values::equal($column, $values['local'], $values['external'])[0];
            $cells[$column->key] = ['status' => match ($equal) {
                true => self::SAME,
                false => self::CHANGED,
                null => self::UNKNOWN,
            }] + array_map(Values::shown(...), $values);
        }

        $statuses = array_column($cells, 'status');

        return ['status' => match (true) {
            !$known['local'] || !$known['external'] => self::UNKNOWN,
            !isset($group['local'], $group['external']) => isset($group['local']) ? self::ONLY_LOCAL : (isset($group['external']) ? self::ONLY_EXTERNAL : self::GONE),
            in_array(self::CHANGED, $statuses, true) => self::CHANGED,
            in_array(self::UNKNOWN, $statuses, true) => self::UNKNOWN,
            default => self::SAME,
        }, 'cells' => $cells];
    }

    /** Without the hidden texts that were read to be shown. */
    private static function key(array $row): string
    {
        return Jcs::encode(array_map(static fn (array $cell) => array_diff_key($cell, ['p' => true]), $row));
    }
}
