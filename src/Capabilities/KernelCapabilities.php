<?php

namespace Elcreator\aFina\Capabilities;

/**
 * What the kernel itself does, without any connector. Finance declares its own lines, a connector those of
 * its service. docs/accounting-capabilities.md shows them; a test keeps it in step.
 */
final class KernelCapabilities
{
    /** Not a connection: the id of the kernel's own declaration. */
    public const PROVIDER = 'afina';

    public const TESTED_VERSIONS = ['aFina after 0.1.80', 'Evolution CMS 3.5.12', 'PHP 8.3', 'SQLite'];
    private const TESTED_ON = '2026-12-19';
    private const DOCUMENTS = 'docs/legal-documents.md#legal-documents';

    public static function declaration(): CapabilityDeclaration
    {
        $test = static fn (string $test, string $source = self::DOCUMENTS): CapabilityEvidence => new CapabilityEvidence($source, $test, self::TESTED_VERSIONS, self::TESTED_ON);
        $unverified = static fn (CapabilityArea $area, TransactionType $type, string $limit, string $route): Capability => new Capability(
            $area, $type, CapabilityLevel::UNVERIFIED, limits: [$limit], manualRoute: $route);
        $retention = static fn (string $jurisdiction, CapabilityEvidence $evidence, array $limits): Capability => new Capability(
            CapabilityArea::RETENTION, TransactionType::ANY, CapabilityLevel::ASSISTED, $jurisdiction,
            evidence: $evidence, effectiveFrom: self::TESTED_ON, limits: $limits,
            manualRoute: 'Check the period with your accountant and set documents.retention. Keep the documents of other systems there.');
        $related = new CapabilityEvidence(self::DOCUMENTS, 'tests/Unit/DocumentRegistryTest.php::counts retention from the year a document relates to, not from the year of issue',
            self::TESTED_VERSIONS, '2026-12-29');
        $end = 'aFina records the last day and deletes no document. It counts from the year of the supply, tax point or service period the package reported, else from the year of issue. Check it when the package reported none of them.';

        return new CapabilityDeclaration(self::PROVIDER, 'elcreator/afina', 3, [
            new Capability(CapabilityArea::INVOICE, TransactionType::SALE, CapabilityLevel::EXTERNAL_ONLY,
                evidence: $test('tests/Unit/DocumentRegistryTest.php::refuses other content for an issued document and changes nothing'), effectiveFrom: self::TESTED_ON,
                limits: ['aFina keeps what the issuing service reported. It builds, numbers and validates no invoice.'],
                manualRoute: 'Connect a package that issues invoices, or issue them in your accounting service.'),
            $unverified(CapabilityArea::INVOICE, TransactionType::ADVANCE, 'No test covers the documents of an advance.', 'Issue and settle advance documents in your accounting service.'),
            $unverified(CapabilityArea::RECEIPT, TransactionType::SALE, 'A fiscal receipt can be recorded like an invoice; no test covers it.', 'Issue receipts with your cash register or fiscal service.'),
            new Capability(CapabilityArea::E_INVOICE, TransactionType::SALE, CapabilityLevel::EXTERNAL_ONLY,
                evidence: $test('tests/Unit/DocumentRegistryTest.php::walks an efaktura.sk invoice from issue through Peppol to delivery, rejection or a missing registration'),
                effectiveFrom: self::TESTED_ON,
                limits: ['aFina keeps the statuses a package reports. It sends nothing to Peppol or a tax authority, and the reports of the test are simulated.'],
                manualRoute: 'Connect a package that sends e-invoices, or send them from your accounting service.'),
            $unverified(CapabilityArea::TAX, TransactionType::SALE, 'aFina decides no tax treatment. It keeps the totals it is given.', 'Let your accountant decide the treatment and set it in the accounting service or its package.'),
            new Capability(CapabilityArea::ADJUSTMENT, TransactionType::CORRECTION, CapabilityLevel::EXTERNAL_ONLY,
                evidence: $test('tests/Unit/DocumentRegistryTest.php::records a credit note as a new document linked to the invoice it corrects, and cancels the invoice only when told'),
                effectiveFrom: self::TESTED_ON,
                limits: ['aFina links a reported correction to its original. It issues none.'],
                manualRoute: 'Issue the correction in the service that issued the document.'),
            new Capability(CapabilityArea::ADJUSTMENT, TransactionType::CANCELLATION, CapabilityLevel::EXTERNAL_ONLY,
                evidence: new CapabilityEvidence('docs/legal-documents.md#after-issue',
                    'tests/Unit/DocumentObservationsTest.php::keeps the issued invoice through an external edit, another file, a void and a deletion, each recorded beside it',
                    self::TESTED_VERSIONS, '2026-12-20'),
                effectiveFrom: '2026-12-20',
                limits: ['aFina keeps what was issued and records a void, an edit or a deletion that a package reports. It reads no service itself and voids nothing; the reports of the test are simulated.'],
                manualRoute: 'Void the document in the service that issued it, and check there what became of it.'),
            $unverified(CapabilityArea::ADJUSTMENT, TransactionType::REFUND, 'A refund by itself corrects no document in aFina.', 'Check in the accounting service that the refund has its credit note.'),
            $unverified(CapabilityArea::FX, TransactionType::ANY, 'A document keeps the exchange rate its issuer supplied. aFina values nothing.', 'Let your accountant post exchange differences.'),
            new Capability(CapabilityArea::SERVICE_PERIOD, TransactionType::SUBSCRIPTION, CapabilityLevel::ASSISTED,
                evidence: $test('tests/Unit/ServicePeriodsTest.php::exports an annual plan across the year end with its upgrade, cancellation and credit, and spreads nothing', 'docs/service-periods.md#export-for-the-accountant'),
                effectiveFrom: self::TESTED_ON,
                limits: ['aFina keeps and exports the service periods a package records. It spreads no amount over accounting periods, and no test shows a service period arriving in an accounting service.',
                    'An empty export means that no package recorded anything.'],
                manualRoute: 'Export the service periods and let your accountant enter them in the books. Enter those that no package recorded on the invoice or in the books.'),
            $unverified(CapabilityArea::VOUCHER, TransactionType::ANY, 'aFina does not classify vouchers.', 'Let your accountant decide how each kind of voucher is treated.'),
            $retention('', $test('tests/Unit/DocumentRegistryTest.php::computes the end of retention from the legal dates in the issuer zone, never from UTC'),
                ['Without a setting for the country a document has no end date. aFina deletes no document.']),
            $retention('SK', $related, [$end]),
            $retention('CZ', $related, [$end]),
            new Capability(CapabilityArea::DEADLINE, TransactionType::ANY, CapabilityLevel::ASSISTED,
                evidence: $test('tests/Unit/DocumentDeadlinesTest.php::warns once within the warning time and marks the deadline missed once its last day ended in its own zone', 'docs/legal-documents.md#deadlines'),
                effectiveFrom: self::TESTED_ON,
                limits: ['aFina watches the deadlines packages record. It computes none and does not say that a date is legally right.'],
                manualRoute: 'Act on the warning, and keep a calendar for every duty no package records.'),
            $unverified(CapabilityArea::READ_BACK, TransactionType::ANY, 'Reading back and comparing is up to each connector.', 'Compare the accounting service with the shop regularly.'),
        ], KernelRequirements::all());
    }
}
