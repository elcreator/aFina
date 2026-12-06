<?php

namespace Elcreator\aFina\Webhooks;

/** Verifier and processor per provider id; only code-registered classes are ever run. */
final class WebhookRegistry
{
    /** @var array<string, array{ConnectorWebhookVerifierInterface, ConnectorWebhookProcessorInterface|null}> */
    private array $entries = [];

    public function register(string $provider, ConnectorWebhookVerifierInterface $verifier, ?ConnectorWebhookProcessorInterface $processor = null): void
    {
        $this->entries[$provider] = [$verifier, $processor];
    }

    public function verifier(string $provider): ?ConnectorWebhookVerifierInterface
    {
        return ($this->entries[$provider] ?? [null])[0];
    }

    public function processor(string $provider): ?ConnectorWebhookProcessorInterface
    {
        return ($this->entries[$provider] ?? [null, null])[1];
    }
}
