<?php

namespace Elcreator\aFina\Commerce;

/** A postal address as the order stored it. Personal data. Null: the source did not store it. */
final readonly class PostalAddress
{
    /**
     * @param string|null $country ISO 3166-1 alpha-2, only when the stored value is one
     * @param string|null $countryText the stored country as entered, for consumers that map free text
     */
    public function __construct(
        public ?string $name = null,
        public ?string $company = null,
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $city = null,
        public ?string $postcode = null,
        public ?string $region = null,
        public ?string $country = null,
        public ?string $countryText = null,
    ) {
        if ($country !== null && preg_match('/\A[A-Z]{2}\z/', $country) !== 1) {
            throw new \InvalidArgumentException('An address country is an ISO 3166-1 alpha-2 code.');
        }
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'company' => $this->company,
            'line1' => $this->line1,
            'line2' => $this->line2,
            'city' => $this->city,
            'postcode' => $this->postcode,
            'region' => $this->region,
            'country' => $this->country,
            'country_text' => $this->countryText,
        ];
    }
}
