<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Security\SecretMask;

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

    /**
     * The answering source's objections to the settings (ValidatingConnectionSource); none from a
     * source that does not validate. Messages are cut and scrubbed of secret-looking text.
     *
     * @param array<string, mixed> $fields
     * @return array<string, string> a message by field key
     */
    public function validate(ConnectionSchema $schema, array $fields, string $environment, ?Connection $current = null): array
    {
        $source = $this->find($schema->provider)[0];

        if (!$source instanceof ValidatingConnectionSource) {
            return [];
        }

        $out = [];

        foreach ($source->validate($fields, $schema, $environment, $current) as $field => $message) {
            $out[(string) $field] = SecretMask::redact(is_string($message) ? $message : 'is not valid', 300);
        }

        return $out;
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
