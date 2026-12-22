<?php

namespace Elcreator\aFina\Capabilities;

/**
 * The provisions aFina has read, each with its entry in docs/legal-basis.md. The capability declaration lists them and
 * Guidance\KernelGuidance names them as sources. Released guidance keeps the text it was written from: when a provision
 * changes, add another entry beside this one.
 */
final class KernelRequirements
{
    private const SK_2026 = ['text in force on 2026-01-01; the text from 2027-01-01 reads the same', 'https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html'];
    private const SK_2026_TO_2030 = ['text in force on 2026-01-01; the texts from 2027-01-01 and 2030-07-01 read the same', 'https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html'];
    private const SK_INVOICES = ['text in force on 2026-01-01; the text from 2027-01-01 reads the same, the one from 2030-07-01 adds an exception for the form of some invoices', 'https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html'];
    private const SK_2027 = ['text in force on 2027-01-01', 'https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html'];
    private const SK_2030 = ['text in force on 2030-07-01, as published on 2026-12-19', 'https://static.slov-lex.sk/static/SK/ZZ/2004/222/20300701.print.html'];
    private const CZ = ['text in force on 2026-01-01; the text from 2027-01-01 reads the same', 'https://e-sbirka.gov.cz/sb/2004/235/2026-01-01'];
    private const READ = '2026-12-19';
    private const SK_AUTHORITY = 'Slov-Lex, legal portal of the Ministry of Justice of the Slovak Republic';
    private const CZ_AUTHORITY = 'e-Sbírka, legal portal of the Ministry of the Interior of the Czech Republic';

    /** @return list<StatutoryRequirement> */
    public static function all(): array
    {
        return [
            self::slovakRetention(), self::slovakInvoiceDuty(), self::slovakInvoicePeriod(), self::slovakInvoicePeriodFrom2030(),
            self::slovakEInvoicePeriod(), self::slovakCorrection(), self::slovakCorrectionPeriod(), self::slovakCorrectionPeriodFrom2030(),
            self::slovakECorrectionPeriod(), self::czechRetention(), self::czechDocumentDuty(), self::czechDocumentPeriod(),
            self::czechSupplyDay(), self::czechCorrection(), self::czechCorrectionPeriod(),
        ];
    }

    public static function slovakRetention(): StatutoryRequirement
    {
        return new StatutoryRequirement('LB-SK-VAT-76', CapabilityArea::RETENTION, 'SK',
            'A VAT payer keeps copies of issued invoices for ten years following the year they relate to.',
            '222/2004 Z. z. § 76 ods. 1 písm. a)', self::SK_2026[0], self::SK_2026[1], self::READ, entity: 'vat_payer', language: 'sk', authority: self::SK_AUTHORITY);
    }

