<?php

namespace Elcreator\aFina\Mappings;

/**
 * Scope of a mapping lookup. Resolution order: the exact key, then the declared
 * wildcard key `*` in the same scope, then (only with $allowDefault) the same two in
 * the default scope (no connection, no source) of the SAME environment. It never
 * crosses environments.
 */
final class MappingQuery
{
    public const WILDCARD = '*';

    public function __construct(
        public readonly string $domain,
        public readonly string $sourceKey,
        public readonly string $connectionId = '',
        public readonly string $environment = '',
        public readonly string $source = '',
        public readonly bool $allowDefault = false,
    ) {
    }
}
