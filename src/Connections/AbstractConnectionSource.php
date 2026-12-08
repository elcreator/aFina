<?php

namespace Elcreator\aFina\Connections;

/**
 * A base for connection sources: no check, no delete blockers and no settings validation until
 * a source overrides them. Only schemas() is required.
 */
abstract class AbstractConnectionSource implements ValidatingConnectionSource
{
    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        return null;
    }

    public function deleteBlockers(Connection $connection): array
    {
        return [];
    }

    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        return [];
    }
}
