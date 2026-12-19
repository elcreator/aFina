<?php

namespace Elcreator\aFina\Reconciliation;

/** The fields an entity type is compared by. */
final readonly class EntitySchema
{
    /** @var array<string, FieldSpec> by key */
    public array $fields;

    /** @param list<FieldSpec> $fields */
    public function __construct(array $fields)
    {
        $byKey = [];

        foreach ($fields as $field) {
            if (!$field instanceof FieldSpec || isset($byKey[$field->key])) {
                throw new \InvalidArgumentException('A schema has different FieldSpec objects.');
            }

            $byKey[$field->key] = $field;
        }

        if ($byKey === []) {
            throw new \InvalidArgumentException('A schema needs fields.');
        }

        $this->fields = $byKey;
    }

    /** Whether an answer holds every required field, so that the entity need not be read by its id. */
    public function covers(Observation $observation): bool
    {
        if ($observation->state !== Observation::PRESENT) {
            return false;
        }

        foreach ($this->fields as $key => $field) {
            $value = array_key_exists($key, $observation->fields) ? $observation->fields[$key] : new Unavailable();

            if ($field->required && ($value instanceof Unavailable || ($field->type === FieldSpec::ROWS && is_array($value) && !self::coversRows($field, $value)))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed> $rows */
    private static function coversRows(FieldSpec $field, array $rows): bool
    {
        foreach ($rows as $row) {
            foreach ($field->columns as $column) {
                if ($column->required && (!is_array($row) || !array_key_exists($column->key, $row) || $row[$column->key] instanceof Unavailable)) {
                    return false;
                }
            }
        }

        return true;
    }
}
