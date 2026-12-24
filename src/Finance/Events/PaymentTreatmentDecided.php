<?php

namespace Elcreator\aFina\Finance\Events;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;

/**
 * The treatment of an internal capture that was unknown when its money was taken is decided (docs/payment-events.md#a-treatment-decided-later).
 * No money moved: the amount is the one of the capture. Published once per payment.
 *
 * The entity is `payment_treatment` with the payment's id, not the payment: deliveries of one entity wait for each other, so a
 * consumer that parked the capture until this decision would never get it.
 */
final class PaymentTreatmentDecided
{
    public const TYPE = 'PaymentTreatmentDecided';
    public const VERSION = 1;
    public const SOURCE = 'afina';
    public const ENTITY = 'payment_treatment';

    /**
     * @param object $payment afina_payments row
     * @param object $capture its afina_transactions capture row
     * @param string $decidedBy TreatmentDecisions::PERSON or SOURCE; who exactly stays in aFina
     */
    public static function event(object $payment, object $capture, CaptureTreatment $treatment, string $decidedBy, \DateTimeInterface $at): IntegrationEvent
    {
        $at = Timestamp::format($at);

        return new IntegrationEvent(IntegrationEvent::newId(), self::TYPE, self::VERSION, self::SOURCE, self::ENTITY, (string) $payment->uuid, null, $at, $at,
            (string) $capture->correlation_id, $capture->event_id === null ? null : (string) $capture->event_id, [
                'payment_id' => (string) $payment->uuid,
                'capture_fact_id' => (string) $capture->fact_id,
                'environment' => (string) $payment->environment,
                'provider' => (string) $payment->provider,
                'provider_ref' => (string) $capture->provider_fact_id,
                'amount_minor' => (int) $capture->amount_minor,
                'currency' => (string) $capture->currency,
                'method_code' => (string) $payment->method_code,
                'order' => [
                    'commerce_source' => (string) $payment->commerce_source,
                    'order_local_type' => (string) $payment->order_local_type,
                    'order_local_id' => (string) $payment->order_local_id,
                ],
                'treatment' => $treatment->toArray(),
                'decided_by' => $decidedBy,
                'decided_at' => $at,
            ]);
    }
}
