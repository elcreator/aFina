<?php

namespace Elcreator\aFina\Connections;

/** What a connection of one provider needs: its type, environments and settings. */
final readonly class ConnectionSchema
{
    /**
     * @param list<string> $environments
     * @param list<ConnectionField> $fields
     * @param string $name translation key (any namespace) or plain text
     */
    public function __construct(
        public string $provider,
        public string $type,
        public array $environments,
        public array $fields,
        public string $name = '',
    ) {
        $keys = [];

        foreach ($fields as $field) {
            if (!$field instanceof ConnectionField || isset($keys[$field->key])) {
                throw new ConnectionException("Connection schema {$provider}: invalid or duplicate field.");
            }

            $keys[$field->key] = true;
        }

        if ($environments === []) {
            throw new ConnectionException("Connection schema {$provider}: at least one environment is required.");
        }
    }

    public function field(string $key): ?ConnectionField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /** @return list<ConnectionField> */
    public function publicFields(): array
    {
        return array_values(array_filter($this->fields, static fn (ConnectionField $f) => !$f->secret));
    }

    /** @return list<ConnectionField> */
    public function secretFields(): array
    {
        return array_values(array_filter($this->fields, static fn (ConnectionField $f) => $f->secret));
    }

    /** @return list<string> */
    public function secretKeys(): array
    {
        return array_map(static fn (ConnectionField $f) => $f->key, $this->secretFields());
    }

    /** @return list<string> */
    public function requiredSecretKeys(): array
    {
        return array_values(array_map(static fn (ConnectionField $f) => $f->key, array_filter($this->secretFields(), static fn (ConnectionField $f) => $f->required)));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'type' => $this->type,
            'name' => $this->name,
            'environments' => $this->environments,
            'fields' => array_map(static fn (ConnectionField $f) => $f->toArray(), $this->fields),
        ];
    }
}
