<?php

namespace Elcreator\aFina\Reconciliation;

/**
 * Compares both sides with the pair they last agreed on. Pure: it reads and writes nothing.
 *
 * A proven deletion goes before everything; a side nobody could read makes the whole unknown. Otherwise each field
 * is judged by which side moved away from the agreed pair. Both sides equal now is always `converged`, whoever
 * moved, so a repair on either side ends a difference.
 */
final class Comparator
{
    /**
     * @param Snapshot $local present, deleted or unavailable
     * @param Snapshot|null $agreedLocal null when nothing was agreed yet
     * @param list<string> $accepted keys of the fields a person accepted as different
     */
    public static function compare(EntitySchema $schema, Snapshot $local, Snapshot $external, ?Snapshot $agreedLocal, ?Snapshot $agreedExternal, array $accepted = []): Comparison
    {
        $now = [Comparison::LOCAL => $local, Comparison::EXTERNAL => $external];
        $then = [Comparison::LOCAL => $agreedLocal, Comparison::EXTERNAL => $agreedExternal];
        $missing = $restored = $unreadable = [];

        foreach ($now as $side => $snapshot) {
            $gone = $then[$side]?->state === Observation::DELETED;

            if ($snapshot->state === Observation::UNAVAILABLE) {
                $unreadable[] = $side;
            } elseif ($snapshot->state === Observation::DELETED) {
                $missing = $gone ? $missing : [...$missing, $side];
            } elseif ($gone) {
                $restored[] = $side;
            }
        }

        if ($local->state === Observation::DELETED && $external->state === Observation::DELETED) {
            $class = $missing === [] ? Classification::UNCHANGED : Classification::CONVERGED;

            return new Comparison($class, self::groups($schema, $class), []);
        }

        $fields = [];

        foreach ($schema->fields as $key => $field) {
            $fields[$key] = self::field($field, $now, $then);
        }

        if ($missing !== [] || $unreadable !== []) {
            $class = $missing !== [] ? Classification::MISSING : Classification::UNKNOWN;

            return new Comparison($class, self::groups($schema, $class), $fields, $missing, $restored, $unreadable);
        }

        $own = $followed = [];

        foreach ($fields as $result) {
            $group = $result->field->group;
            $own[$group] ??= [];
            $followed[$group] ??= [];
            $result->followed ? $followed[$group][] = $result->classification : $own[$group][] = $result->classification;
        }

        foreach ($own as $group => $classes) {
            $own[$group] = self::group($classes);
            $followed[$group] = Classification::worst($followed[$group]);
        }

        // What the external side may change by itself counts only where nothing else happened.
        $sum = static fn (string $mine, string $theirs): string => $mine === Classification::UNCHANGED || $theirs === Classification::UNKNOWN ? Classification::worst([$mine, $theirs]) : $mine;
        $groups = [];

        foreach ($own as $group => $class) {
            $groups[$group] = $sum($class, $followed[$group]);
        }

        $overall = $sum(Classification::worst(array_values($own)), Classification::worst(array_values($followed)));

        if ($restored !== []) {
            $overall = Classification::worst([$overall, in_array(Comparison::EXTERNAL, $restored, true) ? Classification::EXTERNAL_ONLY : Classification::LOCAL_ONLY]);
        }

        $edited = array_filter($fields, static fn (FieldComparison $f) => !$f->followed && $f->localChanged && $f->equal !== true);
        $kept = $external->state === Observation::DELETED ? $edited
            : array_filter($fields, static fn (FieldComparison $f, string $key) => in_array($key, $accepted, true) && $f->equal !== true, ARRAY_FILTER_USE_BOTH);

        return new Comparison($overall, $groups, $fields, $missing, $restored, $unreadable, $edited === [] ? [] : array_keys($kept));
    }

    /**
     * @param array<string, Snapshot> $now
     * @param array<string, Snapshot|null> $then
     */
    private static function field(FieldSpec $field, array $now, array $then): FieldComparison
    {
        $values = array_map(static fn (Snapshot $s) => $s->value($field), $now);
        $agreed = array_map(static fn (?Snapshot $s) => $s?->value($field), $then);
        [$equal, $between] = Values::equal($field, $values['local'], $values['external']);
        $moved = $columns = [];

        foreach ($now as $side => $snapshot) {
            // A side whose deletion was agreed has no values that could have moved.
            if ($snapshot->state === Observation::DELETED) {
                $moved[$side] = false;
                continue;
            }

            [$same, $unknown] = Values::equal($field, $values[$side], $agreed[$side]);
            $moved[$side] = $same === null ? null : !$same;
            $columns = [...$columns, ...$unknown];
        }

        $followed = $field->owner === FieldSpec::EXTERNAL;
        ['local' => $local, 'external' => $external] = $moved;
        $unverified = $columns !== [];

        if ($equal === true && ($local !== false || $external !== false)) {
            $class = Classification::CONVERGED;
            $columns = [...$columns, ...$between];
            $unverified = $columns !== [];
        } elseif ($equal === false && ($local === null || $external === null || array_diff($columns, $between) !== []) && !$followed) {
            // They differ and one of them, or a column both have now, was never agreed on: nobody can say who changed.
            $class = Classification::UNKNOWN;
        } else {
            if (!$field->required) {
                $unverified = $unverified || $local === null || $external === null;
                $local ??= false;
                $external ??= false;
            }

            $class = match (true) {
                // A known value of its owner is enough, whatever was agreed.
                $followed && $external === null && $values['external'] !== null && !isset($values['external']['u']) => Classification::EXTERNAL_ONLY,
                $local === null || $external === null => Classification::UNKNOWN,
                $local && $external => $followed ? Classification::EXTERNAL_ONLY : Classification::CONFLICTING,
                $local => Classification::LOCAL_ONLY,
                $external => Classification::EXTERNAL_ONLY,
                default => Classification::UNCHANGED,
            };
        }

        return new FieldComparison($field, $class, $local === true, $external === true, $equal, $followed, $unverified, array_values(array_unique($columns)));
    }

    /** @param list<string> $classes */
    private static function group(array $classes): string
    {
        return in_array(Classification::LOCAL_ONLY, $classes, true) && in_array(Classification::EXTERNAL_ONLY, $classes, true)
            ? Classification::CONFLICTING : Classification::worst($classes);
    }

    /** @return array<string, string> */
    private static function groups(EntitySchema $schema, string $class): array
    {
        return array_fill_keys(array_unique(array_map(static fn (FieldSpec $f) => $f->group, array_values($schema->fields))), $class);
    }
}
