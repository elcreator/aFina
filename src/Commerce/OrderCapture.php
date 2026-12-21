<?php

namespace Elcreator\aFina\Commerce;

/** One capture aFina recorded for an order, as a CaptureRecordsInterface is asked about it; the amount in minor units. */
final readonly class OrderCapture
{
    /**
     * @param string $factId `fact_id` of its PaymentCaptured
     * @param string $paymentId the payment's public uuid
     * @param string $provider the provider or internal source, e.g. `stripe`, `giftcard`
     * @param string $providerRef the provider's id of the capture (`provider_ref` of the event)
     */
    public function __construct(
        public string $factId,
        public string $paymentId,
        public string $provider,
        public string $providerRef,
        public string $environment,
        public int $amountMinor,
        public string $currency,
    ) {
    }
}
