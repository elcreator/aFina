<?php

namespace Elcreator\aFina\Finance\Internal;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Support\EventTime;

/**
 * Money an internal payment source (a gift card, store credit) took for an order, without a
 * gateway: identified by the source and its own reference, e.g. the redemption id.
 */
final readonly class InternalCapture
{
    public const LEDGER_KINDS = ['deposit', 'final', 'manual'];

    /**
     * @param string $reference the source's id of this money movement, 1 to 191 bytes; one capture per source and reference
     * @param string $methodCode payment method code consumers map; empty means the source id
     * @param string|null $occurredAt RFC 3339 UTC with milliseconds; null means now
     * @param string|null $correlationId lowercase UUID; null starts a new correlation
     * @param bool $shopRecorded the capture is made from the order source's own ledger, which shows the money already:
     *        it takes no lock on the order's money (PaymentQueries::onItsWay())
     * @param CaptureTreatment|null $treatment how the source treats this money, published as `PaymentCaptured.treatment`;
     *        null publishes the capture as before treatments existed
     * @param string|null $dayZone the time zone the source tells its days in, an IANA name, kept with the money (EventTime);
     *        null for the website's. It is not published, and a repeat with another one is still the same capture
     * @param bool $dayZoneAssumed the source did not keep $dayZone when the money moved
     */
    public function __construct(
        public string $source,
        public string $reference,
        public Money $money,
        public string $environment,
        public string $ledgerKind,
        public string $commerceSource,
        public string $orderLocalId,
        public string $methodCode = '',
        public string $orderLocalType = 'order',
        public ?string $occurredAt = null,
        public ?string $correlationId = null,
        public ?string $actorId = null,
        public ?string $causationId = null,
        public bool $shopRecorded = false,
        public ?CaptureTreatment $treatment = null,
        public ?string $dayZone = null,
        public bool $dayZoneAssumed = false,
    ) {
        if ($reference === '' || strlen($reference) > 191) {
            throw new FinanceException('An internal capture reference is 1 to 191 bytes.');
        }

        if ($money->amount_minor <= 0) {
            throw new FinanceException('An internal capture carries a positive amount.');
        }

        if (!in_array($environment, ExecutionContext::ENVIRONMENTS, true)) {
            throw new FinanceException('An internal capture is test or live.');
        }

        if (!in_array($ledgerKind, self::LEDGER_KINDS, true)) {
            throw new FinanceException('An internal capture has a ledger kind of deposit, final or manual.');
        }

        foreach ([$commerceSource, $orderLocalId, $orderLocalType] as $value) {
            if ($value === '' || strlen($value) > 64) {
                throw new FinanceException('An internal capture names its order: commerce source, type and id of 1 to 64 bytes.');
            }
        }

        if (strlen($methodCode) > 64) {
            throw new FinanceException('A method code is at most 64 bytes.');
        }

        if ($occurredAt !== null && Timestamp::parse($occurredAt) === null) {
            throw new FinanceException('An internal capture time is RFC 3339 UTC with milliseconds.');
        }

        if ($dayZone !== null && !EventTime::isZone($dayZone)) {
            throw new FinanceException('The time zone of an internal capture is an IANA name such as Europe/Bratislava.');
        }
    }
}
