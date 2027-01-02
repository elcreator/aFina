<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionChecks;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionSaved;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Security\CryptException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Support\Label;
use Elcreator\aFina\Webhooks\WebhookEndpoints;
use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Creating and changing connections for the manager module and the agent tools, over
 * {@see ConnectionManager} (which the console uses directly). Same rules as {@see Operations}:
 * the manager's own permission, the channel's write gate, answers without secrets and without
 * settings, and an audit line (`aFina connection change`) with actor, action, connection and
 * reason, never a value.
 *
 * Secrets come in through the manager module and, only when the owner turned on
 * `mcp.connection_secrets`, through the agent tools as a destructive call with `confirm=true`.
 * Deleting is destructive on every channel.
 */
final class ConnectionAdmin
{
    public const SECRETS_SETTING = 'cms.settings.aFina.mcp.connection_secrets';

    public const ACTIONS = ['create', 'update', 'credentials', 'disable', 'enable', 'delete'];

    /** Outcomes of the OAuth connect a page may explain: OAuthConnect's, and `forbidden`. */
    public const OAUTH_OUTCOMES = [...OAuthConnect::OUTCOMES, 'forbidden'];

    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    public static function secretsOverMcp(): bool
    {
        $app = Container::getInstance();

        return $app->bound('config') && (bool) $app['config']->get(self::SECRETS_SETTING, false);
    }

    /** @return list<array<string, mixed>> the providers a connection can be created for, with their fields */
    public function providers(): array
    {
        $this->access->require(Permissions::VIEW);

        return array_map(fn (ConnectionSchema $s) => $this->schemaView($s), $this->manager()->schemas());
    }

    /**
     * One connection for its edit form: the declared public settings with their values, and per
     * secret only whether one is stored; and the webhook address to enter at the service. Needs afina_manage.
     *
     * @param array<string, mixed> $a
     */
    public function edit(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $connection = $this->call(fn (ConnectionManager $m) => $m->get($this->required($a, 'connection', 64)));
        $schema = $this->manager()->schemas();
        $schema = array_values(array_filter($schema, static fn (ConnectionSchema $s) => $s->provider === $connection->provider()))[0] ?? null;
        $stored = $this->call(fn (ConnectionManager $m) => $m->storedSecretKeys($connection->id()));
        $config = $connection->config();
        $fields = [];

        foreach ($schema?->fields ?? [] as $field) {
            $value = $field->secret ? null : ($config[$field->key] ?? null);
            $fields[] = $this->fieldView($field, $connection->provider(), $field->key) + [
                // Raw: the form posts it back, so a masked value would be saved. Public settings only, for afina_manage.
                'value' => $value,
                'stored' => $field->secret ? in_array($field->key, $stored, true) : null,
            ] + ($field->choicesAfterConnect && $connection->managedBy() !== 'config' ? $this->choicesState($connection->id(), $field->key) : []);
        }

        $oauth = $this->call(fn (ConnectionManager $m) => $m->oauthConnected($connection->id()));
        $redirect = $oauth === true ? $this->call(fn (ConnectionManager $m) => $m->oauthRedirectHash($connection->id())) : null;

        return ['connection' => $this->view($connection), 'provider' => $schema === null ? null : $this->schemaView($schema), 'fields' => $fields]
            + ['oauth' => $oauth === null ? null : ['connected' => $oauth, 'redirect_hash' => $redirect]]
            + ['webhook' => $this->app->bound(WebhookEndpoints::class) ? $this->app->make(WebhookEndpoints::class)->of($connection) : null];
    }

    /**
     * The values the provider offers for a field chosen after connect, read from the service now. Read only; needs afina_manage.
     *
     * @param array<string, mixed> $a `connection`, `field`, optional `search` and `offset` to reach choices past the display limit
     * @return array{connection: string, field: string, choices: list<array{value: string, label: string}>, total: int, offset: int, incomplete: bool}
     */
    public function choices(array $a): array
    {
        $this->access->require(Permissions::MANAGE);
        $id = $this->required($a, 'connection', 64);
        $field = $this->required($a, 'field', 64);

        $search = is_string($a['search'] ?? null) ? mb_substr($a['search'], 0, 100) : '';
        $page = $this->call(fn (ConnectionManager $m) => $m->choicePage($id, $field, $search, is_numeric($a['offset'] ?? null) ? (int) $a['offset'] : 0));

        return ['connection' => $id, 'field' => $field] + $page;
    }

