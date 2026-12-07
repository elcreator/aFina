<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Payments\PaymentAllocation;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFact;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Finance\Data\ExecutionContext;

/**
 * Builds the canonical PaymentCaptured envelope (Finance spec section 11).
 * `payload.environment` is the transport discriminator and always equals
 * `payload.context.environment`; context correlation and causation equal the envelope's.
 * The payload meets the payment event contract v1 (Events\Payments\PaymentContract).
 */
final class PaymentCaptured
{
    public const TYPE = 'PaymentCaptured';
    public const SOURCE = 'afina';
    public const ENTITY = 'payment';

    /**
     * @param object $payment afina_payments row
     * @param object $transaction afina_transactions values just written
     * @param list<PaymentFee> $fees what the provider reported for this capture
     */
    public static function event(object $payment, object $transaction, ExecutionContext $context, string $eventId, string $capturedAt, string $recordedAt, array $fees = []): IntegrationEvent
    {
        $fact = new PaymentFact(
            self::TYPE,
            (int) $transaction->amount_minor,
            $transaction->currency,
            $payment->ledger_kind,
            $payment->provider,
            $transaction->provider_fact_id,
            $context->environment,
            self::allocations($payment, $transaction),
            $fees,
            $transaction->method_code,
            factId: $transaction->fact_id,
            details: [
                'parent_fact_id' => null,
                'payment_id' => $payment->uuid,
                'transaction_id' => $transaction->uuid,
                'provider_account' => $payment->account_key,
                'captured_at' => $capturedAt,
                'context' => $context->toArray(),
            ],
        );

        // Internal payment sources have no connection; the envelope then omits it.
        return PaymentEvents::event($fact, self::SOURCE, $payment->uuid, $capturedAt, $payment->connection_id === '' ? null : $payment->connection_id,
            $eventId, $recordedAt, $context->correlationId, $context->causationId, self::ENTITY);
    }

    /**
     * @internal The order link of a capture or refund row.
     * @return list<PaymentAllocation>
     */
    public static function allocations(object $payment, object $transaction): array
    {
        if ($payment->order_local_id === '') {
            return [];
        }

        // Derived from the fact, so a rebuilt payload keeps the same allocation identity.
        return [new PaymentAllocation($payment->commerce_source, $payment->order_local_id, (int) $transaction->amount_minor,
            self::uuidFrom($transaction->fact_id . '/allocation/0'))];
    }

    /** @internal Name-based UUID (v5 layout) so derived ids are stable. */
    public static function uuidFrom(string $name): string
    {
        $hash = substr(sha1('afina.finance:' . $name), 0, 32);
        $hash[12] = '5';
        $hash[16] = dechex(hexdec($hash[16]) & 0x3 | 0x8);

        return sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20));
    }
}
