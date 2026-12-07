<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Support\Facades\DB;

/**
 * Creates and changes connections for the manager module, the console, the AI agent tools and
 * `afina:connections:sync`. The fields come from the provider's schema ({@see ConnectionSources}):
 * unknown fields and wrong types are refused, secret fields go to the encrypted credentials only
 * and never to `config`. After a change the connection is checked where its provider can; the
 * outcome sets the status (active, error, ...), and a connection still missing a required setting
 * or secret stays `pending_auth`.
 *
 * Connections managed in config are read-only here: `afina:connections:sync` changes them.
 */
final class ConnectionManager
{
    private const ACCOUNT_PATTERN = '/^[^\x00-\x1F\x7F]{0,191}$/Du';

    public function __construct(
        private ConnectionRepository $connections,
        private ConnectionSources $sources,
        private ?SubscriptionRegistry $subscriptions = null,
    ) {
    }

    /** @return list<ConnectionSchema> */
    public function schemas(): array
    {
        return $this->sources->schemas();
    }

    /** @throws ConnectionRefused when no installed package declares the provider */
    public function schema(string $provider): ConnectionSchema
    {
        return $this->sources->schema($provider) ?? throw ConnectionRefused::invalid('provider', $provider === ''
            ? 'A provider is required.'
            : "No installed package offers connections of the provider {$provider}.");
    }

    public function get(string $id): Connection
    {
        try {
            return $this->connections->get($id);
        } catch (ConnectionException) {
            throw new ConnectionRefused(ConnectionRefused::NOT_FOUND, 'No aFina connection has this id.', 'connection');
        }
    }

    /**
     * @param array<string, mixed> $config public settings
     * @param array<string, mixed> $credentials secret settings
     */
    public function create(string $provider, string $type, string $environment, string $accountKey, array $config = [], array $credentials = [], ?string $actorId = null): ConnectionSaved
    {
        [$schema, $type, $environment, $accountKey] = $this->binding($provider, $type, $environment, $accountKey);
        $config = $this->normalizeConfig($schema, $config);
        $credentials = $this->normalizeCredentials($schema, $credentials);

        if (($existing = $this->find($provider, $environment, $accountKey)) !== null) {
            throw new ConnectionRefused(ConnectionRefused::EXISTS, "A {$provider} connection for this account and environment exists already ({$existing->id()}); change that one.", 'account');
        }

        $connection = $this->connections->upsert(new ConnectionChange($provider, $type, $environment, $accountKey, 'pending_auth', $config));

        if ($credentials !== []) {
            try {
                $this->connections->replaceCredentials($connection->id(), 0, $credentials);
            } catch (\Throwable $e) {
                // No half-made connection (one without its secrets would block a retry as "exists").
                $this->connections->delete($connection->id(), $connection->configRevision());

                throw $e;
            }
        }

        return $this->test($connection->id(), $actorId);
    }

    /**
     * Replaces the public settings (settings left out are removed) and sets the given secrets,
     * then checks the connection once. Stored settings the schema does not declare (written by
     * the provider's package itself, such as an env variable name) are kept as they are.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $credentials empty values keep the stored secret
     */
    public function update(string $id, int $expectedRevision, array $config, array $credentials = [], ?string $actorId = null): ConnectionSaved
    {
        $connection = $this->editable($id);
        $schema = $this->schema($connection->provider());
        $declared = array_flip(array_map(static fn (ConnectionField $f) => $f->key, $schema->publicFields()));
        $kept = array_diff_key($connection->config(), $declared);

        foreach ($kept as $key => $value) {
            // Passed back unchanged (an agent or the console merges the stored settings first) is fine.
            if (array_key_exists($key, $config) && $config[$key] === $value) {
                unset($config[$key]);
            }
        }

        $config = $this->normalizeConfig($schema, $config) + $kept;
        $credentials = $this->normalizeCredentials($schema, $credentials);

        if ($connection->configRevision() !== $expectedRevision) {
            throw $this->conflict($connection);
        }

        if ($config !== $connection->config()) {
            $this->write($connection, $config, $expectedRevision);
        }

        if ($credentials !== []) {
            $this->replaceCredentials($connection, $credentials, null);
        }

        return $this->test($id, $actorId);
    }

