<?php

namespace Elcreator\aFina\Facts;

final readonly class CanonicalFactResult
{
    public const CREATED = 'created';
    public const EXISTING = 'existing';
    public const QUARANTINED = 'quarantined';

    /**
     * @param string $factId the accepted fact, or the quarantine record when quarantined
     * @param string|null $eventId canonical event id; null when quarantined
     * @param array<string, mixed> $conflict reason and the existing fact it clashed with
     */
    public function __construct(
        public string $factId,
        public ?string $eventId,
        public string $status,
        public array $conflict = [],
    ) {
    }
}
