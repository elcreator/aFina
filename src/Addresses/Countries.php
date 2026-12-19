<?php

namespace Elcreator\aFina\Addresses;

/** The countries of ISO 3166-1, and what shops stored instead of their two-letter codes. Nothing here guesses. */
final class Countries
{
    /** Languages whose country names are recognised besides English, when ext-intl is there: those of Evolution CMS. */
    private const LOCALES = ['az', 'be', 'bg', 'cs', 'da', 'de', 'es', 'et', 'fa', 'fi', 'fr', 'he', 'hr', 'hu', 'hy', 'it', 'ja', 'ka', 'kk',
        'ky', 'lt', 'lv', 'nl', 'nn', 'pl', 'pt', 'ro', 'ru', 'sk', 'sl', 'sv', 'tg', 'tk', 'tr', 'uk', 'uz', 'zh'];

    /** Names some language gives one country although two share them. */
    private const SHARED = ['congo', 'kongo', 'конго', 'korea', 'корея', 'saint martin', 'saint-martin', 'st. martin', 'virgin islands'];

    /** @var array{names: array<string, list<string>>, profile: array<int, string>, no_postcode: list<string>}|null */
    private static ?array $data = null;

    /** @var array<string, string|false>|null code by normalized name; false: the name of several countries */
    private static ?array $byName = null;

    /** Whether the value is an officially assigned code, in capitals as ISO writes it. */
    public static function has(?string $code): bool
    {
        return $code !== null && isset(self::data()['names'][$code]);
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::data()['names']);
    }

    /** Whether addresses of the country have a postal code. */
    public static function hasPostcode(string $code): bool
    {
        return !in_array($code, self::data()['no_postcode'], true);
    }

    /**
     * The code of a stored country: a code in any case, or a name that is exactly one country's. Null for everything
     * else; then the buyer or a person has to say it.
     */
    public static function code(?string $stored): ?string
    {
        $stored = trim((string) $stored);

        if ($stored === '') {
            return null;
        }

        if (preg_match('/\A[A-Za-z]{2}\z/', $stored) === 1 && self::has(strtoupper($stored))) {
            return strtoupper($stored);
        }

        return (self::byName()[self::normalized($stored)] ?? false) ?: null;
    }

    /** As code(), also for the country number of an Evolution CMS user profile. Only for values that come from one. */
    public static function fromProfile(?string $stored): ?string
    {
        $stored = trim((string) $stored);

        return preg_match('/\A[1-9][0-9]{0,2}\z/', $stored) === 1 ? self::data()['profile'][(int) $stored] ?? null : self::code($stored);
    }

    /**
     * Names by code for the country field of a checkout, sorted: in the language when ext-intl is there, else English.
     *
     * @return array<string, string>
     */
    public static function names(string $locale = 'en'): array
    {
        $names = [];

        foreach (self::data()['names'] as $code => $english) {
            $names[$code] = self::localName($code, $locale) ?? $english[0];
        }

        if (class_exists(\Collator::class) && ($collator = \Collator::create($locale)) !== null) {
            $collator->asort($names);
        } else {
            asort($names);
        }

        return $names;
    }

    /** @return array<string, string|false> */
    private static function byName(): array
    {
        if (self::$byName !== null) {
            return self::$byName;
        }

        $byName = [];
        $add = static function (string $name, string $code) use (&$byName): void {
            $name = self::normalized($name);
            $byName[$name] = ($byName[$name] ?? $code) === $code ? $code : false;
        };

        foreach (self::data()['names'] as $code => $names) {
            foreach ($names as $name) {
                $add($name, $code);
            }

            foreach (self::LOCALES as $locale) {
                if (($name = self::localName($code, $locale)) !== null) {
                    $add($name, $code);
                }
            }
        }

        return self::$byName = array_fill_keys(self::SHARED, false) + $byName;
    }

    private static function localName(string $code, string $locale): ?string
    {
        $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $code, $locale) : '';

        return $name === '' || $name === $code ? null : $name;
    }

    private static function normalized(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim(str_replace('’', "'", $name))));
    }

    /** @return array{names: array<string, list<string>>, profile: array<int, string>, no_postcode: list<string>} */
    private static function data(): array
    {
        return self::$data ??= require __DIR__ . '/country-data.php';
    }
}
