<?php

namespace Elcreator\aFina\Connections;

/**
 * Outcome of a connection check: the status it maps to and a reason without secrets.
 * `checked` is false when the provider has no check and only the settings were verified.
 */
final readonly class ConnectionCheck
{
    /** Statuses a check may set. */
    public const RESULTS = ['active', 'degraded', 'needs_reauth', 'error', 'pending_auth'];

    /** @param array<string, scalar|null> $checks */
    public function __construct(
        public string $status,
        public string $message = '',
        public array $checks = [],
        public bool $checked = true,
    ) {
        if (!in_array($status, self::RESULTS, true)) {
            throw new ConnectionException("A check cannot set the status {$status}.");
        }
    }

    public static function failed(string $message, array $checks = []): self
    {
        return new self('error', $message, $checks);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['status' => $this->status, 'ok' => $this->status === 'active', 'checked' => $this->checked, 'message' => $this->message, 'checks' => $this->checks];
    }
}
