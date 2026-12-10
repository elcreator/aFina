# Integrating a package with aFina

This guide is for developers who build an Evolution CMS 3.5 package on top of aFina: an ERP connector, a payment
provider, a gift card module or anything else that reacts to what happens in the shop. It walks through the decisions
in the order you meet them and points to the reference pages listed in the [README](../README.md#documentation) for the full rules of each subsystem.

Everything named here exists in this version of aFina. The example packages mentioned by name (aDolibarr,
aFinaStripe, aFinaBuymeacoffee, aVoucher) are real integrations; read their source when you want to see a pattern in
full.

## 1. Pick your role

Most packages play one or two of these roles. Pick yours first: it decides which parts of aFina you need.

| Role | What it does | Main aFina pieces | Example |
| --- | --- | --- | --- |
| ERP or accounting connector | Sends shop orders and payments to an external system and remembers what it created there | `ConnectorManifest`, `ConnectionRepository`, `EventSubscriberInterface`, `OperationRunner`, `MappingRepository`, `ExternalReferenceRepository` | aDolibarr |
| Payment provider | Opens payments at checkout, turns the provider's notifications into captures and refunds | Finance: `ProviderManifest`, `PaymentProviderInterface`, `WebhookPaymentProvider`, `RecoversCreate`, `Refundable` | aFinaStripe |
| Connector with webhooks | Receives signed notifications from a service (no checkout) and records them as facts and events | `ConnectorManifest`, `WebhookRegistry`, `ConnectorWebhookVerifierInterface`, `ConnectorWebhookProcessorInterface`, `CanonicalFactRegistry`, `EventPublisher`, `PaymentEvents` | aFinaBuymeacoffee |
| Internal payment source | Takes money without a gateway (gift card, store credit) and records it as a capture | Finance: `ProviderRegistry::registerInternalSource()`, `InternalPayments` | aVoucher |
| Event consumer without an external service | Reacts to events inside the site, for example issues a gift card when an order is paid | `EventSubscriberInterface`, `SubscriptionRegistry`, `OrderProviderInterface` | aVoucher |
| Transport | Carries events to a hosted service | `Transport\RemoteTransportInterface` (see [Optional transport](transport.md#optional-transport)) | aSync |

aVoucher shows that roles combine: it is an internal payment source (gift card payments) and an event consumer (it
issues cards when a `PaymentCaptured` arrives).

## 2. Package skeleton

### Composer

Require `elcreator/afina` and announce your service provider for package discovery, like aFina does in its own
`composer.json`:

```json
{
  "name": "acme/aexample",
  "type": "evolutioncms-plugin",
  "require": {
    "php": "^8.3",
    "evolution-cms/evolution": "^3.5.9",
    "elcreator/afina": "@dev"
  },
  "autoload": { "psr-4": { "Acme\\aExample\\": "src/" } },
  "extra": { "laravel": { "providers": ["Acme\\aExample\\aExampleServiceProvider"] } }
}
```

aFina has no tagged release yet, so the example packages require `@dev` with a Composer `path` repository that points
at an aFina checkout. Switch to a version constraint once aFina is tagged.

### Service provider

Extend `EvolutionCMS\ServiceProvider`. Do the aFina wiring in `register()`, not in `boot()`: console workers such as
`afina:deliver` and `afina:jobs:drain` resolve kernel services before any `boot()` runs. All four example packages
use the same pattern: if the kernel registry already exists, register on it now; otherwise register the moment it is
first built.

```php
<?php

namespace Acme\aExample;

use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Events\SubscriptionRegistry;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;

class aExampleServiceProvider extends ServiceProvider
{
    /** Translation namespace and config key under `cms.settings`. */
    public const NAME = 'aExample';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aExample.php', 'cms.settings.' . self::NAME);

        $this->whenResolved(ConnectorRegistry::class, static function (ConnectorRegistry $registry): void {
            if (!$registry->has(ExampleConnector::ID)) {
                $registry->register(ExampleConnector::manifest());
            }
        });

        $this->whenResolved(SubscriptionRegistry::class, fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
    }

    /** Runs $callback on the kernel singleton now if it exists, else as soon as it is first built. */
    private function whenResolved(string $abstract, callable $callback): void
    {
        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract), $this->app);
        } else {
            $this->app->afterResolving($abstract, $callback);
        }
    }

    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        // See "4. Event subscribers".
    }
}
```

The same pattern registers a payment provider on `Finance\ProviderRegistry`, connector webhooks on
`Webhooks\WebhookRegistry` and job handlers on `Jobs\JobHandlerRegistry`.

Keep `register()` cheap and safe. It runs on every request, so build clients, read credentials and call services only
on first use (aDolibarr passes a closure that builds its exporter lazily). If your registration uses kernel services,
ask `ConnectionRepository::installed()` first: on a fresh install the migrations have not run yet. aDolibarr wraps its subscription in a
`try` and reports errors, so a broken integration never takes the site down.

### Database, permissions and translations

- **Migrations** create your own tables only, named with your package's prefix (`bmc_`, `avoucher_`, `adolibarr_`).
  Guard each one with `Schema::hasTable()` so a re-run is harmless. The `afina_` prefix is reserved for the kernel:
  never create, alter, read or write `afina_*` tables; use the repositories and services described below, and the
  [read APIs](#reading-kernel-state) for what you show or decide on.
- **Permissions.** aFina registers `afina_view`, `afina_manage`, `afina_documents_view`, `afina_refund` and
  `afina_capture` (`Elcreator\aFina\Security\Permissions`). The example packages add no permissions of their own:
  their manager and MCP features check `Permissions::VIEW` for reading and `Permissions::MANAGE` for changes. Money
  moves need the explicit `afina_refund` or `afina_capture`; document files and recipients need
  `Permissions::DOCUMENTS`. See [Permissions](permissions.md#permissions).
- **Translations.** Ship `lang/en/global.php` and load it under your package name. Messages the operator sees, such
  as remedies and mapping errors, are passed to aFina as full keys like `aExample::global.error_unmapped_product` and
  translated only when shown.

## 3. Connectors and connections

### The connector manifest

A connector describes itself with a `ConnectorManifest`: id, label key, package, version, type, domains, public and
secret settings, declared operations, environments and the connector class. Only manifests registered in code are
trusted; nothing stored in the database names a class to run. The connector class implements `ConnectorInterface`
(`capabilities()` and a read-only `health()`).

```php
<?php

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;

final class ExampleConnector implements ConnectorInterface
{
    public const ID = 'example';

    public function capabilities(ConnectionInterface $connection): array
    {
        return $connection->capabilities();
    }

    public function health(ConnectionInterface $connection): array
    {
        return ['ok' => true]; // A read-only check of the connection's account.
    }

    public static function manifest(): ConnectorManifest
    {
        return new ConnectorManifest(
            id: self::ID,
            labelKey: 'aExample::global.connector_example',
            package: 'acme/aexample',
            version: '0.1.0',
            type: 'erp',
            domains: ['customer', 'sales_order'],
            publicSettings: [['key' => 'base_url', 'type' => 'string', 'label' => 'aExample::global.field_base_url', 'required' => true]],
            secretSettings: [['key' => 'api_key', 'type' => 'string', 'label' => 'aExample::global.field_api_key', 'required' => true]],
            operations: [],
            environments: ['live', 'test'],
            connectorClass: self::class,
        );
    }
}
```

The manifest is validated when it is built: the connector class must exist and implement `ConnectorInterface`, and
field types are `string`, `text`, `bool`, `int` or `select`. Payment providers use a different manifest
(`ProviderManifest`, see [Finance](#9-finance)).

### Connections

A connection is one account of one service in one environment: the binding provider + account key + environment
never changes, and a different binding is a different connection. `Connections\ConnectionRepository` is the only way
to read and change them.

- `get($id)`, `getByPublicId($publicId)` and `list($provider, $status)` return `Connection` models without
  credentials.
- `upsert(new ConnectionChange(...))` creates a connection, or updates its status and public config. An update needs
  the `expectedRevision` you read, so two editors never overwrite each other. A change with a `configKey` creates a
  configuration-managed connection (`managed_by = config`) that only the same key may change later.
- `credentials($id)` decrypts the secret settings. Call it only where you are about to use them, and never log or
  return them. `replaceCredentials($id, $expectedRevision, $update)` merges new secret values; a `null` value removes
  a key. Credentials are encrypted with the site key (see [Secrets](connections.md#secrets)); never put them into config
  files. aDolibarr also accepts the name of an environment variable that holds the key.
- `withLock($id, $effect)` runs `$effect` in a transaction holding the connection's row lock. `credentials()` and
  `replaceCredentials()` use it too, so never call a remote service inside it.
- `find($provider, $accountKey, $environment)` returns the connection of one binding or null, and
  `findByConfigKey($configKey)` the one a config entry manages; no need to scan `list()`.

You rarely call `upsert()` yourself. Owners create and change connections in the manager, in config
(`afina:connections:sync`), with the `afina:connection:*` commands or through the `afina.connection.save` agent tool
(see [Creating connections](connections.md#creating-connections)). All four go through
`Connections\ConnectionManager`, which builds its form and checks from the fields your package declares: a
connector's `publicSettings` and `secretSettings`, a payment provider's config schema, or a `ConnectionSource` (next
section). Secret fields only ever reach the encrypted credentials. After each change the manager runs your check and
stores the status it maps to. A connector's `health()` is that check: its `status` (`active`, `degraded`,
`needs_reauth`, `error`) sets the status, otherwise `ok` decides. Its `message` is shown to the owner after known
secret values are masked.

`Connection::STATUSES` lists the statuses: `pending_auth`, `active`, `degraded`, `needs_reauth`, `paused`, `disabled`
and `error`. Decide which ones your package works with. aDolibarr subscribes for `active` and `degraded` connections;
Finance takes payments only through `active` ones.

### Connection status and rate limits

When your connector finds out at run time that a connection needs attention, record it on the connection rather than
only in a delivery error. Two calls do this. Both take the connection's row lock and leave the settings, the
credentials and `config_revision` alone, so a form the owner has open still saves.

- `ConnectionRepository::transitionStatus($id, $to, $reason, $expectFrom)` moves the status, for example to
  `needs_reauth` when the provider answers `invalid_grant`, and back to `active` after a successful check. Pass
  `$expectFrom` with the statuses you may move from. From any other status, such as `disabled` set by the owner, it
  changes nothing and throws `StatusTransitionException` (`current`, `to`, `expected`). A connection already in `$to`
  is returned unchanged with its first reason, so several workers that hit the same failure change it once.
- The reason is a short code or a plain sentence, never a provider response body. aFina masks every value of the
  connection's credentials in it, scrubs other secret-looking text and cuts it to 255 bytes. Keep codes under 32
  characters: a longer run of letters, digits and underscores looks like a token and is masked. The next status
  change, also one from a manager check or an `upsert()`, replaces or clears it.
- `ConnectionRepository::throttle($id, $until)` records that the provider asked to wait until `$until` (a daily
  quota, a 429 with a long Retry-After). The window only grows: an earlier `$until` than a stored one that has not
  passed changes nothing. `throttle($id, null)` lifts it. Read it back with `Connection::throttledUntil()` and
  `Connection::isThrottled()`.

Owners see the status, its reason and time, and a throttle window that has not passed on the Connections tab of the
manager module. AI agents see the same in `afina.connections` (`status_reason`, `status_changed_at`,
`throttled_until`). The kernel never throttles a connection and never moves its status back on a schedule of its
own. The delivery worker runs a consumer's deliveries whatever the status and throttle window of its connection,
even though `SubscriptionRegistry::register()` records the connection id. Registering only for `active`
connections does not help either: the status can change while a worker runs. So your subscriber reads the
connection first, before it calls the provider, and answers a wait:

```php
<?php

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aFina\Delivery\DeliveryOutcome;

$connections = app(ConnectionRepository::class);
$connection = $connections->get($this->connectionId);

// needs_reauth, paused, disabled, error, pending_auth (Connection::STATUSES): no call until the owner acts.
if (!in_array($connection->status(), ['active', 'degraded'], true)) {
    return DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, "CONNECTION_NOT_ACTIVE: the connection is {$connection->status()}.");
}

// A deferred wait counts towards the wait limit (below); a window longer than the limit's hours waits as inactive.
$limitSeconds = 3600 * (int) config('cms.settings.aFina.delivery.wait_limit.hours', 24);

if ($connection->isThrottled()) {
    $seconds = max(1, $connection->throttledUntil()->getTimestamp() - time());
    $reason = $limitSeconds > 0 && $seconds > $limitSeconds ? DeliveryOutcome::INACTIVE : DeliveryOutcome::DEFERRED;

    return DeliveryOutcome::wait($reason, 'THROTTLED: the provider asked to wait.', $seconds);
}

try {
    $invoice = $api->createInvoice($order);
} catch (ExampleRateLimited $e) {
    $connections->throttle($this->connectionId, $e->until);
    $reason = $limitSeconds > 0 && $e->retryAfter > $limitSeconds ? DeliveryOutcome::INACTIVE : DeliveryOutcome::DEFERRED;

    return DeliveryOutcome::wait($reason, 'THROTTLED: daily quota reached.', $e->retryAfter);
} catch (ExampleTokenRevoked) {
    try {
        $connections->transitionStatus($this->connectionId, 'needs_reauth', 'invalid_grant', expectFrom: ['active', 'degraded']);
    } catch (StatusTransitionException) {
        // The owner moved it meanwhile, for example to disabled: leave it.
    }

    return DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'NEEDS_REAUTH: the provider revoked the token.');
}
```

A deferred wait counts towards the delivery's wait limit (`delivery.wait_limit`: 50 waits or 24 hours by default);
for a window longer than that, answer `wait(DeliveryOutcome::INACTIVE, ...)`, which never costs an attempt and pauses
the consumer, with one probe delivery every `delivery.pause.probe_minutes`. The status does matter elsewhere: Finance
refuses new payments and refunds on a connection that is not `active`, and connector webhooks reach only `active`
and `degraded` connections. See [Connection status and throttling](connections.md#connection-status-and-throttling).

### Connection kinds of other packages

Connectors and payment providers need nothing more: aFina turns their manifests into connection kinds. A package
that is neither, such as a feed or a shipping service, declares its kinds with a `Connections\ConnectionSource`:

- `schemas()` returns one `ConnectionSchema` per provider id: the type, the environments (the first is the default
  when `live` is not among them) and the fields. A `ConnectionField` has a key (lowercase, digits, `_`), a type
  (`string`, `text`, `bool`, `int` or `enum` with `options`; `list` and `object` below), `required`, a label and help
  (translation keys or plain text). A field with `secret: true` must be `string` or `text`. It is write-only and lives in the encrypted
  credentials.
- `check()` checks the connection against the service, read-only, and answers a `ConnectionCheck`: a status
  (`active`, `degraded`, `needs_reauth`, `error`, `pending_auth`) and a message without secrets. Return `null` when
  there is nothing to check; the settings are then only checked against the schema. A thrown exception counts as
  `error`. Read the secrets with `ConnectionRepository::credentials()` inside `check()`.
- `deleteBlockers()` lists why a connection cannot be deleted yet, such as records that still refer to it. Return an
  empty list when nothing does. aFina itself already refuses while deliveries wait or operations are unsettled.

#### Structured fields, fields bound after connect and validation

- **Structured fields.** A `ConnectionField` of type `list` holds a JSON array whose items follow `items` (another
  `ConnectionField`; any scalar when null). One of type `object` holds a JSON object whose keys follow `fields`
  (unknown keys and missing required keys are refused; any keys when `fields` is empty). They are at most
  `ConnectionField::MAX_STRUCTURED_BYTES` (16 KiB) as JSON and `MAX_DEPTH` (8) deep, never secret and hold no secret
  field. Forms and `--config` take them as JSON text, whose `[]` or `{}` decides list or object at every level (so
  `{"0": "x"}` is an object); a PHP array with keys other than 0..n-1 is an object, a list-shaped one passes as
  either. Use them for a list of services, per-connection overrides or a
  `mappings_file` with options. Secrets stay secret fields, entered as credentials or `credentials_env`.
- **Bound after connect.** `boundAfterConnect: true` marks a field your package fills in after the connection is
  made, such as the data centre or organization chosen in OAuth. It is never required up front (`missing()` still
  lists it while empty, so the connection stays `pending_auth`), and `afina:connections:sync` never overwrites a
  stored value: a config value that differs is reported as a warning. Settings your package writes that the schema
  does not declare (`api_domain`, `org_snapshot`) are kept by every update, sync included.
- **Validation before the save.** Implement `Connections\ValidatingConnectionSource` (or extend
  `Connections\AbstractConnectionSource`, whose `validate()`, `check()` and `deleteBlockers()` do nothing) to check
  settings before they are stored. `validate(array $fields, ConnectionSchema $schema, string $environment,
  ?Connection $current)` gets the typed public settings merged with those kept (no secrets), the schema (its
  provider, for a source of several), the environment and the stored connection on an update. Return a message by
  field key, empty when fine. The manager, the console, the agent tools and config sync all call it and store
  nothing on an objection; a throw counts as one. Keep it local: `check()` is where the service is asked. A source
  that only implements `ConnectionSource` is never asked, so existing packages need no change.

#### Config-declared connections of a package

`afina:connections:sync` applies `cms.settings.aFina.connections`. A package with its own list runs
`app(ConnectionConfigSync::class)->sync($entries, 'config', ['example_feed'])`: only entries of the given providers
are applied (others are reported as `skipped`), and only config-managed connections of those providers whose key is
missing are disabled. Without the providers argument the scope is the providers that have entries. Neither run
touches connections of another provider. The report lists `created`, `updated`, `disabled`, `unchanged`, `skipped`,
`failed` and `warnings` by config key, never a secret.

```php
<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSource;
use Elcreator\aFina\Connections\ConnectionSources;

final class FeedConnectionSource implements ConnectionSource
{
    public function schemas(): array
    {
        return [new ConnectionSchema(
            provider: 'example_feed',
            type: 'feed',
            environments: ['live', 'test'],
            fields: [
                new ConnectionField(key: 'base_url', required: true, label: 'aExample::global.field_base_url'),
                new ConnectionField(key: 'format', type: 'enum', options: ['json', 'xml']),
                new ConnectionField(key: 'api_key', required: true, secret: true, label: 'aExample::global.field_api_key'),
            ],
            name: 'aExample::global.connection_feed',
        )];
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        return FeedClient::for($connection)->ping()
            ? new ConnectionCheck('active')
            : ConnectionCheck::failed('The feed refused the API key.');
    }

    public function deleteBlockers(Connection $connection): array
    {
        return [];
    }
}

// In your service provider's register(): the first source that declares a provider id answers for it.
$this->app->afterResolving(ConnectionSources::class, static fn (ConnectionSources $sources) => $sources->add(new FeedConnectionSource()));
```

### OAuth connections

A service that authorizes with OAuth 2 (authorization code) is connected by the kernel: the *Connect* button on the
connection's card, the callback, the state, PKCE, client registration and the token refresh are aFina's. Your
package declares how the provider speaks OAuth and asks for an access token when it calls the API. It never builds an
authorize URL, handles the callback or stores a token itself, and it needs no OAuth library: aFina's own client is on
`elcreator/hybridauth`.

**Declaring the profile.** Your `ConnectionSource` also implements `Connections\OAuth\OAuthConnectionSource`, whose
`oauthProfile(Connection $connection)` returns an `OAuthProfile` for the connection (or `null` when this connection
does not use OAuth, such as one with a static API key):

- `authorizeUrl`, `tokenUrl` and `revokeUrl` (RFC 7009, used on disconnect; optional), all `https://` or `http://`.
- `scopes` (sent space-separated; none when empty) and `resource` (RFC 8707, sent to the authorize and every token
  request).
- `pkce`: `OAuthProfile::PKCE_REQUIRED`, `PKCE_SUPPORTED` (S256 is sent; the default) or `PKCE_NONE` for a provider
  that refuses an unknown parameter.
- `clientAuth`: `OAuthProfile::CLIENT_BASIC` (HTTP Basic; the default) or `CLIENT_POST` (`client_id` and
  `client_secret` in the form body).
- `rotatesRefreshToken`: whether a refresh answers a new refresh token that replaces the old one. A refresh token
  not sent again is kept either way.
- `registration`: an `OAuthRegistration` for dynamic client registration (RFC 7591): the endpoint and the metadata
  to send, such as `client_name`. aFina adds `redirect_uris` (never yours), the grant and response types and the
  client authentication method, registers once per connection and again when the redirect URI changed (the new
  client replaces the old one, with the grant, only when that connect succeeds). Without it,
  the schema declares the secret fields `client_id` and `client_secret`, which the owner fills in from the
  provider's developer console.
- `claims`: claims to read from the access token or the ID token when it is a JWT, such as `org_id`, and `fields`:
  extra keys of the token answer to keep. They are read without verifying the signature, so treat them as a hint
  (prefill a field bound after connect, show which account was connected), never as proof.
- `headers`: extra headers of the token, registration and revocation requests, such as the `User-Agent` a
  provider requires. `Authorization` is aFina's.

The schema must not declare a field named like the keys aFina keeps the grant under (`access_token`,
`refresh_token`, `expires_at`, `grant_client` and the `oauth_` ones of `OAuthCredentials::KEYS`). They live with the
connection's encrypted credentials, written by the kernel without raising `credentials_revision`, and are never
listed by `storedSecretKeys()`, shown or logged.

**Getting a token.** `OAuthTokens::for($connection)->accessToken()` returns a valid access token, refreshed when it
expires within `oauth.refresh_before_seconds` (300), under the connection's row lock: concurrent workers make one
refresh between them and all get its token. It throws `OAuthException` with a `reason`:

- `OAuthException::INACTIVE`: the connection is paused or disabled (nothing is sent), or not `active`/`degraded`.
  Inside `check()` use `OAuthTokens::forCheck($connection)`, which also serves `pending_auth`, `needs_reauth` and
  `error`, so a check after the connect can make the connection `active`.
- `NOT_CONNECTED`: no grant yet, or the grant of another client. `REFUSED`: the provider refused the grant
  (`oauthError` is `invalid_grant`, `invalid_client`, `connection_revoked`, ...); aFina has already moved the
  connection to `needs_reauth` with that reason, and the owner connects again.
- `UNREACHABLE`, `REJECTED`, `INVALID_RESPONSE`: the token endpoint failed; nothing changed, retry later.
- `IN_TRANSACTION`: a provider that rotates refresh tokens is not refreshed inside your open database transaction,
  whose rollback would lose the new refresh token. Get the token before opening one.

When the API answers 401 for a token aFina handed out, call `renew()` once and retry; `invalidate()` drops the
stored token only while it is still the one you got. When the API says the authorization was revoked, call
`reportRevoked()` (reason `connection_revoked` by default): the connection moves to `needs_reauth` and sends nothing
more. `claims()` returns the claims kept at the last token answer, `connected()` whether a grant is held and
`disconnect()` revokes the refresh token at the provider (best effort), drops the grant and moves the connection to
`pending_auth`. Messages of `OAuthException` are fixed texts without the provider's answer.

A provider without PKCE that takes a client id and secret from its developer console, wants HTTP Basic and a
`User-Agent`, and keeps refresh tokens:

```php
<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\OAuth\OAuthConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthException;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthTokens;

final class BooksConnectionSource implements OAuthConnectionSource
{
    public function schemas(): array
    {
        return [new ConnectionSchema(
            provider: 'example_books',
            type: 'invoicing',
            environments: ['live'],
            fields: [
                new ConnectionField(key: 'account', required: true, label: 'aExample::global.field_account'),
                new ConnectionField(key: 'client_id', required: true, secret: true, label: 'aExample::global.field_client_id'),
                new ConnectionField(key: 'client_secret', required: true, secret: true, label: 'aExample::global.field_client_secret'),
            ],
            name: 'aExample::global.connection_books',
        )];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return new OAuthProfile(
            authorizeUrl: 'https://app.books.example/oauth',
            tokenUrl: 'https://app.books.example/oauth/token',
            pkce: OAuthProfile::PKCE_NONE,
            clientAuth: OAuthProfile::CLIENT_BASIC,
            headers: ['User-Agent' => 'aExample (shop.example.com)'],
        );
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        try {
            $token = OAuthTokens::forCheck($connection)->accessToken();
        } catch (OAuthException $e) {
            return match ($e->reason) {
                OAuthException::NOT_CONNECTED => new ConnectionCheck('pending_auth', 'Connect the account.'),
                OAuthException::REFUSED => new ConnectionCheck('needs_reauth', 'Connect the account again.'),
                default => ConnectionCheck::failed('The token endpoint did not answer.'),
            };
        }

        return BooksClient::withToken($token)->ping() ? new ConnectionCheck('active') : ConnectionCheck::failed('The API refused the token.');
    }

    public function deleteBlockers(Connection $connection): array
    {
        return [];
    }
}
```

A provider that registers clients (DCR), requires PKCE, scopes and a resource indicator, rotates refresh tokens and
names the organization in a JWT claim:

```php
<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\OAuthRegistration;

public function oauthProfile(Connection $connection): ?OAuthProfile
{
    return new OAuthProfile(
        authorizeUrl: 'https://auth.invoices.example/oauth/authorize',
        tokenUrl: 'https://auth.invoices.example/oauth/token',
        revokeUrl: 'https://auth.invoices.example/oauth/revoke',
        scopes: ['openid', 'offline_access', 'invoice:write'],
        resource: 'https://api.invoices.example/v1',
        pkce: OAuthProfile::PKCE_REQUIRED,
        rotatesRefreshToken: true,
        registration: new OAuthRegistration(
            endpoint: 'https://auth.invoices.example/oauth/register',
            metadata: ['client_name' => 'aFina', 'software_id' => 'aexample'],
        ),
        claims: ['org_id'],
    );
}
```

Calling the API with it, renewing once on a 401 and passing a revoked authorization on:

```php
<?php

use Elcreator\aFina\Connections\OAuth\OAuthTokens;

$tokens = OAuthTokens::for($connection);
$response = $http->withToken($tokens->accessToken())->post($url, $body);

if ($response->status() === 401) {
    $response = $http->withToken($tokens->renew())->post($url, $body);
}

if ($response->json('error') === 'connection_revoked') {
    $tokens->reportRevoked();
}

$organization = $tokens->claims()['org_id'] ?? null;
```

Tests: run the connect against a fake provider behind `Http::fake()` (the kernel's client uses the bound
`Illuminate\Http\Client\Factory`). Store a grant for a test with the kernel's own flow, or fake `OAuthClient`.

### Checking mapping values

If your connector class also implements `Connectors\MappingValueValidator`, the manager's Mappings tab and the
`afina.mapping.save` tool ask it before a mapping value is saved. `validateMapping()` may read the service, never
write to it, and answers `MappingCheck::valid()`, `MappingCheck::normalized($value)` (store this value instead) or
`MappingCheck::invalid($message, $messageKey, $replace, $suggestion)`. When it cannot check, it throws
`MappingCheckFailed` with the reason `unavailable`, `permission_denied` or `failed`, and nothing is saved. aDolibarr
looks values up in Dolibarr this way. See [Manager module](manager.md#manager-module).

## 4. Event subscribers

A subscriber is a durable consumer of events. `afina:deliver` calls it once per delivery row and records the outcome.

```php
<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Delivery\ServiceUnavailableException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Events\PaymentCaptured;

final class ExampleSubscriber implements EventSubscriberInterface
{
    public function __construct(private string $connectionId, private string $environment)
    {
    }

    /** Durable: package + connection + environment + handler version. Never a process id. */
    public function id(): string
    {
        return "aexample/{$this->connectionId}/{$this->environment}/orders.v1";
    }

    public function eventTypes(): array
    {
        return [PaymentCaptured::TYPE];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        // Nothing this package caused comes back to it.
        if ($event->source === 'aexample') {
            return DeliveryOutcome::succeeded(['skipped' => 'own_event']);
        }

        try {
            $invoice = $this->export($event->event_id, $event->payload);
        } catch (ExampleUnreachable $e) {
            throw new ServiceUnavailableException('CONNECTION_UNREACHABLE: the service did not answer.', $e->retryAfter, $e);
        } catch (ExampleUnmapped $e) {
            throw new RetryableIntegrationException("UNMAPPED_PRODUCT: {$e->sku} has no mapping.", null, $e);
        } catch (ExampleForbidden $e) {
            throw new PermanentIntegrationException('PERMISSION_DENIED: the API user may not create invoices.', 'aExample::global.remedy_permission', $e);
        }

        return DeliveryOutcome::succeeded(['invoice_id' => $invoice]);
    }
}
```

### Registering

Register the subscriber with `SubscriptionRegistry::register($subscriber, $connectionId, $environment)` from the
`afterResolving` hook shown above. The registry lives in memory, so the registration must happen in every process:
in web requests, where events are published and fanned out to the consumers registered at that moment, and in the
`afina:deliver` worker, which runs the handlers. A consumer registered only in the console never gets the events
published from the storefront.

```php
<?php

use Elcreator\aFina\Connections\ConnectionRepository;

foreach ($app->make(ConnectionRepository::class)->list(ExampleConnector::ID, 'active') as $connection) {
    $registry->register(new ExampleSubscriber($connection->id(), $connection->environment()), $connection->id(), $connection->environment());
}
```

- One consumer per connection and environment is the usual shape, so the ids are built from the connection
  (aDolibarr: `adolibarr/<connection id>/<environment>/orders.v1`). Ids are 1 to 128 bytes. Bump the version suffix
  only when the handler's meaning changes; a new id starts with no history.
- Events whose payload carries `environment` fan out by it. A consumer that declares no environment takes only live
  events. Declare `'test'` for a test consumer, or `SubscriptionRegistry::ALL` to take every environment.
- Return `[SubscriptionRegistry::ALL]` from `eventTypes()` to take every event type (it returns an array).

### What `handle()` reports

| Situation | Return or throw | What aFina does |
| --- | --- | --- |
| Done, or nothing to do | `DeliveryOutcome::succeeded($receipt)` | Settles the delivery. Keep the receipt short and free of secrets. |
| A transient error of this event | throw `RetryableIntegrationException`, or return `DeliveryOutcome::retry($reason, $retryAfter)` | Retries with backoff until the attempts run out, then `dead`. |
| The service is down (unreachable, timeout, 503) | throw `ServiceUnavailableException`, or return `DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, $reason)` | Waits without using an attempt and pauses the consumer; one probe delivery finds out when it is back. |
| The service is up but not taking this event yet | `DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, $retryAfter)` | Waits without using an attempt, up to the wait limit. |
| It waits for a known business condition, such as a payment another consumer has not recorded | `DeliveryOutcome::park($code, $reason, $wakeOn, remedy: $remedy)` | Parks it without using an attempt until an event of a `$wakeOn` subject or a recheck; the optional remedy tells the operator what to do meanwhile. See [Waiting for a business condition](#waiting-for-a-business-condition). |
| A retry cannot fix it | throw `PermanentIntegrationException($message, $remedy)`, or return `DeliveryOutcome::permanent($reason, $remedy)` | Goes `dead` at once and shows the remedy to the operator. |
| Any other throwable | | Counts as transient. |

Keep `ServiceUnavailableException` for real outages. An error of one event, such as a missing mapping, must stay a
plain retry, otherwise one bad order pauses the whole consumer. aDolibarr even checks Dolibarr's status before it
treats a timeout as an outage.

Start the message with a short code (`UNMAPPED_PRODUCT: ...`): aFina stores it as the error code that the manager
filters by. Give every permanent failure a remedy, a full translation key of your package
(`aExample::global.remedy_permission`) or plain text, telling the operator what to change before redelivering
(`Delivery\Remedy`). The details, including retries, waits and the wait limit, are in
[Delivery](delivery.md#delivery).

### Waiting for a business condition

Pick the outcome by what you wait for:

- **park**: a known record must change first, and that may take days without anything being wrong. Another consumer
  has not recorded the payment yet, the invoice does not exist yet, the order is not fully paid.
- **wait** (`DEFERRED`): the service holds this delivery back for a short while and you cannot say why, such as a
  lock or a rate limit. The wait limit catches a wait that never ends.
- **retry**: something failed. It costs an attempt and goes `dead` when the attempts run out.

`DeliveryOutcome::park($code, $reason, $wakeOn, $until, $remedy)` costs no attempt, never counts for the wait limit
and never pauses the consumer. The delivery is `parked`, so later events of the same aggregate still wait for it at
this consumer; other aggregates and consumers carry on. The code (3 to 64 upper-case letters, digits and
underscores) is stored as the delivery's error code while it is parked, so the manager filters by it. aDolibarr
parks a capture until the shop has recorded the payment, so the order no longer looks unpaid:

```php
<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Subject;

// In handle() for a PaymentCaptured whose order the shop does not show as paid yet.
$ledger = app(DeliveryQueries::class)->statusOf('afina/scommerce/ledger.v1', $event->event_id);

if ($ledger !== null && !in_array($ledger, DeliveryStatus::SETTLED, true)) {
    return DeliveryOutcome::park(
        'AWAITING_PAYMENT_RECORD',
        "The shop has not recorded this payment of order {$orderId} yet.",
        // Recording the payment changes the order, and the OrderUpdated of the order wakes this delivery.
        Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $orderId])->toArray(),
        remedy: 'aExample::global.remedy_shop_ledger',
    );
}
```

- **Wake.** A subject (`Delivery\Subject`) is the `source`, `entity_type` and `entity_id` of events. Any event of a
  `$wakeOn` subject, whoever publishes it, makes the parked delivery due in the transaction that stores the event,
  without polling. Pass one subject or a list; an empty list relies on the recheck alone. When the condition is not
  an event, for example an invoice your package created itself, wake the deliveries yourself with
  `Delivery\Parking::wake($subject, $consumerId)` on the container's `Parking`; a subject no event carries, such as
  aDolibarr's `order_export`, works for that too.
- **Recheck and deadline.** A parked delivery also runs again after 1 minute, then 2, 4 and so on, up to
  `delivery.park.recheck_max_minutes` (360). The deadline is `$until`, but no later than `delivery.park.max_days` (90)
  after the delivery was first parked; `delivery.park.max_days_by_consumer` sets other limits per consumer id or
  prefix. Parking again can bring the deadline forward, never push it back. At the deadline the delivery runs once
  more, and if it parks again it goes `dead` with the error code `PARKED_EXPIRED`, keeping what it waited for.
- **Remedy.** `$remedy`, a translation key of your package or plain text, tells the operator what to do meanwhile.
  It is kept while the delivery stays parked.
- **Operators.** The Deliveries tab of the manager module, the MCP tools and `php artisan afina:deliveries` run a
  waiting delivery now (`afina.delivery.retry_now`, `retry-now`), retry every delivery with an error or park code
  (`afina.deliveries.retry`, `retry --code=AWAITING_PAYMENT_RECORD`) and wake the deliveries of a subject
  (`afina.deliveries.wake`, `wake --subject=scommerce:order:42`). Your package can do the same through
  `DeliveryOperations::retryNow()`, `retryCode()` and `wake()`, with an actor and a reason, for example after it fixed
  the cause itself.

See [Parked deliveries](delivery.md#parked-deliveries).

### Idempotency and order

- A delivery can run more than once: a lost lease, a crash before the outcome was written, an operator redelivery.
  Make every effect idempotent on the event id, or on a key derived from it. Remote writes go through the
  `OperationRunner` (section 6), which gives you this for free.
- Within one aggregate (`source`, `source_entity_type`, `source_entity_id`) a consumer gets event n+1 only after
  event n succeeded or was ignored. A failing delivery holds back later events of that aggregate for that consumer
  only.
- Read what you need from the source at handling time rather than trusting a big payload. aDolibarr's events only
  say which order; the order itself is loaded from the shop.

### Batches and lanes

Start with `EventSubscriberInterface`. Move up only when you need more:

- `RecordSubscriberInterface`: `handleRecord(EventRecord)` gets the whole stored record (stream position, payload
  hash, redactions) instead of the bare envelope.
- `BatchRecordSubscriberInterface`: `handleBatch()` takes up to `maxBatchSize()` records in one call and returns an
  outcome per event id. Use it when the service has a bulk endpoint.
- `LaneSubscriberInterface`: also separates history (older events from a catch-up) from live events and lets a
  partial live batch wait `lingerSeconds()`. The hosted transport uses it.

### Re-running after a mapping is saved

When a delivery fails on a missing mapping, the operator saves the mapping and expects the order to go through. Listen
with `MappingRepository::onSaved()` and redeliver your dead deliveries that failed on that key with
`DeliveryOperations::redeliver($deliveryId, $actorId, $reason)`. The listener runs after the commit and must only
schedule work. aDolibarr's `requeueOnMapping()` is a complete example.

### Waking parked deliveries after a change

A delivery parked on something that is not an event, such as an order no connection takes yet, wakes by itself after
a mapping of its consumer's connection (or of the default scope of its environment) is saved, and after that
connection is created, changed or enabled. aFina calls `DeliveryOperations::wakeParked()` then for the consumers
bound to the connection and those bound to none in its environment. For anything else, call
`wakeParked($consumerId, $connectionId, $reason)` yourself: it makes up to `WAKE_PARKED_BATCH` (500) parked
deliveries due per call, only parked ones, and is safe to repeat. With `$connectionId` it skips deliveries of events
of other connections. Pass `$actorId` only for an operator's request; then it needs a reason and is always recorded.
Every written mapping save wakes, so a handler that saves a mapping and then parks would wake the parked deliveries
of its connection on every pass: save mappings from imports and operator actions, not from `handle()`.

## 5. Minimisation: what your consumer sees

Every consumer gets a view of the event filtered by its minimisation policy. The default is observe-only: an opaque
id, status (or the event type), amount, currency, time and environment. That is rarely enough for a connector, so
install an allowlist policy for your own consumer id, unless the site owner already configured one. Do it before the
delivery worker builds its minimiser, which is why the example packages do it in the same `afterResolving` hook that
registers the subscriber:

```php
<?php

use Elcreator\aFina\Minimisation\Minimiser;

// Write the whole map: consumer ids contain dots, which config keys would split.
$recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

if (!isset($recipients[$subscriber->id()])) {
    $recipients[$subscriber->id()] = [
        'mode' => Minimiser::ALLOWLIST,
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/method_code', '/environment'],
        'mask' => [],
    ];
    $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
}
```

Ask for the smallest set of fields that works. Card data is refused before it is stored, whatever the policy. When a
field you need is missing, fail with a clear permanent error (aDolibarr: `MINIMISATION_POLICY_MISSING`) instead of
guessing. See [Data minimisation and data subjects](privacy.md#data-minimisation-and-data-subjects).

A statistics consumer needs no list of paths: the preset `Minimiser::ANALYTICS` (`'mode' => 'analytics'`) is the
observe view plus `method_code` and the order link of each allocation (`commerce_source`, `order_local_id`). That is
enough to count conversions with their value, and says nothing about the payer or the provider account. It is meant
for a statistics consumer such as aAnalytics; see
[Consuming payment facts for analytics](payment-events.md#consuming-payment-facts-for-analytics).

The observe and analytics views keep the `backfill: true` marker of orders loaded from the shop's history (see
[Orders from before aFina](#orders-from-before-afina)). An allowlist policy needs `/backfill` in its list to see it.
They also keep an order's `payment_method` (`code`, `kind`, `provider`, `label`), which is not personal data; an
allowlist policy lists `/payment_method`.

### Data subjects

When the owner looks up, exports or erases the data of one person with `afina:subject:find|export|erase`, aFina
covers its own tables: events, deliveries, facts, webhook receipts, source copies and external references. It
expands the subject through external references, so bind your remote ids to local ones with
`ExternalReferenceRepository::attach()`: then a local customer leads to its id in your service and back. After an
erasure aFina refuses to bind an erased identifier again (`ReferenceException`), so a replayed import cannot bring
it back.

Data in your own tables is yours to answer for. The commands fire the string event `evo.SubjectData`; listen to it
and answer for your package only:

```php
<?php

use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Privacy\SharedSubject;

$this->app->make('events')->listen(SoftEvents::SUBJECT_DATA, static function (array $payload) use ($supporters): ?array {
    $action = $payload['action'] ?? null;
    $email = $payload['subject']['email'] ?? null; // also user_id and external_ids

    // Export and erase only while the owner shares them, whoever fires the event.
    if (!is_string($email) || ($action !== 'find' && !SharedSubject::enabled())) {
        return null;
    }

    $found = $supporters->count($email);

    if ($found === 0) {
        return null; // nothing held: no line for this package
    }

    $answer = ['package' => 'aExample', 'locations' => ['aexample_supporters'], 'found' => $found];
    $dryRun = ($payload['dry_run'] ?? true) !== false; // an erase never happens by omission

    if ($action === 'export' && !$dryRun) {
        $answer['exported'] = $supporters->export($email);
    } elseif ($action === 'erase' && !$dryRun) {
        $answer['erased'] = $supporters->erase($email, $payload['actor'], $payload['reason'], $payload['erasure_id']);
    }

    return $answer;
});
```

- The payload is `{action, subject: {email, user_id, external_ids}, dry_run}`. Branch on `action`: `find` and
  `export` come with `dry_run: false`, and only an erase without `--force` is a dry run. A real erase runs after aFina
  erased its own data and adds `actor`, `reason` and the aFina `erasure_id`; keep them in your own audit.
- Answer `{package, locations, found}`, plus `exported` (JSON-encodable, otherwise the answer is listed as
  `invalid_answer`) or `erased` (a count), or null when you hold nothing.
- Export and erase reach listeners only while the owner sets `privacy.shared_subject` to `true` in
  `config/aFina.php` (off by default); `find` always does. A listener that throws is listed as `listener_failed`
  with its exception class, never its message, and the other listeners still run.
- The `afina.subject.*` MCP tools cover aFina's own data and do not fire the event.

See [Data minimisation and data subjects](privacy.md#data-minimisation-and-data-subjects).

## 6. Operations with an external service

Every call that changes something remotely (create an invoice, capture a payment) goes through
`Operations\OperationRunner::run($request, $effect, $recover)`. It runs the effect at most once per idempotency key and
keeps track of calls whose outcome is unknown, such as a timeout after the request was sent.

```php
<?php

use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;

$request = new OperationRequest(
    idempotencyKey: "aexample/{$connectionId}/invoice/create/{$orderId}",
    class: OperationClass::NORMAL_WRITE,
    body: ['order_id' => $orderId],
    scope: 'invoices',
    connectionId: $connectionId,
    environment: $environment,
    target: "order:{$orderId}",
    recovery: RecoveryStrategy::QUERY,
);

// After the last dispatch, until when an empty search can still miss the invoice: the request may still arrive
// (the HTTP timeout, here 30 s, at least the lease), the service may still be processing it, and a new invoice may
// not be searchable yet. The last two are the provider's documented bounds; without them, never answer absent.
$window = max(30, (int) config('cms.settings.aFina.operations.lease_seconds', 300))
    + ExampleApi::MAX_PROCESSING_SECONDS + ExampleApi::SEARCH_DELAY_SECONDS + 60; // plus a clock margin

$result = app(OperationRunner::class)->run(
    $request,
    // The effect: pass the key on wherever the service supports idempotency keys.
    fn (OperationContext $op) => $api->createInvoice($orderId, $op->idempotencyKey),
    // The recovery: only reads. Search from when the operation was first recorded, not from now.
    function (OperationContext $op) use ($api, $orderId, $window): Recovery {
        // Nothing found proves absence only once the last request can no longer arrive, finish or stay hidden.
        // Take the time before the search: a search that starts inside the window can miss an invoice that
        // becomes visible while it runs.
        $sentAt = $op->lastDispatchedAt ?? $op->createdAt;
        $windowOver = $sentAt !== null && time() > $sentAt->getTimestamp() + $window;

        try {
            $found = $api->findInvoiceByOrder($orderId, $op->createdAt);
        } catch (\Throwable $e) {
            return Recovery::inconclusive($e->getMessage());
        }

        if ($found !== null) {
            return Recovery::found($found);
        }

        return $windowOver ? Recovery::absent() : Recovery::inconclusive('The create may still be in flight.');
    },
);

if ($result->succeeded()) {
    $invoice = $result->result;
}
```

- **The key is deterministic.** Build it from what the operation is about (connection, action, local id), never from
  a time or a random value, so a retry from another worker or a redelivery reaches the same operation. The same key
  with a different request throws `OperationConflictException`.
- **`OperationContext`** carries the operation id, the idempotency key, the attempt number and two times.
  `OperationContext::$createdAt` is when the operation was first recorded, the same in every attempt: search the
  service from then on, not from now. `OperationContext::$lastDispatchedAt` is when the runner last handed the
  operation to the effect: now in the effect, the latest attempt in a recovery. Both have second precision and may
  read back up to a second early, so keep a margin.
- **Recovery answers.** `found` settles the operation as succeeded with the result you found; `absent` proves the
  effect never happened, so it may run again; `failed` settles it as failed; `inconclusive` (or an exception) leaves
  it `unknown`, and the next `run()` with the same key asks your recovery again. Answer `absent` only when your
  search can really prove it, otherwise the effect runs twice.
- **When an empty search proves absence.** Only when three bounds are known, counted from `lastDispatchedAt`, or
  from `createdAt` when it is null, never from now:
  - how long a request may take to reach the service: your HTTP client's timeout, at least the operation lease
    (`operations.lease_seconds`, 300);
  - how long the service may go on processing a request it got: some keep working after the client gave up;
  - how long a new object may take to show up in the search: some searches are eventually consistent.

  The last two are the provider's. Take them from its documentation, or from a guarantee such as "the object is
  stamped when the request arrives and the list filters on that stamp, with consistent reads". Answer `absent` only
  once their sum plus a clock margin has passed. When the provider gives no such bound, never answer `absent`: answer
  `inconclusive`, and the operation stays `unknown` for the next run and for the operator. A null time means unknown
  too: when both are null, a miss stays `inconclusive`. Passing the provider idempotency key on (see the effect
  above) is the second safeguard: a re-sent create that the provider still remembers by its key returns the first
  object instead of a second one.

  aFinaStripe's `StripeProvider::recoverCreate()` lists Checkout Sessions by Stripe's `created` stamp, from the record
  time less 60 s to the end of the last dispatch window (the lease or its 80 s HTTP timeout, whichever is longer, plus
  60 s) and matches its metadata; its create always passes the operation's idempotency key on. Finance passes the same
  two times to a refund lookup as `RefundRequest::$operationCreatedAt` and `$operationLastDispatchedAt`.
- **What the effect throws.** `OperationRejectedException` for a definite refusal (`failed`), and
  `OperationNotSentException` when the request provably never left (back to `pending`). Anything else makes the
  outcome `unknown`.
- **Never inside a transaction.** `run()` refuses to start inside one: the request must be committed as `pending`
  before anything is sent, and a remote call must never hold database locks.
- **Reading the result.** `succeeded()`; `needsRecovery()` when the outcome is unknown; `retryable()` while it is
  pending or running elsewhere. In a subscriber, turn the last two into a retryable exception and let the next
  delivery attempt pick up the recorded state.
- **Irreversible operations** need a `LocalAuthorization` (an actor and a reason) in the request.

To let an operator start one of your operations through the `afina.operation.run` MCP tool, register an
`OperationDescriptor` with `OperationRegistry::register()` (or declare it in your connector manifest's `operations`)
and a handler implementing `OperationHandlerInterface` with `OperationHandlers::register($connector, $operation,
$handler)`. Operations without a handler are listed but cannot be run. See [Operations](operations.md#operations) and
[AI agents (MCP)](mcp.md#ai-agents-mcp).

## 7. Mappings, external references, facts and connector webhooks

### Mappings

`Mappings\MappingRepository` stores what a site value means in the service, per connection and environment: a SKU to a
product id, a payment method code to a payment type, a tax rate to a tax code. `resolve(new MappingQuery($domain,
$sourceKey, $connectionId, $environment))` looks up the exact key, then the wildcard `*` of the same scope, and never
crosses environments. `put(new MappingChange(...))` saves with a revision check. Operators maintain mappings in the
manager and through `afina.mapping.save`; your connector reads them and fails with a clear `UNMAPPED_*` error when one
is missing.

### External references

`References\ExternalReferenceRepository` remembers which remote object belongs to which local one (this shop customer is
that ERP thirdparty). `find(ReferenceQuery)` looks up the binding, `attach(ReferenceBinding)` stores it (idempotent for
the same remote id; a different remote id on an existing binding is a conflict), and `reverse(ExternalIdentity)` finds
the local side of a remote id; `reverseMany()` and `existsForConnection()` are in
[Reading kernel state](#reading-kernel-state). An erased data subject cannot be linked again.

### Facts

`Facts\CanonicalFactRegistry::record(FactCandidate)` records a verified claim that money moved and answers `created`,
`existing` (a replay) or `quarantined` (the same identity with a different amount, currency or account). Publish your
event only for `created`, in the same transaction, using the event id the registry allocated. aFinaBuymeacoffee does
exactly this:

```php
<?php

use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFina\Facts\FactCandidate;
use Illuminate\Support\Facades\DB;

DB::transaction(function () use ($connection, $receiptId, $occurredAt) {
    $result = app(CanonicalFactRegistry::class)->record(new FactCandidate(
        kind: 'captured',
        producer: 'aexample',
        provider: 'example',
        accountKey: $connection->accountKey(),
        environment: $connection->environment(),
        receiptId: $receiptId,
        money: new Money(2500, 'EUR'),
        occurredAt: $occurredAt,
    ));

    if ($result->status === CanonicalFactResult::CREATED) {
        app(EventPublisher::class)->publish(new IntegrationEvent(
            event_id: (string) $result->eventId,
            event_type: 'ExampleSupportReceived',
            schema_version: 1,
            source: 'aexample',
            source_entity_type: 'payment',
            source_entity_id: $receiptId,
            connection_id: $connection->id(),
            occurred_at: $occurredAt,
            recorded_at: max($occurredAt, Timestamp::now()), // never before occurred_at
            correlation_id: IntegrationEvent::newId(),
            causation_id: null,
            payload: ['amount_minor' => 2500, 'currency' => 'EUR', 'environment' => $connection->environment()],
        ));
    }
});
```

`EventPublisher::publish()` is a transactional outbox: inside an open transaction it joins it, so a rollback leaves
nothing behind. When consumers should treat the money as a payment, publish a `PaymentCaptured` built with
`PaymentEvents` instead of your own type (see [Publishing payment events](#publishing-payment-events)). See
[Events](events.md#events) and [Facts and connector webhooks](payment-events.md#facts-and-connector-webhooks). To find a recorded fact later, such as the capture a refund
belongs to, use `FactQueries` ([Reading kernel state](#reading-kernel-state)).

### Reading kernel state

Packages never query `afina_*` tables, not even to read them: the columns are the kernel's to change. Everything a
package needs to show or decide comes from these services. Resolve them from the container or take them in your
constructor; they return read-only objects and change nothing.

| What you need | Call |
| --- | --- |
| Deliveries of your consumer by status | `Delivery\DeliveryQueries::statusCounts($consumerId)`: every `DeliveryStatus` value, 0 when none |
| Your delivery of one event | `DeliveryQueries::find($consumerId, $eventId, $withPayload)`: a `DeliveryRecord` or null |
| Whether another consumer has done its part for an event | `DeliveryQueries::statusOf($consumerId, $eventId)`: the status only, or null |
| Your deliveries by status, event type, source, entity or error text | `DeliveryQueries::list(DeliveryFilter, $limit, $offset)` |
| Whether your consumer is paused | `DeliveryQueries::pause($consumerId)`: a `ConsumerPauseState` |
| A fact recorded earlier | `Facts\FactQueries::find(...)` or `findByAlias(...)`: a `StoredFact` or null |
| The local side of many remote ids | `References\ExternalReferenceRepository::reverseMany(...)` |
| Whether a connection holds external references | `ExternalReferenceRepository::existsForConnection($connectionId)` |
| The payments of an order (Finance) | `Finance\Payments\PaymentQueries::forOrder($orderId, $environment)`, optionally with `commerceSource`, `orderLocalType` and `offset` for paging: none without Finance |
| The refunds of a payment (Finance) | `Finance\Refunds\RefundQueries::forPayment($paymentUuid)`: `RefundRecord`s oldest first, whatever their status; none without Finance |
| Whether the kernel tables exist yet | `Connections\ConnectionRepository::installed()` |
| The connection of a binding, or of a config key | `ConnectionRepository::find($provider, $accountKey, $environment)`, `findByConfigKey($configKey)`: a `Connection` or null |
| All live mappings of a connection, by domain | `Mappings\MappingRepository::page($connectionId, $environment, $limit, $domains, $cursor)`: a `MappingPage` (`items`, `nextCursor`) |
| The first mappings of a connection, by domain | `MappingRepository::list($connectionId, $environment, $limit, $domains)`: a list, as before |
| The legal documents of an order | `Documents\DocumentQueries::forOrder($orderLocalId, $environment)`, optionally with `commerceSource`, `orderLocalType`, `limit` and `offset`: a list of `LegalDocument`, empty before the documents migration |
| One legal document and its status history | `DocumentQueries::find($id)`, `findByExternal(...)`, `findByNumber(...)`; `history($id, $dimension)`: `StatusReport` objects |

```php
<?php

use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Payments\PaymentQueries;

$deliveries = app(DeliveryQueries::class);
$counts = $deliveries->statusCounts($consumerId); // ['queued' => 0, 'running' => 0, 'retry' => 2, ...]
$pause = $deliveries->pause($consumerId);         // ->paused, ->reason, ->pausedAt, ->nextProbeAt, ->waits

// This consumer's deliveries of one order: the captures of the order's payments, newest first.
$payments = app(PaymentQueries::class)->forOrder($orderId, $connection->environment());
$captures = $deliveries->list(new DeliveryFilter(
    consumerId: $consumerId,
    eventType: PaymentCaptured::TYPE,
    entityType: PaymentCaptured::ENTITY,
    entityIds: array_map(static fn ($payment) => $payment->id, $payments),
    withPayload: true,
), limit: 50);

foreach ($captures as $delivery) {
    // $delivery->status, ->attempts, ->errorCode, ->error, ->receipt, ->nextAt, ->park?->code, ->payload['allocations']
    $whatToDo = Remedy::text($delivery->remedy);
}

// Dead deliveries that failed on one mapping key, for a redelivery after the mapping was saved.
$failed = $deliveries->list(new DeliveryFilter(consumerId: $consumerId, statuses: [DeliveryStatus::DEAD], errorContains: '[product:A-1]'), limit: 500);

// Has the shop ledger recorded this payment event yet? Only the status of another consumer's delivery.
$ledger = $deliveries->statusOf('afina/scommerce/ledger.v1', $eventId);
```

- **Deliveries.** `list()` returns at most `DeliveryQueries::MAX_LIMIT` (500) records, newest first (last change,
  then creation, then id); page with `$offset`. Every set criterion of the `DeliveryFilter` must match: `statuses`,
  `eventType`, `source`, `exceptSource` (leave out your own events), `entityType`, `entityIds` (an empty list
  matches nothing) and `errorContains` (literal text; the database may ignore case). For a bulk action, such as
  redelivering every match, collect the ids page by page before you change anything.
- **What a record holds.** Event identity (`eventType`, `source`, `entityType`, `entityId`), `status`,
  `attempts`, `errorCode`, the redacted `error`, the stored `remedy` (a key or text: show it with `Remedy::text()`),
  your `receipt`, `nextAt` while it waits, the times in UTC and, for a parked delivery or one that expired parked,
  `park` (code, reason, the subjects it waits for, since, until, rechecks).
- **Payload.** Only with `withPayload: true`, and only as your consumer's minimisation policy shows it, exactly as
  your subscriber got it; null when the event cannot be read. Another package's deliveries are not yours to read:
  ask `statusOf()` for the status and nothing else.

```php
<?php

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Facts\FactQueries;
use Elcreator\aFina\References\ExternalReferenceRepository;

// In register(), before anything reads the kernel: a fresh install has no tables yet. Needs no encryption key.
if (!ConnectionRepository::installed()) {
    return;
}

// The capture a refund belongs to: provider, account, environment, kind and receipt id, as FactCandidate names them.
$captured = app(FactQueries::class)->find('example', $connection->accountKey(), $connection->environment(), 'captured', $receiptId);
$refundOf = $captured?->factId;

$references = app(ExternalReferenceRepository::class);
$bound = $references->reverseMany('dolibarr', 'customer', $thirdpartyIds, $connection->id(), $connection->environment());
$inUse = $references->existsForConnection($connection->id());
```

`FactQueries` answers accepted facts only, never a quarantined record. `findByAlias()` takes the alias type and value
a candidate declared (`receipt` for the receipt id). `reverseMany()` is `reverse()` for many remote ids of one scope
in one call, oldest binding first. `PaymentQueries` lives in Finance, so only packages that require Finance use it;
`PaymentRecord::$id` is the payment uuid that its `PaymentCaptured` events name as `source_entity_id`. `RefundQueries`
too: `RefundRecord::$uuid` is the `refund_id` of the refund's `PaymentRefunded`, `RefundRecord::$status` one of
`requested`, `pending`, `unknown`, `confirmed` and `failed` (every one but `failed` holds its amount), and
`RefundRecord::$origin` is `afina` for a refund requested through `PaymentRefunder` or `provider` for one recorded from
a provider fact alone, such as a refund made in the provider's dashboard. `RefundRecord::$errorCode` says why a refund
failed or is unclear, for example `refund_recorded_elsewhere`.

### Connector webhooks

A connector that receives notifications registers a verifier and a processor for its provider id:

```php
<?php

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Webhooks\WebhookRegistry;

$this->whenResolved(WebhookRegistry::class, fn (WebhookRegistry $registry) => $registry->register(
    ExampleConnector::ID,
    new ExampleWebhookVerifier($this->app->make(ConnectionRepository::class)),
    new ExampleWebhookProcessor(),
));
```

- The service posts to `POST afina/webhooks/{connection public id}`; give the operator that URL with the connection's
  `publicId()`.
- `ConnectorWebhookVerifierInterface::verify(WebhookRequest $request, Connection $connection)` checks the signature
  over the exact raw body with the connection's own secret and returns a `VerifiedWebhook` with the environment the
  event belongs to, its type and its id. It throws `WebhookRejectedException` without saying anything about the
  secret. aFina then refuses an event for another environment than the connection's.
- `ConnectorWebhookProcessorInterface::process(Connection $connection, VerifiedWebhook $webhook, string $rawBody)`
  turns the event into facts, usually as shown above. It must be idempotent. An authentic event it cannot use throws
  `UnprocessableWebhookException` and is quarantined, not retried.
- **A crash is answered 503.** Any other exception from the processor leaves the receipt `failed`, and the service
  gets 503, so it delivers again. A redelivery of a `received` or `failed` receipt is processed again; one of a
  settled receipt is only acknowledged. This holds for the default inline handoff because it implements
  `ReportingWebhookHandoff::handoffReporting()`, which returns the receipt state it left; only `failed` turns into
  503.
  The queued handoff (`webhooks.handoff = queued`) answers 2xx and retries in its job. When a handoff that
  implements only `WebhookHandoff` returns, the answer is 2xx whatever it left.
- **Redeliveries after the replay window.** When your verifier sets `VerifiedWebhook::$signedAt` from the signed
  timestamp, aFina refuses an event signed more than `webhooks.replay_tolerance_seconds` (300) away from now, unless
  a receipt of the same event already exists. So a redelivery that keeps its original signature still completes a
  failed receipt later. Receipts are matched by `VerifiedWebhook::$eventId`, or by the body hash without one: set
  it, and set `VerifiedWebhook::$naturalKey` when the service re-signs a changed envelope under the same id.
- **Refusals are announced.** A refused request (`too_large`, `unknown_connection`, `signature`, `replay`) fires the
  string event `afina.WebhookRejected` with `{route, provider, connection_public_id, reason, ip, at}` and no body or
  headers, for a security or analytics package to count. aFina answers aCloudflare's `aCloudflare.CollectBypass` with
  its two webhook paths, so the edge never caches, challenges or firewalls your connector's webhook route. A package
  with a public endpoint of its own answers the same event with its own paths:

  ```php
  <?php

  use Elcreator\aFina\Hooks\SoftEvents;

  // Full paths under the site's base URL; each listener answers for its own routes.
  $this->app->make('events')->listen(SoftEvents::COLLECT_BYPASS, static fn () => [
      'paths' => [rtrim(EVO_BASE_URL, '/') . '/aexample/callback/*'],
      'cookies' => [],
      'query_params' => [],
      'waf_skip' => false, // true only for routes that must bypass the WAF, such as signed webhooks
  ]);
  ```

  See [Events for external listeners](events.md#events-for-external-listeners).

This is the connector route. Payment providers use Finance's own webhook route and contract (section 9).

## 8. Background jobs

For work that is not a reaction to one event (polling, reconciliation, a slow import), use the task queue. Register a
handler type with `Jobs\JobHandlerRegistry` in `register()`, in every process that enqueues or drains it, and enqueue
work through `Jobs\TaskQueue`:

```php
<?php

use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\TaskQueue;

final class ReconcileHandler implements JobHandlerInterface
{
    public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
    {
        foreach ($this->pages($request->payload['connection_id']) as $page) {
            if ($runtime->cancellationRequested()) {
                // Any outcome but success ends a cancelled job as `cancelled`.
                return JobOutcome::retry('Cancelled by request.');
            }

            $this->reconcile($page);
            $runtime->heartbeat();
        }

        return JobOutcome::succeeded();
    }
}

// In register(), through the whenResolved() helper:
$this->whenResolved(JobHandlerRegistry::class, static fn (JobHandlerRegistry $jobs) => $jobs->register('aexample.reconcile', ReconcileHandler::class));

// Anywhere later:
app(TaskQueue::class)->enqueue(new JobRequest(
    type: 'aexample.reconcile',
    schemaVersion: 1,
    payload: ['connection_id' => $connectionId],
    context: new ExecutionContext('aexample', $connectionId, $environment),
    deduplicationKey: "reconcile:{$connectionId}",
));
```

`php artisan afina:jobs:drain` runs the jobs and is already on the CMS scheduler. A job can run again after a lost
lease, so its effects must be idempotent. The handler honours `RetryableIntegrationException` and
`PermanentIntegrationException` like a subscriber does. See [Background jobs](operations.md#background-jobs).

## 9. Finance

Finance is an optional layer with its own service provider. Use it when your package takes or returns money.

### A payment provider

Register a `ProviderManifest` and your provider class on `Finance\ProviderRegistry`. Registration only validates and
stores: it makes no network call and enables no connection.

```php
<?php

use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\ProviderRegistry;

$this->whenResolved(ProviderRegistry::class, static function (ProviderRegistry $providers): void {
    if (!$providers->has('example')) {
        $providers->registerProvider(new ProviderManifest(
            id: 'example',
            name: 'Example Pay',
            sdkVersion: '1.0',
            package: 'acme/aexamplepay',
            version: '0.1.0',
            configSchema: [
                ['key' => 'secret_key', 'type' => 'secret', 'label' => 'aExamplePay::global.field_secret_key', 'required' => true],
                ['key' => 'webhook_secret', 'type' => 'secret', 'label' => 'aExamplePay::global.field_webhook_secret', 'required' => true],
            ],
            currencies: ['EUR'],
            paymentMethods: ['card'],
            capabilities: [ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_REFUND],
            limits: [ProviderManifest::LIMIT_PARTIAL_REFUND => true],
            webhookAuth: 'signature',
        ), ExamplePayProvider::class);
    }
});
```

The registry checks that the class implements the contract of every declared capability:

| Contract | Methods | Notes |
| --- | --- | --- |
| `PaymentProviderInterface` (always) | `manifest()`, `health(ConnectionInterface)`, `create(PaymentRequest): PaymentResult` | `create()` is called only through the `OperationRunner`. Read secrets with `$request->credentials->get('secret_key')` and pass `$request->idempotencyKey` on as the provider's idempotency key. Providers return data and never store or publish anything. |
| `WebhookPaymentProvider` (capability `webhooks`) | `verify(WebhookRequest): VerifiedNotification`, `normalize(VerifiedNotification): ProviderFacts` | `verify()` checks the signature of the raw body; `normalize()` accepts only verified input, possibly much later from the stored receipt, and returns `ProviderFact`s (`FactKind::CAPTURE`, `PENDING`, `FAILURE`, `REFUND`, `REFUND_PENDING`, ...). |
| `RecoversCreate` (optional) | `recovery(PaymentRequest): \Closure` | A read-only recovery callback, so a create that timed out is found on the next attempt instead of staying unknown. |
| `Refundable` (capability `refund`) | `refund(RefundRequest): RefundResult`, `findRefund(RefundRequest): ?RefundResult` | `refund()` runs at most once per key. `findRefund()` returns null only when the provider certainly never received the request. `$request->recordedRefundRefs` lists the provider refund ids aFina already holds for the payment's other refunds. `findRefund()` answers `RefundResult::recordedElsewhere($id)` when the only refund it holds for the request is one of those. |
| `RecurringProvider` (capability `recurring`, needs `webhooks`) | `checkout()`, `changePriceNow()`, `schedulePriceChange()`, `cancel()`, `resume()`, `subscription()` | Mutations run through the `OperationRunner`, once per key; answer `SubscriptionResult::unknown()` when unsure. See [Recurring payments and one order per period](#recurring-payments-and-one-order-per-period). |

Report fees when the provider states them: `ProviderFact` and `RefundResult::confirmed()` take `fees`, a list of
`PaymentFee`, which reach the event's `fees`.

**Refunds made in the provider's dashboard.** Someone with access to the provider may refund there, before or instead
of the site. Its notification is a `FactKind::REFUND` fact without `refundRef`; aFina records it as a refund of its
own (origin `provider`) and counts it against the capture, so a later site refund of the same money is refused. A
provider that holds such notifications for the operator, or misses them, can answer a site refund with a dashboard
refund it finds for the payment instead of refunding again, but only one whose id is not in
`RefundRequest::$recordedRefundRefs`: those are recorded already. `RefundQueries::forPayment()` gives the same
picture outside a refund call.

**One provider refund, one aFina refund.** aFina links a provider refund id to one refund of the payment and enforces
it in the database (`afina_refund_claims`), so of two writers only one wins:

- A `refund()` or `findRefund()` answer (confirmed, or pending with an id) that names a provider refund another refund
  of the payment holds records nothing: no money, no `PaymentRefunded`, no provider id on the row. The refund becomes
  `unknown` with the error code `refund_recorded_elsewhere` (`PaymentRefunder::RECORDED_ELSEWHERE`), keeps its amount
  and shows the code to the operator. This closes the window between your last `RefundQueries::forPayment()` read and
  your answer, when a notification records the dashboard refund first. Still ask again right before you adopt, so you
  rarely land there.
- A notification fact whose `refundRef` names one refund for a provider refund another refund holds is quarantined as
  `refund_mismatch` and never relinked. Without `refundRef`, a fact of a provider refund that aFina recorded under a
  site refund is a duplicate of that refund, never a second row.
- **Not this refund.** When the only refund you hold for a request is one listed in `recordedRefundRefs` (you put the
  request's metadata on it, but aFina recorded it under another refund), answer `findRefund()` with
  `RefundResult::recordedElsewhere($providerRefundId)`. aFina then releases the request's reservation (`failed`, code
  `refund_recorded_elsewhere`) once it holds `$providerRefundId` under another refund of the same payment that keeps
  its amount; otherwise the refund stays `unknown`. A refund left `unknown` with that code is looked up again by
  `afina:finance:recover`. From `refund()` the same answer is a plain rejection and releases at once. Never answer it
  for a refund you are not sure about: `RefundResult::unknown()` is always safe.
- A notification lists facts of one receipt, applied together: a fact quarantined for a mismatch holds back the other
  facts of that receipt as well, until an operator replays or dismisses it.

**Pending refunds.** A refund the provider holds as pending, without aFina metadata (a SEPA refund started in the
dashboard), is a `FactKind::REFUND_PENDING` fact: `providerFactId` the provider refund id, `money` the amount,
`captureRef` the capture when you know it. aFina reserves the amount on a `pending` refund of origin `provider`, so it
counts in the refundable remainder, in `RefundQueries` and in `recordedRefundRefs`, and publishes nothing. The later
`REFUND` fact of the same id confirms it with the one `PaymentRefunded`; `REFUND_FAILED` releases it. A repeat changes
nothing, a pending fact after the refund was recorded is a duplicate, and one that would hold back more than is left
is quarantined (`over_refund`). With `refundRef` it moves that site refund to `pending` with the id. `recover()` never
looks up a refund aFina did not send, so keep sending its outcome; one still pending after
`finance.provider_pending_max_days` (30) becomes `unknown` with `provider_pending_expired` for the operator, keeps its
amount, and its outcome fact still settles it. Older providers that never send this kind work as before, and the
payment event contract does not change.

Notifications may arrive in any order. A `REFUND_FAILED` for a refund id aFina holds no refund for yet is kept (a
tombstone on the claim), so a `REFUND_PENDING` arriving after it reserves nothing, and one echoing a site refund of
the same payment fails that refund with the stored code; a fact of another payment with that id is quarantined as
`refund_mismatch`. A `REFUND` after a failure is still recorded: money you report returned wins. A
`REFUND_FAILED` that echoes a refund (`refundRef`) must name that refund's provider id; another id, or one another
refund holds, is quarantined as `refund_mismatch` and fails nothing. A pending or confirmed refund id journaled for
another payment, also through another connection of the same provider account, is quarantined as `refund_mismatch`.

**Quarantine from `normalize()`.** A verified notification that `normalize()` cannot read safely (an unknown status,
an amount that contradicts the invoice) throws `Finance\Payments\QuarantineException` with a lowercase code, such as
`invalid_event` or a code of your own like `dashboard_refund_held`; never a message with personal data. The receipt is
quarantined with that code, `afina.FinanceReceiptQuarantined` tells the operator, and after the cause is fixed
`afina:finance-receipts --replay=<id>` runs `normalize()` again on the stored notification. `normalize()` therefore
has to give the same facts for the same notification whenever it runs; for a provider fact, take times from the
provider, never from the site's clock. Any other exception retries the receipt and quarantines it after ten
attempts (`processing_failed`).

The most important rule: **answer `unknown` when you do not know.** A timeout after sending is
`OutcomeStatus::UNKNOWN` (or `RefundResult::unknown()`), never a guess and never `REJECTED`. aFina then recovers through
your recovery callback or `findRefund()` instead of opening a second payment or refunding twice. Money is recorded only
from verified provider facts, never from the answer to `create()` alone.

aFinaStripe is the reference for `create()`, webhooks and `RecoversCreate`. `Finance\Testing\MockPaymentProvider`
implements all five contracts, including refunds and subscriptions, and is the shortest complete example. See
[Finance](finance.md#finance) and [Refunds](finance.md#refunds).

### An internal payment source

A gift card or store credit needs no manifest, connection or webhook. Register the source id once with
`ProviderRegistry::registerInternalSource('giftcard')` (through `whenResolved()`, as aVoucher does) and record each
capture with `InternalPayments::capture(new InternalCapture(...))` **inside** the database transaction that takes the
money; without an open transaction the call is refused. One capture per source and reference, so a repeat returns the
first one. The full example is in [Internal payment sources](finance.md#internal-payment-sources).

### Recurring payments and one order per period

A provider that bills subscriptions declares `ProviderManifest::CAPABILITY_RECURRING` (with `webhooks`) and implements
`RecurringProvider`: `checkout()`, `changePriceNow()`, `schedulePriceChange()`, `cancel()`, `resume()` and
`subscription()`. Its `normalize()` returns `SubscriptionState`s next to money facts in `ProviderFacts`, and marks
invoice facts with `ProviderFact::$invoice` (a `SubscriptionInvoice`): a paid invoice is a `FactKind::CAPTURE`, a
failed attempt a `FactKind::FAILURE`. Map provider statuses onto `incomplete`, `active`, `past_due` and `canceled`, and
let the provider apply a price change at the period end itself, never a timer of the site. When the provider has a
counter it raises with every change of the subscription (an object version), pass it as `SubscriptionState::$sequence`:
two states observed at the same instant are ordered by it, and with the same sequence the stored state stays. Without it, a fresh answer to a call through
`RecurringPayments` wins such a tie; a notification wins it only with a status further in the lifecycle, and with the
same status the stored state stays. Leave `SubscriptionState::$origin` at its default: Finance sets it, to
`SubscriptionState::ORIGIN_CALL` for answers and reads it receives and to `SubscriptionState::ORIGIN_WEBHOOK` for
`normalize()` and replayed answers.

A subscriptions package calls the provider through `RecurringPayments` and never directly. It consumes
`SubscriptionChanged` by `revision`, and turns each `SubscriptionInvoicePaid` into an order of its own, so a refund
covers one period only:

```php
<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;

public function eventTypes(): array
{
    return [SubscriptionContract::INVOICE_PAID];
}

public function handle(IntegrationEvent $event): DeliveryOutcome
{
    $invoice = $event->payload;
    $orderId = $this->periods->orderFor($invoice['invoice_id'], $invoice['local_ref'] ?? null);   // your package: idempotent

    // Publishes the held PaymentCaptured of this invoice with an allocation to the order; a repeat is a duplicate.
    app(SubscriptionInvoices::class)->allocate($event->connection_id, $invoice['invoice_id'], 'scommerce', 'order', $orderId);

    return DeliveryOutcome::succeeded();
}
```

The default observe view lacks `invoice_id`, `local_ref` and `revision`: install `SubscriptionContract::MINIMISATION`
for your consumer id, as in [Minimisation](#5-minimisation-what-your-consumer-sees). Register the consumer for every
environment you handle; a test connection's events reach only consumers that declared `test`.

For the shop ledger to record the payment and for the order screen to refund it, the order of the period carries:

- the invoice currency;
- the checkout context `meta.integration.environment` of the connection (`test` for a test connection; an order
  without it counts as live);
- as its payment method the aFina method of that connection (`payment_info.method`), so the Refund button reaches
  `PaymentRefunder`.

Refunding that order then refunds that period only. Without sCommerce, call
`allocateToSubscriptions($connectionId, $invoiceRef, $periodId)` instead. See
[Recurring payments](finance.md#recurring-payments).

### Publishing payment events

A package that learns about money itself, without Finance, such as a donation platform connector, publishes
`PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` in the shared contract (see
[Payment events](payment-events.md#payment-events)). The outbox refuses anything else, so build them with
`Events\Payments\PaymentEvents`, which throws at once, before your transaction writes anything, and names every
offending member:

```php
<?php

use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Payments\PaymentReference;

$publisher = $app->make(EventPublisher::class);

$publisher->publish(PaymentEvents::captured(
    source: 'aexample',
    entityId: 'donation:77:captured',        // aggregate of this money movement
    occurredAt: '2026-12-06T10:00:00.000Z',
    money: new Money(500, 'USD'),
    ledgerKind: 'final',
    provider: 'aexample',
    providerRef: 'donation:77:captured',
    environment: 'live',
    allocations: [],                         // a donation pays no order
    fees: [new PaymentFee(new Money(25, 'USD'), PaymentFee::PLATFORM)],
    factId: $result->factId,                 // CanonicalFactResult, when you record a fact
    extras: ['family' => 'donation', 'supporter_id' => '9001'],
    connectionId: $connection->id(),
    eventId: $result->eventId,
));

$publisher->publish(PaymentEvents::refunded(
    source: 'aexample',
    entityId: 'donation:77:refunded',
    occurredAt: '2026-12-08T09:00:00.000Z',
    money: new Money(500, 'USD'),
    ledgerKind: 'final',                     // the kind of the capture, never "refund"
    provider: 'aexample',
    providerRef: 'donation:77:refunded',
    environment: 'live',
    refundOf: new PaymentReference(providerRef: 'donation:77:captured'),
    connectionId: $connection->id(),
));
```

- Required are `money`, `ledgerKind`, `provider`, `providerRef`, `environment`, `allocations` and `fees` (both
  may be empty). An order payment gives one `PaymentAllocation` per order it pays.
- Anything only your source knows goes into `extras`, a flat object: never new top-level members. Consumers read
  `extras` only when they know your source, and minimisation hands it out only to a policy that names `/extras`.
- Defaults: a new event id and correlation id, entity type `payment`, and the recording time now (never before
  `occurredAt`). Publish a test event with `environment: 'test'`; only consumers that declared the test environment
  get it.
- `PaymentEvents::event(PaymentFact $fact, ...)` publishes a `PaymentFact` you built yourself.

### Consuming payment events

Finance publishes `PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` through the outbox
(`Finance\Events\PaymentCaptured::TYPE` and so on), and other packages publish them under the same contract.
Subscribe to them like any event. Their payloads carry `provider`, `ledger_kind`, `method_code`, `environment`,
`allocations` (`commerce_source`, `order_local_id`) and `fees`, which is what a connector usually needs to find the
order; the README lists every member. Read the common members only, and `extras` only for a source you know. Your
consumer gets a minimised view, so read it with `PaymentFact::fromEvent($event, lenient: true)`, which never throws
on a missing member. Test payments reach only consumers that declared the test environment.

### Recording legal documents

A package that issues legal documents records each one with `Documents\DocumentRegistry`, so the manager, the
shop and other packages see one history per document (see [Legal documents](legal-documents.md#legal-documents)). aFina
builds, numbers and validates nothing: your package does, and reports what happened. An efaktura.sk package
sending a Peppol BIS 3 invoice does this:

```php
<?php

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentRecipient;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\RecipientCheck;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;

$files = app(DocumentFiles::class);
$registry = app(DocumentRegistry::class);

// 1. Issued: store the UBL original and the PDF, then record the document with both.
$ubl = $files->put($ublXml, DocumentFile::ORIGINAL, 'application/xml', name: 'FA-2027-0001.xml',
    profile: 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0');
$pdf = $files->put($pdfBytes, DocumentFile::VISUAL, 'application/pdf', name: 'FA-2027-0001.pdf');

$result = $registry->record(new DocumentChange(
    provider: 'efaktura',
    environment: 'live',
    kind: LegalDocument::INVOICE,
    externalId: $efakturaId,                 // the issuing system's own id: recording it again changes nothing
    connectionId: $connection->id(),
    issuerId: '2020123456',                  // the seller's DIČ: the number is unique per issuer and series
    jurisdiction: 'SK',
    series: 'FA',
    number: 'FA-2027-0001',
    format: LegalDocument::PEPPOL_BIS3,
    dates: new DocumentDates('Europe/Bratislava', issue: '2027-01-15', supply: '2027-01-14'),
    totals: new DocumentTotals(new Money(12300, 'EUR'), taxBase: new Money(10000, 'EUR'), vat: new Money(2300, 'EUR'),
        vatBreakdown: [['rate' => '23', 'base_minor' => 10000, 'vat_minor' => 2300, 'category' => 'S']]),
    recipient: new DocumentRecipient('Odberateľ s.r.o.', 'SK', companyId: '12345678', taxId: '2021234567',
        vatId: 'SK2021234567', peppolScheme: '0245', peppolId: '2021234567'),
    links: [DocumentLink::order('scommerce', $orderId), DocumentLink::payment($paymentId)],
    files: [$ubl, $pdf],
    checks: [RecipientCheck::discovery('found', 'efaktura', $lookedUpAt, '0245:2021234567')],
    deadlines: [new DocumentDeadline(DocumentDeadline::DELIVER_BY, '2027-01-29', 'Europe/Bratislava')],
    statuses: [new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::PENDING, $submittedAt, source: 'efaktura')],
));
$documentId = $result->document->id;

// 2. The access point accepted it: its receipt, the Peppol message id, the status.
$registry->attach($documentId, $files->put($receiptXml, DocumentFile::RECEIPT, 'application/xml'));
$registry->amend($documentId, identifiers: ['peppol_message_id' => $messageId]);
$registry->transition($documentId, new StatusReport(DocumentStatus::SUBMISSION, DocumentStatus::ACCEPTED, $acceptedAt,
    source: 'peppol', evidence: $messageId));

// 3. Delivered, or the recipient turned out not to be registered for Peppol.
$registry->transition($documentId, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::DELIVERED, $deliveredAt, source: 'peppol'));
$registry->amend($documentId, checks: [RecipientCheck::discovery('not_registered', 'efaktura', $failedAt, '0245:2021234567')]);
$registry->transition($documentId, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, $failedAt,
    reason: 'recipient_not_registered', source: 'peppol'));

// 4. The buyer's answer is a dimension of its own: delivered never means accepted.
$registry->transition($documentId, new StatusReport(DocumentStatus::RESPONSE, DocumentStatus::REJECTED, $answeredAt,
    reason: $buyerReason, source: 'peppol', actor: 'buyer'));
```

- **One document, many reports.** `record()` finds the document by provider, connection, environment and
  `externalId`, adds what is new (links, files, identifiers, deadlines, checks, statuses) and publishes events only
  for statuses that became current. Report a draft with `lifecycle: DocumentStatus::DRAFT`; its content may change
  until it is issued (the default). Once issued, other content, another original or another value of an identifier
  throws `DocumentConflictException` (with the differing `fields`) and changes nothing. A correction is a new
  document: `kind: LegalDocument::CREDIT_NOTE` with `DocumentLink::document($documentId, 'corrects')`; move the
  original to `cancelled` with `transition()` only when the law says the original is cancelled.
- **Statuses.** `StatusReport` names the dimension, the status, when it happened (UTC; now by default) and where it
  came from (`source`, `actor`, `evidence`, `reason`; reasons are masked for secrets). A report older than the
  current one of its dimension lands in the history with `applied` false and no event; the same report twice is
  ignored. Give the provider's time wherever you have it: in a repeated `record()` a status without a time that its
  dimension already had is skipped, so a retried `record()` never moves a status back. The lifecycle never goes back
  (`DocumentTransitionException`); every other dimension accepts any status after any other, so retry a failed
  delivery by reporting `pending` or `sent` again with `transition()`.
- **Not registered for Peppol** is `delivery: failed` with the reason and the discovery result, on the same
  document. Do not issue a second invoice or e-mail a PDF on your own: show the owner the state and let them choose.
- **Files.** `DocumentFiles::put()` takes a string or a stream, refuses more than `documents.max_bytes` and stores
  the bytes once under their SHA-256 on aFina's private disk; pass `sourceUrl` to record where your service keeps a
  copy too. `DocumentFiles::read()` returns a stream after checking the hash and size. A file whose bytes an
  erasure removed meanwhile is refused by `record()` and `attach()`: `put()` it again. Never link to a file
  directly: the manager offers downloads to managers with `afina_documents_view`.
- **Events.** `DocumentIssued` and `DocumentStatusChanged` (`DocumentContract::TYPES`) have the document as their
  subject (`LegalDocument::SOURCE`, `LegalDocument::ENTITY`, the document id) and list the linked orders, so
  subscribe to them like any event; read the recipient, number and history with `DocumentQueries`. A delivery parked
  on an order (`Subject::of()` with the shop's source, `order` and the order id) wakes when a document of that order
  changes.
- **Legal dates and money.** Give dates as the document prints them, in the issuer's zone, never cut from a UTC
  time; the retention end (`documents.retention`, 10 years after the year of issue in SK and CZ) is computed from
  the issue date. Totals are not negative: a credit note says what it is by its kind.

```php
<?php

use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;

$documents = app(DocumentQueries::class);

foreach ($documents->forOrder($orderId, 'live', commerceSource: 'scommerce', orderLocalType: 'order') as $document) {
    $delivery = $document->status(DocumentStatus::DELIVERY);  // null until reported
    $history = $documents->history($document->id, DocumentStatus::DELIVERY);
    $xml = stream_get_contents(app(DocumentFiles::class)->read($document->original()));
}

$same = $documents->findByNumber('live', 'SK', '2020123456', 'FA-2027-0001', series: 'FA');
```

### Document deadlines

Your package computes the deadlines of its documents from the law it knows; aFina stores them, watches them and
publishes events (see [Deadlines](legal-documents.md#deadlines)). aFina never computes a deadline and does not claim one is
legally right, so give the rule as `basis`: the manager shows it next to the date.

```php
<?php

use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;

$registry = app(DocumentRegistry::class);

// Record: with the document, or later with amend(). Reporting `reported` meets this one by itself.
$registry->amend($documentId, deadlines: [
    new DocumentDeadline(DocumentDeadline::REPORT_BY, '2027-01-20', 'Europe/Bratislava', basis: 'SK 222/2004 § 85o',
        fulfilledBy: [DocumentStatus::REPORTING => [DocumentStatus::REPORTED]]),
    new DocumentDeadline(DocumentDeadline::ADVANCE_DOCUMENT_BY, '2027-01-30', 'Europe/Prague', basis: 'CZ 235/2004 Sb. § 28'),
]);

// Met: no status says so, so report it with the time and a reference to the proof.
$registry->fulfil($documentId, DocumentDeadline::ADVANCE_DOCUMENT_BY, $taxDocumentIssuedAt, evidence: $taxDocumentId);

// Where they stand: open, warned, overdue, fulfilled or waived.
foreach (app(DocumentQueries::class)->deadlines($documentId) as $watched) {
    $late = $watched->late();  // met after its last day ended
}
```

- **Recording.** One deadline per kind and document; a later one of the same kind replaces it. The same deadline
  again changes nothing. A new last day reopens a deadline that is still watched (open, warned or overdue), so it
  warns and can be missed again for that day; a fulfilled or waived deadline stays so. An end the deadline had
  before (a stale replay of your first report, say) comes back with its state and events: no end is announced twice. `$due` is the last day in `$timeZone`: the
  deadline is missed at the following midnight there.
- **Fulfilling.** `fulfilledBy` maps dimensions to statuses: the first of them that becomes current on the document
  fulfils the deadline as of the status time, with the status evidence, also when the document had reached it before
  the deadline was recorded. A report that arrives late (older than the current status of its dimension) fulfils
  nothing. Otherwise call `DocumentRegistry::fulfil()`; a second call changes nothing, and a deadline fulfilled after
  it was missed keeps its `DocumentDeadlineMissed` (`WatchedDeadline::late()` says so).
- **Taking one off.** A package fulfils a deadline that no longer applies (with the evidence why, such as the id of the
  cancelling document); only an operator with `afina_manage` waives one, with a reason, on the Documents tab.
- **Events.** Subscribe to `DocumentContract::DEADLINE_TYPES` (`DocumentDeadlineApproaching`,
  `DocumentDeadlineMissed`) like any document event: the subject is the document and the payload carries its orders
  and statuses and `deadline_kind`, `due`, `time_zone`, `due_at` and `basis`. They are not in `DocumentContract::TYPES`,
  so a subscriber to the status events does not get them. Each is published once per deadline end; the miss is
  dated at the end of the last day. aFina sends no e-mail: an alert is your subscriber's choice.

## 10. sCommerce orders

Never read `s_orders` or other shop tables yourself. When sCommerce is installed (PHP 8.4), aFina's adapter reads
orders as `Commerce\OrderSnapshot` through `OrderProviderInterface::get($localId)`, with stable line keys, SKUs, money
in minor units and the tax fields the shop stored.

When sCommerce is present, aFina binds `OrderProviderInterface` to its adapter, unless another shop engine bound it
first. Without an order source the interface is not bound. The example packages look for the interface first, then
for the adapter (aFina versions before the interface binding), and fail clearly when neither exists:

```php
<?php

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;

$shop = match (true) {
    $app->bound(OrderProviderInterface::class) => $app->make(OrderProviderInterface::class),
    $app->bound('Elcreator\aFina\SCommerce\SCommerceAdapter') => $app->make('Elcreator\aFina\SCommerce\SCommerceAdapter'),
    default => throw new PermanentIntegrationException('ORDER_SOURCE_MISSING: no order source is installed.', 'aExample::global.remedy_order_source'),
};

$order = $shop->get($orderId);
```

Name the adapter as a string: it is never loaded on a site without sCommerce. Order changes reach consumers as
`OrderCreated` and `OrderUpdated` events. See [sCommerce adapter](scommerce-adapter.md#scommerce-adapter) and [Order snapshot
fields](scommerce-adapter.md#order-snapshot-fields).

### Orders from before aFina

aFina does not flood consumers with the shop's history. The first run of its order scan records a baseline and
publishes nothing; orders created or changed after that are sent as usual. An old order is sent when it changes,
as `OrderCreated`, because aFina has not seen it before. The rest of the history goes out only when the owner loads
it: the sCommerce tab of the manager module, `php artisan afina:scommerce:backfill` or the
`afina.scommerce.backfill` tool, with a dry run that counts the orders and lists the consumers that would get them.

Your consumer gets one `OrderCreated` per old order, with the usual snapshot and `"backfill": true` at the top level
of the payload, on the live lane, if it takes `OrderCreated` in that order's environment. Orders aFina already sent
are skipped, so a repeated run sends nothing twice. Treat history apart where it matters:

```php
<?php

// In handle() for an OrderCreated.
$history = ($event->payload['backfill'] ?? false) === true;

if ($history) {
    // Book the order, but send no customer email and move no stock: it happened long ago.
}
```

Later changes of such an order are ordinary `OrderUpdated` events without the marker. Ask for `/backfill` in an
allowlist policy; the observe and analytics views keep it. See [Existing orders](scommerce-adapter.md#existing-orders).

### Reading orders

Events tell you what changed. For a backfill, a reconcile or a list of unpaid orders, query the order source.
`OrderProviderInterface` has only `get()`. A source that can enumerate orders also implements
`OrderQueryProviderInterface`, which extends it with `list()`, `openOrders()` and `changes()`. The sCommerce adapter
does, and aFina binds both interfaces to it. Another engine may implement only `get()`, so resolve
`OrderProviderInterface` and check `instanceof`. That way you query the same source you read single orders from:

```php
<?php

use Elcreator\aFina\Commerce\ChangeQuery;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;

$shop = $app->make(OrderProviderInterface::class);

if (!$shop instanceof OrderQueryProviderInterface) {
    // This source reads single orders only: reconcile by the ids you already know.
    return;
}

$cursor = null;

do {
    $page = $shop->openOrders(new OrderQuery(environment: 'live', cursor: $cursor, limit: 200));

    foreach ($page->items as $order) {
        // $order->revision, $order->customer?->vatId, $order->billingAddress?->country, ...
    }

    $cursor = $page->nextCursor;
} while ($cursor !== null);

// Keep the returned cursor after every call, also when the page is empty.
$changes = $shop->changes(new ChangeQuery(cursor: $savedCursor, limit: 100));
$savedCursor = $changes->nextCursor;
```

- `list(OrderQuery)`: all orders, cancelled and soft-deleted ones included, by id. Filters: `environment` (`live` or
  `test`), the creation period `[createdFrom, createdBefore)`, `statuses`, `paymentStatuses` (the shop's own codes)
  and `ids` (at most 1,000). An empty list means no filter.
- `openOrders(OrderQuery)`: the same filters, limited to orders not paid in full that are not deleted, cancelled,
  returned or failed.
- `changes(ChangeQuery)`: orders changed after the cursor, oldest change first, by `(updated_at, id)`, the keyset of
  aFina's own scan. Orders with the same `updated_at` are neither skipped nor repeated.
- Pages hold 1 to 200 orders (`limit`, default 50). Items are `OrderSnapshot` with the revision aFina stored for them
  (0 for an order no event has carried yet). Cursors are opaque strings. `OrderPage::$nextCursor` is `null` on the
  last page. `ChangePage::$nextCursor` is never `null`, and `hasMore` tells that more changes are waiting now. A
  `changes` cursor and a `list`/`openOrders` cursor are not interchangeable.
- What `changes()` cannot see: a write that does not move `updated_at`, a transaction that commits after a later
  change was already read, intermediate states between two calls, and hard deletions. Reconcile with `list()` over a
  period now and then.
- Unlike aFina's scan, `changes()` has no baseline. Without a cursor it starts at the oldest change and walks every
  order in the shop, history included. To follow only new changes, page through to the end once and keep the cursor.

Snapshots also carry these fields. Each is `null` when the source did not store it or stored it in a wrong type,
never guessed:

- `customer` (`OrderCustomer`: `type` person or company, `name`, `company`, `vatId`, `vatValidated`, `email`,
  `phone`) and `billingAddress` (`PostalAddress`: `name`, `company`, `line1`, `line2`, `city`, `postcode`, `region`,
  `country`, `countryText`). Personal data: observe-only consumers never get them, so list the JSON Pointers you need
  (`/customer/vat_id`, `/billing_address/country`) in your allowlist. `country` is ISO 3166-1 alpha-2 or `null`;
  `countryText` keeps what the buyer entered. `vatValidated` is only a flag the site stored; aFina validates nothing.
- `deliveryRequired`: whether anything is shipped; `null` when the source cannot tell.
- `paymentSchedule`: a list of `PaymentInstallment` (`id`, `kind`, `amount`, `due`, `label`), `null` for an order
  paid in one payment.
- `meta` (allowlisted, non-personal keys only), `lang` and `domain`.
- `paymentMethod` (`PaymentMethod`: `code`, `kind`, `provider`, `label`): the method the buyer chose, `null` when
  the order stored none. `kind` is one of `PaymentMethod::KINDS` (`bank_transfer`, `card`, `cash_on_delivery`,
  `cash`, `wallet`, `other`), or `null` when the site did not classify the code. Not personal data.
- On lines: `variantSku` (the effective SKU when it differs from the product SKU), `unitPriceNet`, `unitPriceGross`,
  `taxNet` and `taxGross`.

Where each field comes from in sCommerce, and which ones it never stores, is in [Order snapshot
fields](scommerce-adapter.md#order-snapshot-fields). New fields do not make old orders change: an order whose content is
otherwise unchanged publishes no `OrderUpdated` after aFina is updated. The payment method is the exception: an
order stored before it that has one gets one `OrderUpdated` on its next save, carrying the method.

### Acting on the payment method

An invoicing package can issue a proforma (an advance invoice with the bank details) for an order paid by bank
transfer, and leave card and wallet orders to their gateway. The kernel only says which method was chosen. Issuing
the document, and remembering that it was issued, is the package's work. Ask for `/payment_method` in the allowlist
and take both `OrderCreated` and `OrderUpdated`: the method of an older order may arrive in an update.

```php
<?php

use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Delivery\DeliveryOutcome;

// In handle() for an OrderCreated or OrderUpdated.
if (($event->payload['payment_method']['kind'] ?? null) !== PaymentMethod::BANK_TRANSFER) {
    // A card or wallet order is paid through its gateway.
    return DeliveryOutcome::succeeded(['skipped' => 'not_bank_transfer']);
}

$orderId = $event->source_entity_id;

// Not paid in full and not cancelled, by the source's own status codes.
$unpaid = $shop instanceof OrderQueryProviderInterface
    && $shop->openOrders(new OrderQuery(ids: [$orderId], limit: 1))->items !== [];

// The event may be late: the buyer can have switched to a card since. Decide on the current order.
$current = $shop->get($orderId);

if ($unpaid && $current->paymentMethod?->kind === PaymentMethod::BANK_TRANSFER && !$this->proformas->issued($orderId)) {
    $this->proformas->issue($current);
}

return DeliveryOutcome::succeeded();
```

A paid or cancelled order, or one whose current method is no longer a bank transfer, gets no proforma. Your own record of issued proformas makes a repeated or late event
harmless. Record the proforma with `DocumentRegistry` (see [Recording legal documents](#recording-legal-documents))
so the shop and the manager see it.

## 11. Manager and AI agents (MCP)

aFina's manager module and its `afina.*` MCP tools already show your consumers, deliveries with your remedies and
mappings; the tools also list operations. Most packages need no screen of their own for that.

To give AI agents tools of your own next to `afina.*`, follow aDolibarr and aVoucher:

- **Soft dependency.** In `boot()`, register a tool provider only when eMCP is installed, after
  `Elcreator\aFina\Mcp\Compat::ensure()`, so your tool classes load on an older eMCP too:

  ```php
  <?php

  $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

  if (interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') && class_exists($registry)) {
      \Elcreator\aFina\Mcp\Compat::ensure();
      $this->app->make($registry)->register(new Mcp\ToolProvider());
  }
  ```

- **Same server.** Your `ToolProvider::server()` returns `cms.settings.aFina.mcp.server` (default `content`) unless
  your own config names another, so the agent finds your tools beside aFina's.
- **Same gates.** Each tool implements eMCP's `RequiresPermission` and `HasDefinitionRevision`, returns
  `Permissions::VIEW` or `Permissions::MANAGE`, and checks the permission again in its own code with
  `Access::current(Access::MCP)->require(...)`. Tools that change something implement `WritesSite` (and
  `DestructiveSite` when irreversible), call the write gate (`Mcp\CompatWriteGate`) before the change, require a
  `reason` and record the actor as `mcp:<user id>`.
- **Same answers.** Wrap the work in `AfinaTool::respond()`, so refusals become the same `ToolError` results as
  aFina's. Never return credentials, connection settings, raw service answers, delivery error texts or customer data.
  Show a failure by its code and its translated remedy (`Delivery\Remedy::text()`).
- **A skill.** Ship a `skills/<package>/SKILL.md` that tells the agent the diagnosis order, like aFina's
  `skills/afina/`.

aDolibarr's `Mcp\Operations` keeps the logic free of eMCP and Laravel MCP, so permissions and answer shapes are
tested in the ordinary suite. See [Manager module](manager.md#manager-module) and
[AI agents (MCP)](mcp.md#ai-agents-mcp).

## 12. Tests

The example packages test against aFina's source, without a vendor directory of their own:

- The suite borrows the autoloader of an Evolution CMS 3.5 core that has its dev dependencies installed, including
  Pest 4 (`EVO_CORE_PATH_TEST`), and loads aFina from a checkout (`AFINA_PATH_TEST`). Never run Composer inside that
  core.
- The bootstrap builds an in-memory SQLite database from aFina's migrations and your own, and stubs what the CMS
  would define at boot. aFina's `tests/bootstrap.php` and aDolibarr's `tests/` are good templates.
- Run the suite on PHP 8.3 and 8.4:

  ```sh
  export AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core
  php8.3 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage
  php8.4 "$EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest" --no-coverage
  ```

- **No real service in tests.** aDolibarr replays responses recorded from a real Dolibarr container through Laravel's
  HTTP client fake with `preventStrayRequests()`, so any unexpected request fails the test. Record fixtures from a
  disposable instance and strip keys and hosts before you commit them.
- **Payments.** Register `Finance\Testing\MockPaymentProvider` with
  `registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class)`. It simulates pending,
  confirmed, rejected and unknown answers, recovery, refunds (notifications `refund.succeeded`, `refund.pending` and
  `refund.failed`) and signed webhooks. It is never registered on a real site.
- **Test what can go wrong**: a delivery that runs twice, a timeout after sending (the operation stays unknown and
  recovery settles it), a service outage (the consumer waits instead of spending attempts), a missing mapping, and the
  test environment never touching live data.

See [Development](development.md#development).

## 13. Checklist before a release

- [ ] Every effect of a subscriber, job and webhook processor is idempotent; remote writes go through the
      `OperationRunner` with a deterministic key and, where the service allows it, a recovery callback.
- [ ] Unknown outcomes are reported as unknown, never guessed.
- [ ] No secret in logs, exceptions, receipts, events, MCP answers or config files. Credentials come only from
      `ConnectionRepository::credentials()` (or an environment variable) at the moment of use.
- [ ] Every permanent failure has a remedy, a translation key in `lang/en`, and its message starts with a code.
- [ ] `ServiceUnavailableException` only for real outages; errors of one event stay plain retries.
- [ ] Your consumer installs the smallest minimisation policy that works and fails clearly when a field is missing.
- [ ] Subscribers and handlers are registered in `register()`, in every process, and registration survives missing
      kernel tables and a site without your service configured.
- [ ] You never read or write aFina's `afina_*` tables; use the repositories, services and
      [read APIs](#reading-kernel-state). Your own tables have your package's prefix, never `afina_`.
- [ ] Shop data comes from `OrderProviderInterface`, never from `s_orders`.
- [ ] Payment events you publish are built with `PaymentEvents`; source-specific data sits in `extras`.
- [ ] Code that needs the client's IP address asks the request (`request()->ip()`; aVoucher resolves the `request`
      service and calls `ip()`), so the site's trusted proxy settings apply, never `$_SERVER['REMOTE_ADDR']` directly.
- [ ] Test and live stay apart: test consumers declare the test environment, and test events never create live data.
- [ ] The suite passes on PHP 8.3 and 8.4.
