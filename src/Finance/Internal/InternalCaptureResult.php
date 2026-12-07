<?php

namespace Elcreator\aFina\Finance\Internal;

/** What InternalPayments::capture() left: the payment, its capture fact and the event published for it. */
final readonly class InternalCaptureResult
{
    public function __construct(
        public string $status,
        public string $paymentId,
        public string $transactionId,
        public string $factId,
        public string $eventId,
    ) {
    }

    public function duplicate(): bool
    {
        return $this->status === InternalPayments::DUPLICATE;
    }
}
