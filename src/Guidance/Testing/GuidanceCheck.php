<?php

namespace Elcreator\aFina\Guidance\Testing;

use Elcreator\aFina\Capabilities\StatutoryRequirement;
use Elcreator\aFina\Guidance\GuidanceRecord;
use Elcreator\aFina\Guidance\GuidanceStatement;

/**
 * For a package's test suite: whether everything its guidance refers to is there. It reads files only and opens no
 * source: that a provision still says what the text says is for a person to read (docs/guidance.md).
 */
final class GuidanceCheck
{
    /**
     * @param list<GuidanceRecord> $records
     * @param string $packageRoot where docs/legal-basis.md is
     * @param \Closure(string): string $english the English text of a key, plain text as it is, '' for a missing one
     * @param array<string, string> $released fingerprint() of every version released so far, by its ref
     * @return list<string> what is missing or was changed; empty when all is in order
     */
    public static function problems(array $records, string $packageRoot, \Closure $english, array $released = []): array
    {
        $out = [];
        $entries = self::entries((string) @file_get_contents($packageRoot . '/docs/legal-basis.md'));
        $byRef = [];

        foreach ($records as $r) {
            $byRef[$r->ref()] = $r;

            foreach ($r->texts() as $text) {
                if ($english($text) === '') {
                    $out[] = "{$r->ref()}: no English text {$text}";
                }
            }

            if ($r->withdrawnReason !== '' && $english($r->withdrawnReason) === '') {
                $out[] = "{$r->ref()}: no English text {$r->withdrawnReason}";
            }

            foreach ($r->statements as $s) {
                if ($s->source !== null) {
                    array_push($out, ...array_map(static fn (string $p) => "{$r->ref()}: {$p}", self::source($s->source, $entries)));
                }
            }
        }

        foreach ($released as $ref => $fingerprint) {
            if (!isset($byRef[$ref])) {
                $out[] = "{$ref}: a released version is gone";
            } elseif (self::fingerprint($byRef[$ref], $english) !== $fingerprint) {
                $out[] = "{$ref}: a released version was changed; add the next version instead";
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Changes with the case, the days, the sources and the English texts of a version, but not with its review, its
     * withdrawal or the name of the authority that publishes a source: those may come later.
     *
     * @param \Closure(string): string $english as for problems()
     */
    public static function fingerprint(GuidanceRecord $r, \Closure $english): string
    {
        // Which text is the law, an example or the software, and which source belongs to which.
        $statements = array_map(static fn (GuidanceStatement $s) => [$s->kind->value, $s->source?->id], $r->statements);
        $data = array_diff_key($r->toArray(), array_flip(['review_by', 'reviewer', 'reviewed_on', 'withdrawn_on', 'withdrawn_reason']));
        $data['sources'] = array_map(static fn (array $source) => array_diff_key($source, ['authority' => 0]), $data['sources']);

        return substr(hash('sha256', (string) json_encode([$data, array_map($english, $r->texts()), $statements], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * @param array<string, string> $entries
     * @return list<string>
     */
    private static function source(StatutoryRequirement $source, array $entries): array
    {
        $entry = $entries[$source->id] ?? null;

        if ($entry === null) {
            return ["docs/legal-basis.md has no entry {$source->id}"];
        }

        if (!$source->verified()) {
            return str_contains($entry, '**unverified**') ? [] : ["docs/legal-basis.md, {$source->id}: not marked **unverified**"];
        }

        $missing = array_filter(['address' => $source->source, 'day of the check' => (string) $source->checkedOn], static fn (string $v) => $v === '' || !str_contains($entry, $v));

        return array_values(array_map(static fn (string $name) => "docs/legal-basis.md, {$source->id}: another {$name}, or none", array_keys($missing)));
    }

    /** @return array<string, string> text of each entry by its id */
    private static function entries(string $legalBasis): array
    {
        $out = [];

        foreach (preg_split('/^(?=#{2,4} )/m', $legalBasis) ?: [] as $part) {
            if (preg_match('/^#{2,4} (LB-[A-Z0-9-]*[A-Z0-9])/', $part, $m) === 1) {
                $out[$m[1]] = $part;
            }
        }

        return $out;
    }
}
