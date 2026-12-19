<?php

namespace Elcreator\aFina\Capabilities;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentDates;

/** One question: an area and transaction type in one jurisdiction on one day. */
final readonly class CapabilityQuery
{
    public string $day;

    /**
     * @param string $jurisdiction where the seller accounts for the transaction, as the owner stated it; '' asks for
     *        behaviour that does not look at the country. Never guess it from a currency, language or address.
     * @param string|null $entity kind of legal entity (Capability::$entity) the owner stated; null is the connection's own
     * @param string|null $edition API edition; null is the connection's own, or the only one
     * @param string|null $day calendar date Y-m-d; null is today
     */
    public function __construct(
        public CapabilityArea $area,
        public TransactionType $transaction = TransactionType::ANY,
        public string $jurisdiction = '',
        public ?string $entity = null,
        public ?string $edition = null,
        ?string $day = null,
    ) {
        $this->day = $day ?? Carbon::now()->format('Y-m-d');

        if (!Capability::jurisdiction($jurisdiction) || !Capability::entity($entity ?? '') || !DocumentDates::date($this->day)) {
            throw new InvalidCapabilityException('A capability query takes an ISO 3166 code (or none), a lowercase entity code (or none) and a calendar date Y-m-d.');
        }
    }
}