    /**
     * Sets the given secrets; empty values are skipped and stored secrets not given stay.
     *
     * @param array<string, mixed> $credentials
     * @param ?int $expectedRevision the credentials revision seen; null takes the current one
     */
    public function setCredentials(string $id, array $credentials, ?int $expectedRevision = null, ?string $actorId = null): ConnectionSaved
    {
        $connection = $this->editable($id);
        $credentials = $this->normalizeCredentials($this->schema($connection->provider()), $credentials);

        if ($credentials === []) {
            throw ConnectionRefused::invalid('credentials', 'Enter at least one secret value.');
        }

        $this->replaceCredentials($connection, $credentials, $expectedRevision);

        return $this->test($id, $actorId);
    }

    /** @return list<string> keys of the secrets stored for the connection, never their values */
    public function storedSecretKeys(string $id): array
    {
        $connection = $this->get($id);

        return $connection->hasCredentials() ? array_keys($this->connections->credentials($id)) : [];
    }

    /**
     * Stops the connection's use; disabling a disabled connection changes nothing. A status move
     * only: the config revision stays, and the reason (scrubbed of secrets) is shown with the status.
     * An expected revision is compared under the row lock of the move.
     */
    public function disable(string $id, ?int $expectedRevision = null, ?string $reason = null): Connection
    {
        $connection = $this->editable($id);

        return $this->atRevision($connection, $expectedRevision, fn () => $this->connections->transitionStatus($id, 'disabled', $reason === '' ? null : $reason));
    }

    /** Takes a disabled or paused connection back into use, then checks it. */
    public function enable(string $id, ?int $expectedRevision = null, ?string $actorId = null): ConnectionSaved
    {
        $connection = $this->editable($id);

        $this->atRevision($connection, $expectedRevision, function () use ($id) {
            try {
                $this->connections->transitionStatus($id, 'pending_auth', null, ['disabled', 'paused']);
            } catch (StatusTransitionException) {
                // Not disabled or paused (any more): the check below is all enabling does then.
            }
        });

        return $this->test($id, $actorId);
    }

    /**
     * Deletes a connection nothing depends on any more: no waiting deliveries, no unsettled
     * operations, no external references, no poller at work and nothing a source holds on to
     * (Finance: payments). Otherwise refused with the reasons; disabling is the alternative.
     * Its checkpoints go with it; its mappings and webhook receipts stay (ConnectionRepository::delete()).
     */
    public function delete(string $id, ?int $expectedRevision = null): void
    {
        $connection = $this->editable($id);

        if ($expectedRevision !== null && $expectedRevision !== $connection->configRevision()) {
            throw $this->conflict($connection);
        }

        $blockers = $this->deleteBlockers($connection);

        if ($blockers !== []) {
            throw new ConnectionRefused(ConnectionRefused::IN_USE, 'The connection is still in use: ' . implode(' ', $blockers) . ' Disable it instead.', 'connection', $blockers);
        }

        try {
            $this->connections->delete($id, $connection->configRevision());
        } catch (ConnectionBusyException) {
            throw new ConnectionRefused(ConnectionRefused::IN_USE, 'The connection is still in use: a poller holds its checkpoint lease right now. Disable it instead.', 'connection',
                ['A poller holds its checkpoint lease right now.']);
        } catch (ConnectionException) {
            throw $this->conflict($connection);
        }
    }

