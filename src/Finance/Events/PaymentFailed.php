<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Payments\PaymentAllocation;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Payments\PaymentStatus;

/**
 * Builds the PaymentFailed envelope: an opened payment failed for good and no money moved.
 * Minimised by construction: payment, order link, amount and a reason code, but no execution
 * context, provider account or customer data. `status` is always `failed`; `outcome` is the fact
 * kind (failure, expired or canceled), or `rejected` when the provider refused the create itself
 * (no provider reference then).
 */
final class PaymentFailed
{
    public const TYPE = 'PaymentFailed';

    /** Outcome of a payment the provider refused to create. */
    public const REJECTED = 'rejected';

    /** @param object $payment afina_payments row */
    public static function event(object $payment, ProviderFact $fact, string $reason, ExecutionContext $context, string $eventId, string $recordedAt): IntegrationEvent
    {
        return self::build($payment, $fact->kind->value, $reason, $fact->providerFactId, $fact->occurredAt,
            $fact->methodCode !== '' ? $fact->methodCode : $payment->method_code, $context, $eventId, $recordedAt, $fact->fees);
    }

    /**
     * A create the provider refused, failed at $recordedAt; or, with outcome `canceled`, one that by its proof never arrived.
     *
     * @param object $payment afina_payments row
     */
    public static function rejected(object $payment, string $reason, ExecutionContext $context, string $eventId, string $recordedAt,
        string $outcome = self::REJECTED): IntegrationEvent
    {
        return self::build($payment, $outcome, $reason, null, $recordedAt, $payment->method_code, $context, $eventId, $recordedAt);
    }

    /** @param list<PaymentFee> $fees */
    private static function build(object $payment, string $outcome, string $reason, ?string $providerRef, string $failedAt, string $methodCode,
        ExecutionContext $context, string $eventId, string $recordedAt, array $fees = []): IntegrationEvent
    {
        $fact = new PaymentFact(
            self::TYPE,
            (int) $payment->amount_minor,
            $payment->currency,
            $payment->ledger_kind,
            $payment->provider,
            $providerRef,
            $context->environment,
            // Like captures: an order without a commerce source is kept in extras, not allocated.
            $payment->order_local_id === '' || $payment->commerce_source === '' ? [] : [new PaymentAllocation($payment->commerce_source, $payment->order_local_id)],
            $fees,
            $methodCode,
            extras: PaymentCaptured::orderExtras($payment),
            details: [
                'payment_id' => $payment->uuid,
                'status' => PaymentStatus::FAILED,
                'outcome' => $outcome,
                'reason' => $reason,
                'failed_at' => $failedAt,
            ],
        );

        return PaymentEvents::event($fact, PaymentCaptured::SOURCE, $payment->uuid, $failedAt, $payment->connection_id === '' ? null : $payment->connection_id,
            $eventId, $recordedAt, $context->correlationId, $context->causationId, PaymentCaptured::ENTITY);
    }
}
