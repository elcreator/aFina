<?php

namespace Elcreator\aFina\Mappings;

final class MappingValue
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $domain,
        public readonly string $sourceKey,
        public readonly mixed $value,
        public readonly string $connectionId,
        public readonly string $environment,
        public readonly string $source,
        public readonly int $revision,
        public readonly string $origin,
        public readonly ?int $remoteVersion,
        public readonly string $managedBy,
        public readonly bool $tombstone,
        public readonly ?array $metadata,
    ) {
    }
}
