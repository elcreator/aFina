<?php

namespace Elcreator\aFina\Commerce;

/** The buyer as the order stored them. Personal data. Null: the source did not store it. */
final readonly class OrderCustomer
{
    public const PERSON = 'person';
    public const COMPANY = 'company';

    /**
     * @param string $type company when a company name or a VAT id is present, else person
     * @param bool|null $vatValidated a flag the site stored; aFina never validates a VAT id
     */
    public function __construct(
        public string $type,
        public ?string $name = null,
        public ?string $company = null,
        public ?string $vatId = null,
        public ?bool $vatValidated = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {
        if (!in_array($type, [self::PERSON, self::COMPANY], true)) {
            throw new \InvalidArgumentException('A customer type is person or company.');
        }
    }

    /** @return array<string, string|bool|null> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'company' => $this->company,
            'vat_id' => $this->vatId,
            'vat_validated' => $this->vatValidated,
            'email' => $this->email,
            'phone' => $this->phone,
        ];
    }
}
