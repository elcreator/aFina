<?php

namespace Elcreator\aFina\Jobs;

/**
 * Immutable scope a job runs in. Source, connection and environment are part of the
 * deduplication scope; '' means "none" / "default", as in the kernel tables.
 * Not to be confused with Finance\Data\ExecutionContext, the context of a payment attempt.
 */
final readonly class ExecutionContext
{
    public function __construct(
        public string $source,
        public string $connectionId = '',
        public string $environment = '',
        public ?string $correlationId = null,
    ) {
        if ($source === '' || strlen($source) > 64 || strlen($connectionId) > 36 || strlen($environment) > 32
            || ($correlationId !== null && ($correlationId === '' || strlen($correlationId) > 64))) {
            throw new JobException('Job context needs a source of 1 to 64 bytes, a connection id of at most 36, an environment of at most 32 and a correlation id of 1 to 64.');
        }
    }

    /** @return array{source: string, connection_id: string, environment: string, correlation_id?: string} */
    public function toArray(): array
    {
        return ['source' => $this->source, 'connection_id' => $this->connectionId, 'environment' => $this->environment]
            + ($this->correlationId === null ? [] : ['correlation_id' => $this->correlationId]);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['source'] ?? ''),
            (string) ($data['connection_id'] ?? ''),
            (string) ($data['environment'] ?? ''),
            isset($data['correlation_id']) ? (string) $data['correlation_id'] : null,
        );
    }
}
