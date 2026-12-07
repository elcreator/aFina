<?php

namespace Elcreator\aFina\Mappings;

/** After-commit notification: carries identity only, so listeners re-read the value. */
final class MappingSaved
{
    public function __construct(
        public readonly string $mappingId,
        public readonly int $revision,
        public readonly string $domain,
        public readonly string $sourceKey,
        public readonly string $connectionId,
        public readonly string $environment,
        public readonly string $source,
    ) {
    }
}
