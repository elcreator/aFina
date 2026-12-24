<?php

namespace Elcreator\aFina\Finance\Internal;

/** The treatment in force after a decision; `eventId` is null when the capture was recorded with it, so nothing was published. */
final readonly class TreatmentDecisionResult
{
    public function __construct(
        public string $status,
        public string $paymentId,
        public CaptureTreatment $treatment,
        public ?string $eventId,
    ) {
    }

    public function duplicate(): bool
    {
        return $this->status === InternalPayments::DUPLICATE;
    }
}
