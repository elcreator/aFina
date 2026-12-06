<?php

namespace Elcreator\aFina\References;

/** A local binding plus the remote id and provenance to attach to it. */
final class ReferenceBinding
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public readonly ReferenceQuery $local,
        public readonly string $externalId,
        public readonly ?array $metadata = null,
    ) {
    }
}
