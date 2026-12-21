<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Capabilities\CapabilityQuery;

/** The guidance found for one topic, jurisdiction, registration and day, with everything that speaks against relying on it. */
final readonly class GuidanceAnswer
{
    /**
     * @param list<GuidanceRecord> $records the versions that cover the day; more than one means they overlap
     * @param list<GuidanceRecord> $others the other versions for the same case, by id and version
     * @param list<GuidanceGap> $gaps
     */
    public function __construct(public CapabilityQuery $query, public array $records, public array $others, public array $gaps)
    {
    }

    /** Whether one reviewed record with sources read in time covers the case. It is still no decision for a shop. */
    public function settled(): bool
    {
        return count($this->records) === 1 && $this->gaps === [];
    }

    /** @return array<string, mixed> plain data to keep with a decision */
    public function toArray(): array
    {
        return [
            'topic' => (string) new GuidanceTopic($this->query->area, $this->query->transaction),
            'jurisdiction' => $this->query->jurisdiction,
            'registration' => $this->query->entity ?? '',
            'day' => $this->query->day,
            'guidance' => array_map(static fn (GuidanceRecord $r) => $r->toArray(), $this->records),
            'gaps' => array_map(static fn (GuidanceGap $g) => $g->value, $this->gaps),
        ];
    }
}
