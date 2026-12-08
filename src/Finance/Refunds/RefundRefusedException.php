<?php

namespace Elcreator\aFina\Finance\Refunds;

use Elcreator\aFina\Finance\FinanceException;

/**
 * PaymentRefunder refused a refund before reserving anything or calling the provider. `$reason` is a
 * stable code (see the constants), translated as `aFina::global.refund_refused_<reason>`.
 */
final class RefundRefusedException extends FinanceException
{
    public const PERMISSION_DENIED = 'permission_denied';
    public const PAYMENT_NOT_FOUND = 'payment_not_found';
    public const NOT_REFUNDABLE = 'not_refundable';
    public const CONNECTION_UNAVAILABLE = 'connection_unavailable';
    public const REFUND_UNSUPPORTED = 'refund_unsupported';
    public const PARTIAL_UNSUPPORTED = 'partial_refund_unsupported';
    public const ENVIRONMENT_MISMATCH = 'environment_mismatch';
    public const CURRENCY_MISMATCH = 'currency_mismatch';
    public const CAPTURE_REQUIRED = 'capture_required';
    public const EXCEEDS_REFUNDABLE = 'exceeds_refundable';
    public const CONFLICT = 'idempotency_conflict';
    /** The payment pays a subscription invoice that is not allocated to an order yet (Subscriptions\SubscriptionInvoices). */
    public const ALLOCATION_PENDING = 'allocation_pending';

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct('Refund refused: ' . $reason . ($detail === '' ? '.' : ": {$detail}"));
    }
}