    /**
     * What the edit form shows for a field with choices: the list, or why there is none (not connected yet, provider failed).
     *
     * @return array<string, mixed>
     */
    private function choicesState(string $id, string $field): array
    {
        try {
            $page = $this->manager()->choicePage($id, $field);

            return ['choices' => $page['choices'], 'choices_total' => $page['total'], 'choices_incomplete' => $page['incomplete']];
        } catch (ConnectionRefused $e) {
            return $e->reason === ConnectionRefused::NOT_CONNECTED
                ? ['choices_pending' => true]
                : ['choices_error' => SecretMask::redact($e->getMessage(), 500)];
        }
    }

    /**
     * Starts connecting a connection with OAuth: the authorize URL to send the manager's browser to, or the outcome
     * code why not. Manager pages only (the URL carries the one-time state); needs afina_manage.
     *
     * @param array<string, mixed> $a `connection`
     * @param ?string $returnUrl the module callback URL on the manager host the connect starts from
     * @return array{outcome: string, connection: ?string, url?: string}
     */
    public function oauthStart(array $a, string $redirectUri, ?string $returnUrl = null): array
    {
        $this->oauthAllowed();
        $id = $this->required($a, 'connection', 64);
        $started = $this->app->make(OAuthConnect::class)->start($id, $this->access->userId, $redirectUri, $returnUrl);
        $this->oauthAudit('oauth_connect', $started->connectionId ?? $id, $started->outcome);

        return ['outcome' => $started->outcome, 'connection' => $started->connectionId] + ($started->url === null ? [] : ['url' => $started->url]);
    }

    /**
     * Finishes connecting from the provider's redirect back; the session's manager must be the one who started.
     * Never echoes the query. Needs afina_manage.
     *
     * @param array<string, mixed> $query
     * @param string|list<string> $redirectUri the redirect URI, or each one the connect may have been started with
     * @return array{outcome: string, connection: ?string, status: ?string}
     */
    public function oauthCallback(array $query, string|array $redirectUri): array
    {
        $this->oauthAllowed();
        $done = $this->app->make(OAuthConnect::class)->complete($query, $this->access->userId, $redirectUri, $this->access->actorId());
        $this->oauthAudit('oauth_callback', $done->connectionId, $done->outcome);

        return ['outcome' => $done->outcome, 'connection' => $done->connectionId, 'status' => $done->status];
    }

