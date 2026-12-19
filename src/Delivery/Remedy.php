<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;

/**
 * What an operator has to change before redelivering a dead delivery. Subscribers give either a
 * translation key such as `aDolibarr::global.error_order_source_missing` or plain text. It is
 * stored as given in `afina_deliveries.remedy`, apart from `last_error`, and translated only when
 * shown, in the reader's language with English as the fallback.
 */
final class Remedy
{
    /** Width of the `remedy` column. */
    public const MAX = 500;

    private const KEY = '/^[A-Za-z][A-Za-z0-9_-]*::[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+$/D';

    /** Marker older rows used to append the remedy to last_error. */
    private const LEGACY = ' Remedy: ';

    public static function isKey(string $remedy): bool
    {
        return strlen($remedy) <= self::MAX && preg_match(self::KEY, $remedy) === 1;
    }

    /** The column value: a key verbatim (redact() would mask a long key), free text redacted; null when empty. */
    public static function store(string $remedy): ?string
    {
        $remedy = trim($remedy);

        if ($remedy === '') {
            return null;
        }

        return self::isKey($remedy) ? $remedy : SecretMask::redact($remedy, self::MAX);
    }

    /** Text a package gives for display: a key verbatim, to be translated later; free text redacted to $limit bytes. */
    public static function shown(string $text, int $limit): string
    {
        return self::isKey($text) ? $text : SecretMask::redact($text, $limit);
    }

    /**
     * The remedy for display: a known key translated in $locale (default: the current locale),
     * else in English; an unknown key or free text as it is.
     */
    public static function text(?string $remedy, ?string $locale = null): string
    {
        $remedy = trim((string) $remedy);

        if ($remedy === '' || !self::isKey($remedy)) {
            return $remedy;
        }

        try {
            $container = Container::getInstance();

            if (!$container->bound('translator')) {
                return $remedy;
            }

            $translator = $container->make('translator');

            foreach (array_unique([$locale ?? $translator->getLocale(), 'en']) as $candidate) {
                if ($translator->has($remedy, $candidate, false)) {
                    $text = $translator->get($remedy, [], $candidate, false);

                    if (is_string($text) && $text !== '') {
                        return $text;
                    }
                }
            }
        } catch (\Throwable) {
            // Display must not fail on a translator problem.
        }

        return $remedy;
    }

    /**
     * Error and remedy of a delivery row. Rows written before the `remedy` column carry the
     * remedy at the end of last_error, after " Remedy: ".
     *
     * @return array{error: string, remedy: string}
     */
    public static function fromRow(?string $lastError, ?string $remedy): array
    {
        $error = (string) $lastError;
        $remedy = (string) $remedy;

        if ($remedy === '' && ($at = strrpos($error, self::LEGACY)) !== false) {
            $remedy = substr($error, $at + strlen(self::LEGACY));
            $error = substr($error, 0, $at);
        }

        return ['error' => $error, 'remedy' => $remedy];
    }
}
