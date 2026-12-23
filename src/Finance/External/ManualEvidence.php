<?php

namespace Elcreator\aFina\Finance\External;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;

/**
 * A movement a person reports from an accounting service no package reads: the evidence basis, aFina's own internal
 * source and the order they named as the only candidate. The order is bound only when aFina's references bind it on
 * the named connection; otherwise, and always for a service without a connection, the movement waits for a person.
 */
final class ManualEvidence
{
    /** aFina's internal payment source of money a person reported (ProviderRegistry::registerInternalSource()). */
    public const SOURCE = 'manual_evidence';
    /** The connection id of a service aFina has no connection to: a real connection id is a uuid. */
    public const SERVICE_PREFIX = 'service:';

    public function __construct(private ExternalReferenceRepository $references)
    {
    }

    /** The movement's connection id for a service named by a person: lowercase, spaces collapsed, at most 64 bytes. */
    public static function serviceConnection(string $name): string
    {
        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

        if ($name === '' || strlen(self::SERVICE_PREFIX . $name) > 64) {
            throw new FinanceException('A service is named with 1 to ' . (64 - strlen(self::SERVICE_PREFIX)) . ' bytes.');
        }

        return self::SERVICE_PREFIX . $name;
    }

    /**
     * @param string $occurredOn the day (Y-m-d) the service shows for it
     * @param int|null $orderTotalMinor what the order owes in total in $orderCurrency; null when unknown
     * @param string $label how a person recognises the order, such as its number
     *
     * @throws FinanceException
     */
    public function movement(string $connectionId, string $environment, string $organization, string $kind, string $remoteId, Money $money,
        string $occurredOn, string $evidence, ?string $reference, OrderIdentity $order, string $orderCurrency, ?int $orderTotalMinor, string $label = ''): ExternalMovement
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $occurredOn, new \DateTimeZone('UTC'));

        if ($day === false || $day->format('Y-m-d') !== $occurredOn) {
            throw new FinanceException('The day of a reported movement is a date (YYYY-MM-DD).');
        }

        $target = new AdoptionTarget($order, $organization, $orderCurrency, $orderTotalMinor, $this->binding($connectionId, $order), $label);

        return new ExternalMovement(self::SOURCE, $connectionId, $environment, $organization, $kind, $remoteId, $money, [$target],
            basis: ExternalMovement::EVIDENCE, evidence: $evidence, occurredAt: $day->format('Y-m-d\T00:00:00.000\Z'), reference: $reference);
    }

    /** The earliest live binding of the order on the connection: the ledger checks it again under its lock. */
    private function binding(string $connectionId, OrderIdentity $order): ?ExternalIdentity
    {
        if (str_starts_with($connectionId, self::SERVICE_PREFIX)) {
            return null;
        }

        $found = $this->references->ofLocal($connectionId, $order->environment, $order->source, $order->localType, $order->localId)[0] ?? null;

        return $found === null ? null
            : new ExternalIdentity($found->local->provider, $found->local->entityType, $found->externalId, $connectionId, $order->environment);
    }
}
