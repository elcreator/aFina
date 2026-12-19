<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Events\Jcs;

/**
 * One side as it is stored: normalized values by storage key. A value is
 * `{v: string|null}` as it is, `{h: {key id: hash}}` a keyed fingerprint, `{r: rows}` rows of such values, or
 * `{u: reason}` unavailable.
 */
final readonly class Snapshot
{
    /**
     * @param string $state one of Observation's states
     * @param array<string, array<string, mixed>> $values
     */
    public function __construct(public string $state, public array $values = [])
    {
    }

    /** @return array<string, mixed>|null null when nothing was ever stored for the field */
    public function value(FieldSpec $field): ?array
    {
        return $this->values[$field->storageKey] ?? null;
    }

    public function hash(): string
    {
        return Jcs::hash([$this->state, $this->values === [] ? new \stdClass() : $this->values]);
    }

    /** @return array{state: string, values: array<string, array<string, mixed>>} */
    public function toArray(): array
    {
        return ['state' => $this->state, 'values' => $this->values];
    }

    /** @param array<string, mixed> $stored */
    public static function fromArray(array $stored): self
    {
        return new self((string) $stored['state'], (array) $stored['values']);
    }
}
