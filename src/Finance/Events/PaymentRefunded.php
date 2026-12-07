<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Payments\PaymentReference;
use Elcreator\aFina\Finance\Data\ExecutionContext;

/**
 * Builds the canonical PaymentRefunded envelope (Finance spec section 11): money of a capture
 * went back to the payer. Same shape rules as PaymentCaptured, with `refunded_at` instead of
 * `captured_at`, the original capture as `parent_fact_id` and `parent_provider_ref`, and the
 * aFina refund row as `refund_id` (a refund made in the provider dashboard gets one too). `refund_of`
 * names the capture by both. `lines` is empty: refunds are not allocated to order lines yet.
 */
final class PaymentRefunded
{
    public const TYPE = 'PaymentRefunded';

    /**
     * @param object $payment afina_payments row
     * @param object $transaction the refund row of afina_transactions just written, plus
     *        `parent_provider_ref`, `method_code`, `refund_id` and `reason`
     * @param list<PaymentFee> $fees what the provider reported for this refund
     */
    public static function event(object $payment, object $transaction, ExecutionContext $context, string $eventId, string $refundedAt, string $recordedAt, array $fees = []): IntegrationEvent
    {
        $fact = new PaymentFact(
            self::TYPE,
            (int) $transaction->amount_minor,
            $transaction->currency,
            $payment->ledger_kind,
            $payment->provider,
            $transaction->provider_fact_id,
            $context->environment,
            PaymentCaptured::allocations($payment, $transaction),
            $fees,
            $transaction->method_code,
            new PaymentReference($transaction->parent_fact_id, $transaction->parent_provider_ref),
            extras: PaymentCaptured::orderExtras($payment),
            factId: $transaction->fact_id,
            details: [
                'parent_fact_id' => $transaction->parent_fact_id,
                'payment_id' => $payment->uuid,
                'transaction_id' => $transaction->uuid,
                'refund_id' => $transaction->refund_id,
                'parent_provider_ref' => $transaction->parent_provider_ref,
                'provider_account' => $payment->account_key,
                'refunded_at' => $refundedAt,
                'reason' => $transaction->reason,
                'context' => $context->toArray(),
            ],
        );

        return PaymentEvents::event($fact, PaymentCaptured::SOURCE, $payment->uuid, $refundedAt, $payment->connection_id === '' ? null : $payment->connection_id,
            $eventId, $recordedAt, $context->correlationId, $context->causationId, PaymentCaptured::ENTITY);
    }
}
