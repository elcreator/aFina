<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;

/**
 * One immutable fact a provider proved. Persistence and publication happen in
 * Finance services, never in the provider.
 */
final readonly class ProviderFact
{
    public const REASON = '/^[a-z0-9][a-z0-9_.-]{0,63}$/D';

    /**
     * @param string $providerFactId stable remote identity of the money movement (e.g. the charge id),
     *        shared by every notification that reports it
     * @param string|null $paymentRef the Finance payment uuid echoed back from create() metadata
     * @param string $occurredAt provider time, RFC 3339 UTC with milliseconds
     * @param array<string, scalar|null> $evidence normalized, without secrets or card data
     * @param string $reason for a failure kind: a machine code such as `insufficient_funds` (lowercase, at most
     *        64 bytes), never provider message text; empty uses the kind's default
     * @param string|null $refundRef for a refund kind (REFUND, REFUND_PENDING, REFUND_FAILED): the aFina refund uuid echoed
     *        back from refund() metadata; null for a refund made outside aFina (e.g. in the provider's dashboard)
     * @param string|null $captureRef for a refund kind: providerFactId of the capture it returns, when the provider names it
     * @param list<PaymentFee> $fees fees the provider reported for this money movement; empty when it reported none.
     *        They reach the event's `fees` and the journal row's metadata.
     * @param SubscriptionInvoice|null $invoice the subscription invoice a CAPTURE pays or a FAILURE failed to pay. Such a
     *        capture needs no payment opened through PaymentInitiator: it opens one payment per invoice itself
     *        (Subscriptions\SubscriptionInvoices). Such a failure touches no payment.
     */
    public function __construct(
        public FactKind $kind,
        public string $providerFactId,
        public string $remotePaymentId,
        public ?string $paymentRef,
        public ?Money $money,
        public string $occurredAt,
        public string $methodCode = '',
        public array $evidence = [],
        public string $reason = '',
        public ?string $refundRef = null,
        public ?string $captureRef = null,
        public array $fees = [],
        public ?SubscriptionInvoice $invoice = null,
    ) {
        if ($providerFactId === '' || strlen($providerFactId) > 191 || $remotePaymentId === '' || strlen($remotePaymentId) > 191) {
            throw new FinanceException('Provider fact and payment ids are 1 to 191 bytes.');
        }

        if (Timestamp::parse($occurredAt) === null) {
            throw new FinanceException('A provider fact time is RFC 3339 UTC with milliseconds.');
        }

        if (in_array($kind, [FactKind::CAPTURE, FactKind::REFUND, FactKind::REFUND_PENDING], true) && ($money === null || $money->amount_minor <= 0)) {
            throw new FinanceException('A capture or refund carries a positive amount.');
        }

        if (strlen((string) $refundRef) > 36 || strlen((string) $captureRef) > 191) {
            throw new FinanceException('A refund reference is at most 36 bytes and a capture reference at most 191.');
        }

        if ($reason !== '' && !preg_match(self::REASON, $reason)) {
            throw new FinanceException('A failure reason is a lowercase code of at most 64 bytes.');
        }

        if (strlen($methodCode) > 64) {
            throw new FinanceException('A method code is at most 64 bytes.');
        }

        if ($invoice !== null && !in_array($kind, [FactKind::CAPTURE, FactKind::FAILURE], true)) {
            throw new FinanceException('Only a capture or a failure settles a subscription invoice.');
        }

        if (!array_is_list($fees) || array_filter($fees, static fn ($fee) => !$fee instanceof PaymentFee) !== []) {
            throw new FinanceException('Provider fees are a list of PaymentFee.');
        }
    }
}
