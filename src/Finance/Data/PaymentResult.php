<?php

namespace Elcreator\aFina\Finance\Data;

/** Provider answer to create(); money facts arrive separately as verified notifications. */
final readonly class PaymentResult
{
    /** @param array<string, scalar|null> $evidence normalized, without secrets */
    public function __construct(
        public OutcomeStatus $status,
        public ?string $remotePaymentId = null,
        public ?string $redirectUrl = null,
        public ?string $errorCode = null,
        public array $evidence = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            OutcomeStatus::from((string) ($data['status'] ?? '')),
            $data['remote_payment_id'] ?? null,
            $data['redirect_url'] ?? null,
            $data['error_code'] ?? null,
            (array) ($data['evidence'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'remote_payment_id' => $this->remotePaymentId,
            'redirect_url' => $this->redirectUrl,
            'error_code' => $this->errorCode,
            'evidence' => $this->evidence,
        ];
    }
}
