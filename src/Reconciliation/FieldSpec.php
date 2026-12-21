<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Documents\DocumentChange;

/**
 * One field both sides are compared by.
 *
 * The group keeps content, status and balance apart. The owner says who may change the field: a change of the
 * external side in a field it owns is followed without a decision, any other one waits for a person. `required`
 * false is for a field some answers do not have: while it is unavailable it is reported as unverified and does not
 * make the comparison unknown.
 */
final readonly class FieldSpec
{
    public const CONTENT = 'content';
    public const STATUS = 'status';
    public const BALANCE = 'balance';

    public const GROUPS = [self::CONTENT, self::STATUS, self::BALANCE];

    public const LOCAL = 'local';
    public const EXTERNAL = 'external';
    public const SHARED = 'shared';

    public const TEXT = 'text';
    /** A number as a decimal string; trailing zeros say nothing. */
    public const DECIMAL = 'decimal';
    /** Whole numbers, such as money in minor units. */
    public const INTEGER = 'integer';
    public const BOOL = 'bool';
    public const DATE = 'date';
    /** Rows with columns, such as invoice lines: their order says nothing, their number does. */
    public const ROWS = 'rows';

    /** Where the value is stored: another version, type or visibility is not comparable with what was stored before. */
    public string $storageKey;

    /**
     * @param bool $clear a text is stored as a keyed fingerprint unless it is clear: only for codes, ids and numbers
     *        that say nothing about a person. Other types are always clear.
     * @param list<self> $columns of ROWS
     * @param int $version raise it when the connector writes the same value differently
     */
    private function __construct(
        public string $key,
        public string $type,
        public string $group,
        public string $owner,
        public bool $required,
        public bool $clear,
        public array $columns = [],
        public int $version = 1,
    ) {
        if (preg_match(DocumentChange::CODE, $key) !== 1 || !in_array($group, self::GROUPS, true) || !in_array($owner, [self::LOCAL, self::EXTERNAL, self::SHARED], true) || $version < 1) {
            throw new \InvalidArgumentException('A field has a lowercase key, a group, an owner and a version from 1.');
        }

        $this->storageKey = "{$key}@{$version}:{$type}" . ($type === self::TEXT && !$clear ? ':hidden' : '');
    }

    /** @param bool $clear false keeps only a keyed fingerprint: names, addresses, emails and free text */
    public static function text(string $key, string $group = self::CONTENT, string $owner = self::SHARED, bool $required = true, bool $clear = false, int $version = 1): self
    {
        return new self($key, self::TEXT, $group, $owner, $required, $clear, version: $version);
    }

    public static function decimal(string $key, string $group = self::CONTENT, string $owner = self::SHARED, bool $required = true, int $version = 1): self
    {
        return new self($key, self::DECIMAL, $group, $owner, $required, true, version: $version);
    }

    public static function integer(string $key, string $group = self::CONTENT, string $owner = self::SHARED, bool $required = true, int $version = 1): self
    {
        return new self($key, self::INTEGER, $group, $owner, $required, true, version: $version);
    }

    public static function bool(string $key, string $group = self::CONTENT, string $owner = self::SHARED, bool $required = true, int $version = 1): self
    {
        return new self($key, self::BOOL, $group, $owner, $required, true, version: $version);
    }

    public static function date(string $key, string $group = self::CONTENT, string $owner = self::SHARED, bool $required = true, int $version = 1): self
    {
        return new self($key, self::DATE, $group, $owner, $required, true, version: $version);
    }

    /** @param list<self> $columns their group and owner say nothing, the rows have them */
    public static function rows(string $key, array $columns, string $group = self::CONTENT, string $owner = self::SHARED, bool $required = true, int $version = 1): self
    {
        $seen = [];

        foreach ($columns as $column) {
            if (!$column instanceof self || $column->type === self::ROWS || isset($seen[$column->key])) {
                throw new \InvalidArgumentException('The columns of rows are different plain fields.');
            }

            $seen[$column->key] = true;
        }

        if ($columns === []) {
            throw new \InvalidArgumentException('Rows need columns.');
        }

        return new self($key, self::ROWS, $group, $owner, $required, true, array_values($columns), $version);
    }
}
