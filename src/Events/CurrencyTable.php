<?php

namespace Elcreator\aFina\Events;

/** ISO 4217 minor-unit exponents, table version 1. Unknown codes are rejected, never guessed. */
final class CurrencyTable
{
    public const VERSION = 1;

    private const EXPONENT_0 = 'BIF CLP DJF GNF ISK JPY KMF KRW PYG RWF UGX UYI VND VUV XAF XOF XPF';
    private const EXPONENT_3 = 'BHD IQD JOD KWD LYD OMR TND';
    private const EXPONENT_4 = 'CLF UYW';
    private const EXPONENT_2 = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BMD BND BOB BOV BRL BSD BTN BWP BYN BZD '
        . 'CAD CDF CHE CHF CHW CNY COP COU CRC CUP CVE CZK DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GTQ GYD '
        . 'HKD HNL HTG HUF IDR ILS INR IRR JMD KES KGS KHR KPW KYD KZT LAK LBP LKR LRD LSL MAD MDL MGA MKD MMK MNT MOP MRU '
        . 'MUR MVR MWK MXN MXV MYR MZN NAD NGN NIO NOK NPR NZD PAB PEN PGK PHP PKR PLN QAR RON RSD RUB SAR SBD SCR SDG SEK '
        . 'SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TOP TRY TTD TWD TZS UAH USD UYU UZS VES WST XCD YER ZAR ZMW ZWG';

    /** @var array<string, int>|null */
    private static ?array $table = null;

    public static function exponent(string $currency): ?int
    {
        return self::table()[$currency] ?? null;
    }

    /**
     * The codes with their names, sorted by code: in the language when ext-intl is there, else the codes alone.
     *
     * @return array<string, string>
     */
    public static function names(string $locale = 'en'): array
    {
        $bundle = class_exists(\ResourceBundle::class) ? \ResourceBundle::create($locale, 'ICUDATA-curr') : null;
        $named = $bundle?->get('Currencies');
        $names = [];

        foreach (array_keys(self::table()) as $code) {
            $name = $named instanceof \ResourceBundle ? $named->get($code)?->get(1) : null;
            $names[$code] = is_string($name) && $name !== $code ? "{$code} ({$name})" : $code;
        }

        ksort($names);

        return $names;
    }

    /** @return array<string, int> */
    private static function table(): array
    {
        if (self::$table === null) {
            self::$table = [];

            foreach ([0 => self::EXPONENT_0, 2 => self::EXPONENT_2, 3 => self::EXPONENT_3, 4 => self::EXPONENT_4] as $exp => $codes) {
                foreach (explode(' ', $codes) as $code) {
                    self::$table[$code] = $exp;
                }
            }
        }

        return self::$table;
    }
}
