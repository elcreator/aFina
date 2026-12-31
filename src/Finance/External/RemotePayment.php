<?php

namespace Elcreator\aFina\Finance\External;

/** A payment of an accounting service that a Finance payment stands for, named as ExternalMoneyLedger::find() takes it. See ExternalOrigins::remotesOf(). */
final readonly class RemotePayment
{
    /**
     * @param string $organization '' when the service has none
     * @param string $kind such as ExternalMovement::PAYMENT
     * @param string|null $allocationId '' when the service told none; null when aFina does not know it any more, as of a payment taken out of Finance
     */
    public function __construct(
        public string $environment,
        public string $connectionId,
        public string $organization,
        public string $kind,
        public string $remoteId,
        public ?string $allocationId = null,
    ) {
    }
}
