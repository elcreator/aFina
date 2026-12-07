<?php

namespace Elcreator\aFina\References;

/**
 * One complete local binding. Connection and environment '' mean "none" / "default
 * environment"; scopes never fall back to each other, so test and live stay apart.
 */
final class ReferenceQuery
{
    public function __construct(
        public readonly string $provider,
        public readonly string $entityType,
        public readonly string $localType,
        public readonly string $localId,
        public readonly string $connectionId = '',
        public readonly string $environment = '',
        public readonly string $source = '',
        public readonly string $role = '',
    ) {
    }
}
