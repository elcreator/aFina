<?php

namespace Elcreator\aFina\References;

final class ExternalReference
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public readonly string $id,
        public readonly ReferenceQuery $local,
        public readonly string $externalId,
        public readonly ?array $metadata,
        public readonly int $revision,
    ) {
    }
}
