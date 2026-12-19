<?php

namespace Elcreator\aFina\Reconciliation;

/** What a comparison found. It says what is different and never does anything about it. */
final readonly class Comparison
{
    public const LOCAL = FieldSpec::LOCAL;
    public const EXTERNAL = FieldSpec::EXTERNAL;

    /**
     * @param string $classification the worst of the groups, or `missing`
     * @param array<string, string> $groups classification by group (content, status, balance), those the schema has
     * @param array<string, FieldComparison> $fields by field key
     * @param list<string> $missing the sides proven deleted without an agreement
     * @param list<string> $restored the sides that are back although their deletion was agreed
     * @param list<string> $unreadable the sides nobody could read
     * @param list<string> $overwrites fields where a person accepted what the external side has, now that the local
     *        side changed: writing it would undo them. After an accepted deletion, the changed fields.
     */
    public function __construct(
        public string $classification,
        public array $groups,
        public array $fields,
        public array $missing = [],
        public array $restored = [],
        public array $unreadable = [],
        public array $overwrites = [],
    ) {
    }

    /** The classification of one group; `unchanged` for one the schema does not have. */
    public function of(string $group): string
    {
        return $this->groups[$group] ?? Classification::UNCHANGED;
    }

    /** @return list<string> keys of the fields with one of these classifications */
    public function fieldsOf(string ...$classifications): array
    {
        return $this->keys(static fn (FieldComparison $f) => in_array($f->classification, $classifications, true));
    }

    /** @return list<string> fields a person decides about: conflicts, external changes and differences nobody agreed to */
    public function undecided(): array
    {
        return $this->keys(static fn (FieldComparison $f) => !$f->followed && ($f->classification === Classification::CONFLICTING || $f->classification === Classification::EXTERNAL_ONLY
            || ($f->classification === Classification::UNKNOWN && ($f->externalChanged || $f->equal === false))));
    }

    /** @return list<string> required fields nobody can compare right now */
    public function unknown(): array
    {
        return $this->keys(static fn (FieldComparison $f) => $f->classification === Classification::UNKNOWN && !$f->externalChanged && $f->equal !== false);
    }

    /** @return list<string> fields, or columns as `lines.vat_code`, this comparison says nothing about; they do not make it unknown */
    public function unverified(): array
    {
        $out = [];

        foreach ($this->fields as $key => $field) {
            if ($field->unverified) {
                $out = [...$out, ...($field->columns === [] ? [$key] : array_map(static fn (string $column) => "{$key}.{$column}", $field->columns))];
            }
        }

        return $out;
    }

    /** Whether a person has to look before the connector writes over the external side. */
    public function needsDecision(): bool
    {
        return $this->missing !== [] || $this->restored !== [] || $this->overwrites !== [] || $this->undecided() !== [] || in_array(Classification::CONFLICTING, $this->groups, true);
    }

    /** Whether nothing known or unknown stands against writing the local side. It is no request to write. */
    public function writable(): bool
    {
        return !$this->needsDecision() && $this->unreadable === [] && $this->unknown() === [];
    }

    /**
     * @param \Closure(FieldComparison): bool $test
     * @return list<string>
     */
    private function keys(\Closure $test): array
    {
        return array_keys(array_filter($this->fields, $test));
    }

    /** @return array{classification: string, groups: array<string, string>, fields: array<string, string>, missing: list<string>, restored: list<string>, unreadable: list<string>, overwrites: list<string>, unverified: list<string>} without any value */
    public function toArray(): array
    {
        return [
            'classification' => $this->classification,
            'groups' => $this->groups,
            'fields' => array_filter(array_map(static fn (FieldComparison $f) => $f->classification, $this->fields), static fn (string $c) => $c !== Classification::UNCHANGED),
            'missing' => $this->missing,
            'restored' => $this->restored,
            'unreadable' => $this->unreadable,
            'overwrites' => $this->overwrites,
            'unverified' => $this->unverified(),
        ];
    }
}
