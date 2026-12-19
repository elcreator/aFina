<?php

namespace Elcreator\aFina\Support;

/** Texts packages declare as a translation key (any namespace) or as plain text. */
final class Label
{
    /**
     * A translation key in the current locale or English; plain text as it is; else the fallback.
     *
     * @param ?object $translator Laravel's translator
     * @param array<string, string> $replace
     */
    public static function resolve(?object $translator, string $key, string $fallback = '', array $replace = []): string
    {
        if ($key === '') {
            return $fallback;
        }

        try {
            foreach ($translator === null ? [] : array_unique([$translator->getLocale(), 'en']) as $locale) {
                if ($translator->has($key, $locale, false)) {
                    return (string) $translator->get($key, $replace, $locale, false);
                }
            }
        } catch (\Throwable) {
            // Untranslated: decided below.
        }

        // A bare key like `webhook_secret` or `aDolibarr::global.field_x` without its file reads as the fallback;
        // a plain word such as a manifest's `Stripe` is already the name.
        return preg_match('/^[A-Za-z0-9_.:\-]+$/D', $key) === 1 && strpbrk($key, '_.:') !== false ? $fallback : $key;
    }
}
