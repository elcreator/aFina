<?php

namespace Elcreator\aFina\Finance;

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityEntity;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\KernelCapabilities;
use Elcreator\aFina\Capabilities\TransactionType;

/** What Finance does for every payment provider. What one provider can do is for its own package to declare. */
final class FinanceCapabilities
{
    /** Not a connection: the id of Finance's own declaration. */
    public const PROVIDER = 'afina_finance';

    private const TESTED_ON = '2026-12-19';

    public static function declaration(): CapabilityDeclaration
    {
        $test = static fn (string $source, string $test): CapabilityEvidence => new CapabilityEvidence($source, $test, KernelCapabilities::TESTED_VERSIONS, self::TESTED_ON);
        $provider = 'Shown with a simulated payment provider. Each provider package declares what its service does.';

        return new CapabilityDeclaration(self::PROVIDER, 'elcreator/afina', 1, [
            new Capability(CapabilityEntity::PAYMENT, TransactionType::SALE, CapabilityLevel::AUTOMATED,
                evidence: $test('docs/finance.md#webhook-receipts', 'tests/Unit/FinanceWebhookTest.php::records one capture and one PaymentCaptured for repeated and out-of-order notifications'),
                effectiveFrom: self::TESTED_ON, limits: ['Records the payment and publishes it once. It posts nothing to any books.', $provider]),
            new Capability(CapabilityEntity::PAYMENT, TransactionType::SUBSCRIPTION, CapabilityLevel::AUTOMATED,
                evidence: $test('docs/finance.md#recurring-payments', 'tests/Unit/FinanceSubscriptionsTest.php::opens one payment per paid invoice, publishes SubscriptionInvoicePaid and holds PaymentCaptured until allocated'),
                effectiveFrom: self::TESTED_ON, limits: ['The payment is published once it is allocated to an order.', $provider]),
            new Capability(CapabilityEntity::PAYMENT, TransactionType::REFUND, CapabilityLevel::ASSISTED,
                evidence: $test('docs/finance.md#refunds', 'tests/Unit/FinanceRefundsTest.php::refunds a whole capture once: one refund row in the journal, refunded_minor and one PaymentRefunded'),
                effectiveFrom: self::TESTED_ON, limits: [$provider],
                manualRoute: 'A manager makes or approves the refund. Where the provider takes none from aFina, refund in its dashboard.'),
            new Capability(CapabilityEntity::SETTLEMENT, TransactionType::PAYOUT, CapabilityLevel::UNVERIFIED,
                limits: ['Fees a provider reports are kept with the payment. Payouts are not matched to the bank.'],
                manualRoute: 'Reconcile payouts with the reports of the payment provider.'),
        ]);
    }
}
