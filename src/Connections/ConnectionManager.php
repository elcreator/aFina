<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\SettingDecision;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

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
        private ?DeliveryOperations $deliveries = null,
        private ?LoggerInterface $logger = null,
        private ?ConnectionChecks $checks = null,
    ) {
        $this->logger ??= new NullLogger();
        $this->checks ??= new ConnectionChecks($connections);
    }

    /** @return list<ConnectionSchema> */
    public function schemas(): array
    {
        return $this->sources->schemas();
    }

    /** Whether connections of the provider may be connected with OAuth. */
    public function offersOAuth(string $provider): bool
    {
        return $this->sources->offersOAuth($provider);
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
     * The values the provider offers for a field marked `choicesAfterConnect`, read from the service now.
     *
     * @return list<array{value: string, label: string}>
     * @throws ConnectionRefused invalid (no such field), not_connected (pending_auth or disabled) or choices_unavailable (the provider failed or listed too many; the message is cut and scrubbed); the list is cut to MAX_CHOICES, see choicePage()
     */
    public function fieldChoices(string $id, string $field): array
    {
        return $this->choicePage($id, $field)['choices'];
    }

    /**
     * One page of the choices, for a list longer than MAX_CHOICES: the ones whose value or label contains the search
     * term (all when empty), from the offset on.
     *
     * @return array{choices: list<array{value: string, label: string}>, total: int, offset: int, incomplete: bool} total counts the matches; incomplete is true when some are not in this page
     * @throws ConnectionRefused as fieldChoices()
     */
    public function choicePage(string $id, string $field, string $search = '', int $offset = 0): array
    {
        $all = $this->allChoices($id, $field);

        if ($search !== '') {
            $all = array_values(array_filter($all, static fn (array $c) => mb_stripos($c['value'], $search) !== false || mb_stripos($c['label'], $search) !== false));
        }

        $offset = max(0, $offset);
        $page = array_slice($all, $offset, ConnectionSources::MAX_CHOICES);

        return ['choices' => $page, 'total' => count($all), 'offset' => $offset, 'incomplete' => $offset > 0 || count($all) > count($page)];
    }

    /** @return list<array{value: string, label: string}> every choice the provider lists (what a saved value is checked against) */
    private function allChoices(string $id, string $field): array
    {
        $connection = $this->get($id);
        $declared = $this->schema($connection->provider())->field($field);

        if ($declared === null || !$declared->choicesAfterConnect) {
            throw ConnectionRefused::invalid('config.' . $field, "The setting {$field} takes no choices from the provider.");
        }

        if ($connection->status() === 'disabled' || ($connection->status() === 'pending_auth' && !$this->pendingOnlyForChoices($connection))) {
            throw new ConnectionRefused(ConnectionRefused::NOT_CONNECTED, "The choices for {$field} are available once the connection is authorized and enabled.", 'config.' . $field);
        }

        try {
            return $this->sources->choices($connection, $field);
        } catch (\Throwable $e) {
            $reason = $e->getMessage() === '' ? null : $this->scrub($connection, $e->getMessage());

            throw new ConnectionRefused(ConnectionRefused::CHOICES_UNAVAILABLE, "The choices for {$field} could not be read from {$connection->provider()}: "
                . SecretMask::redact($reason ?? (new \ReflectionClass($e))->getShortName(), 200), 'config.' . $field);
        }
    }

    /**
     * Masks every stored credential value of the connection in a provider's text; redact() alone misses short plain
     * secrets. Null when the text must not be shown: it holds a value too short to mask (under 4 characters), or the
     * stored values cannot be read to check it.
     */
    private function scrub(Connection $connection, string $text): ?string
    {
        try {
            $values = self::maskable($text, $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : []);
        } catch (\Throwable) {
            return null;
        }

        if ($values === null) {
            return null;
        }

        usort($values, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $values === [] ? $text : str_replace($values, SecretMask::MASK, $text);
    }

    /**
     * The stored values to mask in $text; null when it holds one too short to mask, so it must not be shown.
     *
     * @param array<array-key, mixed> $secrets
     * @return list<string>|null
     */
    private static function maskable(string $text, #[\SensitiveParameter] array $secrets): ?array
    {
        $values = [];

        foreach ($secrets as $value) {
            $value = is_scalar($value) ? (string) $value : '';

            if ($value === '') {
                continue;
            }

            if (strlen($value) >= 4) {
                $values[] = $value;
            } elseif (str_contains($text, $value)) {
                return null;
            }
        }

        return $values;
    }

    /**
     * Whether a pending connection waits only for a required field that takes its choices after connect, so it is
     * authorized already and the choice is the very thing it needs.
     */
    private function pendingOnlyForChoices(Connection $connection): bool
    {
        $schema = $this->sources->schema($connection->provider());

        if ($schema === null || $this->oauthConnected($connection->id()) === false) {
            return false;
        }

        $secrets = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];
        $missing = $this->missing($schema, $connection->config(), $secrets);
        $choosable = array_map(static fn (ConnectionField $f) => $f->key, array_filter($schema->fields, static fn (ConnectionField $f) => $f->choicesAfterConnect));

        return $missing !== [] && array_diff($missing, $choosable) === [];
    }

    /**
     * A value of a field with choices after connect, changed from the stored one, must be one the provider lists now;
     * a provider that cannot be asked refuses it rather than store it blind. Unchanged and cleared values pass.
     *
     * @param array<string, mixed> $config the typed settings to store
     * @param array<string, mixed> $stored the stored settings; empty when the connection is being made
     */
    private function checkChoices(ConnectionSchema $schema, array $config, array $stored, ?string $id): void
    {
        foreach ($schema->publicFields() as $field) {
            $value = $config[$field->key] ?? null;

            if (!$field->choicesAfterConnect || $value === null || $value === ($stored[$field->key] ?? null)) {
                continue;
            }

            if ($id === null) {
                throw ConnectionRefused::invalid('config.' . $field->key, "{$field->key} can be chosen once the connection is authorized: save it after connecting.");
            }

            foreach ($this->allChoices($id, $field->key) as $choice) {
                if ($choice['value'] === $value) {
                    continue 2;
                }
            }

            throw ConnectionRefused::invalid('config.' . $field->key, "{$field->key} is not one of the values {$schema->provider} offers.");
        }
    }

    /**
     * @param array<string, mixed> $config public settings
     * @param array<string, mixed> $credentials secret settings
     */
    public function create(string $provider, string $type, string $environment, string $accountKey, array $config = [], array $credentials = [], ?string $actorId = null, ?string $reason = null): ConnectionSaved
    {
        $accountField = $this->schema(trim($provider))->accountField;
        $named = $accountField === '' ? '' : trim(is_scalar($config[$accountField] ?? null) ? (string) $config[$accountField] : '');

        if ($accountField !== '' && $named === '') {
            throw ConnectionRefused::invalid('config.' . $accountField, "The setting {$accountField} is required.");
        }

        [$schema, $type, $environment, $accountKey] = $this->binding($provider, $type, $environment, trim($accountKey) === '' ? $named : $accountKey);
        $config = $this->normalizeConfig($schema, $schema->withEnvironment($config, $environment), []);
        $credentials = $this->normalizeCredentials($schema, $credentials);

        $this->validateFields($schema, $config, $environment);

        if ($accountField !== '' && $accountKey !== $config[$accountField]) {
            throw ConnectionRefused::invalid('account', "The account is the {$accountField} of the connection: leave it out or enter the same value.");
        }

        $this->checkChoices($schema, $config, [], null);
        $provisional = self::provisional($schema, $accountKey);

        if (!$provisional && ($existing = $this->connections->find($schema->provider, $accountKey, $environment)) !== null) {
            throw new ConnectionRefused(ConnectionRefused::EXISTS, "A {$provider} connection for this account and environment exists already ({$existing->id()}); change that one.", 'account');
        }

        $connection = $this->connections->upsert(new ConnectionChange($provider, $type, $environment, $accountKey, 'pending_auth', $config, provisionalAccount: $provisional,
            decision: new SettingDecision($actorId, $reason), secrets: array_values($credentials)));

        if ($credentials !== []) {
            try {
                $this->connections->replaceCredentials($connection->id(), 0, $credentials);
            } catch (\Throwable $e) {
                // No half-made connection (one without its secrets would block a retry as "exists").
                $this->connections->delete($connection->id(), $connection->configRevision());

                throw $e;
            }
        }

        $saved = $this->test($connection->id(), $actorId);
        // A consumer that routes between connections may have parked an order no connection took yet.
        $this->wakeParked($saved->connection, 'connection_created');

        return $saved;
    }

    /**
     * Replaces the public settings (settings left out are removed) and sets the given secrets,
     * then checks the connection once. Stored settings the schema does not declare (written by
     * the provider's package itself, such as an env variable name) are kept as they are.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $credentials empty values keep the stored secret
     */
    public function update(string $id, int $expectedRevision, array $config, array $credentials = [], ?string $actorId = null, ?string $reason = null): ConnectionSaved
    {
        $connection = $this->editable($id);
        $schema = $this->schema($connection->provider());
        $config = $this->settingsFor($connection, $config);
        $credentials = $this->normalizeCredentials($schema, $credentials);

        if ($connection->configRevision() !== $expectedRevision) {
            throw $this->conflict($connection);
        }

        $this->checkChoices($schema, $config, $connection->config(), $id);
        $changed = !ConfigEquality::same($config, $connection->config());

        if ($changed || $credentials !== []) {
            // One transaction: a refused secret save leaves the settings unsaved too.
            $this->connections->withLock($id, function () use ($connection, $config, $expectedRevision, $credentials, $changed, $actorId, $reason): void {
                if ($changed) {
                    $this->write($connection, $config, $expectedRevision, new SettingDecision($actorId, $reason), array_values($credentials));
                }

                if ($credentials !== []) {
                    $this->replaceCredentials($connection, $credentials, null);
                }
            });
        }

        $saved = $this->test($id, $actorId);

        if ($changed || $credentials !== []) {
            $this->wakeParked($saved->connection, 'connection_updated');
        }

        return $saved;
    }

    /**
     * The settings to store for the given ones, checked, or a refusal; nothing is written. For the preview of a change.
     *
     * @param array<string, mixed> $config settings left out are removed
     * @param bool $choices also ask the provider for the values it offers
     * @return array<string, mixed>
     * @throws ConnectionRefused
     */
    public function checkedSettings(string $id, array $config, bool $choices = true): array
    {
        $connection = $this->editable($id);
        $config = $this->settingsFor($connection, $config);

        if ($choices) {
            $this->checkChoices($this->schema($connection->provider()), $config, $connection->config(), $id);
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function settingsFor(Connection $connection, array $config): array
    {
        $schema = $this->schema($connection->provider());
        $declared = array_flip(array_map(static fn (ConnectionField $f) => $f->key, $schema->publicFields()));
        $kept = array_diff_key($connection->config(), $declared);

        foreach ($kept as $key => $value) {
            // Passed back unchanged (an agent or the console merges the stored settings first) is fine.
            if (array_key_exists($key, $config) && ConfigEquality::same($config[$key], $value)) {
                unset($config[$key]);
            }
        }

        // Left out, the mode stays as stored, even where an earlier version let it differ from the environment.
        $mode = $connection->config()['environment'] ?? null;
        $config = $this->normalizeConfig($schema, $schema->withEnvironment($config, is_string($mode) && $mode !== '' ? $mode : $connection->environment()), $connection->config()) + $kept;
        $account = $schema->accountField === '' ? null : $config[$schema->accountField];

        // One stored unlike the key by an earlier version still saves unchanged.
        if ($account !== null && $account !== $connection->accountKey() && $account !== ($connection->config()[$schema->accountField] ?? null)) {
            throw ConnectionRefused::invalid('config.' . $schema->accountField, "The {$schema->accountField} of a connection is fixed ({$connection->accountKey()}); connect another account as a new connection.");
        }

        $this->validateFields($schema, $config, $connection->environment(), $connection);

        return $config;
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
        $saved = $this->test($id, $actorId);
        // Work parked under the old credentials is due now, as after update().
        $this->wakeParked($saved->connection, 'connection_updated');

        return $saved;
    }

    /**
     * Keys of the secrets stored for the connection, never their values. The tokens and the registered client aFina
     * keeps for an OAuth connection are not among them.
     *
     * @return list<string>
     */
    public function storedSecretKeys(string $id): array
    {
        $connection = $this->get($id);
        $keys = $connection->hasCredentials() ? array_keys($this->connections->credentials($id)) : [];

        return $this->oauthProfile($connection) === null ? $keys : array_values(array_diff($keys, OAuth\OAuthCredentials::KEYS));
    }

    /** The connection's OAuth profile when its provider's package declares one (OAuth\OAuthConnectionSource), else null. */
    public function oauthProfile(Connection $connection): ?OAuth\OAuthProfile
    {
        return $this->sources->oauthProfile($connection);
    }

    /**
     * Null when the connection's source accepts a new grant, else its reason (OAuth\GrantVetoingConnectionSource).
     *
     * @param array<string, string> $claims
     */
    public function acceptGrant(Connection $connection, array $claims, ?string $tokenUrl = null): ?string
    {
        return $this->sources->acceptGrant($connection, $claims, $tokenUrl);
    }

    /** Null when the connection's source accepts a new grant after checking it with the service, else its reason (OAuth\GrantVerifyingConnectionSource). */
    public function verifyGrant(Connection $connection, OAuth\OAuthGrant $grant, ?string $tokenUrl = null): ?string
    {
        return $this->sources->verifyGrant($connection, $grant, $tokenUrl);
    }

    /** Whether the connection's source declares the redirect-back parameter of a token endpoint choice (OAuth\TokenEndpointDeclaringConnectionSource). */
    public function declaresTokenEndpoint(Connection $connection, string $param): bool
    {
        return $this->sources->declaresTokenEndpoint($connection, $param);
    }

    /** Whether an OAuth connection holds a grant of its current client; null when it is not authorized with OAuth. */
    public function oauthConnected(string $id): ?bool
    {
        $connection = $this->get($id);
        $profile = $this->oauthProfile($connection);

        if ($profile === null) {
            return null;
        }

        return $connection->hasCredentials() && OAuth\OAuthCredentials::connected($profile, $this->connections->credentials($id));
    }

    /**
     * For a connected OAuth connection whose client the manager registered at the provider by hand: the hash of the
     * redirect URI its last connect used, '' for a connect that stored none (before aFina kept it). Null otherwise:
     * not OAuth, not connected, or a client aFina registers itself and registers again when the redirect URI moves.
     */
    public function oauthRedirectHash(string $id): ?string
    {
        $connection = $this->get($id);
        $profile = $this->oauthProfile($connection);

        if ($profile === null || $profile->registration !== null || $this->oauthConnected($id) !== true) {
            return null;
        }

        return (string) ($this->connections->credentials($id)[OAuth\OAuthCredentials::CLIENT_REDIRECT] ?? '');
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

        $saved = $this->test($id, $actorId);
        $this->wakeParked($saved->connection, 'connection_enabled');

        return $saved;
    }

    /**
     * Deletes a connection nothing depends on any more: no waiting deliveries, no unsettled
     * operations, no external references, no poller at work and nothing a source holds on to
     * (Finance: payments). Otherwise refused with the reasons; disabling is the alternative.
     * Its checkpoints go with it; its mappings and webhook receipts stay (ConnectionRepository::delete()).
     */
    public function delete(string $id, ?int $expectedRevision = null, ?string $actorId = null, ?string $reason = null): void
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
            $this->connections->delete($id, $connection->configRevision(), new SettingDecision($actorId, $reason));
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
        $before = null;

        // Credentials replaced during the check make its outcome say nothing about the ones stored now: once more with those.
        for ($attempt = 1; ; $attempt++) {
            $asked = $connection = $this->get($id);
            [$check, $missing] = $this->observe($connection, $actorId);
            $checked = $connection->credentialsRevision();
            // One step: an automatic test that ends meanwhile sees none of this or finds its claim gone.
            $connection = $this->connections->withLock($id, function () use ($id, $asked, $check, $checked, $attempt, &$before): Connection {
                // Read before it is overwritten, and once: the second attempt would read what the first one stored.
                if ($attempt === 1) {
                    $before = $this->connections->lastCheck($id);
                }

                $stored = $this->connections->recordCheck($id, $check->toArray()
                    // What was checked: a later change of the settings makes the check say nothing about them.
                    + ['config_revision' => $asked->configRevision(), 'credentials_revision' => $checked], $check->status);

                if ($stored->credentialsRevision() === $checked) {
                    $this->checks->byHand($asked, $check, $before);
                }

                return $stored;
            });

            if ($connection->credentialsRevision() === $checked) {
                return new ConnectionSaved($connection, $check, $missing);
            }

            if ($attempt === 2) {
                $status = in_array($connection->status(), ConnectionCheck::RESULTS, true) ? $connection->status() : 'error';

                return new ConnectionSaved($connection, new ConnectionCheck($status,
                    'The credentials were changed during the check, so its outcome was not kept. Check the connection again.', [], false), $missing);
            }
        }
    }

    /**
     * Asks the service as test() does and records nothing: the automatic test, after which the connection has the
     * status it had before, whatever its package reported meanwhile.
     *
     * @return array{ConnectionCheck, bool, ?\DateTimeImmutable} the outcome, whether the package reported the login as refused, and
     *     the end of a rate limit it reported
     */
    public function probe(Connection $connection): array
    {
        if ($this->sources->schema($connection->provider()) === null) {
            return [new ConnectionCheck('error', "No installed package offers connections of the provider {$connection->provider()}.", [], false), false, null];
        }

        return $this->connections->observing($connection, fn () => $this->observe($connection, null)[0]);
    }

    /** @return array{ConnectionCheck, list<string>} the outcome of a check and the required settings or secrets not stored; nothing is recorded */
    private function observe(Connection $connection, ?string $actorId): array
    {
        $schema = $this->sources->schema($connection->provider());

        if ($schema === null) {
            return [ConnectionCheck::failed("No installed package offers connections of the provider {$connection->provider()}."), []];
        }

        $missing = [];

        try {
            $secrets = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];
            $missing = $this->missing($schema, $connection->config(), $secrets);
            $check = $this->check($connection, $actorId, $secrets);
        } catch (CryptException) {
            return [ConnectionCheck::failed('The stored credentials cannot be decrypted; check AFINA_SECRET or enter them again.'), $missing];
        }

        if ($missing !== [] && (!$check->checked || !in_array($check->status, ['active', 'degraded'], true))) {
            // The status says what to fill in; what the service answered stays, e.g. a refused key from the environment.
            return [new ConnectionCheck('pending_auth', trim('Missing: ' . implode(', ', $missing) . '. ' . $check->message), $check->checks, $check->checked,
                $check->outcome()), $missing];
        }

        // The service accepted the connection: whatever is not stored, its package found elsewhere.
        return [$check, []];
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
     * Binds the real account key of a connection created with a provisional one (ConnectionSchema::$deferredAccount),
     * once, for the package that answers for its provider, typically after the grant told it the account id. Binding
     * the key it holds again changes nothing; afterwards the key never changes. A key another connection of the
     * provider and environment holds is refused and an operator warning logged; neither connection changes.
     * Rows recorded under the provisional key move to the real one in the same transaction.
     *
     * @throws ConnectionRefused not_found, not_owner, invalid, account_bound or account_taken
     */
    public function bindAccountKey(string $connectionId, string $accountKey, ConnectionSource $source): Connection
    {
        $connection = $this->get($connectionId);

        if (!$this->sources->answers($source, $connection->provider())) {
            throw new ConnectionRefused(ConnectionRefused::NOT_OWNER, "Only the package that answers for {$connection->provider()} binds its account keys.", 'source');
        }

        $accountKey = trim($accountKey);

        if ($accountKey === '' || preg_match(self::ACCOUNT_PATTERN, $accountKey) !== 1 || str_starts_with($accountKey, Connection::PROVISIONAL_ACCOUNT_PREFIX)) {
            throw ConnectionRefused::invalid('account', 'The account is 1 to 191 characters without control characters.');
        }

        $schema = $this->schema($connection->provider());

        if (!$schema->acceptsAccount($accountKey)) {
            throw self::accountForm($schema);
        }

        try {
            return $this->connections->withLock($connectionId, function (Connection $current) use ($accountKey): Connection {
                if (!$current->accountKeyProvisional()) {
                    if ($current->accountKey() === $accountKey) {
                        return $current;
                    }

                    throw new ConnectionRefused(ConnectionRefused::ACCOUNT_BOUND, 'The account of this connection is bound already, to another account; connect that account as a new connection.', 'account');
                }

                if (($other = $this->connections->find($current->provider(), $accountKey, $current->environment())) !== null) {
                    throw $this->accountTaken($current, $other->id());
                }

                if (!$this->connections->bindAccountKey($current, $accountKey)) {
                    throw new ConnectionException("Connection {$current->id()} was bound meanwhile.");
                }

                return $this->connections->get($current->id());
            });
        } catch (UniqueConstraintViolationException) {
            // Taken by another connection (or rows left by one) between the check above and the write: rolled back.
            throw $this->accountTaken($connection, null);
        }
    }

    private static function accountForm(ConnectionSchema $schema): ConnectionRefused
    {
        // The help may be a translation key; the pattern reads the same from the screen, the CLI and MCP.
        return ConnectionRefused::invalid('account', "The account key does not have the form {$schema->provider} expects (pattern {$schema->accountPattern}).");
    }

    /**
     * True when the connection is to be created with a provisional account key: its provider learns the account
     * only from the grant and none was given.
     */
    public static function provisional(ConnectionSchema $schema, string $accountKey): bool
    {
        return $schema->deferredAccount && trim($accountKey) === '';
    }

    /**
     * @param ?Connection $current the connection a config entry already made
     * @return array{0: ConnectionSchema, 1: string, 2: string, 3: string} schema, type, environment and account key
     */
    public function binding(string $provider, string $type, string $environment, string $accountKey, ?Connection $current = null): array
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

        if (preg_match(self::ACCOUNT_PATTERN, $accountKey) !== 1 || str_starts_with($accountKey, Connection::PROVISIONAL_ACCOUNT_PREFIX)) {
            throw ConnectionRefused::invalid('account', 'The account is at most 191 characters without control characters.');
        }

        // An empty key of a deferred account becomes a provisional one; its package binds the real key later. The key
        // $current has already never changes, so a form declared after it was created does not break its config entry.
        if (!self::provisional($schema, $accountKey) && $current?->accountKey() !== $accountKey && !$schema->acceptsAccount($accountKey)) {
            throw self::accountForm($schema);
        }

        return [$schema, $type, $environment, $accountKey];
    }

    /**
     * The public settings as the schema types them. Empty values are left out; an unknown
     * setting, a secret, a wrong type or a missing required setting is refused.
     *
     * @param array<array-key, mixed> $config
     * @param array<string, mixed> $stored the settings so far; one known only once the connection exists may be missing until it was entered
     * @return array<string, scalar|array<array-key, mixed>>
     */
    public function normalizeConfig(ConnectionSchema $schema, array $config, array $stored): array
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

            $value = $value === null || $value === '' ? null : $this->value($field, $value, 'config.' . $key);

            // An empty list or object counts as left out, like an empty string.
            if ($value !== null && $value !== []) {
                $out[$key] = $value;
            }
        }

        foreach ($schema->publicFields() as $field) {
            // Bound after connect: its package fills it in later; until then `missing()` lists it.
            if ($field->required && !$field->boundAfterConnect && !($field->entersAfterCreate() && !isset($stored[$field->key])) && !array_key_exists($field->key, $out)) {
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

            if ($value !== '' && !$field->accepts($value)) {
                throw ConnectionRefused::invalid('credentials.' . $key, "The secret {$key} does not have the form the provider expects.");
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

    /**
     * Asks the provider's source to check the settings about to be stored (ValidatingConnectionSource),
     * before anything is written. The manager calls it on create and update, config sync on every write.
     *
     * @param array<string, mixed> $config the typed settings, merged with those kept
     * @throws ConnectionRefused (invalid) naming the first field objected to; details hold `field: message` for each
     */
    public function validateFields(ConnectionSchema $schema, array $config, string $environment, ?Connection $current = null): void
    {
        try {
            $errors = $this->sources->validate($schema, $config, $environment, $current);
        } catch (\Throwable $e) {
            // Fails closed: settings nobody could check are not stored.
            throw ConnectionRefused::invalid('config', "The settings of {$schema->provider} could not be validated (" . (new \ReflectionClass($e))->getShortName() . ').');
        }

        if ($errors === []) {
            return;
        }

        $details = array_map(static fn (string $field, string $message) => "{$field}: {$message}", array_keys($errors), $errors);

        throw new ConnectionRefused(ConnectionRefused::INVALID, 'The settings are not valid: ' . implode('; ', $details), 'config.' . array_key_first($errors), $details);
    }

    /**
     * Makes the parked deliveries this connection's change may concern due now
     * (DeliveryOperations::wakeParkedFor()): its consumers and the unbound ones of its environment.
     * Best effort: a failure here never fails the change, the park's recheck covers it.
     *
     * @return int deliveries woken
     */
    public function wakeParked(Connection $connection, string $reason): int
    {
        if ($this->deliveries === null || $this->subscriptions === null) {
            return 0;
        }

        try {
            return $this->deliveries->wakeParkedFor($this->subscriptions, $connection->id(), $connection->environment(), $reason);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * A list or object value: JSON text or an array, its items or keys typed by the field's schema,
     * at most MAX_STRUCTURED_BYTES as JSON and MAX_DEPTH deep.
     *
     * JSON text says which container it is, at every level: an object with numeric keys is an
     * object, never a list. A PHP array cannot say: one with keys other than 0..n-1 is an object,
     * and a list-shaped one passes as either.
     *
     * @param bool $json whether the value comes from JSON text, where an array is always a JSON list
     * @return array<array-key, mixed>
     */
    private function structured(ConnectionField $field, mixed $value, string $name, int $depth, bool $json = false): array
    {
        $fail = static fn (string $why) => throw ConnectionRefused::invalid($name, "{$field->key} {$why}.");

        if (is_string($value)) {
            try {
                $value = trim($value) === '' ? [] : json_decode($value, false, ConnectionField::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
                $json = true;
            } catch (\JsonException) {
                $fail('is not valid JSON');
            }
        }

        $object = $value instanceof \stdClass;
        $value = $object ? get_object_vars($value) : $value;

        if (!is_array($value)) {
            $fail($field->type === 'list' ? 'is a list' : 'is an object');
        }

        $list = !$object && ($json || array_is_list($value));

        if ($value === []) {
            return [];
        }

        if ($depth === 0 && strlen((string) json_encode($value)) > ConnectionField::MAX_STRUCTURED_BYTES) {
            $fail('is larger than ' . ConnectionField::MAX_STRUCTURED_BYTES . ' bytes as JSON');
        }

        if ($depth >= ConnectionField::MAX_DEPTH) {
            $fail('is nested too deep');
        }

        if ($field->type === 'list') {
            if (!$list) {
                $fail('is a list, not an object');
            }

            $out = [];

            foreach ($value as $i => $item) {
                $out[] = $field->items === null
                    ? $this->free($item, "{$name}.{$i}", $depth + 1, true)
                    : $this->value($field->items, $item, "{$name}.{$i}", $depth + 1, $json);
            }

            return $out;
        }

        if ($list && $json) {
            $fail('is an object, not a list');
        }

        if ($field->fields === []) {
            $out = [];

            foreach ($value as $key => $item) {
                $out[(string) $key] = $this->free($item, "{$name}.{$key}", $depth + 1, false);
            }

            return $out;
        }

        $out = [];
        $nested = new ConnectionSchema($field->key, 'object', ['-'], $field->fields);

        foreach ($value as $key => $item) {
            $child = $nested->field((string) $key) ?? $fail('has no key ' . $key);

            if ($item !== null && $item !== '') {
                $item = $this->value($child, $item, "{$name}.{$key}", $depth + 1, $json);

                if ($item !== []) {
                    $out[$child->key] = $item;
                }
            }
        }

        $ordered = [];

        foreach ($field->fields as $child) {
            if (array_key_exists($child->key, $out)) {
                $ordered[$child->key] = $out[$child->key];
            } elseif ($child->required) {
                $fail("needs {$child->key}");
            }
        }

        return $ordered;
    }

    /** An item of a list or object without a schema: a scalar, or (in an object) nested JSON. */
    private function free(mixed $item, string $name, int $depth, bool $scalarOnly): mixed
    {
        if (is_string($item)) {
            if (mb_strlen($item) > ConnectionField::MAX_LENGTH || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $item) === 1) {
                throw ConnectionRefused::invalid($name, 'A value is too long or holds control characters.');
            }

            return $item;
        }

        if ($item === null || is_int($item) || is_float($item) || is_bool($item)) {
            return $item;
        }

        $item = $item instanceof \stdClass ? get_object_vars($item) : $item;

        if ($scalarOnly || !is_array($item)) {
            throw ConnectionRefused::invalid($name, 'The items of this list are plain values.');
        }

        if ($depth >= ConnectionField::MAX_DEPTH) {
            throw ConnectionRefused::invalid($name, 'The value is nested too deep.');
        }

        $out = [];

        foreach ($item as $key => $value) {
            $out[$key] = $this->free($value, "{$name}.{$key}", $depth + 1, false);
        }

        return $out;
    }

    /** The source's check, with known secret values and secret-looking text removed from its answer. */
    private function check(Connection $connection, ?string $actorId, array $secrets): ConnectionCheck
    {
        try {
            $check = $this->sources->check($connection, $actorId) ?? new ConnectionCheck('active', '', [], false);
        } catch (\Throwable $e) {
            $check = ConnectionCheck::failed((new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage());
        }

        // The granted scope is no secret, and a short one such as `api` would withhold ordinary answers.
        if (strlen((string) ($secrets[OAuth\OAuthCredentials::SCOPE] ?? '')) < 4) {
            unset($secrets[OAuth\OAuthCredentials::SCOPE]);
        }

        $clean = static function (string $text) use ($secrets): string {
            $known = self::maskable($text, $secrets);

            return $known === null ? SecretMask::MASK : SecretMask::redact(SecretMask::scrub($text, $known), 500);
        };
        $checks = [];

        foreach ($check->checks as $key => $value) {
            $checks[$clean((string) $key)] = is_string($value) ? $clean($value) : $value;
        }

        return new ConnectionCheck($check->status, $clean($check->message), $checks, $check->checked, $check->outcome());
    }

    /** @return string|int|bool|array<array-key, mixed> */
    private function value(ConnectionField $field, mixed $value, string $name, int $depth = 0, bool $json = false): string|int|bool|array
    {
        $fail = static fn (string $why) => throw ConnectionRefused::invalid($name, "{$field->key} {$why}.");

        if (in_array($field->type, ConnectionField::STRUCTURED, true)) {
            return $this->structured($field, $value, $name, $depth, $json);
        }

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
                return is_string($value) && in_array($value, $field->options, true) ? $value : $fail(count($field->options) > 50
                    ? 'is one of the ' . count($field->options) . ' values the form lists, such as ' . $field->options[0]
                    : 'is one of: ' . implode(', ', $field->options));
            default:
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    return $fail('is text');
                }

                $text = $field->type === 'string' ? trim((string) $value) : (string) $value;

                if (mb_strlen($text) > ConnectionField::MAX_LENGTH || preg_match($field->type === 'string' ? '/[\x00-\x1F\x7F]/' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
                    return $fail('is too long or holds control characters');
                }

                if ($text !== '' && !$field->accepts($text)) {
                    return $fail('does not have the form the provider expects');
                }

                return $text;
        }
    }

    /** @param array<string, string> $credentials */
    private function replaceCredentials(Connection $connection, array $credentials, ?int $expectedRevision): void
    {
        try {
            $this->connections->replaceCredentials($connection->id(), $expectedRevision ?? $connection->credentialsRevision(), $credentials);
        } catch (RevisionConflictException) {
            throw new ConnectionRefused(ConnectionRefused::CONFLICT, "The credentials of connection {$connection->id()} changed meanwhile; reload and enter them again.", 'credentials_revision');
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
     *
     * @param list<string> $secrets credentials stored right after it
     */
    private function write(Connection $connection, ?array $config, int $revision, SettingDecision $decision, #[\SensitiveParameter] array $secrets = []): Connection
    {
        try {
            return $this->connections->withLock($connection->id(), fn (Connection $current) => $this->connections->upsert(new ConnectionChange(
                $connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(), $current->status(), $config, $revision, decision: $decision, secrets: $secrets,
            )));
        } catch (RevisionConflictException) {
            throw $this->conflict($connection);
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

    private function accountTaken(Connection $connection, ?string $otherId): ConnectionRefused
    {
        $this->logger->warning('aFina connection account key refused: another connection has this account', [
            'connection_id' => $connection->id(), 'other_connection_id' => $otherId, 'provider' => $connection->provider(), 'environment' => $connection->environment(),
        ]);

        return new ConnectionRefused(ConnectionRefused::ACCOUNT_TAKEN, $otherId === null
            ? 'Another connection of this provider and environment, or records one left, has this account; nothing was merged.'
            : "Another connection of this provider and environment has this account ({$otherId}); use that one and delete this one.", 'account', $otherId === null ? [] : [$otherId]);
    }

    private function conflict(Connection $connection): ConnectionRefused
    {
        $current = $this->connections->get($connection->id())->configRevision();

        return new ConnectionRefused(ConnectionRefused::CONFLICT, "Connection {$connection->id()} changed meanwhile (now revision {$current}); reload and try again.", 'expected_revision', [(string) $current]);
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
