<?php

namespace Elcreator\aFina\Finance\Data;

/**
 * Provider answer to a subscription change: CONFIRMED with the state after it, PENDING (accepted; the state
 * follows by notification), REJECTED without effect (a safe error code such as `card_declined`) or UNKNOWN.
 * A timeout after sending is UNKNOWN or an exception, never REJECTED.
 */
final readonly class SubscriptionResult
{
    public function __construct(
        public OutcomeStatus $status,
        public ?SubscriptionState $state = null,
        public ?string $errorCode = null,
    ) {
    }

    public static function confirmed(SubscriptionState $state): self
    {
        return new self(OutcomeStatus::CONFIRMED, $state);
    }

    public static function pending(?SubscriptionState $state = null): self
    {
        return new self(OutcomeStatus::PENDING, $state);
    }

    public static function rejected(string $errorCode): self
    {
        return new self(OutcomeStatus::REJECTED, errorCode: $errorCode);
    }

    public static function unknown(): self
    {
        return new self(OutcomeStatus::UNKNOWN);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            OutcomeStatus::from((string) ($data['status'] ?? '')),
            is_array($data['state'] ?? null) ? SubscriptionState::fromArray($data['state']) : null,
            $data['error_code'] ?? null,
        );
    }

    public function toArray(): array
    {
        return ['status' => $this->status->value, 'state' => $this->state?->toArray(), 'error_code' => $this->errorCode];
    }
}
