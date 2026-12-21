<?php

namespace Elcreator\aFina\Reconciliation;

/** An open review of a difference, as a connector gets it to say what can be done. */
final readonly class ReconciliationCase
{
    /**
     * @param string $code one of Reconciliation's review codes
     * @param list<string> $fields keys of the fields it is about
     * @param list<string> $missing the sides proven deleted (Comparison::LOCAL, Comparison::EXTERNAL)
     */
    public function __construct(
        public ReconciliationRecord $record,
        public string $code,
        public array $fields,
        public array $missing,
        public \DateTimeImmutable $openedAt,
    ) {
    }
}
