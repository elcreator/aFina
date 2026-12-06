<?php

namespace Elcreator\aFina\Events;

/**
 * An envelope plus transport metadata. stream_seq, aggregate_seq and payload_hash
 * live here, never inside the envelope.
 */
final readonly class EventRecord
{
    /**
     * @param list<array{path: string, method: string}> $redactions
     * @param array{request_id: string, original_stream_seq: int}|null $replay
     */
    public function __construct(
        public IntegrationEvent $event,
        public int $stream_seq,
        public string $aggregate_key,
        public ?int $aggregate_seq,
        public string $payload_hash,
        public string $residency,
        public array $redactions = [],
        public ?array $replay = null,
    ) {
        $errors = EventValidator::record($this->toArray());

        if ($errors !== []) {
            throw new InvalidEventException($errors);
        }
    }

    public static function forEvent(IntegrationEvent $event, int $streamSeq, string $residency, ?int $aggregateSeq = null): self
    {
        return new self($event, $streamSeq, $event->aggregateKey(), $aggregateSeq, $event->payloadHash(), $residency);
    }

    /**
     * @param array<mixed> $data decoded record
     * @param bool $wire true for the output of Jcs::decode
     */
    public static function fromArray(array $data, bool $wire = false): self
    {
        $errors = EventValidator::record($data, $wire);

        if ($errors !== []) {
            throw new InvalidEventException($errors);
        }

        $t = $data['transport'];

        return new self(
            IntegrationEvent::fromArray($data['envelope'], $wire),
            $t['stream_seq'],
            $t['aggregate_key'],
            $t['aggregate_seq'] ?? null,
            $t['payload_hash'],
            $t['residency'],
            $t['redactions'] ?? [],
            $t['replay'] ?? null,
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

    /** @return array{envelope: array<string, mixed>, transport: array<string, mixed>} */
    public function toArray(): array
    {
        $transport = [
            'stream_seq' => $this->stream_seq,
            'aggregate_key' => $this->aggregate_key,
            'aggregate_seq' => $this->aggregate_seq,
            'payload_hash' => $this->payload_hash,
            'residency' => $this->residency,
        ];

        if ($this->redactions !== []) {
            $transport['redactions'] = $this->redactions;
        }

        if ($this->replay !== null) {
            $transport['replay'] = $this->replay;
        }

        return [
            'envelope' => $this->event->toArray(),
            'transport' => array_filter($transport, static fn ($v) => $v !== null),
        ];
    }

    public function toJson(): string
    {
        return Jcs::encode($this->toArray());
    }
}
