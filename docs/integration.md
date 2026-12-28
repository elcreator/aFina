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
  [read APIs](integration/analytics-edge.md#reading-kernel-state) for what you show or decide on.
- **Times.** Store when something happened as described in [Times and their zone](#times-and-their-zone).
- **Permissions.** aFina registers `afina_view`, `afina_manage`, `afina_documents_view`, `afina_refund` and
  `afina_capture` (`Elcreator\aFina\Security\Permissions`). The example packages add no permissions of their own:
  their manager and MCP features check `Permissions::VIEW` for reading and `Permissions::MANAGE` for changes. Money
  moves need the explicit `afina_refund` or `afina_capture`; document files and recipients need
  `Permissions::DOCUMENTS`. See [Permissions](permissions.md#permissions).
- **Translations.** Ship `lang/en/global.php` and load it under your package name. Messages the operator sees, such
  as remedies and mapping errors, are passed to aFina as full keys like `aExample::global.error_unmapped_product` and
  translated only when shown.

### Times and their zone

A stored time must mean the same everywhere, and an event keeps the time zone it is told in. aFina and its packages store
both the same way, and `Elcreator\aFina\Support\EventTime` writes and reads them:

| Column | Type | What it holds |
| --- | --- | --- |
| `<name>_ts` | `bigInteger`, nullable | The moment: whole seconds since 1970 UTC. |
| `day_zone` | `string(64)`, nullable | The zone of a real event (a payment, order, document, decision), an IANA name. Not an offset. Leases and retries have none. |
| `day_zone_from` | `string(8)`, nullable | `recorded`: kept when the event was recorded. `assumed`: a guess for an older row. NULL: not known. |

```php
$table->insert(['happened_ts' => EventTime::seconds($at, EventTime::EARLIER)] + EventTime::zone());
$at = EventTime::read($row, 'happened', EventTime::EARLIER);   // UTC, null without a time
$day = SiteDay::of($at, EventTime::zoneOf($row));              // the day in the kept zone
$day = EventTime::dayOf($row, 'occurred_at');                  // the same of a column that holds UTC
```

- Beside a column named `<name>_at` the seconds are in `<name>_ts`: `created_at` and `created_ts`.
- `columns($name, $at, $side)` gives both columns to write, the older one in the website's local time.
  `maybePassed($query, $name, $now)` narrows a query to rows whose time may have passed; ask `read()` before acting on one.
- `zone()` gives the website's zone of now. Pass the zone of the source when it tells one: the bank of a business in
  California may be in Texas, and its 1 January stays 1 January. An `InternalCapture` and
  an `ExternalMovement` take it as `dayZone`. [The time zone a service works in](provider-time-zones.md) has the connection field for it.
- A day for the books is taken in the [time zone of the business](business-time-zone.md), asked once and kept with the row.
- Never take the day of a stored event in the website's zone of today; the setting may have changed.
- A day the service or a person told is stored as that day. `SiteDay::at($day, $zone)` gives a time for it.
- `EARLIER` and `LATER` say where a fraction of a second goes, and which moment counts when a row allows more than one.
  Choose the side on which nothing is sent, paid or released twice: a lease is read with `LATER`.
- A table that already has `<name>` in the website's local time keeps it and still writes it for older readers. Without
  `<name>_ts`, `read()` takes `<name>` in the zone of the row, else the website's. Where the row keeps
  the zone of its source, pass the website's as the fourth argument, as `<name>` was written in that one.
  `stale()` tells that an older worker changed only `<name>`. It cannot tell a change of a second or less from rounding,
  so `read()` then takes both moments and `$side` chooses. Stop the workers during such an update.
- `fixed($row, $name, $side)` reads `<name>_ts` alone where the row has it. Use it for a deadline you write back: with `read()`
  a change of the website's zone could move it. It does not notice a `<name>` that an older worker changed alone, so
  stop the workers during the update.
- `told($row, $name)` is `fixed()` for a past event you show or publish. Write its seconds with `EARLIER`.
- `moments($local, $zone)` gives both moments of the hour the clocks repeat in autumn. The text alone cannot tell them
  apart: list such old rows for a person when you convert them.
- The zone goes into no event payload and no hash. [Accounting dates](accounting-periods.md) keep a time zone of their own.

aFina keeps the zone with payments (`afina_payments`), their refunds (`afina_refunds`), the captured and refunded money (`afina_transactions`, whose `occurred_at` is UTC) and with money
recorded by hand in the shop. The day of money recorded by hand is its `paid_on`, not the day of its `occurred_at`. A payment adopted from an accounting service has the zone of its
[movement](external-money.md#days-and-time-zones).

## 3. Connectors and connections

### The connector manifest

A connector describes itself with a `ConnectorManifest`: id, label key, package, version, type, domains, public and
secret settings, declared operations, environments and the connector class. Only manifests registered in code are
trusted; nothing stored in the database names a class to run. The connector class implements `ConnectorInterface`
(`capabilities()` and a read-only `health()`).

Each declared operation is `name => ['class' => ..., 'scopes' => [...]]`. A `financial_write` operation also states
the money it moves, `'money' => 'refund'` or `'money' => 'capture'` (an `OperationDescriptor` registered in code takes
it as the `money` argument); that kind decides whether an agent needs `afina_refund` or `afina_capture`. Without it
agents cannot start the operation; a kind on any other class, or another value, is an invalid manifest.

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
(`ProviderManifest`, see [Payment provider](integration/payment-provider.md#a-payment-provider)).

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
manager module. AI agents see the same in `afina.connection.list` (`status_reason`, `status_changed_at`,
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

## Guides by case

The parts of this guide that belong to one kind of package live in [docs/integration/](integration/README.md):

- [Taking payments in an sCommerce shop](integration/scommerce-shop.md): taking payments and refunding them from the order screen.
- [Building a payment provider](integration/payment-provider.md): events contract, recovery, OAuth and the internal payment source.
- [Connecting accounting and ERP systems](integration/accounting-erp.md): deliveries, parked deliveries, mappings, order queries and legal documents.
- [Issuing documents for orders](integration/document-issuer.md): claiming an order before you invoice it, so two packages never invoice the same one.
- [Subscriptions and SaaS](integration/subscriptions-saas.md): recurring payments, one order per period.
- [Analytics and edge consumers](integration/analytics-edge.md): soft hooks, minimisation, facts and signed webhooks.
- [Operating aFina](integration/operator.md): the manager module, MCP tools, quarantine and retries.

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
      [read APIs](integration/analytics-edge.md#reading-kernel-state). Your own tables have your package's prefix, never `afina_`.
- [ ] Shop data comes from `OrderProviderInterface`, never from `s_orders`.
- [ ] Payment events you publish are built with `PaymentEvents`; source-specific data sits in `extras`.
- [ ] Code that needs the client's IP address asks the request (`request()->ip()`; aVoucher resolves the `request`
      service and calls `ip()`), so the site's trusted proxy settings apply, never `$_SERVER['REMOTE_ADDR']` directly.
- [ ] Test and live stay apart: test consumers declare the test environment, and test events never create live data.
- [ ] The suite passes on PHP 8.3 and 8.4.
