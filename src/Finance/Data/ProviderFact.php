<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;

/**
 * One immutable fact a provider proved. Persistence and publication happen in
 * Finance services, never in the provider.
 */
final readonly class ProviderFact
{
    /**
     * @param string $providerFactId stable remote identity of the money movement (e.g. the charge id),
     *        shared by every notification that reports it
     * @param string|null $paymentRef the Finance payment uuid echoed back from create() metadata
     * @param string $occurredAt provider time, RFC 3339 UTC with milliseconds
     * @param array<string, scalar|null> $evidence normalized, without secrets or card data
     */
    public function __construct(
        public FactKind $kind,
        public string $providerFactId,
        public string $remotePaymentId,
        public ?string $paymentRef,
        public ?Money $money,
        public string $occurredAt,
        public string $methodCode = '',
        public array $evidence = [],
    ) {
        if ($providerFactId === '' || strlen($providerFactId) > 191 || $remotePaymentId === '' || strlen($remotePaymentId) > 191) {
            throw new FinanceException('Provider fact and payment ids are 1 to 191 bytes.');
        }

        if (Timestamp::parse($occurredAt) === null) {
            throw new FinanceException('A provider fact time is RFC 3339 UTC with milliseconds.');
        }

        if ($kind === FactKind::CAPTURE && ($money === null || $money->amount_minor <= 0)) {
            throw new FinanceException('A capture carries a positive amount.');
        }
    }
}
