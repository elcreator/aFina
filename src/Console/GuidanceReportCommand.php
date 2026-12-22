<?php

namespace Elcreator\aFina\Console;

use Carbon\Carbon;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\GuidanceRecord;
use Elcreator\aFina\Guidance\GuidanceReport;
use Elcreator\aFina\Guidance\LinkProbe;
use Elcreator\aFina\Support\Label;
use Elcreator\aFina\aFinaServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Translation\Translator;

/**
 * For the maintainers of guidance: what is overdue, withdrawn, unverified or incomplete, and which translations lag the
 * source revision, from packaged data only. Addresses are asked about only with --links. Changes no setting and stores
 * nothing. See docs/guidance.md.
 */
class GuidanceReportCommand extends Command
{
    protected $signature = 'afina:guidance:report
        {--on= : Judge by this day (Y-m-d) instead of today, to repeat a report}
        {--locale=* : Translations to compare; by default the languages in the lang folder of aFina}
        {--links : Ask the official addresses whether they answer (apart from the findings about the texts)}
        {--json : Print the report as JSON}
        {--strict : Exit with an error while a finding needs action}';

    protected $description = 'Report guidance that is overdue, withdrawn, unverified or lagging in translation, offline.';

    /** The translator is the application's registered `translator` service; a test may pass its own. */
    public function handle(GuidanceLibrary $library, LinkProbe $links, mixed $translator = null): int
    {
        /** @var Translator $translator */
        $translator ??= $this->laravel->make('translator');
        $on = (string) ($this->option('on') ?: Carbon::now()->format('Y-m-d'));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $on) !== 1 || Carbon::createFromFormat('Y-m-d', $on)->format('Y-m-d') !== $on) {
            $this->error('--on is a calendar day, Y-m-d.');

            return self::FAILURE;
        }

        $probe = $this->option('links') ? $links : null;
        $locales = array_values(array_filter(array_map('strval', (array) $this->option('locale')))) ?: $this->locales();
        // Plain text is its own English text; only a key without a translation is missing.
        $english = static fn (string $key): string => $translator->has($key, 'en', false)
            ? (string) $translator->get($key, [], 'en', false)
            : (Label::keyShaped($key) ? '' : $key);
        $translations = [];

        foreach ($locales as $locale) {
            $translations[$locale] = [
                'has' => static fn (string $key): bool => $translator->has($key, $locale, false),
                'revisions' => $this->revisions($library, $translator, $locale),
            ];
        }

        $report = (new GuidanceReport($library, $probe))->build($on, $english, $translations);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line("Guidance on {$report['date']}: " . count($report['records']) . ' versions, ' . count($report['findings']) . ' findings.');

            foreach ($report['findings'] as $f) {
                $this->line("{$f['ref']}  {$f['kind']}  {$f['detail']}");
            }

            foreach ($report['links'] as $l) {
                $this->line("link  {$l['status']}  {$l['source']}  {$l['url']}");
            }
        }

        return $this->option('strict') && GuidanceReport::actionable($report) > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function locales(): array
    {
        $found = array_map('basename', glob(dirname(__DIR__, 2) . '/lang/*', GLOB_ONLYDIR) ?: []);

        return array_values(array_diff($found, ['en']));
    }

    /**
     * The fingerprint of each ref a translation was made from, kept beside its texts under `_revisions` in the same file
     * as the record's title (a plain-text title: `aFina::guidance_revisions`): `'_revisions' => ['afina.sk_vat_payer.invoice_date@1' => '0123456789abcdef']`.
     *
     * @return array<string, string>
     */
    private function revisions(GuidanceLibrary $library, Translator $translator, string $locale): array
    {
        $out = [];

        foreach ($library->all() as $r) {
            $key = $this->file($r) . '._revisions';
            $kept = $translator->has($key, $locale, false) ? $translator->get($key, [], $locale, false) : null;

            if (is_array($kept) && is_string($kept[$r->ref()] ?? null)) {
                $out[$r->ref()] = $kept[$r->ref()];
            }
        }

        return $out;
    }

    /** The language file of the title; for a plain-text title, the file `guidance_revisions` of aFina. */
    private function file(GuidanceRecord $r): string
    {
        if (Label::keyShaped($r->title) && preg_match('/^(.+)\.[^.]+$/D', $r->title, $m) === 1) {
            return $m[1];
        }

        return aFinaServiceProvider::NAME . '::guidance_revisions';
    }
}
