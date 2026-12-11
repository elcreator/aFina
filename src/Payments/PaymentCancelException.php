<?php

namespace Elcreator\aFina\Payments;

/** A payment cancel refused before anything was sent; `$reason` is one of the constants. */
final class PaymentCancelException extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    /** Not pending (captured, failed or partly captured), or not collected by aFina. */
    public const NOT_PENDING = 'not_pending';
    /** Its provider cannot cancel (no CancelsPayment) or has not answered create() yet. */
    public const UNSUPPORTED = 'unsupported';
    /** An approval capture is queued, in flight or sent (Finance ApprovalCaptures): the money may be taken already. */
    public const CAPTURE_IN_PROGRESS = 'capture_in_progress';
    /** The connection the payment was opened with is no longer the active one. */
    public const CONNECTION_UNAVAILABLE = 'connection_unavailable';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
