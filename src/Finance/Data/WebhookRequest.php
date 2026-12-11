<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Connections\ConnectionInterface;

/**
 * An unverified inbound notification: the exact raw body as received, before
 * any parsing. The route only selected the connection; that is not authentication.
 * Not to be confused with Webhooks\WebhookRequest, the connector webhook request.
 */
final readonly class WebhookRequest
{
    /**
     * @param array<string, string> $headers lowercase names
     * @param string|null $clientIp as the site's trusted proxy setup resolves it (`request()->ip()`); null when unknown,
     *                              so a provider that whitelists source IPs must refuse
     */
    public function __construct(
        public ConnectionInterface $connection,
        public string $rawBody,
        public array $headers,
        public \DateTimeImmutable $receivedAt,
        public ScopedCredentials $credentials,
        public ?string $clientIp = null,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
