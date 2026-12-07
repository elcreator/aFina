<?php

namespace Elcreator\aFina\Connectors;

/**
 * Registered connectors by id. Only manifests registered in code are trusted;
 * nothing stored in the database or sent over HTTP names a class to run.
 */
final class ConnectorRegistry
{
    /** @var array<string, ConnectorManifest> */
    private array $manifests = [];

    public function register(ConnectorManifest $manifest): void
    {
        if (isset($this->manifests[$manifest->id])) {
            throw new InvalidManifestException("Connector {$manifest->id} is already registered.");
        }

        $this->manifests[$manifest->id] = $manifest;
    }

    public function has(string $id): bool
    {
        return isset($this->manifests[$id]);
    }

    public function get(string $id): ConnectorManifest
    {
        return $this->manifests[$id] ?? throw new InvalidManifestException("Connector {$id} is not registered.");
    }

    /** @return list<ConnectorManifest> */
    public function all(): array
    {
        return array_values($this->manifests);
    }
}