    public static function slovakInvoiceDuty(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-72', CapabilityArea::INVOICE, 'A VAT payer makes out an invoice for a domestic supply to another taxable person or to a legal person.',
            '§ 72 ods. 1 písm. a)', self::SK_INVOICES, '2026-01-01');
    }

    public static function slovakInvoicePeriod(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-73-1A', CapabilityArea::INVOICE, 'The invoice is made out within 15 days from the day of supply.',
            '§ 73 ods. 1 písm. a)', self::SK_2026, '2026-01-01', '2030-06-30');
    }

    public static function slovakInvoicePeriodFrom2030(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-73-1A-2030', CapabilityArea::INVOICE, 'The invoice is made out within ten days from the day of supply.',
            '§ 73 ods. 1 písm. a)', self::SK_2030, '2030-07-01');
    }

    public static function slovakEInvoicePeriod(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-85O-6', CapabilityArea::INVOICE, 'A mandatory e-invoice is made out within 15 days from the day of supply.',
            '§ 85o ods. 6 písm. a)', self::SK_2027, '2027-01-01', '2030-06-30');
    }

    public static function slovakCorrection(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-25-1', CapabilityArea::ADJUSTMENT, 'The tax base is corrected when a supply is cancelled, goods are returned or the price changes.',
            '§ 25 ods. 1', self::SK_2026_TO_2030, '2026-01-01');
    }

    public static function slovakCorrectionPeriod(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-73-1E', CapabilityArea::ADJUSTMENT, 'The corrective invoice is made out within 15 days from the end of the month of the event that decides the correction.',
            '§ 73 ods. 1 písm. e)', self::SK_2026, '2026-01-01', '2030-06-30');
    }

    public static function slovakCorrectionPeriodFrom2030(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-73-1E-2030', CapabilityArea::ADJUSTMENT, 'The corrective invoice is made out within ten days from the day of the event that decides the correction.',
            '§ 73 ods. 1 písm. e)', self::SK_2030, '2030-07-01');
    }

    public static function slovakECorrectionPeriod(): StatutoryRequirement
    {
        return self::slovak('LB-SK-VAT-85O-6', CapabilityArea::ADJUSTMENT, 'The correction of a mandatory e-invoice is made out within 15 days from the end of the month of the event that decides it.',
            '§ 85o ods. 6 písm. c)', self::SK_2027, '2027-01-01', '2030-06-30');
    }

    public static function czechRetention(): StatutoryRequirement
    {
        return new StatutoryRequirement('LB-CZ-VAT-35', CapabilityArea::RETENTION, 'CZ',
            'Tax documents are kept for 10 years from the end of the tax period in which the supply took place.',
            '235/2004 Sb. § 35 odst. 2', self::CZ[0], self::CZ[1], self::READ, language: 'cs', authority: self::CZ_AUTHORITY);
    }

    public static function czechDocumentDuty(): StatutoryRequirement
    {
        return self::czech('LB-CZ-VAT-28-1', CapabilityArea::INVOICE, 'A VAT payer makes out a tax document for a supply to a taxable person or to a legal person.', '§ 28 odst. 1 písm. a)');
    }

    public static function czechDocumentPeriod(): StatutoryRequirement
    {
        return self::czech('LB-CZ-VAT-28-8', CapabilityArea::INVOICE, 'The tax document is made out within 15 days from the day on which the duty to declare the tax or the supply arose.', '§ 28 odst. 8');
    }

    public static function czechSupplyDay(): StatutoryRequirement
    {
        return self::czech('LB-CZ-VAT-21', CapabilityArea::INVOICE, 'The duty to declare the tax arises on the day of supply, with a day of its own for goods and for services.', '§ 20a odst. 1, § 21 odst. 1 písm. a) and odst. 3');
    }

    public static function czechCorrection(): StatutoryRequirement
    {
        return self::czech('LB-CZ-VAT-42', CapabilityArea::ADJUSTMENT, 'A VAT payer corrects the tax base when something that changes it happens after the supply.', '§ 42 odst. 1 písm. a)');
    }

    public static function czechCorrectionPeriod(): StatutoryRequirement
    {
        return self::czech('LB-CZ-VAT-42-5', CapabilityArea::ADJUSTMENT, 'The corrective tax document is made out within 15 days from the day of the facts that decide the correction.', '§ 42 odst. 3 písm. a), odst. 4 and odst. 5');
    }

    /** @param array{string, string} $text the version read and its address */
    private static function slovak(string $id, CapabilityArea $area, string $summary, string $section, array $text, string $from, ?string $until = null): StatutoryRequirement
    {
        return new StatutoryRequirement($id, $area, 'SK', $summary, "222/2004 Z. z. {$section}", $text[0], $text[1], self::READ,
            self::transaction($area), 'vat_payer', $from, $until, 'sk', self::SK_AUTHORITY);
    }

    private static function czech(string $id, CapabilityArea $area, string $summary, string $section): StatutoryRequirement
    {
        return new StatutoryRequirement($id, $area, 'CZ', $summary, "235/2004 Sb. {$section}", self::CZ[0], self::CZ[1], self::READ,
            self::transaction($area), 'vat_payer', '2026-01-01', null, 'cs', self::CZ_AUTHORITY);
    }

    /** An invoice entry is about the supply: a payment before it has provisions of its own, which are not listed here. */
    private static function transaction(CapabilityArea $area): TransactionType
    {
        return $area === CapabilityArea::INVOICE ? TransactionType::SALE : TransactionType::ANY;
    }
}