    /**
     * Checks the connection and records the outcome. A required setting or secret that is not
     * stored does not skip the check: the provider's package may take it from elsewhere (such
     * as an environment variable it names in the settings). If the check then fails, the status
     * is `pending_auth` with what is missing rather than `error`. The status of a disabled or
     * paused connection never changes here.
     */
    public function test(string $id, ?string $actorId = null): ConnectionSaved
    {
        $connection = $this->get($id);
        $schema = $this->sources->schema($connection->provider());
        $secrets = [];
        $missing = [];

        if ($schema === null) {
            $check = ConnectionCheck::failed("No installed package offers connections of the provider {$connection->provider()}.");
        } else {
            try {
                $secrets = $connection->hasCredentials() ? $this->connections->credentials($id) : [];
                $missing = $this->missing($schema, $connection->config(), $secrets);
                $check = $this->check($connection, $actorId, $secrets);

                if ($missing !== [] && (!$check->checked || !in_array($check->status, ['active', 'degraded'], true))) {
                    $check = new ConnectionCheck('pending_auth', trim('Missing: ' . implode(', ', $missing) . '. ' . $check->message), $check->checks, $check->checked);
                } else {
                    // The service accepted the connection: whatever is not stored, its package found elsewhere.
                    $missing = [];
                }
            } catch (CryptException) {
                $check = ConnectionCheck::failed('The stored credentials cannot be decrypted; check AFINA_SECRET or enter them again.');
            }
        }

        $connection = $this->connections->recordCheck($id, $check->toArray(), $check->status);

        return new ConnectionSaved($connection, $check, $missing);
    }

    /** @return array<string, mixed>|null the last recorded check */
    public function lastCheck(string $id): ?array
    {
        return $this->connections->lastCheck($id);
    }

    /** @return list<string> why the connection cannot be deleted now */
    public function deleteBlockers(Connection $connection): array
    {
        $out = [];
        $consumers = $this->consumersOf($connection);

        if ($consumers !== []) {
            $waiting = DB::connection()->table('afina_deliveries')->whereIn('consumer_id', $consumers)
                ->whereIn('status', [DeliveryStatus::QUEUED, DeliveryStatus::RETRY, DeliveryStatus::RUNNING])->count();

            if ($waiting > 0) {
                $out[] = "{$waiting} deliveries of its consumers (" . implode(', ', $consumers) . ') are still waiting.';
            }
        }

        $operations = DB::connection()->table('afina_operations')->where('connection_id', $connection->id())
            ->whereIn('state', [OperationState::PENDING->value, OperationState::RUNNING->value, OperationState::UNKNOWN->value])->count();

        if ($operations > 0) {
            $out[] = "{$operations} operations on it are not settled.";
        }

        $references = DB::connection()->table('afina_external_refs')->where('connection_id', $connection->id())->count();

        if ($references > 0) {
            $out[] = "{$references} external references link its records to records at the service; they are kept for good, and a new connection would not find them and could create duplicates.";
        }

        if ($this->connections->hasLivePollLease($connection->id())) {
            $out[] = 'A poller holds its checkpoint lease right now.';
        }

        return [...$out, ...$this->sources->deleteBlockers($connection)];
    }

    /**
     * @return array{0: ConnectionSchema, 1: string, 2: string, 3: string} schema, type, environment and account key
     */
    public function binding(string $provider, string $type, string $environment, string $accountKey): array
    {
        $schema = $this->schema(trim($provider));
        $type = trim($type) === '' ? $schema->type : trim($type);
        $environment = trim($environment) === '' ? (in_array('live', $schema->environments, true) ? 'live' : $schema->environments[0]) : trim($environment);
        $accountKey = trim($accountKey);

        if ($type !== $schema->type) {
            throw ConnectionRefused::invalid('type', "Connections of {$schema->provider} are of type {$schema->type}.");
        }

        if (!in_array($environment, $schema->environments, true)) {
            throw ConnectionRefused::invalid('environment', "The environment is one of: " . implode(', ', $schema->environments) . '.');
        }

        if (preg_match(self::ACCOUNT_PATTERN, $accountKey) !== 1) {
            throw ConnectionRefused::invalid('account', 'The account is at most 191 characters without control characters.');
        }

        return [$schema, $type, $environment, $accountKey];
    }

