<?php

namespace Elcreator\aFina\Settings;

/** Which setting: its kind, the id the kind gave it, the environment and the connection it belongs to, if any. */
final readonly class SettingKey
{
    /** What a text column holds. Ids are kept whole, as the kind reads them back; only the hash is indexed. */
    private const MAX_ID_BYTES = 65535;

    /** Identity in the history tables: all four parts. */
    public string $hash;

    public function __construct(public string $kind, public string $id, public string $environment = '', public string $connectionId = '')
    {
        if (preg_match('/^[a-z][a-z0-9_.]{1,63}$/D', $kind) !== 1 || $id === '' || strlen($id) > self::MAX_ID_BYTES || mb_strlen($environment) > 32 || mb_strlen($connectionId) > 36) {
            throw new \InvalidArgumentException('A setting key has a lowercase kind, an id of 1 to 65535 bytes, an environment of at most 32 characters and a connection id of at most 36.');
        }

        $this->hash = hash('sha256', json_encode([$kind, $environment, $connectionId, $id]) ?: serialize([$kind, $environment, $connectionId, $id])); // not every database holds UTF-8 only
    }

    /** @return array{kind: string, id: string, environment: string, connection_id: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'id' => $this->id, 'environment' => $this->environment, 'connection_id' => $this->connectionId];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['kind'] ?? ''), (string) ($data['id'] ?? ''), (string) ($data['environment'] ?? ''), (string) ($data['connection_id'] ?? ''));
    }
}
