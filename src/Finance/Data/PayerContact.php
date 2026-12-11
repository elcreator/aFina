<?php

namespace Elcreator\aFina\Finance\Data;

/**
 * Personal data of the payer that a provider needs to open a payment (Contracts\NeedsPayerContact).
 * Read from the order for one create() call; aFina never stores, logs or publishes it, so it is not
 * part of PaymentRequest::toArray() and dumps hide its values.
 */
final readonly class PayerContact
{
    public const EMAIL = 'email';
    public const NAME = 'name';
    public const PHONE = 'phone';
    public const FIELDS = [self::EMAIL, self::NAME, self::PHONE];

    public ?string $email;
    public ?string $name;
    public ?string $phone;

    /** Blank values become null. */
    public function __construct(?string $email = null, ?string $name = null, ?string $phone = null)
    {
        $this->email = self::text($email);
        $this->name = self::text($name);
        $this->phone = self::text($phone);
    }

    /**
     * The same contact with only the named fields; unknown names are ignored.
     *
     * @param list<string> $fields
     */
    public function only(array $fields): self
    {
        return new self(
            in_array(self::EMAIL, $fields, true) ? $this->email : null,
            in_array(self::NAME, $fields, true) ? $this->name : null,
            in_array(self::PHONE, $fields, true) ? $this->phone : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->email === null && $this->name === null && $this->phone === null;
    }

    /** var_dump() and dumpers show which fields are present, never their values. */
    public function __debugInfo(): array
    {
        return array_map(static fn (?string $value) => $value === null ? null : '[redacted]',
            ['email' => $this->email, 'name' => $this->name, 'phone' => $this->phone]);
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
