<?php

namespace Elcreator\aFina\Manager;

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Support\AdviceNotice;

/**
 * Presentation helpers of the module views: strings from `aFina::global` (English when the
 * manager's language has none), links that keep the tab's filters, dates and amounts.
 */
final class Ui
{
    /** @param array<string, string> $filters */
    public function __construct(
        private ?object $translator,
        public readonly string $moduleUrl,
        public readonly string $csrf,
        public readonly string $tab,
        public readonly array $filters,
    ) {
    }

    public function t(string $key, array $replace = []): string
    {
        return $this->lookup($key, $replace) ?? $key;
    }

    /** In the manager's language, else in English (only English ships), whatever fallback the site configured. */
    private function lookup(string $key, array $replace = []): ?string
    {
        $full = 'aFina::global.' . $key;

        if ($this->translator === null) {
            return null;
        }

        foreach ([null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return null;
    }

    /** A package's label: its translation key (`aExample::global.tab_plans`) in the manager's language, else the text as given. */
    public function label(string $label, array $replace = []): string
    {
        if ($this->translator === null || !str_contains($label, '::')) {
            return strtr($label, array_combine(array_map(static fn ($k) => ':' . $k, array_keys($replace)), array_map('strval', $replace)) ?: []);
        }

        foreach ([null, 'en'] as $locale) {
            $text = $this->translator->get($label, $replace, $locale);

            if (is_string($text) && $text !== $label) {
                return $text;
            }
        }

        return $label;
    }

    /** The notice about the limits of guidance, in the manager's language. */
    public function advice(): AdviceNotice
    {
        return AdviceNotice::for($this->translator);
    }

    public function locale(): string
    {
        $locale = $this->translator !== null && method_exists($this->translator, 'getLocale') ? (string) $this->translator->getLocale() : '';

        return $locale === '' ? 'en' : str_replace('_', '-', $locale);
    }

    public function has(string $key): bool
    {
        return $this->lookup($key) !== null;
    }

    /** A link to a tab; without a tab, the current one with its filters changed by $query (null drops one). */
    public function url(array $query = []): string
    {
        $query = isset($query['tab']) ? $query : ['tab' => $this->tab] + array_replace($this->filters, $query);
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');

        return $this->moduleUrl . ($query === [] ? '' : '?' . http_build_query($query));
    }

    public function action(string $path): string
    {
        return $this->moduleUrl . '/' . ltrim($path, '/');
    }

    /** The tab and filters a form returns to after the change. */
    public function back(): string
    {
        return http_build_query($this->filters);
    }

    public function time(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }

        try {
            return Carbon::parse($iso)->utc()->format('Y-m-d H:i:s') . ' UTC';
        } catch (\Throwable) {
            return $iso;
        }
    }

    /** Seconds as the largest whole unit: 45 s, 12 min, 3 h, 2 d. */
    public function age(?int $seconds): string
    {
        return match (true) {
            $seconds === null => '',
            $seconds < 120 => $this->t('ui_seconds', ['n' => $seconds]),
            $seconds < 7200 => $this->t('ui_minutes', ['n' => intdiv($seconds, 60)]),
            $seconds < 172800 => $this->t('ui_hours', ['n' => intdiv($seconds, 3600)]),
            default => $this->t('ui_days', ['n' => intdiv($seconds, 86400)]),
        };
    }

    public function money(int $minor, string $currency): string
    {
        $exponent = CurrencyTable::exponent($currency) ?? 2;

        return number_format($minor / (10 ** $exponent), $exponent, '.', ' ') . ' ' . $currency;
    }

    public function json(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * A refusal for the reader: a translated title by its code and, for a field error with a
     * translation, the translated field message; otherwise the refusal's own (secret-free) text.
     *
     * @return array{title: string, detail: string}
     */
    public function failure(AdminFailure $e): array
    {
        $code = match ($e->error) {
            'forbidden', 'not_found', 'invalid', 'refused' => $e->error,
            'afina.mapping_invalid' => 'invalid',
            'afina.conflict', 'ambiguous' => 'conflict',
            default => 'failed',
        };
        $field = array_key_first((array) ($e->extra['errors'] ?? []));
        $detail = match (true) {
            // The connector's own, already translated reason beats the generic field text.
            $e->error === 'afina.mapping_invalid' => $e->getMessage(),
            is_string($field) && $this->has('invalid_' . $field) => $this->t('invalid_' . $field),
            isset($e->extra['current_revision']) => $this->t('ui_conflict_revision', ['revision' => (int) $e->extra['current_revision']]),
            default => $e->getMessage(),
        };

        return ['title' => $this->t('error_' . $code), 'detail' => $detail];
    }
}
