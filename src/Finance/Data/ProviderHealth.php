<?php

namespace Elcreator\aFina\Finance\Data;

/** Evidence of a read-only connection check. */
final readonly class ProviderHealth
{
    /**
     * @param string|null $environment test|live as the provider verified it, if it can tell
     * @param array<string, scalar|null> $checks
     */
    public function __construct(
        public bool $ok,
        public ?string $environment = null,
        public ?string $accountKey = null,
        public array $checks = [],
        public string $message = '',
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
        ];
    }

    public function failed(string $check, string $message): self
    {
        return new self(false, $this->environment, $this->accountKey, [...$this->checks, $check => false], $message);
    }
}
