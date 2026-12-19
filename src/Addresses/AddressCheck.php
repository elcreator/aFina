<?php

namespace Elcreator\aFina\Addresses;

use Elcreator\aFina\Commerce\PostalAddress;

/**
 * Whether the payer's address of an order is complete: country as an ISO 3166-1 code, street, city, and a postal code
 * where the country has them. The one check of checkout, payments and documents; what it allows decides AddressRule.
 */
final class AddressCheck
{
    public const COUNTRY = 'country';
    public const STREET = 'street';
    public const CITY = 'city';
    public const POSTCODE = 'postcode';
    public const FIELDS = [self::COUNTRY, self::STREET, self::CITY, self::POSTCODE];

    /** @return list<string> the fields the address lacks, in the order of FIELDS; empty when it is complete */
    public static function missing(?PostalAddress $address): array
    {
        $country = $address === null ? null : $address->country ?? Countries::code($address->countryText);

        return array_values(array_filter(self::FIELDS, static fn (string $field) => match ($field) {
            self::COUNTRY => !Countries::has($country),
            self::STREET => !self::filled($address?->line1),
            self::CITY => !self::filled($address?->city),
            // Not asked of an unknown country: it may have none.
            self::POSTCODE => Countries::has($country) && Countries::hasPostcode((string) $country) && !self::filled($address?->postcode),
        }));
    }

    /** A dash or a dot typed to get past a required field is no value. */
    public static function filled(mixed $value): bool
    {
        return is_scalar($value) && preg_match('/[\p{L}\p{N}]/u', (string) $value) === 1;
    }
}
