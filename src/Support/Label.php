<?php

namespace Elcreator\aFina\Support;

use Illuminate\Contracts\Container\Container;

/** Texts packages declare as a translation key (any namespace) or as plain text. */
final class Label
{
    /**
     * A translation key in the current locale or English; plain text as it is; else the fallback.
     *
     * @param Container $app its `translator`, when bound
     * @param array<string, string> $replace
     */
    public static function resolve(Container $app, string $key, string $fallback = '', array $replace = []): string
    {
        if ($key === '') {
            return $fallback;
        }

        try {
            $translator = $app->bound('translator') ? $app->make('translator') : null;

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
        return self::keyShaped($key) ? $fallback : $key;
    }

    /** Whether a text reads as a translation key (`file.item`, `ns::file.item`) and not as words. */
    public static function keyShaped(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_.:\-]+$/D', $key) === 1 && strpbrk($key, '_.:') !== false;
    }
}
