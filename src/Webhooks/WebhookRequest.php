<?php

namespace Elcreator\aFina\Webhooks;

/**
 * The request as received: the exact raw body (signatures cover it) and lowercase header names.
 * Not to be confused with Finance\Data\WebhookRequest, a payment provider notification with its connection.
 */
final readonly class WebhookRequest
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $rawBody,
        public array $headers,
        public \DateTimeImmutable $receivedAt = new \DateTimeImmutable(),
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
