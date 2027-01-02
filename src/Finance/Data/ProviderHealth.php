<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\CheckOutcome;

/** Evidence of a read-only connection check. */
final readonly class ProviderHealth
{
    /**
     * @param string|null $environment test|live as the provider verified it, if it can tell
     * @param array<string, scalar|null> $checks
     * @param CheckOutcome|null $outcome what the check showed, when the provider can tell, e.g. that the login was refused
     */
    public function __construct(
        public bool $ok,
        public ?string $environment = null,
        public ?string $accountKey = null,
        public array $checks = [],
        public string $message = '',
        public ?CheckOutcome $outcome = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (bool) ($data['ok'] ?? false),
            $data['environment'] ?? null,
            $data['account_key'] ?? null,
            (array) ($data['checks'] ?? []),
            (string) ($data['message'] ?? ''),
            is_string($data['outcome'] ?? null) ? CheckOutcome::tryFrom($data['outcome']) : null,
        );
    }

    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'environment' => $this->environment,
            'account_key' => $this->accountKey,
            'checks' => $this->checks,
            'message' => $this->message,
            'outcome' => $this->outcome?->value,
        ];
    }

    public function failed(string $check, string $message): self
    {
        // A failure found afterwards, such as the wrong account, is no success, whatever the provider said.
        return new self(false, $this->environment, $this->accountKey, [...$this->checks, $check => false], $message,
            $this->outcome === CheckOutcome::Accepted ? null : $this->outcome);
    }
}
