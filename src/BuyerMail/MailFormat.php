<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * Writes the date and amount values of an e-mail the way the language of its text does: `15. 1. 2027` and `123,00 €`
 * in Slovak. A value stays as it is, `2027-01-15` and `123.00 EUR`, without ext-intl or for a language ICU does not know.
 */
final class MailFormat
{
    /** ICU takes amounts as floats, which hold any decimal of up to so many digits. */
    private const MAX_DIGITS = 15;

    /**
     * @param array<string, string|bool> $params values of {@see MailTemplate::PARAMS} as {@see BuyerMailMessage} has them
     * @param string $language of the text that is filled in, such as `sk` or `pt-br`
     * @return array<string, string|bool>
     */
    public static function params(array $params, string $language): array
    {
        $locale = self::locale($language);

        foreach ($locale === null ? [] : $params as $name => $value) {
            if (is_string($value)) {
                $params[$name] = match (true) {
                    $name === 'TOTAL' => self::amount($value, $locale),
                    str_ends_with($name, '_DATE') => self::date($value, $locale),
                    default => null,
                } ?? $value;
            }
        }

        return $params;
    }

    /** ICU would take the site's or its own default for a language it does not know. */
    private static function locale(string $language): ?string
    {
        $language = strtolower(strtr(trim($language), '_', '-'));

        if (!class_exists(\NumberFormatter::class) || preg_match('/^([a-z]{2,3})(-[a-z0-9]{2,8})?$/D', $language, $m) !== 1) {
            return null;
        }

        return in_array($m[1], \ResourceBundle::getLocales('') ?: [], true) ? strtr($language, '-', '_') : null;
    }

    private static function amount(string $value, string $locale): ?string
    {
        if (preg_match('/^-?(\d+)(?:\.(\d+))? ([A-Z]{3})$/D', $value, $m) !== 1 || strlen($m[1] . $m[2]) > self::MAX_DIGITS) {
            return null;
        }

        return self::attempt(static function () use ($value, $locale, $m) {
            $format = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
            $format->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $m[3]);
            // After the currency, which brings its own: ICU gives some another number of decimals.
            $format->setAttribute(\NumberFormatter::FRACTION_DIGITS, strlen($m[2]));

            return $format->format((float) $value);
        });
    }

    private static function date(string $value, string $locale): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return self::attempt(static fn () => (new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, 'UTC', \IntlDateFormatter::GREGORIAN))
            ->format(new \DateTimeImmutable($value, new \DateTimeZone('UTC'))));
    }

    /** @param \Closure(): (string|false) $format */
    private static function attempt(\Closure $format): ?string
    {
        try {
            $text = $format();
        } catch (\Throwable) {
            return null;
        }

        return is_string($text) && $text !== '' ? $text : null;
    }
}
