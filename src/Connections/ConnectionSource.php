<?php

namespace Elcreator\aFina\Connections;

/**
 * Where connection kinds come from: registered connectors, Finance payment providers or any
 * other package. A source answers for the providers it declares and ignores the rest.
 * Register one with `ConnectionSources::add()`.
 */
interface ConnectionSource
{
    /** @return list<ConnectionSchema> */
    public function schemas(): array;

    /**
     * Checks a connection of one of this source's providers against the service, read-only.
     * Null when this provider has no check. Messages must not carry secrets.
     */
    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck;

    /**
     * Why the connection cannot be deleted, such as payments that still refer to it.
     *
     * @return list<string> empty when nothing of this source holds on to it
     */
    public function deleteBlockers(Connection $connection): array;
}
