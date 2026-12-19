<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Tax\TaxComponent;
use Elcreator\aFina\Tax\TaxMath;

/**
 * Totals of a document as the issuing system computed them; aFina computes no tax and keeps no lines.
 * Totals are not negative: a credit note is told by its kind. A tax component may be, for a discount or a correction
 * inside the document. `vatInTaxCurrency` and `exchangeRate`
 * are for a document in another currency than the one its VAT is reported in.
 */
final readonly class DocumentTotals
{
    public const RATE = '/^\d{1,3}(\.\d{1,4})?$/D';

    /**
     * @param Money $total the amount payable
     * @param Money|null $taxBase the taxable amount
     * @param Money|null $vat the VAT total
     * @param list<array{rate: string, base_minor: int, vat_minor: int, category?: string}> $vatBreakdown per rate (percent as a decimal string) and VAT category code
     * @param Money|null $vatInTaxCurrency the VAT total in the tax-reporting currency
     * @param array{rate: string, source: string, date: string, method?: string}|null $exchangeRate as the issuer applied it:
     *        units of the tax currency per unit of the document currency, its source (such as ECB), date and method
     * @param list<TaxComponent>|null $taxComponents the document's taxes, one per tax: what the VAT breakdown cannot tell, such as
     *        two taxes at 0 %, stacked or withheld ones; null when the issuer told nothing, empty when none applies
     * @param Money|null $gross the total with the added taxes, before anything withheld, advances and deductions
     * @param Money|null $withheld the taxes the customer keeps back
     * @param string|null $taxRounding TaxMath::LINE or DOCUMENT as the issuer rounds; null when not known
     */
    public function __construct(
        public Money $total,
        public ?Money $taxBase = null,
        public ?Money $vat = null,
        public array $vatBreakdown = [],
        public ?Money $vatInTaxCurrency = null,
        public ?array $exchangeRate = null,
        public ?array $taxComponents = null,
        public ?Money $gross = null,
        public ?Money $withheld = null,
        public ?string $taxRounding = null,
    ) {
        foreach ([$total, $taxBase, $vat, $vatInTaxCurrency, $gross, $withheld] as $money) {
            if ($money !== null && $money->amount_minor < 0) {
                throw new \InvalidArgumentException('Document totals are not negative; a credit note is told by its kind.');
            }
        }

        foreach ([$taxBase, $vat, $gross, $withheld] as $money) {
            if ($money !== null && $money->currency !== $total->currency) {
                throw new \InvalidArgumentException('The tax base, the VAT total, the gross and the withheld amount are in the document currency.');
            }
        }

        TaxComponent::assertList($taxComponents, $total->currency);

        if ($taxRounding !== null && !in_array($taxRounding, TaxMath::LEVELS, true)) {
            throw new \InvalidArgumentException('The tax rounding is line or document.');
        }

        foreach ($vatBreakdown as $line) {
            $ok = is_array($line) && is_string($line['rate'] ?? null) && preg_match(self::RATE, $line['rate']) === 1
                && is_int($line['base_minor'] ?? null) && $line['base_minor'] >= 0 && is_int($line['vat_minor'] ?? null) && $line['vat_minor'] >= 0
                && (!isset($line['category']) || (is_string($line['category']) && preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $line['category']) === 1))
                && array_diff(array_keys($line), ['rate', 'base_minor', 'vat_minor', 'category']) === [];

            if (!$ok) {
                throw new \InvalidArgumentException('A VAT breakdown line is {rate: "20", base_minor, vat_minor, category?} with amounts in the document currency.');
            }
        }

        if ($vatInTaxCurrency !== null && $vatInTaxCurrency->currency === $total->currency) {
            throw new \InvalidArgumentException('The VAT in the tax currency is for a document in another currency.');
        }

        if ($exchangeRate !== null) {
            $ok = is_string($exchangeRate['rate'] ?? null) && preg_match('/^\d{1,12}(\.\d{1,10})?$/D', $exchangeRate['rate']) === 1
                && is_string($exchangeRate['source'] ?? null) && $exchangeRate['source'] !== '' && mb_strlen($exchangeRate['source']) <= 64
                && DocumentDates::date($exchangeRate['date'] ?? null)
                && (!isset($exchangeRate['method']) || (is_string($exchangeRate['method']) && $exchangeRate['method'] !== '' && mb_strlen($exchangeRate['method']) <= 64))
                && array_diff(array_keys($exchangeRate), ['rate', 'source', 'date', 'method']) === [];

            if (!$ok) {
                throw new \InvalidArgumentException('An exchange rate is {rate: "25.21", source, date: Y-m-d, method?} as the issuer applied it.');
            }
        }
    }

    /** Whether the issuer gave any of the tax components, gross, withheld amount or rounding. */
    public function hasTaxDetail(): bool
    {
        return $this->taxComponents !== null || $this->gross !== null || $this->withheld !== null || $this->taxRounding !== null;
    }

    /** These totals with the tax detail of others (none: without any). */
    public function withTaxDetailOf(?self $other): self
    {
        return new self($this->total, $this->taxBase, $this->vat, $this->vatBreakdown, $this->vatInTaxCurrency, $this->exchangeRate,
            $other?->taxComponents, $other?->gross, $other?->withheld, $other?->taxRounding);
    }

    /**
     * The tax detail is there only when the issuer gave it, so totals without it keep their content hash.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total->toArray(),
            'tax_base' => $this->taxBase?->toArray(),
            'vat' => $this->vat?->toArray(),
            'vat_breakdown' => $this->vatBreakdown,
            'vat_in_tax_currency' => $this->vatInTaxCurrency?->toArray(),
            'exchange_rate' => $this->exchangeRate,
        ] + array_filter([
            'tax_components' => TaxComponent::arrays($this->taxComponents),
            'gross' => $this->gross?->toArray(),
            'withheld' => $this->withheld?->toArray(),
            'tax_rounding' => $this->taxRounding,
        ], static fn ($v) => $v !== null);
    }

    /** @param array<string, mixed> $data toArray() output */
    public static function fromArray(array $data): self
    {
        $money = static fn (mixed $m) => is_array($m) ? Money::fromArray($m) : null;

        return new self(Money::fromArray($data['total']), $money($data['tax_base'] ?? null), $money($data['vat'] ?? null),
            $data['vat_breakdown'] ?? [], $money($data['vat_in_tax_currency'] ?? null), $data['exchange_rate'] ?? null,
            isset($data['tax_components']) ? array_map(TaxComponent::fromArray(...), $data['tax_components']) : null,
            $money($data['gross'] ?? null), $money($data['withheld'] ?? null), $data['tax_rounding'] ?? null);
    }
}
