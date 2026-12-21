<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Support\Label;
use Illuminate\Container\Container;

/**
 * The guidance for the topics of a setting in the reader's language: the data of the view
 * `aFina::manager.partials.guidance`. Which of it is shown depends only on the registrations the owner stated in
 * `guidance.registrations`; without any, everything is offered, closed and named, and nothing is chosen.
 */
final class GuidanceView
{
    private const T = 'aFina::guidance.';

    private readonly Container $app;

    public function __construct(private readonly GuidanceLibrary $library)
    {
        $this->app = Container::getInstance();
    }

    /**
     * @param list<GuidanceTopic> $topics
     * @return array{notes: list<string>, elsewhere: bool, contexts: list<array{name: string, cases: list<array<string, mixed>>}>}
     */
    public function of(array $topics): array
    {
        [$stated, $invalid] = $this->stated();
        $notes = $invalid ? [$this->t('guidance_invalid')] : [];

        if (count($stated) !== 1) {
            array_unshift($notes, $this->t($stated === [] ? 'guidance_not_stated' : 'guidance_several'));
        }

        $countries = Countries::names($this->locale());
        $contexts = [];

        foreach ($stated ?: $this->available($topics) as [$jurisdiction, $registration]) {
            $contexts[] = [
                'name' => $this->t('context', [
                    'jurisdiction' => $countries[$jurisdiction] ?? $jurisdiction,
                    'registration' => Label::resolve($this->app, self::T . 'registration_' . $registration, str_replace('_', ' ', $registration)),
                ]),
                'cases' => array_map(fn (GuidanceTopic $t) => $this->case(
                    $this->library->ask(new CapabilityQuery($t->area, $t->transaction, $jurisdiction, $registration)),
                ), $topics),
            ];
        }

        // Each case says it; without any case nothing would.
        if ($contexts === [] && $this->library->errors() !== []) {
            $notes[] = $this->t('gap_' . GuidanceGap::UNREADABLE->value);
        }

        return ['notes' => $notes, 'elsewhere' => $stated === [], 'contexts' => $contexts];
    }

    /** @return array{list<array{string, string}>, bool} the registrations the owner stated, and whether an entry is unreadable */
    private function stated(): array
    {
        $entries = $this->app->bound('config') ? $this->app->make('config')->get('cms.settings.' . aFinaServiceProvider::NAME . '.guidance.registrations', []) : [];
        $stated = [];
        $invalid = !is_array($entries);

        foreach (is_array($entries) ? $entries : [] as $entry) {
            $jurisdiction = is_array($entry) ? $entry['jurisdiction'] ?? '' : '';
            $registration = is_array($entry) ? $entry['registration'] ?? '' : '';

            if (!is_string($jurisdiction) || !is_string($registration) || $jurisdiction === '' || $registration === ''
                || !Capability::jurisdiction($jurisdiction) || !Capability::entity($registration)) {
                $invalid = true;

                continue;
            }

            $stated["{$jurisdiction} {$registration}"] = [$jurisdiction, $registration];
        }

        return [array_values($stated), $invalid];
    }

    /**
     * @param list<GuidanceTopic> $topics
     * @return list<array{string, string}>
     */
    private function available(array $topics): array
    {
        $out = [];

        foreach ($this->library->all() as $r) {
            foreach ($topics as $topic) {
                if ($r->answers($topic)) {
                    $out["{$r->jurisdiction} {$r->registration}"] = [$r->jurisdiction, $r->registration];
                }
            }
        }

        ksort($out);

        return array_values($out);
    }

    /** @return array{topic: string, gaps: list<string>, records: list<array<string, mixed>>, others: list<array<string, mixed>>} */
    private function case(GuidanceAnswer $answer): array
    {
        $topic = new GuidanceTopic($answer->query->area, $answer->query->transaction);

        return [
            'topic' => $this->t('topic_' . $topic->area->value . '_' . $topic->transaction->value) ?: (string) $topic,
            'gaps' => array_map(fn (GuidanceGap $g) => $this->t('gap_' . $g->value), $answer->gaps),
            // The gaps say already that the only text was not reviewed; of several texts each says it.
            'records' => array_map(fn (GuidanceRecord $r) => (count($answer->records) === 1 && $r->reviewer === '' ? ['review' => ''] : []) + $this->record($r, $answer->freshness[$r->ref()] ?? [], count($answer->records) === 1 ? $answer->gaps : []), $answer->records),
            'others' => array_map(fn (GuidanceRecord $r) => ['name' => $this->period($r, 'other')] + $this->record($r, $this->library->freshness($r)), $answer->others),
        ];
    }

