<?php

namespace Elcreator\aFina\Settlement;

/** A recorded movement with one of its revisions. */
final readonly class SettlementRecord
{
    public const REPORTED = 'reported';
    /** It contradicted what was known before. */
    public const CORRECTED = 'corrected';
    /** An older report that came late: kept as evidence, never in effect. */
    public const LATE = 'late';
    /** A person confirmed that the provider took the movement back; it does not count any more. */
    public const WITHDRAWN = 'withdrawn';

    public function __construct(
        public string $id,
        public SettlementScope $scope,
        public SettlementEntry $entry,
        public int $revision,
        public string $origin,
        public string $asOf,
        public ?string $actor = null,
        public ?string $reason = null,
    ) {
    }
}
