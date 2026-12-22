<?php

namespace Elcreator\aFina\Finance\Internal;

/** What InternalPayments::refund() left: the payment, its afina_refunds row, the refund fact and the event published for it. */
final readonly class InternalRefundResult
{
    public function __construct(
        public string $status,
        public string $paymentId,
        public string $refundId,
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
