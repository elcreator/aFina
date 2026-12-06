<?php

namespace Elcreator\aFina\Events;

/**
 * The protocol v1 event envelope. Optional members are null in PHP and omitted on the wire.
 * Construction validates, so an instance is always a well-formed envelope.
 */
final readonly class IntegrationEvent
{
    /** @param array<string, mixed> $payload JSON object content; use stdClass inside for nested empty objects */
    public function __construct(
        public string $event_id,
        public string $event_type,
        public int $schema_version,
        public string $source,
        public string $source_entity_type,
        public string $source_entity_id,
        public ?string $connection_id,
        public string $occurred_at,
        public string $recorded_at,
        public string $correlation_id,
        public ?string $causation_id,
        public array $payload,
    ) {
        $errors = EventValidator::envelope($this->toArray());

        if ($errors !== []) {
            throw new InvalidEventException($errors);
        }
    }

    /** A fresh lowercase UUIDv7, to be generated once before the durable insert. */
    public static function newId(): string
    {
        $b = random_bytes(16);
        $ms = (int) floor(microtime(true) * 1000);
        $b = substr(pack('J', $ms), 2) . substr($b, 6);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x70);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        $hex = bin2hex($b);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }

    /**
     * @param array<mixed> $data decoded envelope
     * @param bool $wire true for the output of Jcs::decode
     */
    public static function fromArray(array $data, bool $wire = false): self
    {
        $errors = EventValidator::envelope($data, '', $wire);

        if ($errors !== []) {
            throw new InvalidEventException($errors);
        }

        $payload = $data['payload'];

        return new self(
            $data['event_id'],
            $data['event_type'],
            $data['schema_version'],
            $data['source'],
            $data['source_entity_type'],
            $data['source_entity_id'],
            $data['connection_id'] ?? null,
            $data['occurred_at'],
            $data['recorded_at'],
            $data['correlation_id'],
            $data['causation_id'] ?? null,
            $payload instanceof \stdClass ? get_object_vars($payload) : $payload,
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = Jcs::decode($json);
        } catch (JcsException $e) {
            throw new InvalidEventException(['/'], $e->getMessage());
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new InvalidEventException(['/']);
        }

        return self::fromArray($data, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'event_id' => $this->event_id,
            'event_type' => $this->event_type,
            'schema_version' => $this->schema_version,
            'source' => $this->source,
            'source_entity_type' => $this->source_entity_type,
            'source_entity_id' => $this->source_entity_id,
            'connection_id' => $this->connection_id,
            'occurred_at' => $this->occurred_at,
            'recorded_at' => $this->recorded_at,
            'correlation_id' => $this->correlation_id,
            'causation_id' => $this->causation_id,
            'payload' => $this->payload === [] ? new \stdClass() : $this->payload,
        ], static fn ($v) => $v !== null);
    }

    /** The same envelope with another payload, e.g. a recipient's filtered view. */
    public function withPayload(array $payload): self
    {
        return new self(
            $this->event_id,
            $this->event_type,
            $this->schema_version,
            $this->source,
            $this->source_entity_type,
            $this->source_entity_id,
            $this->connection_id,
            $this->occurred_at,
            $this->recorded_at,
            $this->correlation_id,
            $this->causation_id,
            $payload,
        );
    }

    public function toJson(): string
    {
        return Jcs::encode($this->toArray());
    }

    public function payloadHash(): string
    {
        return EventValidator::payloadHash($this->payload);
    }

    public function aggregateKey(): string
    {
        return EventValidator::aggregateKey($this->source, $this->source_entity_type, $this->source_entity_id);
    }
}