    private function oauthAllowed(): void
    {
        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::refused('Connecting with OAuth needs the owner\'s browser: use Connect on the connection in the manager (Modules > aFina > Connections).');
        }

        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);
    }

    private function oauthAudit(string $action, ?string $connectionId, string $outcome): void
    {
        $this->logger()->info('aFina connection change', [
            'actor_id' => $this->access->actorId(),
            'action' => $action,
            'connection_id' => $connectionId,
            'secrets' => [],
            'reason' => null,
            'outcome' => $outcome,
        ]);
    }

    /**
     * create | update | credentials | disable | enable | delete.
     *
     * @param array<string, mixed> $a
     */
    public function save(array $a): array
    {
        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);
        $action = $this->required($a, 'action', 16);

        if (!in_array($action, self::ACTIONS, true)) {
            throw AdminFailure::invalid('action', 'The action is one of: ' . implode(', ', self::ACTIONS) . '.');
        }

        $reason = $this->text($a, 'reason', 500);

        // Agents always explain a change; on the module page the reason is optional.
        if ($reason === '' && $this->access->channel === Access::MCP) {
            throw AdminFailure::invalid('reason', 'A reason is required: say why, in the owner\'s words; it is kept in the audit log.');
        }

        $config = $this->object($a, 'config');
        $credentials = array_filter($this->object($a, 'credentials'), static fn ($v) => $v !== null && $v !== '');
        $connectionId = $this->text($a, 'connection', 64);
        $outcome = 'refused';

        try {
            if ($credentials !== [] || $action === 'credentials') {
                $this->secretsAllowed($a);
            }

            if ($action === 'delete') {
                $this->destructive();
                $this->confirmed($a);
            }

            if ($action === 'create' && $this->access->channel === Access::MANAGER) {
                $this->secretsGiven($this->text($a, 'provider', 64), $credentials);
            }

            $result = match ($action) {
                'create' => $this->answer($this->call(fn (ConnectionManager $m) => $m->create($this->required($a, 'provider', 64), $this->text($a, 'type', 64),
                    $this->text($a, 'environment', 32), $this->text($a, 'account', 191), $config, $credentials, $this->access->actorId(), $reason))),
                'update' => $this->update($a, $config, $credentials, $reason),
                'credentials' => $this->answer($this->call(fn (ConnectionManager $m) => $m->setCredentials($this->required($a, 'connection', 64), $credentials,
                    $this->revision($a, 'credentials_revision'), $this->access->actorId()))),
                'disable' => ['connection' => $this->view($this->call(fn (ConnectionManager $m) => $m->disable($this->required($a, 'connection', 64), $this->revision($a, 'expected_revision'), $reason)))],
                'enable' => $this->answer($this->call(fn (ConnectionManager $m) => $m->enable($this->required($a, 'connection', 64), $this->revision($a, 'expected_revision'), $this->access->actorId()))),
                'delete' => $this->delete($a, $reason),
            };
            $connectionId = (string) ($result['connection']['id'] ?? $connectionId);
            $outcome = 'ok';

            return ['action' => $action] + $result + ($this->access->channel === Access::MCP && ($result['missing'] ?? []) !== [] ? ['secrets_hint' => $this->secretsHint($connectionId)] : []);
        } catch (AdminFailure $e) {
            $outcome = $e->error;

            throw $e;
        } finally {
            $this->logger()->info('aFina connection change', [
                'actor_id' => $this->access->actorId(),
                'action' => $action,
                'connection_id' => $connectionId === '' ? null : $connectionId,
                'secrets' => array_keys($credentials),
                'reason' => $reason === '' ? null : SecretMask::redact($reason, 200),
                'outcome' => $outcome,
            ]);
        }
    }

    /**
     * The form must bring every required secret that can be known by then. The console and the agent tools may leave
     * them for later: they answer with what is missing, and a package may read a secret from the environment.
     *
     * @param array<string, mixed> $credentials
     */
    private function secretsGiven(string $provider, array $credentials): void
    {
        foreach ($this->manager()->schemas() as $schema) {
            foreach ($schema->provider === $provider ? $schema->secretFields() : [] as $field) {
                if ($field->required && !$field->entersAfterCreate() && trim(is_scalar($credentials[$field->key] ?? null) ? (string) $credentials[$field->key] : '') === '') {
                    throw AdminFailure::invalid('credentials.' . $field->key, 'Enter ' . $this->label($field->label, $field->key) . '.');
                }
            }
        }
    }

    /**
     * Checks the connection against its service and records the status; needs afina_manage.
     *
     * @param array<string, mixed> $a
     */
    public function test(array $a): array
    {
        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);

        return $this->answer($this->call(fn (ConnectionManager $m) => $m->test($this->required($a, 'connection', 64), $this->access->actorId())));
    }

    /**
     * The fields of a connection list entry, without settings or secrets.
     *
     * @return array<string, mixed>
     */
    public function view(Connection $c): array
    {
        $check = $this->manager()->lastCheck($c->id());

        return [
            'id' => $c->id(),
            'provider' => $c->provider(),
            'type' => $c->type(),
            'environment' => $c->environment(),
            'account' => $c->accountKey(),
            'account_provisional' => $c->accountKeyProvisional(),
            'status' => $c->status(),
            'sync_mode' => $c->syncMode(),
            'polling_owner' => $c->pollingOwner(),
            'managed_by' => $c->managedBy(),
            'config_key' => $c->configKey(),
            'config_revision' => $c->configRevision(),
            'credentials_revision' => $c->credentialsRevision(),
            'has_credentials' => $c->hasCredentials(),
            // Null once the window has passed: only a live throttle is worth showing.
            'throttled_until' => $c->isThrottled() ? Timestamp::format($c->throttledUntil()) : null,
            'status_reason' => $c->statusReason(),
            'status_changed_at' => $c->statusChangedAt() === null ? null : Timestamp::format($c->statusChangedAt()),
            'last_check' => $check === null ? null : [
                'status' => (string) ($check['status'] ?? ''),
                'checked' => (bool) ($check['checked'] ?? true),
                'message' => SecretMask::redact((string) ($check['message'] ?? ''), 500),
                'checks' => self::checkDetails($check['checks'] ?? null),
                'checked_at' => is_string($check['checked_at'] ?? null) ? $check['checked_at'] : null,
            ],
            // By hand and automatic: when, when it last worked, when it is tested next. Null until the migrations ran.
            'tests' => $this->app->make(ConnectionChecks::class)->view($c),
        ];
    }

    /** @param array<string, mixed> $a */
    private function update(array $a, array $config, array $credentials, string $reason): array
    {
        $id = $this->required($a, 'connection', 64);
        $current = $this->call(fn (ConnectionManager $m) => $m->get($id));
        $revision = $this->revision($a, 'expected_revision');

        if ($revision === null) {
            throw AdminFailure::invalid('expected_revision', 'expected_revision is required: the config_revision from afina.connection.list.');
        }

        // The form sends every setting; an agent names only those it changes (null removes one).
        if (!$this->flag($a, 'replace')) {
            $config = array_filter(array_replace($current->config(), $config), static fn ($v) => $v !== null);
        }

        return $this->answer($this->call(fn (ConnectionManager $m) => $m->update($id, $revision, $config, $credentials, $this->access->actorId(), $reason)));
    }

    /** @param array<string, mixed> $a */
    private function delete(array $a, string $reason): array
    {
        $id = $this->required($a, 'connection', 64);
        $this->call(fn (ConnectionManager $m) => $m->delete($id, $this->revision($a, 'expected_revision'), $this->access->actorId(), $reason));

        return ['connection' => ['id' => $id], 'deleted' => true];
    }

    /** @param array<string, mixed> $a */
    private function secretsAllowed(array $a): void
    {
        if ($this->access->channel !== Access::MCP) {
            return;
        }

        if (!self::secretsOverMcp()) {
            throw AdminFailure::refused('Secrets are not taken from AI agents on this site, and nothing was saved. ' . $this->secretsHint($this->text($a, 'connection', 64)), 403);
        }

        $this->destructive();
        $this->confirmed($a);
    }

    private function secretsHint(string $id): string
    {
        $ref = $id === '' ? '<connection id>' : $id;

        return 'The owner enters secrets in the manager (Modules > aFina > Connections, Edit), on the server with '
            . "`php artisan afina:connection:credentials {$ref} --stdin`, or as credentials_env in cms.settings.aFina.connections. "
            . 'To let agents enter them, the owner sets ' . self::SECRETS_SETTING . ' to true.';
    }

    private function destructive(): void
    {
        if ($this->gate instanceof DestructiveCallGate) {
            $this->gate->checkDestructiveCall();
        } else {
            $this->gate?->check(true);
        }
    }

    /** @param array<string, mixed> $a */
    private function confirmed(array $a): void
    {
        if (!$this->flag($a, 'confirm')) {
            throw AdminFailure::invalid('confirm', 'This cannot be undone: tell the owner exactly what will happen and call again with confirm=true only after they agreed.');
        }
    }

    /** Values a check may report under a secret-like key (such as `token: missing`) without masking. */
    private const CHECK_STATUS_WORDS = ['ok', 'valid', 'invalid', 'missing', 'set', 'unset', 'present', 'absent', 'configured',
        'expired', 'revoked', 'warning', 'error', 'unknown', 'active', 'degraded', 'needs_reauth', 'pending_auth'];

    /**
     * The connector's check details (such as the webhook URL to enter at the service), redacted and bounded.
     *
     * @return array<string, scalar|null>
     */
    private static function checkDetails(mixed $checks): array
    {
        $out = [];
        $checks = is_array($checks) ? $checks : [];
        // MySQL JSON reorders object keys, so sort before cutting to get the same 20 on every database.
        ksort($checks, SORT_STRING);

        foreach ($checks as $key => $value) {
            if (count($out) >= 20) {
                break;
            }

            if (!is_string($key) || !(is_scalar($value) || $value === null)) {
                continue;
            }

            $out[SecretMask::redact($key, 100)] = match (true) {
                // A credential under a secret-like key may be too short for redact(); only status words stay readable.
                SecretMask::isSecretName($key) && !is_bool($value) && $value !== null && $value !== ''
                    && !in_array(strtolower((string) $value), self::CHECK_STATUS_WORDS, true) => SecretMask::MASK,
                is_string($value) => SecretMask::redact($value, 500),
                default => $value,
            };
        }

        return $out;
    }

    private function answer(ConnectionSaved $saved): array
    {
        return [
            'connection' => $this->view($saved->connection),
            'check' => $saved->check === null ? null : [
                'status' => $saved->check->status,
                'checked' => $saved->check->checked,
                'message' => $saved->check->message,
                'checks' => self::checkDetails($saved->check->checks),
            ],
            'missing' => $saved->missing,
        ];
    }

    /**
     * @template T
     * @param callable(ConnectionManager): T $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call($this->manager());
        } catch (ConnectionRefused $e) {
            $message = SecretMask::redact($e->getMessage(), 500);

            throw match ($e->reason) {
                ConnectionRefused::INVALID => AdminFailure::invalid($e->field === '' ? 'connection' : $e->field, $message),
                ConnectionRefused::NOT_FOUND => AdminFailure::notFound($message),
                ConnectionRefused::CONFLICT => AdminFailure::conflict($message, $e->details === [] ? [] : ['current_config_revision' => (int) $e->details[0]]),
                default => new AdminFailure('refused', $message, 409, ['reason' => $e->reason] + ($e->details === [] ? [] : ['blockers' => $e->details])),
            };
        } catch (ConnectionException $e) {
            throw AdminFailure::refused(SecretMask::redact($e->getMessage(), 500));
        } catch (CryptException) {
            throw AdminFailure::refused('No aFina secret is configured (AFINA_SECRET or core/custom/afina.secret), or it cannot read the stored credentials.');
        }
    }

    private function schemaView(ConnectionSchema $s): array
    {
        return [
            'provider' => $s->provider,
            'name' => $this->label($s->name, $s->provider),
            'type' => $s->type,
            'environments' => $s->environments,
            'fields' => array_map(fn (ConnectionField $f) => $this->fieldView($f, $s->provider, $f->key), $s->fields),
            'deferred_account' => $s->deferredAccount,
            'account_pattern' => $s->accountPattern,
            'account_help' => $s->accountHelp === '' ? '' : $this->label($s->accountHelp, ''),
            'account_field' => $s->accountField,
            'repeats_environment' => $s->repeatsEnvironment(),
            'oauth' => $this->manager()->offersOAuth($s->provider),
        ];
    }

    private function fieldView(ConnectionField $f, string $provider, string $path): array
    {
        try {
            $id = SettingId::connection($provider, $path);
            $guide = $this->app->make(SettingHelps::class)->ofField($id, $f);
        } catch (GuidanceException) {
            // A provider named outside the form of an id keeps its form, without help.
            $id = $guide = null;
        }

        return [
            'key' => $f->key,
            'label' => $this->label($f->label, $f->key),
            'help' => $f->help === '' ? '' : $this->label($f->help, ''),
            'type' => $f->type,
            'required' => $f->required,
            'secret' => $f->secret,
            'options' => $f->options,
        ] + ($f->boundAfterConnect ? ['bound_after_connect' => true] : [])
            + ($f->choicesAfterConnect ? ['choices_after_connect' => true] : [])
            + ($f->items === null ? [] : ['items' => $this->fieldView($f->items, $provider, $path)])
            + ($f->fields === [] ? [] : ['fields' => array_map(fn (ConnectionField $c) => $this->fieldView($c, $provider, $path . '.' . $c->key), $f->fields)])
            + ($f->pattern === '' ? [] : ['pattern' => $f->pattern])
            + ($f->entersAfterCreate() ? ['after_create' => true] : [])
            + ($f->default === null ? [] : ['default' => $f->default])
            + ($id === null ? [] : ['id' => (string) $id])
            + ($guide === null ? [] : ['guide' => $guide]);
    }

    /** A translation key (any namespace) in the current locale or English; plain text as it is; else the fallback. */
    private function label(string $key, string $fallback): string
    {
        return Label::resolve($this->app, $key, $fallback);
    }

    private function manager(): ConnectionManager
    {
        return $this->app->make(ConnectionManager::class);
    }

    private function logger(): LoggerInterface
    {
        try {
            $logger = $this->app->bound(LoggerInterface::class) ? $this->app->make(LoggerInterface::class) : null;
        } catch (\Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
    }

    // ---------------------------------------------------------------- arguments

    /** @return array<string, mixed> */
    private function object(array $a, string $key): array
    {
        $value = $a[$key] ?? [];

        if (is_string($value) && trim($value) !== '') {
            $value = json_decode($value, true);
        }

        if ($value === null || $value === '') {
            return [];
        }

        // Settings may hold lists and objects (structured fields, typed by the schema); secrets are plain values.
        $plain = static fn ($v) => is_scalar($v) || $v === null || ($key === 'config' && is_array($v));

        if (!is_array($value) || array_filter($value, static fn ($v) => !$plain($v)) !== []) {
            throw AdminFailure::invalid($key, "{$key} is an object of field names and plain values.");
        }

        return $value;
    }

    private function revision(array $a, string $key): ?int
    {
        return Input::revision($a, $key);
    }

    private function text(array $a, string $key, int $max): string
    {
        $value = $a[$key] ?? '';
        $value = is_scalar($value) ? trim((string) $value) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }

    private function required(array $a, string $key, int $max): string
    {
        $value = $this->text($a, $key, $max);

        if ($value === '') {
            throw AdminFailure::invalid($key, "{$key} is required.");
        }

        return $value;
    }

    private function flag(array $a, string $key): bool
    {
        return filter_var($a[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
