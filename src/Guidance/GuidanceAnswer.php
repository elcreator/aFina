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
     * @param array<string, list<GuidanceFreshness>> $freshness by ref: what speaks against relying on a found version today
     */
    public function __construct(public CapabilityQuery $query, public array $records, public array $others, public array $gaps, public array $freshness = [])
    {
    }

    /** Whether one reviewed record with sources read in time covers the case. It is still no decision for a shop. */
    public function settled(): bool
    {
        return count($this->records) === 1 && $this->gaps === [];
    }

    /** Whether a found version is outdated, withdrawn, not yet in force or never compared with its sources. */
    public function stale(): bool
    {
        return array_filter($this->freshness) !== [];
    }

    /**
     * The versions an automatic suggestion may be built from: none while anything speaks against relying on them. A
     * suggestion is never made from stale or unreviewed content.
     *
     * @return list<GuidanceRecord>
     */
    public function suggestions(): array
    {
        return $this->settled() ? $this->records : [];
    }

    /**
     * What to ask an accountant or a tax lawyer instead: the questions of the found versions that cannot be relied on, or
     * of all of them while the answer is not settled.
     *
     * @return list<string> translation keys or plain text
     */
    public function questions(): array
    {
        return $this->settled() ? [] : array_values(array_unique(array_map(static fn (GuidanceRecord $r) => $r->question, $this->records)));
    }

    /** @return array<string, mixed> plain data to keep with a decision */
    public function toArray(): array
    {
        return [
            'topic' => (string) new GuidanceTopic($this->query->area, $this->query->transaction),
            'jurisdiction' => $this->query->jurisdiction,
            'registration' => $this->query->entity ?? '',
            'day' => $this->query->day,
            // A version that is fine today has nothing to add, so the data of such an answer stays as it was.
            'guidance' => array_map(fn (GuidanceRecord $r) => $r->toArray() + ($this->freshness[$r->ref()] ?? [] ? ['freshness' => array_map(static fn (GuidanceFreshness $f) => $f->value, $this->freshness[$r->ref()])] : []), $this->records),
            'gaps' => array_map(static fn (GuidanceGap $g) => $g->value, $this->gaps),
        ];
    }
}
