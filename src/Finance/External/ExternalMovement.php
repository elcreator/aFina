<?php

namespace Elcreator\aFina\Finance\External;

use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;

/**
 * Money an accounting service shows for an invoice that the shop did not send there: a payment, a credit applied or a
 * write-off, as the package read it from the service's own record of that movement. A paid status or a lower balance
 * is no movement: without the service's id of the payment, credit or write-off there is nothing to adopt.
 *
 * The identity is the environment, connection, organization, kind, remote id and allocation id; the same remote id in
 * another organization or environment is another movement.
 */
final readonly class ExternalMovement
{
    /** Money received: the only kind that becomes a payment in Finance. */
    public const PAYMENT = 'payment';
    /** A credit (note or customer balance) applied to the invoice: no money moved. */
    public const CREDIT = 'credit';
    /** An amount the accountant wrote off: no money moved. */
    public const WRITE_OFF = 'write_off';
    public const KINDS = [self::PAYMENT, self::CREDIT, self::WRITE_OFF];

    /** Read by the package from the service's record of the movement. */
    public const REMOTE = 'remote';
    /** Reported by a person for a service the package cannot read, with evidence. */
    public const EVIDENCE = 'evidence';
    public const BASES = [self::REMOTE, self::EVIDENCE];

    /**
     * @param string $source the package's internal payment source (ProviderRegistry::registerInternalSource()), such as `zoho`
     * @param string $organization the service's organization or company id; '' when it has none
     * @param string $remoteId the service's id of the payment, credit or write-off
     * @param string $allocationId the service's id of the part applied to one invoice; '' when it has none
     * @param list<AdoptionTarget> $candidates the invoices or orders it may belong to, as the package found them
     * @param bool $partialAllowed a payment below what is open is adopted by itself (customers pay in parts there);
     *        otherwise a person decides
     * @param string|null $occurredAt RFC 3339 UTC with milliseconds; null means unknown and the time of adoption is used.
     *        In a later report of an adopted payment, another day in the time zone kept with the movement opens a review.
     *        Only a time the service told: of a service that tells only a day, report $occurredOn instead
     * @param string|null $evidence where the proof is, such as a bank statement line; needed for the evidence basis
     * @param string|null $reference the payer's or bank's reference the service shows, such as a statement line or a
     *        variable symbol: it recognises a payment a person already recorded in the shop with the same reference
     * @param string|null $occurredOn the day (Y-m-d) the service shows when it tells no time; then $occurredAt is null. It is
     *        compared as it is, whatever the time zones, and SiteDay::at() gives the time of the payment in
     *        Finance, in the time zone kept with the movement
     * @param string|null $dayZone the time zone the service works in, an IANA name (Connections\ProviderZone), when it tells
     *        bare days. A new movement keeps it and takes its day in it; one recorded before keeps the zone it has. Null: the
     *        website's
     */
    public function __construct(
        public string $source,
        public string $connectionId,
        public string $environment,
        public string $organization,
        public string $kind,
        public string $remoteId,
        public Money $money,
        public array $candidates = [],
        public string $allocationId = '',
        public string $basis = self::REMOTE,
        public ?string $evidence = null,
        public bool $partialAllowed = false,
        public ?string $occurredAt = null,
        public string $methodCode = 'bank_transfer',
        public string $ledgerKind = 'final',
        public ?string $reference = null,
        public ?string $occurredOn = null,
        public ?string $dayZone = null,
    ) {
        $ok = preg_match('/^[a-z][a-z0-9_]{1,26}$/D', $source) === 1
            && EventValidator::boundedString($connectionId, 1, 64)
            && in_array($environment, ExecutionContext::ENVIRONMENTS, true)
            && strlen($organization) <= 191
            && in_array($kind, self::KINDS, true)
            && EventValidator::boundedString($remoteId, 1, 191)
            && strlen($allocationId) <= 191
            && $money->amount_minor > 0
            && in_array($basis, self::BASES, true)
            && ($evidence === null || EventValidator::boundedString($evidence, 1, 191))
            && ($basis === self::REMOTE || $evidence !== null)
            && ($occurredAt === null || Timestamp::parse($occurredAt) !== null)
            && ($occurredOn === null || ($occurredAt === null && SiteDay::isDay($occurredOn)))
            && strlen($methodCode) <= 64
            && in_array($ledgerKind, InternalCapture::LEDGER_KINDS, true)
            && ($reference === null || EventValidator::boundedString($reference, 1, 191));

        if (!$ok) {
            throw new FinanceException('An external movement names its source, connection, test or live, kind (' . implode(', ', self::KINDS)
                . '), remote id and a positive amount; the evidence basis needs evidence, and it has a time or a day, not both.');
        }

        if ($dayZone !== null && !EventTime::isZone($dayZone)) {
            throw new FinanceException('The time zone of an external movement is an IANA name such as America/Chicago, not an offset.');
        }

        if (count($candidates) > ReviewActionInput::MAX_OPTIONS) {
            throw new FinanceException('An external movement names at most ' . ReviewActionInput::MAX_OPTIONS . ' candidates; narrow them down first.');
        }

        foreach ($candidates as $candidate) {
            if (!$candidate instanceof AdoptionTarget) {
                throw new FinanceException('The candidates of an external movement are adoption targets.');
            }
        }
    }

    /** One hash per movement and allocation within its environment, connection and organization. */
    public function identityKey(): string
    {
        return self::keyOf($this->environment, $this->connectionId, $this->organization, $this->kind, $this->remoteId, $this->allocationId);
    }

    public static function keyOf(string $environment, string $connectionId, string $organization, string $kind, string $remoteId, string $allocationId = ''): string
    {
        return hash('sha256', implode("\0", [$environment, $connectionId, $organization, $kind, $remoteId, $allocationId]));
    }

    public function isCash(): bool
    {
        return $this->kind === self::PAYMENT;
    }
}