    /**
     * The public settings as the schema types them. Empty values are left out; an unknown
     * setting, a secret, a wrong type or a missing required setting is refused.
     *
     * @param array<array-key, mixed> $config
     * @return array<string, scalar>
     */
    public function normalizeConfig(ConnectionSchema $schema, array $config): array
    {
        $out = [];

        foreach ($config as $key => $value) {
            $field = is_string($key) ? $schema->field($key) : null;

            if ($field === null) {
                throw ConnectionRefused::invalid('config.' . $key, "{$schema->provider} has no setting " . (is_string($key) ? $key : '?') . '.');
            }

            if ($field->secret) {
                throw ConnectionRefused::invalid('config.' . $key, "{$key} is a secret: enter it as a credential, never as a setting.");
            }

            if ($value !== null && $value !== '') {
                $out[$key] = $this->value($field, $value, 'config.' . $key);
            }
        }

        foreach ($schema->publicFields() as $field) {
            if ($field->required && !array_key_exists($field->key, $out)) {
                throw ConnectionRefused::invalid('config.' . $field->key, "The setting {$field->key} is required.");
            }
        }

        // Schema order, so an unchanged form compares equal to the stored settings.
        $ordered = [];

        foreach ($schema->publicFields() as $field) {
            if (array_key_exists($field->key, $out)) {
                $ordered[$field->key] = $out[$field->key];
            }
        }

        return $ordered;
    }

