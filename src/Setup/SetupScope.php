<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Connections\Connection;

/**
 * What one run of a check is about. An empty part means that the check does not tell it apart: a scope without any
 * part is the whole site. A shop with several companies has a connection for each, so the company is the account of
 * the connection; `entity` is for a package that tells more than that.
 */
final readonly class SetupScope
{
    public function __construct(
        public string $environment = '',
        public string $connectionId = '',
        public string $provider = '',
        public string $shop = '',
        public string $entity = '',
    ) {
        foreach (['environment' => 32, 'connectionId' => 36, 'provider' => 64, 'shop' => 191, 'entity' => 191] as $part => $max) {
            if (strlen($this->{$part}) > $max) {
                throw new SetupException("The {$part} of a setup scope is at most {$max} bytes.");
            }
        }
    }

    public static function site(): self
    {
        return new self();
    }

    public static function environment(string $environment): self
    {
        return new self($environment);
    }

    public static function connection(Connection $connection): self
    {
        return new self($connection->environment(), $connection->id(), $connection->provider());
    }

    /** The same scope always has the same key. */
    public function key(): string
    {
        return hash('sha256', json_encode(array_values($this->toArray()), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array{environment: string, connection_id: string, provider: string, shop: string, entity: string} */
    public function toArray(): array
    {
        return ['environment' => $this->environment, 'connection_id' => $this->connectionId, 'provider' => $this->provider, 'shop' => $this->shop, 'entity' => $this->entity];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(...array_map(static fn (string $key) => (string) ($a[$key] ?? ''), ['environment', 'connection_id', 'provider', 'shop', 'entity']));
    }
}
