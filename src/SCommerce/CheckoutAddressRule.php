<?php

namespace Elcreator\aFina\SCommerce;

use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\Countries;
use Illuminate\Contracts\Validation\ValidationRule;

/** One field of the payer's address in sCommerce's checkout rules, with a message of its own. */
final class CheckoutAddressRule implements ValidationRule
{
    /** Read by Laravel: the rule also runs when the field is empty or was not sent. */
    public bool $implicit = true;

    /**
     * @param string $field one of AddressCheck::FIELDS
     * @param mixed $country the country of the same form
     * @param string $message the finished text
     */
    public function __construct(private string $field, private mixed $country, private string $message)
    {
    }

    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $valid = match ($this->field) {
            AddressCheck::COUNTRY => is_scalar($value) && Countries::fromProfile((string) $value) !== null,
            AddressCheck::POSTCODE => AddressCheck::filled($value) || !$this->postcodeNeeded(),
            default => AddressCheck::filled($value),
        };

        if (!$valid) {
            $fail($this->message);
        }
    }

    private function postcodeNeeded(): bool
    {
        $country = is_scalar($this->country) ? Countries::fromProfile((string) $this->country) : null;

        return $country !== null && Countries::hasPostcode($country);
    }
}
