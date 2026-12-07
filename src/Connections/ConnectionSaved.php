<?php

namespace Elcreator\aFina\Connections;

/** A connection after a change of {@see ConnectionManager}, with the check that followed it. */
final readonly class ConnectionSaved
{
    /** @param list<string> $missing required settings or secrets still not stored */
    public function __construct(
        public Connection $connection,
        public ?ConnectionCheck $check = null,
        public array $missing = [],
    ) {
    }
}