    /**
     * @param list<GuidanceFreshness> $fresh what speaks against relying on it today. Then no made-up example is shown: it
     *        would look as current as the text it illustrates, and the accountant's question stays
     * @param list<GuidanceGap> $said what the case says already; the record does not repeat it, except why it was withdrawn
     * @return array<string, mixed>
     */
    private function record(GuidanceRecord $r, array $fresh, array $said = []): array
    {
        $checked = $r->sourcesCheckedOn();
        $statements = $fresh === [] ? $r->statements : array_values(array_filter($r->statements, static fn (GuidanceStatement $s) => $s->kind !== GuidanceKind::EXAMPLE));

        return [
            'ref' => $r->ref(),
            'stale' => $fresh !== [],
            'warnings' => array_map(fn (GuidanceFreshness $f) => $f === GuidanceFreshness::WITHDRAWN
                ? $this->t('gap_withdrawn_on', ['day' => (string) $r->withdrawnOn, 'reason' => $this->text($r->withdrawnReason)]) : $this->t('gap_' . $f->gap()->value),
                array_values(array_filter($fresh, static fn (GuidanceFreshness $f) => $f === GuidanceFreshness::WITHDRAWN || !in_array($f->gap(), $said, true)))),
            'title' => $this->text($r->title),
            'english' => $this->untranslated($r),
            'period' => $this->period($r, 'period'),
            'statements' => array_map(fn (GuidanceStatement $s) => [
                'kind' => $s->kind->value,
                'label' => $this->t('kind_' . $s->kind->value),
                'text' => $this->text($s->text),
                'source' => $s->source === null ? null : [
                    'name' => trim($s->source->jurisdiction . ' ' . $s->source->provision),
                    'id' => $s->source->id,
                    'authority' => $s->source->authority === '' ? $this->t('authority_unknown') : $this->t('authority', ['name' => $s->source->authority]),
                    'url' => CapabilityEvidence::address($s->source->source) ? $s->source->source : '',
                    'language' => $s->source->language,
                    'state' => $s->source->verified() ? $this->t('source_checked', ['version' => $s->source->version, 'day' => (string) $s->source->checkedOn]) : $this->t('source_unchecked'),
                ],
            ], $statements),
            'limits' => array_map($this->text(...), $r->limits),
            'question' => $this->text($r->question),
            'sources' => $checked === null ? '' : $this->t('sources_read', ['day' => $checked, 'by' => $r->reviewBy]),
            'review' => $r->reviewer === '' ? $this->t('not_reviewed') : $this->t('reviewed', ['reviewer' => $r->reviewer, 'day' => (string) $r->reviewedOn]),
        ];
    }

    private function period(GuidanceRecord $r, string $key): string
    {
        return $this->t($key . ($r->effectiveUntil === null ? '_open' : ''), ['from' => $r->effectiveFrom, 'until' => (string) $r->effectiveUntil]);
    }

    /** Whether a text of the record is shown in English because the reader's language has none. */
    private function untranslated(GuidanceRecord $r): bool
    {
        $translator = $this->app->bound('translator') ? $this->app->make('translator') : null;
        $locale = $this->locale();

        if ($translator === null || $locale === 'en') {
            return false;
        }

        foreach ($r->texts() as $key) {
            if ($translator->has($key, 'en', false) && !$translator->has($key, $locale, false)) {
                return true;
            }
        }

        return false;
    }

    private function locale(): string
    {
        return $this->app->bound('translator') ? (string) $this->app->make('translator')->getLocale() : 'en';
    }

    /** A text of a record. One without any translation is said to be missing: a rule is never left out in silence. */
    private function text(string $key): string
    {
        return Label::resolve($this->app, $key) ?: $this->t('text_missing');
    }

    /** @param array<string, string> $replace */
    private function t(string $key, array $replace = []): string
    {
        return Label::resolve($this->app, self::T . $key, '', $replace);
    }
}
