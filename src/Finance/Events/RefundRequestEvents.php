<?php

namespace Elcreator\aFina\Finance\Events;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Support\EventTime;

/**
 * `RefundRequested` and `RefundRequestDecided` (entity `refund_request`, id the request uuid): packages send the buyer
 * their emails from them. Ids, amounts, codes and the manager's decision reason only; never the requester's note or evidence.
 */
final class RefundRequestEvents
{
    public const REQUESTED = 'RefundRequested';
    public const DECIDED = 'RefundRequestDecided';
    public const ENTITY = 'refund_request';
    public const VERSION = 1;

    /** @param object $request afina_refund_requests row; @param object $payment afina_payments row */
    public static function requested(object $request, object $payment): IntegrationEvent
    {
        return self::event(self::REQUESTED, $request, $payment, self::at($request, 'created_at'), [
            'amount_minor' => (int) $request->amount_minor,
            'full' => (bool) $request->full,
            'requested_by' => (string) $request->requested_by,
        ]);
    }

    /**
     * @param string $decision approved or rejected
     * @param int $bankDays for an approval: business days the refund usually takes to reach the buyer (`finance.refund_bank_days`)
     * @param string|null $refundStatus for an approval: the refund's status when it was sent (a RefundStatus value); `failed`
     *        means the provider refused it and no money goes back
     */
    public static function decided(object $request, object $payment, string $decision, int $bankDays = 0, ?string $refundStatus = null): IntegrationEvent
    {
        $approved = $decision === 'approved';

        return self::event(self::DECIDED, $request, $payment, self::at($request, 'decided_at'), [
            'decision' => $decision,
            'amount_minor' => $approved ? (int) $request->approved_minor : (int) $request->amount_minor,
            'reason' => (string) $request->decision_reason,
            'decided_by' => (string) $request->decided_by,
        ] + ($approved ? ['refund_id' => (string) $request->refund_uuid, 'refund_status' => (string) $refundStatus, 'bank_days' => $bankDays] : []));
    }

    private static function at(object $request, string $column): string
    {
        return Timestamp::format(EventTime::told($request, $column) ?? Carbon::now());
    }

    /** @param array<string, mixed> $members */
    private static function event(string $type, object $request, object $payment, string $occurredAt, array $members): IntegrationEvent
    {
        return new IntegrationEvent(
            IntegrationEvent::newId(),
            $type,
            self::VERSION,
            PaymentCaptured::SOURCE,
            self::ENTITY,
            (string) $request->uuid,
            $payment->connection_id === '' ? null : (string) $payment->connection_id,
            $occurredAt,
            max($occurredAt, Timestamp::format(Carbon::now())),
            IntegrationEvent::newId(),
            null,
            [
                'request_id' => (string) $request->uuid,
                'payment_id' => (string) $payment->uuid,
                'currency' => (string) $request->currency,
                'reason_code' => (string) $request->reason_code,
                'source' => (string) $request->source,
                'environment' => (string) $payment->environment,
            ] + $members,
        );
    }
}
