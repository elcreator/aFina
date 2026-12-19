<?php

namespace Elcreator\aFina\Capabilities;

/** Declarations as Markdown tables, for a docs page that a test compares with the code. */
final class CapabilityMatrix
{
    public static function markdown(CapabilityDeclaration ...$declarations): string
    {
        $order = array_flip(array_column(CapabilityArea::cases(), 'value'));
        $lines = array_merge(...array_map(static fn (CapabilityDeclaration $d) => $d->capabilities, array_values($declarations)));
        $named = array_map(static fn (Capability $c) => $c->area->value, $lines);
        usort($lines, static fn (Capability $a, Capability $b) => $order[$a->area->value] <=> $order[$b->area->value]);

        $out = 'Format ' . CapabilityDeclaration::SCHEMA_VERSION . '. Declarations: '
            . implode(', ', array_map(static fn (CapabilityDeclaration $d) => "`{$d->provider}` of {$d->package}, revision {$d->revision}", array_values($declarations))) . ".\n\n"
            . self::row('Area', 'Transaction', 'Jurisdiction', 'Legal entity', 'API edition', 'Level', 'Holds', 'Limits and what a person does', 'Evidence', 'Reviewed')
            . self::row(...array_fill(0, 10, '---'));

        foreach ($lines as $c) {
            $out .= self::row(
                $c->area->value,
                $c->transaction->value,
                $c->jurisdiction === '' ? 'not country-specific' : $c->jurisdiction,
                $c->entity === '' ? '-' : $c->entity,
                $c->edition === '' ? '-' : $c->edition,
                '**' . str_replace('_', ' ', $c->level->value) . '**',
                $c->effectiveFrom === null ? '-' : "from {$c->effectiveFrom}" . ($c->effectiveUntil === null ? '' : " until {$c->effectiveUntil}"),
                implode(' ', [...$c->limits, ...($c->manualRoute === '' ? [] : ["*Manual:* {$c->manualRoute}"]),
                    ...array_map(static fn (CapabilityNeed $n) => "*Needs the {$n->kind}* `{$n->key}`.", $c->needs)]) ?: '-',
                self::evidence($c->evidence),
                $c->reviewer === '' ? 'not yet' : "{$c->reviewer}, {$c->reviewedOn}",
            );
        }

        foreach (array_diff(array_keys($order), $named) as $area) {
            $out .= self::row($area, '-', '-', '-', '-', '**unverified**', '-', 'Not declared.', '-', 'not yet');
        }

        $requirements = array_merge(...array_map(static fn (CapabilityDeclaration $d) => array_values($d->requirements), array_values($declarations)));

        if ($requirements !== []) {
            $out .= "\nWhat the law asks for, whatever a package does:\n\n"
                . self::row('Entry', 'Jurisdiction', 'Legal entity', 'Area', 'Summary', 'Provision', 'Checked')
                . self::row(...array_fill(0, 7, '---'));

            foreach ($requirements as $r) {
                $out .= self::row($r->id, $r->jurisdiction, $r->entity === '' ? '-' : $r->entity, $r->area->value, $r->summary, $r->provision === '' ? '-' : $r->provision, $r->checkedOn ?? '**unverified**');
            }
        }

        return $out;
    }

    private static function evidence(?CapabilityEvidence $e): string
    {
        return $e === null ? '-' : "Source: {$e->source}. Test: {$e->test} ({$e->against}, {$e->testedOn}; " . implode(', ', $e->testedVersions) . ')';
    }

    private static function row(string ...$cells): string
    {
        return '| ' . implode(' | ', array_map(static fn (string $c) => str_replace(['|', "\r", "\n"], ['\|', '', ' '], $c), $cells)) . " |\n";
    }
}
