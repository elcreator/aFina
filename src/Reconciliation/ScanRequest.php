<?php

namespace Elcreator\aFina\Reconciliation;

/** What to list: one entity type of one scope, from a cursor. */
final readonly class ScanRequest
{
    /** @param array<string, mixed> $cursor of the page before; empty for the first one ever */
    public function __construct(
        public string $provider,
        public string $environment,
        public string $entityType,
        public string $connectionId = '',
        public string $organization = '',
        public array $cursor = [],
    ) {
        $this->identity('scope');
    }

    public function identity(string $stableId): EntityIdentity
    {
        return new EntityIdentity($this->provider, $this->environment, $this->entityType, $stableId, $this->connectionId, $this->organization);
    }

    /** @param array<string, mixed> $cursor */
    public function from(array $cursor): self
    {
        return new self($this->provider, $this->environment, $this->entityType, $this->connectionId, $this->organization, $cursor);
    }
}
