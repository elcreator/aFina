<?php

namespace Elcreator\aFina\Mappings;

/** After-commit notification of MappingRepository::delete(): identity, the tombstone's revision and who deleted it. */
final class MappingDeleted
{
    public function __construct(
        public readonly string $mappingId,
        public readonly int $revision,
        public readonly string $domain,
        public readonly string $sourceKey,
        public readonly string $connectionId,
        public readonly string $environment,
        public readonly string $source,
        public readonly string $actorId,
    ) {
    }
}
