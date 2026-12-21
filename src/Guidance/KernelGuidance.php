<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Capabilities\KernelRequirements as Law;
use Elcreator\aFina\Guidance\GuidanceStatement as Says;

/**
 * The guidance aFina ships: when an invoice is made out and how a refund is corrected, for a VAT payer in Slovakia and
 * in the Czech Republic. No accountant or tax adviser has reviewed it, and the empty reviewer of every record says so.
 * Change it only as docs/guidance.md describes.
 */
final class KernelGuidance
{
    public const PACKAGE = 'afina';

    /** When the sources have to be read again. A choice of aFina, no legal deadline. */
    private const REVIEW_BY = '2027-06-30';
    private const T = 'aFina::guidance_records.';

    /** @return list<GuidanceRecord> */
    public static function records(): array
    {
        return [
            self::invoice('SK', 1, '2026-01-01', '2026-12-31', [
                Says::law(Law::slovakInvoiceDuty(), self::T . 'sk_invoice_who'),
                Says::law(Law::slovakInvoicePeriod(), self::T . 'sk_invoice_15_days'),
            ]),
            self::invoice('SK', 2, '2027-01-01', '2030-06-30', [
                Says::law(Law::slovakInvoiceDuty(), self::T . 'sk_invoice_who'),
                Says::law(Law::slovakInvoicePeriod(), self::T . 'sk_invoice_15_days'),
                Says::law(Law::slovakEInvoicePeriod(), self::T . 'sk_e_invoice_15_days'),
            ], ['limit_sk_e_invoice']),
            self::invoice('SK', 3, '2030-07-01', null, [
                Says::law(Law::slovakInvoiceDuty(), self::T . 'sk_invoice_who'),
                Says::law(Law::slovakInvoicePeriodFrom2030(), self::T . 'sk_invoice_10_days'),
            ], ['limit_sk_2030']),
            self::correction('SK', 1, '2026-01-01', '2026-12-31', 'correction_example_month', [
                Says::law(Law::slovakCorrection(), self::T . 'sk_correction_when'),
                Says::law(Law::slovakCorrectionPeriod(), self::T . 'sk_correction_15_days'),
            ]),
            self::correction('SK', 2, '2027-01-01', '2030-06-30', 'correction_example_month', [
                Says::law(Law::slovakCorrection(), self::T . 'sk_correction_when'),
                Says::law(Law::slovakCorrectionPeriod(), self::T . 'sk_correction_15_days'),
                Says::law(Law::slovakECorrectionPeriod(), self::T . 'sk_e_correction_15_days'),
            ], ['limit_sk_e_invoice', 'limit_sk_correction_2026']),
            self::correction('SK', 3, '2030-07-01', null, 'correction_example_day', [
                Says::law(Law::slovakCorrection(), self::T . 'sk_correction_when'),
                Says::law(Law::slovakCorrectionPeriodFrom2030(), self::T . 'sk_correction_10_days'),
            ], ['limit_sk_2030', 'limit_sk_correction_2030']),
            self::invoice('CZ', 1, '2026-01-01', null, [
                Says::law(Law::czechDocumentDuty(), self::T . 'cz_invoice_who'),
                Says::law(Law::czechDocumentPeriod(), self::T . 'cz_invoice_15_days'),
                Says::law(Law::czechSupplyDay(), self::T . 'cz_supply_day'),
            ]),
            self::correction('CZ', 1, '2026-01-01', null, 'correction_example_day', [
                Says::law(Law::czechCorrection(), self::T . 'cz_correction_when'),
                Says::law(Law::czechCorrectionPeriod(), self::T . 'cz_correction_15_days'),
            ]),
        ];
    }

    /**
     * @param list<GuidanceStatement> $law
     * @param list<string> $limits
     */
    private static function invoice(string $jurisdiction, int $version, string $from, ?string $until, array $law, array $limits = []): GuidanceRecord
    {
        return self::record($jurisdiction, 'invoice_date', 'invoice/sale', $version, $from, $until, 'invoice',
            [...$law, Says::product(self::T . 'invoice_product'), Says::example(self::T . 'invoice_example')],
            ['limit_advance', 'limit_sales', ...$limits]);
    }

    /**
     * @param list<GuidanceStatement> $law
     * @param list<string> $limits
     */
    private static function correction(string $jurisdiction, int $version, string $from, ?string $until, string $example, array $law, array $limits = []): GuidanceRecord
    {
        return self::record($jurisdiction, 'refund_correction', 'adjustment/refund', $version, $from, $until, 'correction',
            [...$law, Says::product(self::T . 'correction_product'), Says::example(self::T . $example)],
            ['limit_correction_advance', 'limit_correction_cases', ...$limits]);
    }

    /**
     * @param list<GuidanceStatement> $statements
     * @param list<string> $limits
     */
    private static function record(string $jurisdiction, string $name, string $topic, int $version, string $from, ?string $until, string $texts, array $statements, array $limits): GuidanceRecord
    {
        return new GuidanceRecord(self::PACKAGE . '.' . strtolower($jurisdiction) . "_vat_payer.{$name}", $version, GuidanceTopic::parse($topic), $jurisdiction, 'vat_payer',
            self::T . $texts . '_title', self::T . $texts . '_question', $statements, array_map(static fn (string $l) => self::T . $l, $limits), $from, self::REVIEW_BY, $until);
    }
}
