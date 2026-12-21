<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Guidance\Testing\GuidanceCheck;

/**
 * What a maintainer has to look at in the guidance of the installed packages on a given day: texts that are overdue,
 * withdrawn or never compared with their sources, sources without an address or an authority, translations that lag
 * the source revision, and, when asked, addresses that do not answer. It reads packaged metadata only, so the same
 * data and day give the same report, offline and in any order. Whether an address answers is listed apart and never
 * changes what a text is worth; that a source still reads as quoted is for a person (docs/guidance.md).
 */
final class GuidanceReport
{
    /** Findings that need a person to act; the others only inform. */
    public const ACTIONABLE = ['review_overdue', 'unverified', 'source_incomplete', 'translation_missing', 'translation_lagging', 'link_broken', 'changed', 'legal_basis', 'unreadable'];

    public function __construct(private readonly GuidanceLibrary $library, private readonly ?LinkProbe $probe = null)
    {
    }

    /**
     * @param string $today the day to judge by, Y-m-d
     * @param \Closure(string): string $english the English text of a key, '' for a missing one
     * @param array<string, array{has: \Closure(string): bool, revisions: array<string, string>}> $translations by locale: whether
     *        it has a key, and the fingerprint of every ref its texts were translated from (GuidanceCheck::fingerprint)
     * @param array<string, string> $released fingerprints of released versions, as GuidanceCheck::problems takes them
     * @param string|null $packageRoot where docs/legal-basis.md is, to compare the sources with it
     * @return array{date: string, records: list<array<string, mixed>>, findings: list<array{ref: string, kind: string, detail: string}>, links: list<array{source: string, url: string, status: string}>}
     */
    public function build(string $today, \Closure $english, array $translations = [], array $released = [], ?string $packageRoot = null): array
    {
        $findings = $links = $rows = $probed = [];

        foreach ($this->library->errors() as $package => $why) {
            $findings[] = ['ref' => (string) $package, 'kind' => 'unreadable', 'detail' => $why];
        }

        ksort($translations);

        foreach ($this->library->all() as $r) {
            $fresh = $this->library->freshness($r, $today);
            // A version that no longer covers any day is read for past events only: nobody has to read it again.
            $ended = $r->effectiveUntil !== null && $r->effectiveUntil < $today;
            $fresh = array_values(array_filter($fresh, static fn (GuidanceFreshness $f) => !($ended && $f === GuidanceFreshness::REVIEW_OVERDUE)));
            $withdrawn = $r->withdrawn($today);
            // A withdrawn text is not read again: the withdrawal is all there is to say.
            $fresh = $withdrawn ? [GuidanceFreshness::WITHDRAWN] : $fresh;
            $rows[] = ['ref' => $r->ref(), 'freshness' => array_map(static fn (GuidanceFreshness $f) => $f->value, $fresh), 'review_by' => $r->reviewBy, 'sources_checked_on' => $r->sourcesCheckedOn(), 'reviewed_on' => $r->reviewedOn];

            foreach ($fresh as $f) {
                $findings[] = ['ref' => $r->ref(), 'kind' => $f->value, 'detail' => match ($f) {
                    GuidanceFreshness::REVIEW_OVERDUE => "sources to be read again by {$r->reviewBy}; this does not show that the law changed",
                    GuidanceFreshness::UNVERIFIED => 'a source was never compared with the official text',
                    GuidanceFreshness::WITHDRAWN => "withdrawn on {$r->withdrawnOn}",
                    GuidanceFreshness::SUPERSEDED => 'a later version covers its days',
                    GuidanceFreshness::FUTURE => "starts on {$r->effectiveFrom}",
                }];
            }

            if ($withdrawn) {
                continue;
            }

            foreach ($r->statements as $s) {
                if ($s->source === null) {
                    continue;
                }

                $missing = array_keys(array_filter(['address' => $s->source->source === '', 'provision' => trim($s->source->provision) === '', 'authority' => $s->source->authority === ''], static fn (bool $m) => $m));

                if ($missing !== []) {
                    $findings[] = ['ref' => $r->ref(), 'kind' => 'source_incomplete', 'detail' => "{$s->source->id}: no " . implode(', no ', $missing)];
                }

                if ($s->source->source !== '' && !isset($probed[$s->source->source])) {
                    $probed[$s->source->source] = $s->source->id;
                }
            }

            array_push($findings, ...$this->translations($r, $english, $translations));
        }

        ksort($probed);

        foreach ($probed as $url => $id) {
            $status = $this->probe === null ? 'unchecked' : ($this->probe->reachable($url) ? 'ok' : 'broken');
            $links[] = ['source' => $id, 'url' => $url, 'status' => $status];

            if ($status === 'broken') {
                $findings[] = ['ref' => $id, 'kind' => 'link_broken', 'detail' => "{$url} does not answer; the text it names is not shown to be wrong"];
            }
        }

        if ($packageRoot !== null) {
            foreach (GuidanceCheck::problems($this->library->all(), $packageRoot, $english, $released) as $problem) {
                $findings[] = ['ref' => strstr($problem, ':', true) ?: '-', 'kind' => str_contains($problem, 'released version') ? 'changed' : 'legal_basis', 'detail' => $problem];
            }
        }

        usort($findings, static fn (array $a, array $b) => [$a['ref'], $a['kind'], $a['detail']] <=> [$b['ref'], $b['kind'], $b['detail']]);

        return ['date' => $today, 'records' => $rows, 'findings' => $findings, 'links' => $links];
    }

    /** @param array{findings: list<array{kind: string}>} $report */
    public static function actionable(array $report): int
    {
        return count(array_filter($report['findings'], static fn (array $f) => in_array($f['kind'], self::ACTIONABLE, true)));
    }

    /**
     * @param array<string, array{has: \Closure(string): bool, revisions: array<string, string>}> $translations
     * @return list<array{ref: string, kind: string, detail: string}>
     */
    private function translations(GuidanceRecord $r, \Closure $english, array $translations): array
    {
        $out = [];
        $texts = $r->texts();
        $now = GuidanceCheck::fingerprint($r, $english);

        foreach ($translations as $locale => $translation) {
            $has = count(array_filter($texts, static fn (string $key) => ($translation['has'])($key)));

            if ($has < count($texts)) {
                $out[] = ['ref' => $r->ref(), 'kind' => 'translation_missing', 'detail' => "{$locale}: {$has} of " . count($texts) . ' texts'];
            } elseif (($translation['revisions'][$r->ref()] ?? null) !== $now) {
                $out[] = ['ref' => $r->ref(), 'kind' => 'translation_lagging', 'detail' => "{$locale}: " . (isset($translation['revisions'][$r->ref()]) ? 'translated from an older revision' : 'the revision it was translated from is not recorded')];
            }
        }

        return $out;
    }
}
