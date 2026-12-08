<?php

namespace Elcreator\aFina\Documents;

/**
 * The recipient as the issued document names them, each identifier apart: they are not interchangeable
 * (the Slovak DIČ routes an eFaktúra, the IČO does not). Personal data for a sole trader: shown only with
 * afina_documents_view, never to agents, and blanked on this copy by an erasure (the original file keeps it).
 */
final readonly class DocumentRecipient
{
    /**
     * @param string|null $country ISO 3166-1 alpha-2
     * @param string|null $companyId registration number (IČO, NIP or REGON, ЄДРПОУ, SIREN)
     * @param string|null $taxId tax number that is not the VAT id (DIČ)
     * @param string|null $vatId VAT id (IČ DPH)
     * @param string|null $peppolScheme Peppol participant identifier scheme, such as 0245 or 9950
     * @param string|null $peppolId Peppol participant identifier value
     */
    public function __construct(
        public ?string $name = null,
        public ?string $country = null,
        public ?string $companyId = null,
        public ?string $taxId = null,
        public ?string $vatId = null,
        public ?string $peppolScheme = null,
        public ?string $peppolId = null,
    ) {
        if ($country !== null && preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            throw new \InvalidArgumentException('A recipient country is an ISO 3166-1 alpha-2 code in upper case.');
        }

        if (($peppolScheme === null) !== ($peppolId === null) || ($peppolScheme !== null && preg_match('/^[0-9A-Za-z._-]{1,16}$/D', $peppolScheme) !== 1)) {
            throw new \InvalidArgumentException('A Peppol participant is a scheme (such as 0245) and a value, given together.');
        }

        foreach (['name' => $name, 'companyId' => $companyId, 'taxId' => $taxId, 'vatId' => $vatId, 'peppolId' => $peppolId] as $field => $value) {
            if ($value !== null && ($value === '' || mb_strlen($value) > 191)) {
                throw new \InvalidArgumentException("A recipient {$field} is 1 to 191 characters.");
            }
        }
    }

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        return ['name' => $this->name, 'country' => $this->country, 'company_id' => $this->companyId, 'tax_id' => $this->taxId,
            'vat_id' => $this->vatId, 'peppol_scheme' => $this->peppolScheme, 'peppol_id' => $this->peppolId];
    }

    /** @param array<string, ?string> $data */
    public static function fromArray(array $data): self
    {
        return new self($data['name'] ?? null, $data['country'] ?? null, $data['company_id'] ?? null, $data['tax_id'] ?? null,
            $data['vat_id'] ?? null, $data['peppol_scheme'] ?? null, $data['peppol_id'] ?? null);
    }
}