    /**
     * Secret values by key; empty values are left out. A key that is not a secret of the schema is refused.
     *
     * @param array<array-key, mixed> $credentials
     * @return array<string, string>
     */
    public function normalizeCredentials(ConnectionSchema $schema, array $credentials): array
    {
        $out = [];

        foreach ($credentials as $key => $value) {
            $field = is_string($key) ? $schema->field($key) : null;

            if ($field === null || !$field->secret) {
                throw ConnectionRefused::invalid('credentials.' . $key, $field === null
                    ? "{$schema->provider} has no secret " . (is_string($key) ? $key : '?') . '.'
                    : "{$key} is a setting, not a secret.");
            }

            if ($value === null || $value === '') {
                continue;
            }

            if (!is_string($value) && !is_int($value)) {
                throw ConnectionRefused::invalid('credentials.' . $key, "The secret {$key} is text.");
            }

            $value = $field->type === 'string' ? trim((string) $value) : (string) $value;

            if (strlen($value) > ConnectionField::MAX_SECRET_LENGTH || ($field->type === 'string' && preg_match('/[\x00-\x1F\x7F]/', $value) === 1)) {
                throw ConnectionRefused::invalid('credentials.' . $key, "The secret {$key} is too long or holds control characters.");
            }

            if ($value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Required settings and secrets not stored.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $secrets
     * @return list<string>
     */
    public function missing(ConnectionSchema $schema, array $config, array $secrets): array
    {
        $missing = [];

        foreach ($schema->fields as $field) {
            $value = $field->secret ? ($secrets[$field->key] ?? null) : ($config[$field->key] ?? null);

            if ($field->required && ($value === null || $value === '')) {
                $missing[] = $field->key;
            }
        }

        return $missing;
    }

    /** The source's check, with known secret values and secret-looking text removed from its answer. */
    private function check(Connection $connection, ?string $actorId, array $secrets): ConnectionCheck
    {
        try {
            $check = $this->sources->check($connection, $actorId) ?? new ConnectionCheck('active', '', [], false);
        } catch (\Throwable $e) {
            $check = ConnectionCheck::failed((new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage());
        }

        $known = array_values(array_filter($secrets, static fn ($s) => is_string($s) && strlen($s) >= 4));
        $clean = static fn (string $text) => SecretMask::redact(SecretMask::scrub($text, $known), 500);
        $checks = [];

        foreach ($check->checks as $key => $value) {
            $checks[$clean((string) $key)] = is_string($value) ? $clean($value) : $value;
        }

        return new ConnectionCheck($check->status, $clean($check->message), $checks, $check->checked);
    }

    private function value(ConnectionField $field, mixed $value, string $name): string|int|bool
    {
        $fail = static fn (string $why) => throw ConnectionRefused::invalid($name, "{$field->key} {$why}.");

        switch ($field->type) {
            case 'bool':
                $bool = is_bool($value) ? $value : filter_var(is_scalar($value) ? (string) $value : '', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                return $bool ?? $fail('is yes or no');
            case 'int':
                if (is_int($value) || (is_string($value) && preg_match('/^-?\d{1,18}$/D', trim($value)) === 1)) {
                    return (int) $value;
                }

                return $fail('is a whole number');
            case 'enum':
                return is_string($value) && in_array($value, $field->options, true) ? $value : $fail('is one of: ' . implode(', ', $field->options));
            default:
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    return $fail('is text');
                }

                $text = $field->type === 'string' ? trim((string) $value) : (string) $value;

                if (mb_strlen($text) > ConnectionField::MAX_LENGTH || preg_match($field->type === 'string' ? '/[\x00-\x1F\x7F]/' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
                    return $fail('is too long or holds control characters');
                }

                return $text;
        }
    }

    /** @param array<string, string> $credentials */
    private function replaceCredentials(Connection $connection, array $credentials, ?int $expectedRevision): void
    {
        try {
            $this->connections->replaceCredentials($connection->id(), $expectedRevision ?? $connection->credentialsRevision(), $credentials);
        } catch (ConnectionException $e) {
            throw str_contains($e->getMessage(), 'revision')
                ? new ConnectionRefused(ConnectionRefused::CONFLICT, "The credentials of connection {$connection->id()} changed meanwhile; reload and enter them again.", 'credentials_revision')
                : $e;
        }
    }

    /** A connection the UI, console and agent tools may change: not one managed in config. */
    private function editable(string $id): Connection
    {
        $connection = $this->get($id);

        if ($connection->managedBy() === 'config') {
            throw new ConnectionRefused(ConnectionRefused::MANAGED_IN_CONFIG, "Connection {$id} is managed in config (" . $connection->configKey()
                . '): change its entry in cms.settings.aFina.connections and run afina:connections:sync.', 'connection');
        }

        return $connection;
    }

    /**
     * One settings upsert of a UI-managed connection at the revision it was read at. The status
     * is the one stored now, read under the lock: a status move (transitionStatus) leaves the
     * revision alone, and writing back the status read earlier would undo a disable or a
     * connector's needs_reauth.
     */
    private function write(Connection $connection, ?array $config, int $revision): Connection
    {
        try {
            return $this->connections->withLock($connection->id(), fn (Connection $current) => $this->connections->upsert(new ConnectionChange(
                $connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(), $current->status(), $config, $revision,
            )));
        } catch (ConnectionException $e) {
            throw str_contains($e->getMessage(), 'revision') ? $this->conflict($connection) : $e;
        }
    }

    /**
     * Runs a status move with the expected config revision compared under the connection's row lock,
     * so a settings save between the read and the move is not missed.
     *
     * @template T
     * @param \Closure(): T $move
     * @return T
     */
    private function atRevision(Connection $connection, ?int $expectedRevision, \Closure $move): mixed
    {
        if ($expectedRevision === null) {
            return $move();
        }

        return $this->connections->withLock($connection->id(), fn (Connection $current) => $expectedRevision === $current->configRevision()
            ? $move()
            : throw $this->conflict($connection));
    }

    private function conflict(Connection $connection): ConnectionRefused
    {
        $current = $this->connections->get($connection->id())->configRevision();

        return new ConnectionRefused(ConnectionRefused::CONFLICT, "Connection {$connection->id()} changed meanwhile (now revision {$current}); reload and try again.", 'expected_revision', [(string) $current]);
    }

    private function find(string $provider, string $environment, string $accountKey): ?Connection
    {
        foreach ($this->connections->list($provider) as $connection) {
            if ($connection->environment() === $environment && $connection->accountKey() === $accountKey) {
                return $connection;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function consumersOf(Connection $connection): array
    {
        if ($this->subscriptions === null) {
            return [];
        }

        return array_values(array_filter($this->subscriptions->consumers(),
            fn (string $id) => ($this->subscriptions->get($id)['connection_id'] ?? '') === $connection->id()));
    }
}
