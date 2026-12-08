<?php

namespace Elcreator\aFina\Commerce;

/** The buyer as the order stored them. Personal data. Null: the source did not store it. */
final readonly class OrderCustomer
{
    public const PERSON = 'person';
    public const COMPANY = 'company';

    /** Keys added in K44; see OrderSnapshot::priorFingerprints(). */
    public const K44_KEYS = ['company_id', 'tax_id'];

    /**
     * @param string $type company when a company name, a company id or a VAT id is present, else person: a hint,
     *        never proof of VAT status, of a business purchase or of e-invoice duty (a sole trader is a person)
     * @param string|null $vatId the VAT id (IČ DPH, NIP-VAT, EU VAT), as identifier() and vatIdentifier() write it
     * @param bool|null $vatValidated a flag the site stored; aFina never validates a VAT id
     * @param string|null $companyId the registration number (IČO, NIP or REGON, ЄДРПОУ, SIREN); never validated
     * @param string|null $taxId the tax number that is not the VAT id (DIČ); never validated
     */
    public function __construct(
        public string $type,
        public ?string $name = null,
        public ?string $company = null,
        public ?string $vatId = null,
        public ?bool $vatValidated = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $companyId = null,
        public ?string $taxId = null,
    ) {
        if (!in_array($type, [self::PERSON, self::COMPANY], true)) {
            throw new \InvalidArgumentException('A customer type is person or company.');
        }
    }

    /** A company id or tax id as snapshots carry it: no whitespace anywhere; null when nothing is left. */
    public static function identifier(?string $value): ?string
    {
        $value = $value === null ? '' : (string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', '', $value);

        return $value === '' ? null : $value;
    }

    /** A VAT id as snapshots carry it: identifier() with a leading two-letter country prefix in upper case. */
    public static function vatIdentifier(?string $value): ?string
    {
        $value = self::identifier($value);

        return $value !== null && preg_match('/\A[A-Za-z]{2}/', $value) === 1 ? strtoupper(substr($value, 0, 2)) . substr($value, 2) : $value;
    }

    /** @return array<string, string|bool|null> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'company' => $this->company,
            'company_id' => $this->companyId,
            'tax_id' => $this->taxId,
            'vat_id' => $this->vatId,
            'vat_validated' => $this->vatValidated,
            'email' => $this->email,
            'phone' => $this->phone,
        ];
    }
}
