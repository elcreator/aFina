<?php

namespace Elcreator\aFina\Finance\Data;

use Elcreator\aFina\Finance\FinanceException;

/**
 * A notification whose authenticity the provider proved. Only verify() should
 * build one; it is stored (encrypted) with the receipt and normalized later.
 */
final readonly class VerifiedNotification
{
    /**
     * @param string $environment test|live as verified from the provider (e.g. livemode), not from the route
     * @param array<string, mixed> $data verified fields normalize() needs, JSON-encodable
     */
    public function __construct(
        public string $providerEventId,
        public string $eventType,
        public string $environment,
        public string $accountKey,
        public string $bodyHash,
        public array $data = [],
    ) {
        if ($providerEventId === '' || strlen($providerEventId) > 191) {
            throw new FinanceException('A provider event id is 1 to 191 bytes.');
        }

        if (!preg_match('/^sha256:[0-9a-f]{64}$/D', $bodyHash)) {
            throw new FinanceException('The body hash is sha256:<hex>.');
        }
    }

    public static function hashBody(string $rawBody): string
    {
        return 'sha256:' . hash('sha256', $rawBody);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['provider_event_id'],
            (string) $data['event_type'],
            (string) $data['environment'],
            (string) $data['account_key'],
            (string) $data['body_hash'],
            (array) ($data['data'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'provider_event_id' => $this->providerEventId,
            'event_type' => $this->eventType,
            'environment' => $this->environment,
            'account_key' => $this->accountKey,
            'body_hash' => $this->bodyHash,
            'data' => $this->data,
        ];
    }
}
