<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Security\CryptException;

/**
 * Brings the connections declared in `cms.settings.aFina.connections` into the database, for
 * `afina:connections:sync` (run by hand or on deploy). Each entry is
 * `{key, provider, type, environment, account_key, config, credentials_env: {secret: ENV_NAME}}`.
 *
 * A new key creates a config-managed connection, a changed entry or secret updates it, and a
 * config-managed connection whose key is gone is disabled, never deleted; its entry coming back takes
 * it back by a status move. A settings write keeps the status stored under its row lock, so a status
 * a connector set meanwhile stays. Secrets are read from
 * the named environment variables only, compared with the stored ones and never printed or
 * logged; an unset variable leaves the stored secret alone. A second run without changes writes
 * nothing. A connection is checked only when something about it changed.
 */
final class ConnectionConfigSync
{
    public const KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,190}$/D';
    private const ENV_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D';

    /** @var \Closure(string): ?string */
    private \Closure $env;

    /** @param (callable(string): ?string)|null $env reads one environment variable; null when unset */
    public function __construct(private ConnectionRepository $connections, private ConnectionManager $manager, ?callable $env = null)
    {
        $this->env = $env === null ? self::environment(...) : \Closure::fromCallable($env);
    }

    /**
     * @param array<array-key, mixed> $entries
     * @return array{created: list<string>, updated: list<string>, disabled: list<string>, unchanged: list<string>,
     *     failed: array<string, string>, warnings: list<string>} config keys by outcome; failures and warnings name no secret
     */
    public function sync(array $entries, ?string $actorId = 'config'): array
    {
        $report = ['created' => [], 'updated' => [], 'disabled' => [], 'unchanged' => [], 'failed' => [], 'warnings' => []];
        $seen = [];

        foreach (array_values($entries) as $i => $entry) {
            $key = is_array($entry) && is_string($entry['key'] ?? null) ? $entry['key'] : '#' . $i;

            try {
                if (isset($seen[$key])) {
                    throw ConnectionRefused::invalid('key', 'The key is used by an earlier entry.');
                }

                $seen[$key] = true;
                $report[$this->entry($key, is_array($entry) ? $entry : [], $report['warnings'], $actorId)][] = $key;
            } catch (ConnectionException|CryptException $e) {
                // Messages name fields and ids, never values: ConnectionManager, the repository and Crypt promise that.
                $report['failed'][$key] = $e->getMessage();
            }
        }

        foreach ($this->connections->list() as $connection) {
            $key = $connection->configKey();

            if ($connection->managedBy() !== 'config' || $key === null || isset($seen[$key])) {
                continue;
            }

            if ($connection->status() !== 'disabled') {
                try {
                    $this->connections->transitionStatus($connection->id(), 'disabled', 'removed_from_config');
                    $report['disabled'][] = $key;
                } catch (ConnectionException $e) {
                    $report['failed'][$key] = $e->getMessage();
                }
            }
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string> $warnings
     * @return 'created'|'updated'|'unchanged'
     */
    private function entry(string $key, array $entry, array &$warnings, ?string $actorId): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ConnectionRefused::invalid('key', 'Each entry needs a key: letters, digits, dot, dash or underscore, at most 191.');
        }

        $text = static fn (string $name) => is_scalar($entry[$name] ?? null) ? (string) $entry[$name] : '';
        [$schema, $type, $environment, $account] = $this->manager->binding($text('provider'), $text('type'), $text('environment'), $text('account_key'));
        $config = $this->manager->normalizeConfig($schema, is_array($entry['config'] ?? null) ? $entry['config'] : []);
        $secrets = $this->secrets($key, $schema, $entry['credentials_env'] ?? [], $warnings);
        $connection = $this->connections->getByConfigKey($key);

        if ($connection === null) {
            foreach ($this->connections->list($schema->provider) as $other) {
                if ($other->environment() === $environment && $other->accountKey() === $account) {
                    throw new ConnectionRefused(ConnectionRefused::EXISTS, "Connection {$other->id()} has this provider, account and environment already"
                        . ($other->managedBy() === 'ui' ? ' and is managed in the manager' : '') . '.', 'key');
                }
            }

            $connection = $this->connections->upsert(new ConnectionChange($schema->provider, $type, $environment, $account, 'pending_auth', $config, null, $key));

            if ($secrets !== []) {
                $this->connections->replaceCredentials($connection->id(), 0, $secrets);
            }

            $this->manager->test($connection->id(), $actorId);

            return 'created';
        }

        if ([$connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey()] !== [$schema->provider, $type, $environment, $account]) {
            throw ConnectionRefused::invalid('key', "Connection {$connection->id()} of this key has another provider, type, account or environment;"
                . ' a binding never changes: give the new one its own key.');
        }

        $changed = false;

        if ($config !== $connection->config()) {
            // The status stored now, under the row lock: a status moved since the read above stays.
            $this->connections->withLock($connection->id(), fn (Connection $current) => $this->connections->upsert($this->change($connection, $current->status(), $config, $key)));
            $changed = true;
        }

        if ($connection->status() === 'disabled') {
            try {
                $this->connections->transitionStatus($connection->id(), 'pending_auth', null, ['disabled']);
                $changed = true;
            } catch (StatusTransitionException) {
                // Moved out of disabled meanwhile: that status stands.
            }
        }

        $stored = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];
        $update = array_filter($secrets, static fn (string $value, string $name) => !hash_equals((string) ($stored[$name] ?? ''), $value), ARRAY_FILTER_USE_BOTH);

        if ($update !== []) {
            $this->connections->replaceCredentials($connection->id(), $connection->credentialsRevision(), $update);
            $changed = true;
        }

        if (!$changed) {
            return 'unchanged';
        }

        $this->manager->test($connection->id(), $actorId);

        return 'updated';
    }

    /**
     * @param list<string> $warnings
     * @return array<string, string>
     */
    private function secrets(string $key, ConnectionSchema $schema, mixed $names, array &$warnings): array
    {
        if (!is_array($names)) {
            throw ConnectionRefused::invalid('credentials_env', 'credentials_env maps secret fields to environment variable names.');
        }

        $values = [];

        foreach ($names as $field => $name) {
            if (!is_string($name) || preg_match(self::ENV_PATTERN, $name) !== 1) {
                throw ConnectionRefused::invalid('credentials_env.' . $field, 'An environment variable name is letters, digits and underscores.');
            }

            $value = ($this->env)($name);

            if ($value === null || $value === '') {
                $warnings[] = "{$key}: the environment variable {$name} is not set; the stored " . (is_string($field) ? $field : '?') . ' stays.';
                // Validated with a placeholder so a wrong field name still fails.
                $this->manager->normalizeCredentials($schema, [$field => 'x']);

                continue;
            }

            $values[$field] = $value;
        }

        return $this->manager->normalizeCredentials($schema, $values);
    }

    private function change(Connection $connection, string $status, ?array $config, string $key): ConnectionChange
    {
        return new ConnectionChange($connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(), $status, $config, $connection->configRevision(), $key);
    }

    private static function environment(string $name): ?string
    {
        $value = getenv($name);

        if (!is_string($value)) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return is_string($value) ? $value : null;
    }
}
