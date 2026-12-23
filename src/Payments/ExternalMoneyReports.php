<?php

namespace Elcreator\aFina\Payments;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;

/**
 * A person reports money seen in an accounting service no package reads, with evidence, for one order (Finance binds
 * it when installed). The kernel's admin layer reaches the external money ledger only through this contract.
 */
interface ExternalMoneyReports
{
    /** Kinds of money a service shows: received, a credit applied, written off. */
    public const KINDS = ['payment', 'credit', 'write_off'];

    /** Most bytes of a service's name, as the connection id `service:<name>` has at most 64. */
    public const SERVICE_MAX = 56;

    /**
     * Reports it once: the same id again changes nothing. The ledger's rules decide whether it counts or waits for a
     * person.
     *
     * @param string $connectionId an aFina connection id; '' with $service for a service aFina has no connection to
     * @param string $occurredOn the day (Y-m-d) the service shows
     * @param int|null $orderTotalMinor what the order owes in total in $orderCurrency; null when unknown
     *
     * @return array{movement: string, status: string, state: string, code: ?string, payment: ?string, connection: string}
     *
     * @throws \DomainException when Finance refuses it, such as a repeat in another currency; nothing changed
     */
    public function report(string $connectionId, string $service, string $environment, string $organization, string $kind, string $remoteId,
        Money $money, string $occurredOn, string $evidence, ?string $reference, OrderIdentity $order, string $orderCurrency, ?int $orderTotalMinor,
        string $actorId, ?string $reason): array;
}
