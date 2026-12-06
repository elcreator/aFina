<?php

namespace Elcreator\aFina\Connections;

/** Read model without credentials: safe to hand to the UI and to logs. */
final class Connection implements ConnectionInterface
{
    public const STATUSES = ['pending_auth', 'active', 'degraded', 'needs_reauth', 'paused', 'disabled', 'error'];
    public const MANAGED_BY = ['ui', 'config'];

    /**
     * @param array<string, mixed> $config
     * @param list<string> $capabilities
     */
    public function __construct(
        private string $id,
        private string $provider,
        private string $type,
        private string $environment,
        private string $accountKey,
        private string $status,
        private array $config,
        private int $configRevision,
        private int $credentialsRevision,
        private ?string $configKey,
        private bool $hasCredentials,
        private string $publicId = '',
        private string $managedBy = 'ui',
        private array $capabilities = [],
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function environment(): string
    {
        return $this->environment;
    }

    public function accountKey(): string
    {
        return $this->accountKey;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function capabilities(): array
    {
        return $this->capabilities;
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->config;
    }

    public function configRevision(): int
    {
        return $this->configRevision;
    }

    public function credentialsRevision(): int
    {
        return $this->credentialsRevision;
    }

    public function configKey(): ?string
    {
        return $this->configKey;
    }

    /** Random uuid for webhook URLs; unlike the id it is meant to be exposed. */
    public function publicId(): string
    {
        return $this->publicId;
    }

    /** ui|config */
    public function managedBy(): string
    {
        return $this->managedBy;
    }

    public function hasCredentials(): bool
    {
        return $this->hasCredentials;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'public_id' => $this->publicId,
            'provider' => $this->provider,
            'type' => $this->type,
            'environment' => $this->environment,
            'account_key' => $this->accountKey,
            'status' => $this->status,
            'config' => $this->config,
            'config_revision' => $this->configRevision,
            'credentials_revision' => $this->credentialsRevision,
            'config_key' => $this->configKey,
            'managed_by' => $this->managedBy,
            'has_credentials' => $this->hasCredentials,
        ];
    }
}
