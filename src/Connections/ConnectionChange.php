<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Settings\SettingDecision;

/**
 * Create or update request. The binding (provider, account key, environment) is
 * immutable: a different binding is a different connection. On update only
 * status and config change, guarded by the expected config revision.
 */
final class ConnectionChange
{
    /**
     * @param array<string, mixed>|null $config null keeps the stored config
     * @param ?int $expectedRevision required when the binding already exists
     * @param ?string $configKey set for configuration-managed bindings only
     * @param bool $provisionalAccount create with a provisional account key (the given one is ignored), see
     *        Connection::accountKeyProvisional()
     * @param ?SettingDecision $decision who changes it and why, for the settings history
     * @param list<string> $secrets credentials saved together with the config, which are stored after it: only hides
     *        them in the settings history, where a public setting repeats one
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $type,
        public readonly string $environment,
        public readonly string $accountKey,
        public readonly string $status = 'pending_auth',
        public readonly ?array $config = null,
        public readonly ?int $expectedRevision = null,
        public readonly ?string $configKey = null,
        public readonly bool $provisionalAccount = false,
        public readonly ?SettingDecision $decision = null,
        #[\SensitiveParameter] public readonly array $secrets = [],
    ) {
    }
}
