<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Finance\FinanceException;

/**
 * Immutable attempt context, frozen on the payment when it is created. Callbacks
 * and jobs reuse the stored context; nothing later converts test to live.
 * Not to be confused with Jobs\ExecutionContext, the scope of a background job.
 */
final readonly class ExecutionContext
{
    public const ENVIRONMENTS = ['test', 'live'];

    public function __construct(
        public string $environment,
        public string $connectionId,
        public string $accountKey,
        public string $correlationId,
        public ?string $actorId = null,
        public ?string $causationId = null,
        public string $collectionOwner = 'afina',
    ) {
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new FinanceException('An execution context is test or live; an unknown environment is not accepted for writes.');
        }

        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $correlationId)) {
            throw new FinanceException('The correlation id is a lowercase UUID.');
        }

        if (strlen((string) $causationId) > 64 || strlen((string) $actorId) > 64) {
            throw new FinanceException('Actor and causation ids are at most 64 bytes.');
        }
    }

    /** @param array<string, mixed> $data the toArray() form */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['environment'] ?? ''),
            (string) ($data['connectionId'] ?? ''),
            (string) ($data['accountKey'] ?? ''),
            (string) ($data['correlationId'] ?? ''),
            isset($data['actorId']) ? (string) $data['actorId'] : null,
            isset($data['causationId']) ? (string) $data['causationId'] : null,
            (string) ($data['collectionOwner'] ?? 'afina'),
        );
    }

    /** Canonical event `context` member; optional members are omitted, never null. */
    public function toArray(): array
    {
        return array_filter([
            'environment' => $this->environment,
            'collectionOwner' => $this->collectionOwner,
            'connectionId' => $this->connectionId,
            'accountKey' => $this->accountKey,
            'actorId' => $this->actorId,
            'correlationId' => $this->correlationId,
            'causationId' => $this->causationId,
        ], static fn ($value) => $value !== null);
    }

    public function withCausation(string $causationId): self
    {
        return new self($this->environment, $this->connectionId, $this->accountKey, $this->correlationId, $this->actorId, $causationId, $this->collectionOwner);
    }

    /** The same attempt context with the actor of a later instruction, e.g. the manager who refunded. */
    public function withActor(?string $actorId): self
    {
        return new self($this->environment, $this->connectionId, $this->accountKey, $this->correlationId, $actorId, $this->causationId, $this->collectionOwner);
    }
}
