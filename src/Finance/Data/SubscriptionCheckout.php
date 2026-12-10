<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Events\Timestamp;

/**
 * Provider answer to RecurringProvider::checkout(): PENDING with the page to send the customer to, REJECTED
 * with a safe error code, or UNKNOWN. The subscription itself is reported later, by notification.
 */
final readonly class SubscriptionCheckout
{
    /**
     * @param array<string, scalar|null> $evidence normalized, without secrets
     * @param \DateTimeImmutable|null $expiresAt when the provider closes the page on its own (e.g. Stripe `expires_at`);
     *        null when it did not say
     */
    public function __construct(
        public OutcomeStatus $status,
        public ?string $checkoutRef = null,
        public ?string $redirectUrl = null,
        public ?string $errorCode = null,
        public array $evidence = [],
        public ?\DateTimeImmutable $expiresAt = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            OutcomeStatus::from((string) ($data['status'] ?? '')),
            $data['checkout_ref'] ?? null,
            $data['redirect_url'] ?? null,
            $data['error_code'] ?? null,
            (array) ($data['evidence'] ?? []),
            is_string($data['expires_at'] ?? null) ? Timestamp::parse($data['expires_at']) : null,
        );
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'checkout_ref' => $this->checkoutRef,
            'redirect_url' => $this->redirectUrl,
            'error_code' => $this->errorCode,
            'evidence' => $this->evidence,
            'expires_at' => $this->expiresAt === null ? null : Timestamp::format($this->expiresAt),
        ];
    }
}
