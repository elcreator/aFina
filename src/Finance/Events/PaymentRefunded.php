<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Data\ExecutionContext;

/**
 * Builds the canonical PaymentRefunded envelope (Finance spec section 11): money of a capture
 * went back to the payer. Same shape rules as PaymentCaptured, with `refunded_at` instead of
 * `captured_at`, the original capture as `parent_fact_id` and `parent_provider_ref`, and the
 * aFina refund row as `refund_id` (a refund made in the provider dashboard gets one too). `lines` is
 * empty: refunds are not allocated to order lines yet.
 */
final class PaymentRefunded
{
    public const TYPE = 'PaymentRefunded';

    /**
     * @param object $payment afina_payments row
     * @param object $transaction the refund row of afina_transactions just written, plus
     *        `parent_provider_ref`, `method_code`, `refund_id` and `reason`
     */
    public static function event(object $payment, object $transaction, ExecutionContext $context, string $eventId, string $refundedAt, string $recordedAt): IntegrationEvent
    {
        $allocations = [];

        if ($payment->order_local_id !== '') {
            $allocations[] = [
                'allocation_id' => PaymentCaptured::uuidFrom($transaction->fact_id . '/allocation/0'),
                'commerce_source' => $payment->commerce_source,
                'order_local_id' => $payment->order_local_id,
                'amount_minor' => (int) $transaction->amount_minor,
            ];
        }

        return new IntegrationEvent(
            $eventId,
            self::TYPE,
            1,
            PaymentCaptured::SOURCE,
            PaymentCaptured::ENTITY,
            $payment->uuid,
            $payment->connection_id === '' ? null : $payment->connection_id,
            $refundedAt,
            $recordedAt,
            $context->correlationId,
            $context->causationId,
            [
                'fact_id' => $transaction->fact_id,
                'parent_fact_id' => $transaction->parent_fact_id,
                'payment_id' => $payment->uuid,
                'transaction_id' => $transaction->uuid,
                'refund_id' => $transaction->refund_id,
                'provider' => $payment->provider,
                'provider_ref' => $transaction->provider_fact_id,
                'parent_provider_ref' => $transaction->parent_provider_ref,
                'provider_account' => $payment->account_key,
                'amount_minor' => (int) $transaction->amount_minor,
                'currency' => $transaction->currency,
                'refunded_at' => $refundedAt,
                'reason' => $transaction->reason,
                'ledger_kind' => $payment->ledger_kind,
                'method_code' => $transaction->method_code,
                'environment' => $context->environment,
                'context' => $context->toArray(),
                'allocations' => $allocations,
                'lines' => [],
            ],
        );
    }
}
