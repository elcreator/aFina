<?php

namespace Elcreator\aFina\Documents\Corrections;

use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Events\EventValidator;

/**
 * What a correction changes in one tax treatment (a VAT rate and category, as in the document's VAT breakdown), and
 * optionally in one line of the original. Amounts are signed minor units of the document currency: below zero lowers
 * what is owed (a credit), above zero raises it (a debit). A tax-only change moves amounts between treatments.
 */
final readonly class CorrectionLine
{
    /**
     * @param string|null $lineKey the original's line as the issuer names it; null when the correction names none
     * @param int|null $originalBaseMinor the named line's tax base as issued, when the issuer tells: aFina keeps no lines,
     *        so a line is checked only when its original amounts are known
     */
    public function __construct(
        public string $rate,
        public int $baseDeltaMinor,
        public int $vatDeltaMinor,
        public ?string $category = null,
        public ?string $lineKey = null,
        public ?int $originalBaseMinor = null,
        public ?int $originalVatMinor = null,
    ) {
        if (preg_match(DocumentTotals::RATE, $rate) !== 1) {
            throw new \InvalidArgumentException('A correction line names its VAT rate as a decimal string, such as "23".');
        }

        if ($category !== null && preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $category) !== 1) {
            throw new \InvalidArgumentException('A VAT category is a code of up to 16 letters, digits, _ or -.');
        }

        if ($lineKey !== null && !EventValidator::boundedString($lineKey, 1, 191)) {
            throw new \InvalidArgumentException('A line key has 1 to 191 characters.');
        }

        if (($originalBaseMinor !== null || $originalVatMinor !== null) && ($lineKey === null || $originalBaseMinor === null || $originalVatMinor === null
            || $originalBaseMinor < 0 || $originalVatMinor < 0)) {
            throw new \InvalidArgumentException('The original amounts of a line are both given, not negative, and need its line key.');
        }
    }

    /** The tax treatment, as the remaining amounts are kept. */
    public function treatment(): string
    {
        return self::treatmentOf($this->rate, $this->category);
    }

    public static function treatmentOf(string $rate, ?string $category): string
    {
        // "23" and "23.00" are one rate.
        $rate = str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate;

        return $rate . '|' . ($category ?? '');
    }

    /** @return array{line_key: string, rate: string, category: string, base_delta_minor: int, vat_delta_minor: int, original_base_minor: ?int, original_vat_minor: ?int} */
    public function toRow(): array
    {
        return [
            'line_key' => $this->lineKey ?? '', 'rate' => $this->rate, 'category' => $this->category ?? '',
            'base_delta_minor' => $this->baseDeltaMinor, 'vat_delta_minor' => $this->vatDeltaMinor,
            'original_base_minor' => $this->originalBaseMinor, 'original_vat_minor' => $this->originalVatMinor,
        ];
    }

    public static function fromRow(object $row): self
    {
        return new self((string) $row->rate, (int) $row->base_delta_minor, (int) $row->vat_delta_minor, $row->category === '' ? null : (string) $row->category,
            $row->line_key === '' ? null : (string) $row->line_key,
            $row->original_base_minor === null ? null : (int) $row->original_base_minor, $row->original_vat_minor === null ? null : (int) $row->original_vat_minor);
    }
}
