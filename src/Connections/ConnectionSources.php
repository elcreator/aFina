<?php

namespace Elcreator\aFina\Connections;

/** The registered {@see ConnectionSource}s; the first that declares a provider answers for it. */
final class ConnectionSources
{
    /** @var list<ConnectionSource> */
    private array $sources = [];

    public function add(ConnectionSource $source): void
    {
        $this->sources[] = $source;
    }

    /** @return list<ConnectionSchema> one per provider, sorted by provider id */
    public function schemas(): array
    {
        $out = [];

        foreach ($this->sources as $source) {
            foreach ($source->schemas() as $schema) {
                $out[$schema->provider] ??= $schema;
            }
        }

        ksort($out, SORT_STRING);

        return array_values($out);
    }

    public function schema(string $provider): ?ConnectionSchema
    {
        return $this->find($provider)[1];
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        $source = $this->find($connection->provider())[0];

        return $source?->check($connection, $actorId);
    }

    /** @return list<string> */
    public function deleteBlockers(Connection $connection): array
    {
        $out = [];

        foreach ($this->sources as $source) {
            array_push($out, ...$source->deleteBlockers($connection));
        }

        return $out;
    }

    /** @return array{0: ?ConnectionSource, 1: ?ConnectionSchema} */
    private function find(string $provider): array
    {
        foreach ($this->sources as $source) {
            foreach ($source->schemas() as $schema) {
                if ($schema->provider === $provider) {
                    return [$source, $schema];
                }
            }
        }

        return [null, null];
    }
}
