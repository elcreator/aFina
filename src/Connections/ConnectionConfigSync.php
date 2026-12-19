<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Settings\SettingDecision;

/**
 * Brings the connections declared in `cms.settings.aFina.connections` into the database, for
 * `afina:connections:sync` (run by hand or on deploy). Each entry is
 * `{key, provider, type, environment, account_key, config, credentials_env: {secret: ENV_NAME}}`.
 * A package with connections of its own runs it on its own list with its providers as the scope.
 *
 * A new key creates a config-managed connection, a changed entry or secret updates it, and a
 * config-managed connection of a provider in scope whose key is gone is disabled, never deleted;
 * its entry coming back takes it back by a status move. The scope is the providers of the entries,
 * or the providers given: connections of other providers are never touched. A settings write keeps
 * the status stored under its row lock, so a status a connector set meanwhile stays, and it keeps
 * the settings the schema does not declare (the package's own) and a stored field bound after
 * connect; a config value that differs from such a field is reported as a warning. The source's
 * validation runs before anything is written. Secrets are read from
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
     * @param ?list<string> $providers the scope: only entries of these providers are applied (the rest are skipped)
     *     and only their connections disabled; null takes the providers of the entries
     * @return array{created: list<string>, updated: list<string>, disabled: list<string>, unchanged: list<string>,
     *     failed: array<string, string>, warnings: list<string>, skipped: list<string>} config keys by outcome; failures and warnings name no secret
     */
    public function sync(array $entries, ?string $actorId = 'config', ?array $providers = null): array
    {
        $report = ['created' => [], 'updated' => [], 'disabled' => [], 'unchanged' => [], 'failed' => [], 'warnings' => [], 'skipped' => []];
        $seen = [];
        $only = null;
        $scope = [];

        if ($providers !== null) {
            $only = [];

            foreach ($providers as $provider) {
                $only[trim((string) $provider)] = true;
            }
        }

        foreach (array_values($entries) as $i => $entry) {
            $key = is_array($entry) && is_string($entry['key'] ?? null) ? $entry['key'] : '#' . $i;
            $provider = is_array($entry) && is_scalar($entry['provider'] ?? null) ? trim((string) $entry['provider']) : '';

            if ($only !== null && !isset($only[$provider])) {
                $report['skipped'][] = $key;

                continue;
            }

            if ($provider !== '') {
                $scope[$provider] = true;
            }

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

        foreach (array_keys($only ?? $scope) as $provider) {
            foreach ($this->connections->list((string) $provider) as $connection) {
                $key = $connection->configKey();

                if ($connection->managedBy() !== 'config' || $key === null || isset($seen[$key]) || $connection->status() === 'disabled') {
                    continue;
                }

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
        $connection = $this->connections->getByConfigKey($key);
        [$schema, $type, $environment, $account] = $this->manager->binding($text('provider'), $text('type'), $text('environment'), $text('account_key'), $connection);
        $config = $this->manager->normalizeConfig($schema, $schema->withEnvironment(is_array($entry['config'] ?? null) ? $entry['config'] : [], $environment), $connection?->config() ?? []);
        $secrets = $this->secrets($key, $schema, $entry['credentials_env'] ?? [], $warnings);
        // No account in the entry of a provider that learns it from the grant: the connection's provisional or bound key stands.
        $provisional = ConnectionManager::provisional($schema, $account);

        if ($connection === null) {
            $other = $provisional ? null : $this->connections->find($schema->provider, $account, $environment);

            if ($other !== null) {
                throw new ConnectionRefused(ConnectionRefused::EXISTS, "Connection {$other->id()} has this provider, account and environment already"
                    . ($other->managedBy() === 'ui' ? ' and is managed in the manager' : '') . '.', 'key');
            }

            $this->manager->validateFields($schema, $config, $environment);
            $connection = $this->connections->upsert(new ConnectionChange($schema->provider, $type, $environment, $account, 'pending_auth', $config, null, $key, $provisional,
                new SettingDecision($actorId, origin: SettingDecision::FILE), array_values($secrets)));

            if ($secrets !== []) {
                $this->connections->replaceCredentials($connection->id(), 0, $secrets);
            }

            $this->manager->wakeParked($this->manager->test($connection->id(), $actorId)->connection, 'connection_created');

            return 'created';
        }

        if ([$connection->provider(), $connection->type(), $connection->environment(), $provisional ? '' : $connection->accountKey()] !== [$schema->provider, $type, $environment, $account]) {
            throw ConnectionRefused::invalid('key', "Connection {$connection->id()} of this key has another provider, type, account or environment;"
                . ' a binding never changes: give the new one its own key.');
        }

        $changed = false;
        $merged = $this->merge($schema, $config, $connection->config(), $key, $warnings);
        $this->manager->validateFields($schema, $merged, $environment, $connection);

        if (!self::same($merged, $connection->config())) {
            // Merged again from the row under its lock: settings the package wrote since the read above stay,
            // and so does a status moved meanwhile.
            $this->connections->withLock($connection->id(), function (Connection $current) use ($schema, $config, $key, $merged, $actorId, $secrets, &$changed) {
                $ignored = [];
                $locked = $this->merge($schema, $config, $current->config(), $key, $ignored);

                if (!self::same($locked, $merged)) {
                    // The package wrote meanwhile: what is written now is checked, not what was checked above.
                    $this->manager->validateFields($schema, $locked, $current->environment(), $current);
                }

                $merged = $locked;

                if (!self::same($merged, $current->config())) {
                    $this->connections->upsert(new ConnectionChange($current->provider(), $current->type(), $current->environment(), $current->accountKey(),
                        $current->status(), $merged, $current->configRevision(), $key, decision: new SettingDecision($actorId, origin: SettingDecision::FILE), secrets: array_values($secrets)));
                    $changed = true;
                }
            });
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

        $this->manager->wakeParked($this->manager->test($connection->id(), $actorId)->connection, 'connection_updated');

        return 'updated';
    }

    /**
     * The settings to store: the declared ones from config, in schema order, except a field bound
     * after connect that holds a value already (kept, a differing config value only warned about),
     * then the stored settings the schema does not declare, as they are.
     *
     * @param array<string, mixed> $declared
     * @param array<string, mixed> $stored
     * @param list<string> $warnings
     * @return array<string, mixed>
     */
    private function merge(ConnectionSchema $schema, array $declared, array $stored, string $key, array &$warnings): array
    {
        $out = [];
        $keys = [];

        foreach ($schema->publicFields() as $field) {
            $keys[$field->key] = true;
            $have = $stored[$field->key] ?? null;

            if ($field->boundAfterConnect && $have !== null && $have !== '' && $have !== []) {
                if (array_key_exists($field->key, $declared) && $declared[$field->key] !== $have) {
                    $warnings[] = "{$key}: {$field->key} is bound after connecting and keeps its stored value; the config value differs.";
                }

                $out[$field->key] = $have;
            } elseif (array_key_exists($field->key, $declared)) {
                $out[$field->key] = $declared[$field->key];
            }
        }

        return $out + array_diff_key($stored, $keys);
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

    /**
     * The same settings, in any order of the object keys: a package that wrote its own keys first
     * leaves nothing to write.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function same(array $a, array $b): bool
    {
        return ConfigEquality::same($a, $b);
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
