<?php

namespace Elcreator\aFina\Connections;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;

/** Read model without credentials: safe to hand to the UI and to logs. */
final class Connection implements ConnectionInterface, HasPublicId
{
    public const STATUSES = ['pending_auth', 'active', 'degraded', 'needs_reauth', 'paused', 'disabled', 'error'];
    public const MANAGED_BY = ['ui', 'config'];
    /** Prefix of the account key a connection holds until its package binds the real one (accountKeyProvisional()). */
    public const PROVISIONAL_ACCOUNT_PREFIX = 'afina-provisional:';

    /** The provisional account key a connection holds until its real one is bound. */
    public static function provisionalAccountKey(string $connectionId): string
    {
        return self::PROVISIONAL_ACCOUNT_PREFIX . $connectionId;
    }
    public const SYNC_DIRECT = 'direct';
    public const SYNC_HOSTED = 'hosted';
    public const POLL_INSTANCE = 'instance';
    public const POLL_SERVICE = 'service';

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
        private string $syncMode = self::SYNC_DIRECT,
        private string $pollingOwner = self::POLL_INSTANCE,
        private ?\DateTimeImmutable $throttledUntil = null,
        private ?string $statusReason = null,
        private ?\DateTimeImmutable $statusChangedAt = null,
        private bool $accountKeyProvisional = false,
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

    /**
     * True while the account key is a stand-in of a provider whose account id is known only after the grant
     * (ConnectionSchema::$deferredAccount); its package binds the real key once (ConnectionManager::bindAccountKey()).
     */
    public function accountKeyProvisional(): bool
    {
        return $this->accountKeyProvisional;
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

    /** direct|hosted. Change it only through ConnectionRepository::switchSyncMode(). */
    public function syncMode(): string
    {
        return $this->syncMode;
    }

    /** instance|service: who polls this connection's remote side. */
    public function pollingOwner(): string
    {
        return $this->pollingOwner;
    }

    /**
     * Whether the instance polls. A local poller takes its checkpoint lease first and then
     * re-reads this (or takes the lease under the connection lock); a switch away from the
     * instance is refused while such a lease is live, so the two never poll at once.
     */
    public function pollsLocally(): bool
    {
        return $this->pollingOwner === self::POLL_INSTANCE;
    }

    /** UTC end of the provider's rate-limit window as last recorded by throttle(); it may be in the past. */
    public function throttledUntil(): ?\DateTimeImmutable
    {
        return $this->throttledUntil;
    }

    /** Whether the provider asked to wait until after $now (default: the current time). */
    public function isThrottled(?\DateTimeImmutable $now = null): bool
    {
        return $this->throttledUntil !== null && $this->throttledUntil > ($now ?? Carbon::now()->toDateTimeImmutable());
    }

    /** Reason given with the last status change through transitionStatus(); null after a change by upsert(). */
    public function statusReason(): ?string
    {
        return $this->statusReason;
    }

    /** UTC time of the last status change, null when it never changed since this was recorded. */
    public function statusChangedAt(): ?\DateTimeImmutable
    {
        return $this->statusChangedAt;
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
            'account_key_provisional' => $this->accountKeyProvisional,
            'status' => $this->status,
            'config' => $this->config,
            'config_revision' => $this->configRevision,
            'credentials_revision' => $this->credentialsRevision,
            'config_key' => $this->configKey,
            'managed_by' => $this->managedBy,
            'sync_mode' => $this->syncMode,
            'polling_owner' => $this->pollingOwner,
            'has_credentials' => $this->hasCredentials,
            'throttled_until' => $this->throttledUntil === null ? null : Timestamp::format($this->throttledUntil),
            'status_reason' => $this->statusReason,
            'status_changed_at' => $this->statusChangedAt === null ? null : Timestamp::format($this->statusChangedAt),
        ];
    }
}
