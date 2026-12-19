<?php

namespace Elcreator\aFina\Capabilities;

use Elcreator\aFina\Events\Timestamp;

/**
 * The answer to one question. `level` is safe to read alone: it is never better than what was declared, is
 * `unverified` for everything unknown and `unsupported` for what this connection is not set up to do.
 *
 * It describes the package. It is neither a check that the connection works nor an adviser's opinion.
 */
final readonly class CapabilityAnswer
{
    /**
     * @param CapabilityReason|null $reason null: the level is the declared one
     * @param Capability|null $capability the declared line, null when none covers the question. With
     *        JURISDICTION_UNTESTED it is the line that is not country-specific, if there is one: its needs and route
     *        still help, its level does not hold for the country
     * @param string $manualRoute what a person does instead or besides, translation key or plain text
     * @param list<CapabilityNeed> $unmet settings switched off and permissions refused, each with its remedy
     * @param list<CapabilityNeed> $unknown those that could not be read
     * @param string|null $connectionId null for an answer about the package alone
     * @param int|null $revision of the declaration
     */
    public function __construct(
        public string $provider,
        public CapabilityQuery $query,
        public CapabilityLevel $level,
        public ?CapabilityReason $reason,
        public ?Capability $capability,
        public string $manualRoute,
        public array $unmet = [],
        public array $unknown = [],
        public ?string $connectionId = null,
        public ?int $revision = null,
        public ?\DateTimeInterface $permissionsCheckedAt = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $needs = static fn (array $needs): array => array_map(static fn (CapabilityNeed $n) => ['kind' => $n->kind, 'key' => $n->key, 'remedy' => $n->remedy], $needs);
        $c = $this->capability;

        return [
            'provider' => $this->provider,
            'connection_id' => $this->connectionId,
            'area' => $this->query->area->value,
            'transaction' => $this->query->transaction->value,
            'jurisdiction' => $this->query->jurisdiction,
            'entity' => $this->query->entity,
            'day' => $this->query->day,
            'level' => $this->level->value,
            'reason' => $this->reason?->value,
            'manual_route' => $this->manualRoute,
            'unmet' => $needs($this->unmet),
            'unknown' => $needs($this->unknown),
            'permissions_checked_at' => $this->permissionsCheckedAt === null ? null : Timestamp::format($this->permissionsCheckedAt),
            'revision' => $this->revision,
            'declared' => $c === null ? null : [
                'level' => $c->level->value,
                'jurisdiction' => $c->jurisdiction,
                'entity' => $c->entity,
                'edition' => $c->edition,
                'effective_from' => $c->effectiveFrom,
                'effective_until' => $c->effectiveUntil,
                'limits' => $c->limits,
                'evidence' => $c->evidence === null ? null : [
                    'source' => $c->evidence->source,
                    'test' => $c->evidence->test,
                    'tested_versions' => $c->evidence->testedVersions,
                    'tested_on' => $c->evidence->testedOn,
                    'against' => $c->evidence->against,
                ],
                'reviewer' => $c->reviewer === '' ? null : $c->reviewer,
                'reviewed_on' => $c->reviewedOn,
            ],
        ];
    }
}
