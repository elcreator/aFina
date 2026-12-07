<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Payments\PaymentStatus;

/**
 * Builds the PaymentFailed envelope: an opened payment failed for good and no money moved.
 * Minimised by construction: payment, order link, amount and a reason code, but no execution
 * context, provider account or customer data. `status` is always `failed`; `outcome` is the fact
 * kind (failure, expired or canceled).
 */
final class PaymentFailed
{
    public const TYPE = 'PaymentFailed';

    /** @param object $payment afina_payments row */
    public static function event(object $payment, ProviderFact $fact, string $reason, ExecutionContext $context, string $eventId, string $recordedAt): IntegrationEvent
    {
        return new IntegrationEvent(
            $eventId,
            self::TYPE,
            1,
            PaymentCaptured::SOURCE,
            PaymentCaptured::ENTITY,
            $payment->uuid,
            $payment->connection_id === '' ? null : $payment->connection_id,
            $fact->occurredAt,
            $recordedAt,
            $context->correlationId,
            $context->causationId,
            [
                'payment_id' => $payment->uuid,
                'status' => PaymentStatus::FAILED,
                'outcome' => $fact->kind->value,
                'reason' => $reason,
                'provider' => $payment->provider,
                'provider_ref' => $fact->providerFactId,
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => $payment->currency,
                'failed_at' => $fact->occurredAt,
                'ledger_kind' => $payment->ledger_kind,
                'method_code' => $fact->methodCode !== '' ? $fact->methodCode : $payment->method_code,
                'environment' => $context->environment,
                'allocations' => $payment->order_local_id === '' ? [] : [[
                    'commerce_source' => $payment->commerce_source,
                    'order_local_id' => $payment->order_local_id,
                ]],
            ],
        );
    }
}
