<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Data\ExecutionContext;

/**
 * Builds the canonical PaymentCaptured envelope (Finance spec section 11).
 * `payload.environment` is the transport discriminator and always equals
 * `payload.context.environment`; context correlation and causation equal the envelope's.
 */
final class PaymentCaptured
{
    public const TYPE = 'PaymentCaptured';
    public const SOURCE = 'afina';
    public const ENTITY = 'payment';

    /**
     * @param object $payment afina_payments row
     * @param object $transaction afina_transactions values just written
     */
    public static function event(object $payment, object $transaction, ExecutionContext $context, string $eventId, string $capturedAt, string $recordedAt): IntegrationEvent
    {
        $allocations = [];

        if ($payment->order_local_id !== '') {
            $allocations[] = [
                // Derived from the fact, so a rebuilt payload keeps the same allocation identity.
                'allocation_id' => self::uuidFrom($transaction->fact_id . '/allocation/0'),
                'commerce_source' => $payment->commerce_source,
                'order_local_id' => $payment->order_local_id,
                'amount_minor' => (int) $transaction->amount_minor,
            ];
        }

        return new IntegrationEvent(
            $eventId,
            self::TYPE,
            1,
            self::SOURCE,
            self::ENTITY,
            $payment->uuid,
            // Internal payment sources have no connection; the envelope then omits it.
            $payment->connection_id === '' ? null : $payment->connection_id,
            $capturedAt,
            $recordedAt,
            $context->correlationId,
            $context->causationId,
            [
                'fact_id' => $transaction->fact_id,
                'parent_fact_id' => null,
                'payment_id' => $payment->uuid,
                'transaction_id' => $transaction->uuid,
                'provider' => $payment->provider,
                'provider_ref' => $transaction->provider_fact_id,
                'provider_account' => $payment->account_key,
                'amount_minor' => (int) $transaction->amount_minor,
                'currency' => $transaction->currency,
                'captured_at' => $capturedAt,
                'ledger_kind' => $payment->ledger_kind,
                'method_code' => $transaction->method_code,
                'environment' => $context->environment,
                'context' => $context->toArray(),
                'allocations' => $allocations,
                'fees' => [],
            ],
        );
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
