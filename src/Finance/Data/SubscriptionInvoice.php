<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\ServicePeriods\ServicePeriod;

/**
 * The subscription invoice a provider fact settles (ProviderFact::$invoice). A CAPTURE that carries one opens
 * its own payment (one per invoice), so every paid period can be allocated to an order of its own and refunded
 * alone; a FAILURE that carries one reports a failed attempt without touching any payment.
 */
final readonly class SubscriptionInvoice
{
    /**
     * @param string $invoiceRef the provider's invoice id, at most 128 bytes
     * @param string $subscriptionRef the provider's subscription id, at most 128 bytes
     * @param string $billingReason create (first period), cycle (renewal), update (price change top-up) or other
     * @param int $attempt for a failure: the provider's attempt number, from 1
     * @param string|null $localRef the subscriber reference the site passed at checkout, echoed back
     * @param list<ServicePeriod>|null $servicePeriods the service intervals of the invoice lines as the provider states them, credits
     *        of a plan change included; null when it told nothing. `periodStart` and `periodEnd` stay the billing period
     */
    public function __construct(
        public string $invoiceRef,
        public string $subscriptionRef,
        public string $billingReason = 'cycle',
        public ?string $periodStart = null,
        public ?string $periodEnd = null,
        public string $planRef = '',
        public string $priceRef = '',
        public ?string $localRef = null,
        public int $attempt = 1,
        public ?string $nextAttemptAt = null,
        public ?array $servicePeriods = null,
    ) {
        try {
            ServicePeriod::assertList($servicePeriods);
        } catch (\InvalidArgumentException $e) {
            throw new FinanceException($e->getMessage());
        }

        foreach ([$invoiceRef, $subscriptionRef] as $ref) {
            if ($ref === '' || strlen($ref) > SubscriptionContract::MAX_REF) {
                throw new FinanceException('Invoice and subscription ids are 1 to ' . SubscriptionContract::MAX_REF . ' bytes.');
            }
        }

        if (!in_array($billingReason, SubscriptionContract::BILLING_REASONS, true)) {
            throw new FinanceException('A billing reason is one of ' . implode(', ', SubscriptionContract::BILLING_REASONS) . '.');
        }

        foreach ([$periodStart, $periodEnd, $nextAttemptAt] as $time) {
            if ($time !== null && Timestamp::parse($time) === null) {
                throw new FinanceException('Invoice times are RFC 3339 UTC with milliseconds.');
            }
        }

        if (strlen($planRef) > 191 || strlen($priceRef) > 191 || ($localRef !== null && ($localRef === '' || strlen($localRef) > 191))) {
            throw new FinanceException('Plan, price and local references are at most 191 bytes.');
        }

        if ($attempt < 1) {
            throw new FinanceException('An invoice attempt counts from 1.');
        }
    }
}
