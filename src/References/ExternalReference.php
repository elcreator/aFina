<?php

namespace Elcreator\aFina\References;

final class ExternalReference
{
    /**
     * @param array<string, mixed>|null $metadata
     * @param string|null $detachedAt `Y-m-d H:i:s.v` in the application time zone; null while the binding is live
     */
    public function __construct(
        public readonly string $id,
        public readonly ReferenceQuery $local,
        public readonly string $externalId,
        public readonly ?array $metadata,
        public readonly int $revision,
        public readonly ?string $detachedAt = null,
        public readonly ?string $detachReason = null,
    ) {
    }

    public function isLive(): bool
    {
        return $this->detachedAt === null;
    }
}
