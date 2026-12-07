<?php

namespace Elcreator\aFina\Facts;

use Elcreator\aFina\Events\Money;

/** An accepted canonical fact as FactQueries reads it. */
final readonly class StoredFact
{
    /**
     * @param string $eventId the canonical event id the registry allocated
     * @param string $occurredAt RFC 3339 UTC with milliseconds
     */
    public function __construct(
        public string $factId,
        public string $eventId,
        public string $kind,
        public string $provider,
        public string $accountKey,
        public string $environment,
        public string $receiptId,
        public Money $money,
        public string $occurredAt,
    ) {
    }
}
