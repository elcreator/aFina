<?php

namespace Elcreator\aFina\References;

/** A remote entity, for reverse lookup. A null role matches every role. */
final class ExternalIdentity
{
    public function __construct(
        public readonly string $provider,
        public readonly string $entityType,
        public readonly string $externalId,
        public readonly string $connectionId = '',
        public readonly string $environment = '',
        public readonly ?string $role = null,
    ) {
    }
}
