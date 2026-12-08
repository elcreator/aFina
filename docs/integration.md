# Integrating a package with aFina

This guide is for developers who build an Evolution CMS 3.5 package on top of aFina: an ERP connector, a payment
provider, a gift card module or anything else that reacts to what happens in the shop. It walks through the decisions
in the order you meet them and points to the [README](../README.md) for the full rules of each subsystem.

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
| Transport | Carries events to a hosted service | `Transport\RemoteTransportInterface` (see [Optional transport](../README.md#optional-transport)) | aSync |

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
- **Permissions.** aFina registers `afina_view`, `afina_manage`, `afina_refund` and `afina_capture`
  (`Elcreator\aFina\Security\Permissions`). The example packages add no permissions of their own: their manager and
  MCP features check `Permissions::VIEW` for reading and `Permissions::MANAGE` for changes. Money moves need the
  explicit `afina_refund` or `afina_capture`. See [Permissions](../README.md#permissions).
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
  a key. Credentials are encrypted with the site key (see [Secrets](../README.md#secrets)); never put them into config
  files. aDolibarr also accepts the name of an environment variable that holds the key.
- `withLock($id, $effect)` runs `$effect` in a transaction holding the connection's row lock. `credentials()` and
  `replaceCredentials()` use it too, so never call a remote service inside it.
- `find($provider, $accountKey, $environment)` returns the connection of one binding or null, and
  `findByConfigKey($configKey)` the one a config entry manages; no need to scan `list()`.

You rarely call `upsert()` yourself. Owners create and change connections in the manager, in config
(`afina:connections:sync`), with the `afina:connection:*` commands or through the `afina.connection.save` agent tool
(see [Creating connections](../README.md#creating-connections)). All four go through
`Connections\ConnectionManager`, which builds its form and checks from the fields your package declares: a
connector's `publicSettings` and `secretSettings`, a payment provider's config schema, or a `ConnectionSource` (next
section). Secret fields only ever reach the encrypted credentials. After each change the manager runs your check and
stores the status it maps to. A connector's `health()` is that check: its `status` (`active`, `degraded`,
`needs_reauth`, `error`) sets the status, otherwise `ok` decides. Its `message` is shown to the owner after known
secret values are masked.

When your connector finds out about a connection at run time, for example a revoked token, move the status with
`ConnectionRepository::transitionStatus($id, $to, $reason, $expectFrom)` rather than `upsert()`. It leaves the
settings and `config_revision` alone, so a form the owner has open still saves, and it keeps a short reason with the
status (see [Connection status and throttling](../README.md#connection-status-and-throttling)).

`Connection::STATUSES` lists the statuses: `pending_auth`, `active`, `degraded`, `needs_reauth`, `paused`, `disabled`
and `error`. Decide which ones your package works with. aDolibarr subscribes for `active` and `degraded` connections;
Finance takes payments only through `active` ones.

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

### Checking mapping values

If your connector class also implements `Connectors\MappingValueValidator`, the manager's Mappings tab and the
`afina.mapping.save` tool ask it before a mapping value is saved. `validateMapping()` may read the service, never
write to it, and answers `MappingCheck::valid()`, `MappingCheck::normalized($value)` (store this value instead) or
`MappingCheck::invalid($message, $messageKey, $replace, $suggestion)`. When it cannot check, it throws
`MappingCheckFailed` with the reason `unavailable`, `permission_denied` or `failed`, and nothing is saved. aDolibarr
looks values up in Dolibarr this way. See [Manager module](../README.md#manager-module).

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
| It waits for a known business condition, such as a payment another consumer has not recorded | `DeliveryOutcome::park($code, $reason, $wakeOn, remedy: $remedy)` | Parks it without using an attempt until an event of a `$wakeOn` subject or a recheck; the optional remedy tells the operator what to do meanwhile. See [Parked deliveries](../README.md#parked-deliveries). |
| A retry cannot fix it | throw `PermanentIntegrationException($message, $remedy)`, or return `DeliveryOutcome::permanent($reason, $remedy)` | Goes `dead` at once and shows the remedy to the operator. |
| Any other throwable | | Counts as transient. |

Keep `ServiceUnavailableException` for real outages. An error of one event, such as a missing mapping, must stay a
plain retry, otherwise one bad order pauses the whole consumer. aDolibarr even checks Dolibarr's status before it
treats a timeout as an outage.

Start the message with a short code (`UNMAPPED_PRODUCT: ...`): aFina stores it as the error code that the manager
filters by. Give every permanent failure a remedy, a full translation key of your package
(`aExample::global.remedy_permission`) or plain text, telling the operator what to change before redelivering
(`Delivery\Remedy`). The details, including retries, waits and the wait limit, are in
[Delivery](../README.md#delivery).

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
guessing. See [Data minimisation and data subjects](../README.md#data-minimisation-and-data-subjects).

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

$result = app(OperationRunner::class)->run(
    $request,
    // The effect: pass the key on wherever the service supports idempotency keys.
    fn (OperationContext $op) => $api->createInvoice($orderId, $op->idempotencyKey),
    // The recovery: only reads. Search from when the operation was first recorded, not from now.
    function (OperationContext $op) use ($api, $orderId): Recovery {
        try {
            $found = $api->findInvoiceByOrder($orderId, $op->createdAt);
        } catch (\Throwable $e) {
            return Recovery::inconclusive($e->getMessage());
        }

        return $found === null ? Recovery::absent() : Recovery::found($found);
    },
);

if ($result->succeeded()) {
    $invoice = $result->result;
}
```

- **The key is deterministic.** Build it from what the operation is about (connection, action, local id), never from
  a time or a random value, so a retry from another worker or a redelivery reaches the same operation. The same key
  with a different request throws `OperationConflictException`.
- **`OperationContext`** carries the operation id, the idempotency key, the attempt number and `createdAt`, when the
  operation was first recorded (the same in every attempt).
- **Recovery answers.** `found` settles the operation as succeeded with the result you found; `absent` proves the
  effect never happened, so it may run again; `failed` settles it as failed; `inconclusive` (or an exception) leaves
  it `unknown`. Answer `absent` only when your search can really prove it, otherwise the effect runs twice.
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
$handler)`. Operations without a handler are listed but cannot be run. See [Operations](../README.md#operations) and
[AI agents (MCP)](../README.md#ai-agents-mcp).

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
[Events](../README.md#events) and [Facts and connector webhooks](../README.md#facts-and-connector-webhooks). To find a recorded fact later, such as the capture a refund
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
| Whether the kernel tables exist yet | `Connections\ConnectionRepository::installed()` |
| The connection of a binding, or of a config key | `ConnectionRepository::find($provider, $accountKey, $environment)`, `findByConfigKey($configKey)`: a `Connection` or null |
| All live mappings of a connection, by domain | `Mappings\MappingRepository::page($connectionId, $environment, $limit, $domains, $cursor)`: a `MappingPage` (`items`, `nextCursor`) |
| The first mappings of a connection, by domain | `MappingRepository::list($connectionId, $environment, $limit, $domains)`: a list, as before |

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
`PaymentRecord::$id` is the payment uuid that its `PaymentCaptured` events name as `source_entity_id`.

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
`PermanentIntegrationException` like a subscriber does. See [Background jobs](../README.md#background-jobs).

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
| `WebhookPaymentProvider` (capability `webhooks`) | `verify(WebhookRequest): VerifiedNotification`, `normalize(VerifiedNotification): ProviderFacts` | `verify()` checks the signature of the raw body; `normalize()` accepts only verified input, possibly much later from the stored receipt, and returns `ProviderFact`s (`FactKind::CAPTURE`, `PENDING`, `FAILURE`, `REFUND`, ...). |
| `RecoversCreate` (optional) | `recovery(PaymentRequest): \Closure` | A read-only recovery callback, so a create that timed out is found on the next attempt instead of staying unknown. |
| `Refundable` (capability `refund`) | `refund(RefundRequest): RefundResult`, `findRefund(RefundRequest): ?RefundResult` | `refund()` runs at most once per key. `findRefund()` returns null only when the provider certainly never received the request. |

Report fees when the provider states them: `ProviderFact` and `RefundResult::confirmed()` take `fees`, a list of
`PaymentFee`, which reach the event's `fees`.

The most important rule: **answer `unknown` when you do not know.** A timeout after sending is
`OutcomeStatus::UNKNOWN` (or `RefundResult::unknown()`), never a guess and never `REJECTED`. aFina then recovers through
your recovery callback or `findRefund()` instead of opening a second payment or refunding twice. Money is recorded only
from verified provider facts, never from the answer to `create()` alone.

aFinaStripe is the reference for `create()`, webhooks and `RecoversCreate`. `Finance\Testing\MockPaymentProvider`
implements all four contracts, including refunds, and is the shortest complete example. See
[Finance](../README.md#finance) and [Refunds](../README.md#refunds).

### An internal payment source

A gift card or store credit needs no manifest, connection or webhook. Register the source id once with
`ProviderRegistry::registerInternalSource('giftcard')` (through `whenResolved()`, as aVoucher does) and record each
capture with `InternalPayments::capture(new InternalCapture(...))` **inside** the database transaction that takes the
money; without an open transaction the call is refused. One capture per source and reference, so a repeat returns the
first one. The full example is in [Internal payment sources](../README.md#internal-payment-sources).

### Publishing payment events

A package that learns about money itself, without Finance, such as a donation platform connector, publishes
`PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` in the shared contract (see
[Payment events](../README.md#payment-events)). The outbox refuses anything else, so build them with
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
`OrderCreated` and `OrderUpdated` events. See [sCommerce adapter](../README.md#scommerce-adapter) and [Order snapshot
fields](../README.md#order-snapshot-fields).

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
- On lines: `variantSku` (the effective SKU when it differs from the product SKU), `unitPriceNet`, `unitPriceGross`,
  `taxNet` and `taxGross`.

Where each field comes from in sCommerce, and which ones it never stores, is in [Order snapshot
fields](../README.md#order-snapshot-fields). New fields do not make old orders change: an order whose content is
otherwise unchanged publishes no `OrderUpdated` after aFina is updated.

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
tested in the ordinary suite. See [Manager module](../README.md#manager-module) and
[AI agents (MCP)](../README.md#ai-agents-mcp).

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
  confirmed, rejected and unknown answers, recovery, refunds and signed webhooks. It is never registered on a real
  site.
- **Test what can go wrong**: a delivery that runs twice, a timeout after sending (the operation stays unknown and
  recovery settles it), a service outage (the consumer waits instead of spending attempts), a missing mapping, and the
  test environment never touching live data.

See [Development](../README.md#development).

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
