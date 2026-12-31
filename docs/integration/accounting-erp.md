# Connecting accounting and ERP systems

## Who this is for

Developers of connectors such as aDolibarr, aZoho, Fakturoid or eFaktura that send orders, payments and legal documents to an external system.

## Steps

1. Declare the connector and its connections: [Connection kinds of other packages](#connection-kinds-of-other-packages).
2. Subscribe to events and report the result of each delivery: [Event subscribers](#event-subscribers).
3. Park a delivery until a business condition holds: [Waiting for a business condition](#waiting-for-a-business-condition).
4. Call the service through recoverable operations: [Operations with an external service](#operations-with-an-external-service).
5. Remember what you created there: [Mappings](#mappings) and [External references](#external-references).
6. Read orders: [Reading orders](#reading-orders).
7. If you issue invoices, claim the order first: [Issuing documents for orders](document-issuer.md).
8. Record invoices and fiscal documents: [Recording legal documents](#recording-legal-documents) and [Document deadlines](#document-deadlines).
9. Record the exchange rates of amounts in another currency: [Recording exchange rates](#recording-exchange-rates).
10. Check the period before you post: [Posting into open periods](#posting-into-open-periods).
11. Declare what your package does for the books: [Accounting capabilities](../accounting-capabilities.md#declaring-the-capabilities-of-a-package).

## Connection kinds of other packages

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

### Structured fields, fields bound after connect and validation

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
- **Choices after connect.** On a string field bound after connect, `choicesAfterConnect: true` plus
  `ChoicesProvidingConnectionSource::fieldChoices(Connection $c, string $field)` (a list of `value` and `label`) lets
  the owner pick the value from what the provider lists for the authorized account, such as its organizations. aFina
  asks only for a connection that is not pending_auth or disabled, shows a provider failure as text, refuses a changed
  value that is not listed, and never asks in config sync. Return values and labels without secrets; throw to report a failure.
- **Account and value forms.** `accountPattern: '[a-z0-9][a-z0-9_\-]{0,63}'` (with `accountHelp`, a translation key
  or text that says it in words) makes aFina refuse an account key of another form on every path; `pattern:` does the
  same for a string field. Write the pattern without delimiters or anchors: it matches the whole value, and the form
  also gives it to the browser, which reads it as a JavaScript `v`-mode regex, so escape `-` inside a class. Never
  make a form stricter than what your package accepts at run time: a stored value out of it can no longer be saved.
- **Required, later, default.** `required: true` on a secret makes the add form insist on it. Set `afterCreate: true` on
  a value that exists only once the connection does (a webhook's secret or id), and `default:` to what your package uses
  while nothing is stored: the form starts with it, so an unchecked box never turns a check off unseen.
- **Manifests too.** The fields of a `ConnectorManifest` and a `ProviderManifest` take `pattern`, `after_create` and
  `default`. A connector adds `accountPattern` and `accountHelp`, and its class may have
  `public static function validateSettings(array $fields, string $environment): array` (a message by field key); a payment
  provider adds `accountField`. A package that also supports an older aFina asks first, for example with
  `property_exists(ConnectorManifest::class, 'accountPattern')`.
- **Help to decide.** `guide: new SettingHelp(...)` on a field, or the key `guide` in a manifest, explains what the setting
  decides, with worked examples. See [Help beside settings](../settings-help.md).
- **Links into the service.** Implement `Connections\LinkingConnectionSource`: `connectionLinks(Connection $c)` and
  `documentLinks(Connection $c, LegalDocument $d)` return a list of `label` (text or a translation key) and `url`. The
  document has your `externalId` and `identifiers`. Compute them from stored data; do not call the service.
- **Validation before the save.** Implement `Connections\ValidatingConnectionSource` (or extend
  `Connections\AbstractConnectionSource`, whose `validate()`, `check()` and `deleteBlockers()` do nothing) to check
  settings before they are stored. `validate(array $fields, ConnectionSchema $schema, string $environment,
  ?Connection $current)` gets the typed public settings merged with those kept (no secrets), the schema (its
  provider, for a source of several), the environment and the stored connection on an update. Return a message by
  field key, empty when fine. The manager, the console, the agent tools and config sync all call it and store
  nothing on an objection; a throw counts as one. Keep it local: `check()` is where the service is asked. A source
  that only implements `ConnectionSource` is never asked, so existing packages need no change.

### Config-declared connections of a package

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


## Checking mapping values

If your connector class also implements `Connectors\MappingValueValidator`, the manager's Mappings tab and the
`afina.mapping.save` tool ask it before a mapping value is saved. `validateMapping()` may read the service, never
write to it, and answers `MappingCheck::valid()`, `MappingCheck::normalized($value)` (store this value instead) or
`MappingCheck::invalid($message, $messageKey, $replace, $suggestion)`. When it cannot check, it throws
`MappingCheckFailed` with the reason `unavailable`, `permission_denied` or `failed`, and nothing is saved. aDolibarr
looks values up in Dolibarr this way. See [Manager module](../manager.md#manager-module).

## Mappings only people decide

Some mappings are accounting decisions, such as how a voucher is treated. If your connector class also implements
`Connectors\DeclaresDecisionDomains`, an agent cannot change the domains it names:

```php
public static function decisionDomains(): array
{
    return ['voucher_treatment'];
}
```

`afina.mapping.save`, `afina.mapping.delete` and the `afina.setting.*` tools that apply, plan, take back or withdraw a change
refuse such a mapping (`refused`, 403), whatever is confirmed. The manager works as before, and an agent still reads the
mappings. Other spellings of a declared name are refused too, as the database may take them for the same mapping: case and
spaces do not count, and an agent cannot use a domain with characters outside printable ASCII at such a connector. Without the
interface nothing changes. The interface came after aFina 0.1.87, and a class that names a missing
interface does not load, so require a version that has it. A tool of your own must go through `Admin\Operations` to get the same
check: `MappingRepository` itself does not ask.


## Event subscribers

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
| It waits for a known business condition, such as a payment another consumer has not recorded | `DeliveryOutcome::park($code, $reason, $wakeOn, remedy: $remedy)` | Parks it without using an attempt until an event of a `$wakeOn` subject or a recheck; the optional remedy tells the operator what to do meanwhile. See [Waiting for a business condition](accounting-erp.md#waiting-for-a-business-condition). |
| A retry cannot fix it | throw `PermanentIntegrationException($message, $remedy)`, or return `DeliveryOutcome::permanent($reason, $remedy)` | Goes `dead` at once and shows the remedy to the operator. |
| Any other throwable | | Counts as transient. |

Keep `ServiceUnavailableException` for real outages. An error of one event, such as a missing mapping, must stay a
plain retry, otherwise one bad order pauses the whole consumer. aDolibarr even checks Dolibarr's status before it
treats a timeout as an outage.

Start the message with a short code (`UNMAPPED_PRODUCT: ...`): aFina stores it as the error code that the manager
filters by. Give every permanent failure a remedy, a full translation key of your package
(`aExample::global.remedy_permission`) or plain text, telling the operator what to change before redelivering
(`Delivery\Remedy`). The details, including retries, waits and the wait limit, are in
[Delivery](../delivery.md#delivery).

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
  waiting delivery now (`afina.delivery.retry`, `retry-now`), retry every delivery with an error or park code
  (`afina.delivery.retry_by_code`, `retry --code=AWAITING_PAYMENT_RECORD`) and wake the deliveries of a subject
  (`afina.delivery.wake`, `wake --subject=scommerce:order:42`). Your package can do the same through
  `DeliveryOperations::retryNow()`, `retryCode()` and `wake()`, with an actor and a reason, for example after it fixed
  the cause itself.

See [Parked deliveries](../delivery.md#parked-deliveries).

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


## Operations with an external service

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
$handler)`. Operations without a handler are listed but cannot be run. A `FINANCIAL_WRITE` operation must declare its
money kind (`money: 'refund'` or `'capture'`), or agents cannot start it. See [Operations](../operations.md#operations) and
[AI agents (MCP)](../mcp.md#ai-agents-mcp).


## Mappings

`Mappings\MappingRepository` stores what a site value means in the service, per connection and environment: a SKU to a
product id, a payment method code to a payment type, a tax rate to a tax code. `resolve(new MappingQuery($domain,
$sourceKey, $connectionId, $environment))` looks up the exact key, then the wildcard `*` of the same scope, and never
crosses environments. `put(new MappingChange(...))` saves with a revision check. Operators maintain mappings in the
manager and through `afina.mapping.save`; your connector reads them and fails with a clear `UNMAPPED_*` error when one
is missing.

## External references

`References\ExternalReferenceRepository` remembers which remote object belongs to which local one (this shop customer is
that ERP thirdparty). `find(ReferenceQuery)` looks up the binding, `attach(ReferenceBinding)` stores it (idempotent for
the same remote id; a different remote id on an existing binding is a conflict), and `reverse(ExternalIdentity)` finds
the local side of a remote id; `reverseMany()`, `page()` and `existsForConnection()` are in
[Reading kernel state](analytics-edge.md#reading-kernel-state). An erased data subject cannot be linked again.

When the service takes the link away (an invoice unlinked from its order in the ERP), call
`detach(ReferenceQuery, $reasonCode)` with a short code of at most 64 characters, such as `unlinked_in_service`. The
binding ends, but its row is kept with the time and the code (`ExternalReference::$detachedAt`, `$detachReason`), so
`history(ReferenceQuery)` and subject exports still show it; `find()`, `reverse()`, `reverseMany()`, `page()` and
the [money ledger](../external-money.md#bindings) no longer use it. A repeat answers the stored row unchanged, an
unknown binding answers null. Money adopted through an unlinked invoice stays on the order: call
[`ExternalMoneyLedger::unbound()`](../external-money.md#an-unlinked-invoice) just before `detach()`, in one transaction.
When the invoice is linked to the order again, call `ExternalMoneyLedger::bound()` just before `attach()` in the same way.
To ask what the ledger knows, use `find()`, `tracksDays()` and `ExternalOrigins::remotesOf()` instead of reading its tables:
see [Reading a movement](../external-money.md#reading-a-movement) and [Origins](../external-money.md#origins).
Attaching the binding to the same remote id again revives that row; attaching it to
another remote id is a new row, while a live binding still never changes its remote id. Call `detach()` on its own or
in a short transaction that takes no order's money lock afterwards: the money ledger holds that lock while it reads the
binding, so the other order could deadlock. `existsForConnection()` counts
detached rows too: they are kept for good. Writing `link: unlinked` into the metadata instead changes nothing for the
kernel.

`page($provider, $entityType, $connectionId, $environment, $afterId, $limit)` lists the live references of one scope,
any source, local type and role, ordered by id, at most 500 a page. Pass the last id of a page as `$afterId` for the
next one, until a page comes back empty:

```php
$after = '';

do {
    $page = $references->page('dolibarr', 'invoice', $connection->id(), $connection->environment(), $after);

    foreach ($page as $reference) {
        // $reference->local->localId, $reference->externalId
    }

    $after = $page === [] ? $after : end($page)->id;
} while ($page !== []);
```


A refusal is a `References\ReferenceException`, so catching it still catches all of them. Its subclasses say what to
do without reading the message:

| Thrown | When | What a connector does |
|---|---|---|
| `ReferenceContentionException` | other workers kept changing the binding, or it disappeared while it was attached | try again later |
| `ReferenceErasedException` | the local identity or the external id belongs to an erased data subject | stop for good |
| `ReferenceConflictException` | the local identity is bound to another external id (`$taken` is `ReferenceConflictException::LOCAL_IDENTITY`; `find()` reads the binding) | ask a person |
| `ReferenceException` itself | invalid input, such as a missing value or a detach without a reason code | fix the calling code |

Check the subclasses before the base class. A connector that also supports an older aFina keeps a catch of
`ReferenceException`: a `catch` of a class that does not exist simply never matches.

## Recording legal documents

A package that issues legal documents records each one with `Documents\DocumentRegistry`, so the manager, the
shop and other packages see one history per document (see [Legal documents](../legal-documents.md#legal-documents)). aFina
builds, numbers and validates nothing: your package does, and reports what happened. An efaktura.sk package
sending a Peppol BIS 3 invoice does this (the ids, the amounts and the 23 % rate are made up; take yours from the issued
document, never from this example):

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
- **Seen later.** When you read an issued document again and it was edited, voided, deleted, given another file or followed by
  another document in your service, record that with `observe()` ([After issue](../legal-documents.md#after-issue)). It
  never changes the issued record and may be repeated after every reading. It does not move the lifecycle either: for a
  void call `transition()` too, in one transaction.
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
- **The buyer's link.** When your service gives the document a page that opens without a login, hand its address over:
  `$registry->setBuyerLink($documentId, $url)`; `null` removes it. It is an https address of at most 2048 bytes without
  a user name or password, and its query string is kept, since it may hold the key of the page. It may be set and changed
  after issue and changes no hash or status, publishes nothing and wakes nothing. The answer is false when nothing changed, also for a
  document an erasure restricted: it gets no link again. Treat the address as a secret, since it opens the document: keep it out of
  logs, exceptions, events and `identifiers`. aFina shows it in [the shop's order page and e-mails](../scommerce-adapter.md#your-invoice-on-the-order-page-and-in-e-mails)
  and on the Documents tab to those who may open the files; no event, `LegalDocument`, export or agent answer has it.
  Link a correction to the order too (`DocumentLink::order()`), or the order page does not list it.
- **Events.** `DocumentIssued` and `DocumentStatusChanged` (`DocumentContract::TYPES`) have the document as their
  subject (`LegalDocument::SOURCE`, `LegalDocument::ENTITY`, the document id) and list the linked orders, so
  subscribe to them like any event; read the recipient, number and history with `DocumentQueries`. A delivery parked
  on an order (`Subject::of()` with the shop's source, `order` and the order id) wakes when a document of that order
  changes.
- **Legal dates and money.** Give dates as the document prints them, in the issuer's zone, never cut from a UTC
  time; the retention end (`documents.retention`, 10 years after the year the document relates to in SK and CZ) is
  computed from them. Report the supply date or the tax point: with an issue date alone the year of issue counts. Totals are not negative: a credit note says what it is by its kind. Stacked, withheld or
  differently treated taxes go into `taxComponents`, `gross` and `withheld` ([Passing on taxes](#passing-on-taxes)).

```php
<?php

use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\Unavailable;

$registry = app(DocumentRegistry::class);
$by = new ObservedBy('example.poll', seenAt: $readAt, occurredAt: $changedAt, actor: 'user:12', evidence: $logEntryId);

// The fields you read, in the words of the issued record; leave out or pass Unavailable what you could not read.
$new = $registry->observe($documentId, DocumentObservation::content($by, [
    'number' => 'FA-2027-0099',
    'total' => new Money(12300, 'EUR'),
    'issue' => '2027-01-15',
    'vat' => new Unavailable(Unavailable::NOT_REPORTED),
    'recipient' => true,  // you found it different; no value is kept
]));

$registry->observe($documentId, DocumentObservation::voided($by));
$registry->observe($documentId, DocumentObservation::followedBy($by, 'replaces', externalId: 'ef-9000', number: 'FA-2027-0100'));
$registry->observe($documentId, DocumentObservation::deleted($by, DeletionEvidence::notFoundById('GET /organizations/1')));
```

`observe()` returns null when there is nothing new, so raise your review only for an answer. After a
`DocumentConflictException` call it once the refused transaction has ended; inside it the observation is rolled back too.
A file is worth reporting (`DocumentObservation::file()`) only when your service serves the same bytes each time.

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

### Corrections and how they were settled

A package that issues credit notes, debit notes or tax-only corrections tells aFina what each one changes with
`Documents\Corrections\CorrectionLedger`, beside recording the correcting document as above (see
[Corrections](../legal-documents.md#corrections)). Optional: a package that does not call it keeps working, and its
credit notes linked by `corrects` are counted from their VAT breakdown. Amounts are signed minor units: below zero lowers
what is owed.

```php
<?php

use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\Settlement;

$ledger = app(CorrectionLedger::class);
$credit = new Correction($invoiceId, 'example', $creditNoteExternalId, 'EUR', [
    new CorrectionLine('23', -4000, -920, 'S', lineKey: 'line-2', originalBaseMinor: 8000, originalVatMinor: 1840),
], reasonCode: 'return');

try {
    $reserved = $ledger->reserve($credit);           // before asking the issuer: holds the amount
} catch (CorrectionException $e) {
    // $e->reason: exceeds_correctable, remaining_unknown, currency_mismatch, line_mismatch, ...
}

// Issued: record the credit note with DocumentRegistry (DocumentLink::document($invoiceId, 'corrects')), then
$ledger->record(new Correction($invoiceId, 'example', $creditNoteExternalId, 'EUR', $credit->lines, documentId: $creditNoteId, issuedOn: '2027-01-20'));

// The issuer issued another amount than was reserved: abandon the reservation and record what it issued, under another
// key, in one transaction (a refused record leaves the reservation pending).
[$abandoned, $issued] = $ledger->reissue($reserved->id, 'issuer_amount', new Correction($invoiceId, 'example', $issuedCreditNoteExternalId, 'EUR',
    documentId: $issuedCreditNoteId, issuedOn: '2027-01-20'));

// The issuer's API cannot issue it: a manager issues it in the issuer's own screens and records it by the external route.
$ledger->block($reserved->id, 'second_correction_unsupported');

// Money went back through aFina's refund, which a manager made: name it.
$ledger->settle($reserved->id, new Settlement(Settlement::REFUND, $refundUuid, 4000, 'EUR', settledOn: '2027-01-19'));
// The rest of the same refund later, such as a top-up after an approved difference: tag it.
$ledger->settle($reserved->id, new Settlement(Settlement::REFUND, $refundUuid . '#topup-1', 920, 'EUR', settledOn: '2027-01-25'));

// The issuer voided the credit note: record its cancellation with DocumentRegistry::transition(), then take the
// correction back, alone (withdraw()) or with the next credit note reserved under the same lock.
$next = new Correction($invoiceId, 'example', $nextCreditNoteExternalId, 'EUR', $credit->lines, reasonCode: 'return');
[$withdrawn, $reservedNext] = $ledger->withdrawAndReserve($reserved->id, 'issuer_voided', $next, actor: 'example');
```

- **Installed.** `(new CorrectionQueries())->installed()` tells whether the ledger's tables exist, so a package can skip the ledger on an aFina whose migrations have not run yet. It never throws, and
  names no table for you: packages do not read kernel tables.
- **Finding a correction.** `(new CorrectionQueries())->forDocument($creditNoteId)` returns the correction a correcting
  document stands for, by the document's aFina id, whatever its status (also `withdrawn`), or null. A credit note of
  several invoices stands for one correction of each: name the invoice, `forDocument($creditNoteId, $invoiceId)`, or it
  is `document_ambiguous`. A cancellation in place is found by the invoice's own id.
- **Transactions.** Each call locks the original first and is one transaction. Call it outside a transaction of your own
  that has read already, or the database may show it rows older than the lock.
- **Identity.** Source and key are the correction's identity: report it again and nothing changes; other lines under the
  same key are refused (`conflict`). When the correcting document is recorded by your package under that key as its
  external id, aFina finds it without `documentId`. When the key is something else, such as your refund's id, reserve with
  `documentExternalId:` the id the issuer will give the document: from the moment your package records that document
  until `record()` attaches it, it is counted once, as the reservation, so another worker's reserve is not refused for
  room that is really free. Only while it is what the reservation stands for: one of another relation or other amounts, under that id or the key,
  leaves what is left unknown and opens a `review` duty `expected_document_differs` until a person settles it, for example
  by `reissue()` with that document. `record()` then finds the document by that id; another id under the same key, or a
  `documentId` of another document, is `conflict`. A correcting document stands for one correction of each original; a
  credit note of several invoices needs its lines per invoice, since its totals do not tell each share.
- **A cancellation or replacement** (`Correction::CANCELS`, `REPLACES`) without lines takes everything left. Lines named
  for one must take exactly what is left (`remaining_not_covered`, or `exceeds_correctable` when they take more); when
  what is left is not known, the lines named are what closes the document.
- **Without lines**, a credit note is read from its own VAT breakdown; a correcting invoice says nothing of its direction,
  so name the lines (`lines_required`).
- **Issued at another amount.** `reissue($pendingId, $reasonCode, $correction)` abandons the reservation with that reason
  and records the issued correction under its own key, under one lock of the original: both or neither, so a failure
  leaves the reservation pending. The abandoned reservation names the correction it was reissued as (`reissuedAs`), and
  the same call again returns both as stored. A reservation no longer pending is `not_pending`, a key already recorded
  for another correction is `conflict`, and the reservation's own key is refused (`InvalidArgumentException`).
- **A person may decide first.** On the Documents tab a manager can settle an issued credit, issue your reservation by the
  external route, release one you blocked, move the money of a withdrawn correction to one that stands, or
  release it ([decisions by hand](../legal-documents.md#decisions-by-hand)); no event says so. Released money that is no
  aFina refund is handed over to external settlement (`SettlementRecord::$handedOverMinor`): its `withdrawn_settled` duty
  closes, which never means that the money was returned, so do not record a refund or a payment because of it.
  Your later call then meets it as any other worker's: `record()` with another document is `conflict`, a released key is
  `not_pending`, and `settle()` of a refund the person named with another amount is `conflict`. Read the correction again
  with `CorrectionQueries` and follow what it says; do not issue or settle past it.
- **A cancellation in place.** When the issuer cancelled the invoice itself, without a correcting document, record the
  cancellation in aFina's documents (`DocumentRegistry::transition()`), then
  `record(new Correction($invoiceId, 'example', $key, 'EUR', relation: Correction::CANCELS, documentId: $invoiceId, route: Correction::EXTERNAL, evidence: $number, actor: 'example'))`.
  A plain cancellation reserved before asking the issuer is issued by the same call. Settle its refund as usual.
  Refused: the invoice still issued (`original_not_cancelled`), a draft (`original_not_issued`), a reservation
  (`in_place_not_reserved`), another one of the same invoice (`conflict`); it is never withdrawn (`cancelled_in_place`).
- **A voided credit note.** `withdraw($correctionId, $reasonCode, $actor)` takes back an issued correction once its
  correcting document is cancelled in aFina (`not_issued`, `document_not_cancelled` otherwise): it is `withdrawn`, keeps
  everything it held and stops counting. The same reason again returns it as stored; another is `conflict`. Its key
  cannot be reserved or recorded again (`not_pending`): the next credit note has its own key. `withdrawAndReserve()`
  withdraws and reserves the replacement in one transaction, so another worker cannot take the room in between; when
  the replacement is refused, the correction stays issued. Settlements of a withdrawn correction stay in its history,
  and a `withdrawn_settled` review duty asks a person where that money belongs; an aFina refund it named no longer
  counts as held by it, so the replacement can be settled by the same refund. `withdrawAndReserve()` names the
  replacement (`replacedBy`): settle it with the same refund, or the same kind and ref, and it takes that amount over
  from the withdrawn one, whose review closes as far (`heldMinor()` of its settlement tells what it still holds). An
  external refund identified as an aFina refund stays that refund with the replacement, also when that one is settled by
  more money: `identifiedMinor` tells which part is the refund, never more than was identified before. What the refund no longer covers, because
  another correction used it, stays with the withdrawn one. Use it
  rather than `withdraw()` and `reserve()` apart, which leave the review to a person. When several corrections name one
  refund, aFina cannot tell a replaced part from separate parts: a refund they may fully hold is a `review` duty
  `refund_overlap_unknown` with no amount, and a refund with some part open either way is a `correction_due` with no
  amount. Do not send a credit note without a
  reservation because an earlier one was voided: withdraw it.
- **Never a refund.** Recording or settling a correction starts no refund and asks for none. Settle a credit with
  `REFUND` (an aFina refund of a payment linked to the document or made for its order), `EXTERNAL_REFUND` (with
  evidence), `OFFSET` (another recorded document), `RETAINED` (a balance the customer keeps) or `APPLIED` (the
  corrected document's own open amount); a debit with `PAYMENT`.
- **A refund in parts.** A refund settles at most its own amount across the corrections that stand. Kind and ref are one
  settlement's identity, and the same ref with another amount is `conflict`, so settle more of the same refund later,
  such as a top-up the accountant refunds after an approved difference, under the ref `<refund uuid>#<tag>` (up to 64 of
  `A-Za-z0-9._:-`; another tag is `refund_unknown`): the same tag again returns the stored part. aFina takes a tag rather
  than raising the stored amount, so each part keeps its own day, actor and evidence, a retry of an earlier part still
  returns it, and no stored settlement changes. More than the refund holds is `refund_exhausted`, more than the
  correction is owed `exceeds_settleable`.
- **An external refund recorded in aFina later.** When you settled a credit by `EXTERNAL_REFUND` and the shop then records
  its own refund of the same money, aFina sees a refund without a correction (`correction_due`; not for one that only follows
  the accounting service, see [Later changes](../external-money.md#later-changes)). Once you know that they
  are one, call `identifySettlement($settlementId, $refundId, $actor)`: the refund is held by that settlement up to its
  amount, and the duty closes or keeps the rest. The settlement keeps its kind, ref and evidence, so your retry of
  `settle()` still finds it; `identifiedAs` names the refund. The same pair again returns it as stored; another refund is
  `conflict`, also for a part the first one does not cover, unless the first one failed. Refused: a settlement of another kind (`wrong_settlement`), one of which a person
  moved or released any part (`exceeds_held`: identify the settlement that took a part over), a refund that failed, is of another currency or order, or has less left than the
  settlement's amount (`refund_exhausted`), and `not_installed` before the migrations have run. Never guess the pair from equal amounts.
  These rules always hold: only `identifySettlement()` tells that money is a refund, and a replacement or a move takes over
  no more of that than the settlement still held; the corrections that stand hold a refund for at most its amount; when
  the refund fails, the money outside aFina stays with its settlement and in the `withdrawn_settled` review; and
  `settle()` is never refused for money outside aFina because of what it was identified as.
- **A credit applied to the invoice it corrects.** When a credit note only lowers what the customer still owes on the
  invoice it corrects, settle it as `APPLIED` with the invoice's aFina id as ref: no money moves and no other document
  takes the credit. Examples: a Zoho credit note of a cancelled order whose invoice was never paid, applied to that
  invoice in Zoho; a Fakturoid credit note of an invoice that was not paid yet, which only lowers what is owed on it. The ledger caps it at what the invoice still had open: its total, less aFina payments linked to it or made for
  its orders net of refunds, less refunds that settled its corrections, credits kept for the customer (`RETAINED`) or
  offset against another document (`OFFSET`), external refunds the payments also show as refunded (counted once; one the
  payments do not show lowers nothing again), and credits applied before (`exceeds_open`). Kind and ref are one
  settlement's identity, so when only part of a credit fits, apply the rest later with the ref `<invoice id>#<tag>` (for
  example `#2`; up to 64 of `A-Za-z0-9._:-`): the same tag again returns the stored settlement.
  When that cannot be told (no total or currency, a related payment in another currency or of unknown status) it is
  refused with `open_unknown`, never guessed; a ref other than the corrected document is `applied_not_original`. Settle
  the paid part another way, such as `REFUND`. `APPLIED` is never cash or a refund: it settles no refund and leaves
  `correction_due` as it was. A payment recorded later that takes the open amount below zero opens a `review` duty
  `applied_then_paid` for a person; nothing is reversed. Payments recorded only in the issuer and not in aFina are not
  seen, so check them before settling. The settlements of a withdrawn correction no longer count, so its replacement
  can be applied.

```php
$ledger->settle($creditId, new Settlement(Settlement::APPLIED, $invoiceId, 12300, 'EUR', settledOn: '2027-01-20', actor: 'example'));
```

## Document deadlines

Your package computes the deadlines of its documents from the law it knows; aFina stores them, watches them and
publishes events (see [Deadlines](../legal-documents.md#deadlines)). aFina never computes a deadline and does not claim one is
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

// Not met, but the document is not bound by it any more: a code of your package, and the proof.
$registry->noLongerApplies($documentId, DocumentDeadline::REPORT_BY, 'INVOICE_CANCELLED', evidence: $cancellingDocumentId);

// Where they stand: open, warned, overdue, fulfilled, waived or not_applicable.
foreach (app(DocumentQueries::class)->deadlines($documentId) as $watched) {
    $late = $watched->late();  // met after its last day ended
}
```

- **Recording.** One deadline per kind and document; a later one of the same kind replaces it. The same deadline
  again changes nothing. A new last day reopens a deadline that is still watched (open, warned or overdue), so it
  warns and can be missed again for that day; a fulfilled or waived deadline, or one that no longer applies, stays so. An end the deadline had
  before (a stale replay of your first report, say) comes back with its state and events: no end is announced twice. `$due` is the last day in `$timeZone`: the
  deadline is missed at the following midnight there.
- **Fulfilling.** `fulfilledBy` maps dimensions to statuses: the first of them that becomes current on the document
  fulfils the deadline as of the status time, with the status evidence, also when the document had reached it before
  the deadline was recorded. A report that arrives late (older than the current status of its dimension) fulfils
  nothing. Otherwise call `DocumentRegistry::fulfil()`; a second call changes nothing, and a deadline fulfilled after
  it was missed keeps its `DocumentDeadlineMissed` (`WatchedDeadline::late()` says so).
- **Taking one off.** When a deadline you set no longer applies, such as after a cancellation or a handover another way,
  call `DocumentRegistry::noLongerApplies()` with a reason code (upper-case letters, digits and underscores; no text, no
  personal data). Do not `fulfil()` it: that claims the report was made. A deadline already fulfilled, waived or taken off
  stays as it is and nothing is thrown, so a retry is safe. It cannot be undone, also not by a new last day. Only an
  operator with `afina_manage` waives one, with a reason, on the Documents tab.
- **Events.** Subscribe to `DocumentContract::DEADLINE_TYPES` (`DocumentDeadlineApproaching`,
  `DocumentDeadlineMissed`) like any document event: the subject is the document and the payload carries its orders
  and statuses and `deadline_kind`, `due`, `time_zone`, `due_at` and `basis`. They are not in `DocumentContract::TYPES`,
  so a subscriber to the status events does not get them. Each is published once per deadline end; the miss is
  dated at the end of the last day. aFina sends no e-mail: an alert is your subscriber's choice.


## Recording exchange rates

When an amount is valued in another currency, tell aFina with `Fx\FxRegistry` beside what you already do (see
[Foreign exchange](../foreign-exchange.md)). It is optional: a connector that does not call it works as before.

```php
<?php

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Fx\FxEntry;
use Elcreator\aFina\Fx\FxQueries;
use Elcreator\aFina\Fx\FxRegistry;

$registry = app(FxRegistry::class);
$order = Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $orderId]);

// 1. The invoice: USD 100 booked at EUR 90, with the rate as the accounting system quotes it.
$invoice = $registry->record(new FxEntry(
    provider: 'zoho',
    environment: 'live',
    purpose: FxEntry::DOCUMENT,
    eventKey: 'invoice:' . $zohoInvoiceId,   // the same key on every retry
    original: new Money(10000, 'USD'),
    currency: 'EUR',
    value: new Money(9000, 'EUR'),           // null when the source tells none; never a guess
    rate: new ExchangeRate('USD', 'EUR', '0.9', 'zoho_invoice', '2027-01-15'),
    connectionId: $connection->id(),
    documentId: $documentId,
    orders: [$order],
    asOf: $lastModified,                     // orders two reports; without it a value that returns is taken for a retry
));

// 2. In the payment provider's package: what the payout was worth. It knows its payment and no invoice.
$registry->record(new FxEntry(
    provider: 'stripe',
    environment: 'live',
    purpose: FxEntry::SETTLEMENT,
    eventKey: 'balance_transaction:' . $transactionId,
    original: new Money(10000, 'USD'),
    currency: 'EUR',
    value: new Money(9200, 'EUR'),
    fees: [new PaymentFee(new Money(300, 'EUR'))],   // [] for no fees, null when nobody told
    net: new Money(8900, 'EUR'),
    paymentId: $paymentId,
    orders: [$order],
));

// 3. In the accounting connector, which knows the invoices: one PAYMENT entry per invoice the payment covers.
$settlement = array_values(array_filter(app(FxQueries::class)->forPayment($paymentId, 'live'),
    fn ($entry) => $entry->purpose === FxEntry::SETTLEMENT && $entry->currency === 'EUR'))[0] ?? null;

if ($settlement?->ready() !== true) {
    return $parkOnTheOrder;                          // the provider's entry wakes it; recording now would ask an operator
}

$payment = $registry->record(new FxEntry(
    provider: 'zoho',
    environment: 'live',
    purpose: FxEntry::PAYMENT,
    eventKey: "payment:{$paymentId}:invoice:{$zohoInvoiceId}",
    original: new Money(10000, 'USD'),               // the part of the payment this invoice gets
    currency: 'EUR',
    value: $settlement->valued(),                    // its share, when the payment covers more
    connectionId: $connection->id(),
    settles: $invoice->id,
    differenceBy: FxEntry::BY_CONNECTOR,             // BY_ERP when the accounting system calculates it
    paymentId: $paymentId,
    orders: [$order],
));

// 4. Post only what is ready and yours: a gain of EUR 2, apart from the fee.
$post = $payment->ready() ? app(FxQueries::class)->difference($payment->id)?->postable() : null;
```

- **Who links.** The package that knows the settled entry records the entry that settles it. A provider records its
  payout alone, with `paymentId`, fees and net; the accounting connector finds it with `forPayment()`. When one
  payment covers several invoices, each gets its own `PAYMENT` entry with its part of the amount and of the value;
  cut the values from the running total, so that they add up to the payout. Fees stay on the provider's entry.
- **Wait for `ready()`.** False means the value is unknown, a review is open or the accountant handles the entry
  elsewhere. Park the delivery on the order (see [Waiting for a business condition](#waiting-for-a-business-condition));
  an operator's decision wakes it. For `decision` `external`, finish without posting.
- **Who posts.** `postable()` is null unless the entry says `BY_CONNECTOR`. For `BY_ERP` pass `inputs()` on, or
  nothing at all when the system has the rates already, and report what it calculated as `difference`. Post through an
  [operation](#operations-with-an-external-service) keyed by the entry id, so a lost answer does not post twice.
  An accepted change can move a difference you posted already: compare with what you posted and leave the rest to the
  accountant, do not post the new amount on top.
- **Quote the rate as you got it.** "1 EUR = 1.1111 USD" is base EUR, quote USD, also for a USD invoice. Pass the
  decimal string of the raw answer, not a float. A value that fits the inverse of its rate throws `FxException` with
  the reason `inverted` and stores nothing: fix the mapping, do not retry.
- **Partial payments** each name the same `settles`. A payment recorded before its invoice gets its `settles` with a
  later report. When the payment is in another currency than the invoice, `applied` says how much of the invoice it
  covers.
- **Documents from before.** A correction or payment of an invoice that has no entry yet needs one first: record the
  invoice as a `DOCUMENT` entry with the rate `ExchangeRate::ofDocument()` reads from its stored totals. Without a
  stored rate record it without one; a review then asks for the historic rate.
- **Refunds and credit notes.** A credit note is a `CORRECTION` with `corrects`; without a rate it takes the historic
  one. The refund is a `PAYMENT` with the direction `OUT` that settles the credit note.
  Without a credit note, as for a chargeback, it settles the invoice and reopens it by its amount.
- **Tax.** Record the VAT as a `TAX` entry with `rateRequired: true` when the report needs the rate itself. The
  `exchangeRate` of `DocumentTotals` stays as it is; `ExchangeRate::forDocument()` gives that shape and throws
  `inexact` rather than round.
- In a transaction that also publishes an event, publish first and record after it.

## Passing on taxes

An order line has one `taxRate`, `taxCode` and `taxAmount`. When the shop states more, `taxComponents` lists every tax
of the line ([Taxes](../taxes.md)). Read it first: `null` means the shop told nothing and your present path
applies, an empty list means no tax applies.

Declare what your target system takes and how a person completes the rest. Then map the components one by one:

```php
<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Tax\TaxComponent;
use Elcreator\aFina\Tax\TaxSupport;

$support = new TaxSupport(
    manualRoute: 'aDemo::global.remedy_tax_by_hand',
    categories: [TaxComponent::STANDARD, TaxComponent::EXEMPT, TaxComponent::REVERSE_CHARGE],
    perLine: 1,
);

foreach ($order->lines as $line) {
    if ($line->taxComponents === null) {
        continue; // the single rate, as before
    }

    $mapping = $support->map($line->taxComponents, fn (TaxComponent $tax) => $taxIds[$tax->category][$tax->rate] ?? null);

    if (!$mapping->complete()) {
        return DeliveryOutcome::permanent("Line {$line->lineKey}: " . $mapping->message(), $support->manualRoute, $mapping->gaps[0]->code);
    }

    // $mapping->targets has the counterpart of every component, by its position in the list.
}
```

- Send nothing of an order with a gap. Do not leave the tax out, send 0 % or take the jurisdiction from the currency.
- `TaxTotals::of()` gives the net, taxes, gross, withheld and payable amounts of a line, `TaxTotals::merge()` the sums
  per tax of a document. An amount is `null` when it depends on an unknown fact. A tax whose category, direction,
  jurisdiction, rate, inclusion or source code is unknown is not summed: each stays an entry to handle by itself.
- The components of `totals` are the whole order's, lines and shipping included: compare with them, do not add them to
  those of the lines. A tax withheld from the whole order is only there.
- When the target rounds by document and the shop by line, or the other way round, use `TaxMath::allocate()` and
  `TaxMath::difference()` instead of an own rounding.

On the document you record, state the taxes as the issuing system printed them:

```php
<?php

use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Tax\TaxComponent;

// 100.00 plus 21 % VAT, 15 % income tax withheld by the customer: 121.00 gross, 106.00 payable.
$totals = new DocumentTotals(
    total: new Money(10600, 'EUR'),
    taxBase: new Money(10000, 'EUR'),
    vat: new Money(2100, 'EUR'),
    taxComponents: [
        new TaxComponent(TaxComponent::STANDARD, TaxComponent::ADDED, 'ES', new Money(10000, 'EUR'), '21', new Money(2100, 'EUR'), included: false),
        new TaxComponent(TaxComponent::WITHHOLDING, TaxComponent::WITHHELD, 'ES', new Money(10000, 'EUR'), '15', new Money(1500, 'EUR'), sourceCode: 'IRPF15'),
    ],
    gross: new Money(12100, 'EUR'),
    withheld: new Money(1500, 'EUR'),
);
```

## Passing on service periods

`OrderLine::$servicePeriods` says for which time a line is sold ([Service periods](../service-periods.md)). `null` means
that the shop told nothing and your present path applies; an empty list means that the line has no service period.
The register has the same periods also for subscriptions without a shop, and everything that changed them later.

Declare what your target system takes and how a person completes the rest:

```php
<?php

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Elcreator\aFina\ServicePeriods\ServicePeriodQueries;
use Elcreator\aFina\ServicePeriods\ServicePeriodSupport;

$support = new ServicePeriodSupport(
    manualRoute: 'aDemo::global.remedy_service_period_by_hand',
    kinds: [ServicePeriod::SERVICE],
    perLine: 1,
);

foreach ($order->lines as $line) {
    $gaps = $support->gaps($line->servicePeriods ?? []);

    foreach ($gaps as $gap) {
        $notes[] = $gap->message(); // and $gap->manualRoute: tell the operator, send no date
    }

    if ($gaps === [] && ($line->servicePeriods ?? []) !== []) {
        $period = $line->servicePeriods[0];
        $dates = [$period->firstDay(), $period->lastDay()]; // calendar days in the zone of the source
    }
}

// With or without a shop, as the payment allocation names the order:
$paidPeriod = Subject::of(['source' => 'subscriptions', 'entity_type' => 'subscription_period', 'entity_id' => $periodId]);
$records = app(ServicePeriodQueries::class)->forOrder('live', $paidPeriod);
$history = app(ServicePeriodQueries::class)->history('live', $records[0]->period->key());
```

- Send no date of a period with a gap. Do not take the order, invoice or payment date instead, and do not leave an
  ended or credited interval out silently.
- Whether an invoice without its service dates may be sent is a setting of your package with a safe default, not a
  decision of aFina. Name the missing period to the operator in either case.
- Do not change an issued invoice when a period is ended later. The change is an entry of its own, with its own document
  when the issuing system makes one.
- Send the dates as facts. Leave the spreading of income to the accounting system, and create no such entry yourself.
- On the document you record, pass in `DocumentChange::$servicePeriods` the intervals the issuing system printed, with
  the keys the order has. The amounts of `ended` and `credit` entries are negative also where a credit note prints them
  without a sign.
- The register publishes no event and wakes no parked delivery. Read it when you handle the order, the document, the
  refund or the change of the subscription; a change without any of these reaches the accountant with the export.

## Posting into open periods

Check each entry you write into a ledger with `Periods\PeriodRegistry` (see [Accounting periods](../accounting-periods.md)).
It is optional: a connector that does not call it works as before.

```php
<?php

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Periods\AccountingDate;
use Elcreator\aFina\Periods\AccountingDates;
use Elcreator\aFina\Periods\Ledger;
use Elcreator\aFina\Periods\Period;
use Elcreator\aFina\Periods\PeriodRegistry;
use Elcreator\aFina\Periods\PostingPlan;
use Elcreator\aFina\Periods\PostingRecord;

$periods = app(PeriodRegistry::class);
$order = Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $orderId]);
$ledger = new Ledger('zoho', 'live', entity: $organizationId, connectionId: $connection->id());

// 1. Ask the accounting system, when it can tell. Without such a call report nothing: the period is then unknown.
$askedAt = new DateTimeImmutable();                       // before the request
$periods->report($ledger, Period::lockedThrough($api->lockDate()), $zone, 'zoho_transaction_lock', $askedAt);

// 2. Plan the posting at every attempt, with the same event key and the same dates.
$posting = $periods->plan(new PostingPlan(
    ledger: $ledger,
    eventKey: "credit_note:refund:{$refundId}",
    purpose: 'credit_note',
    dates: new AccountingDates(
        issue: new AccountingDate($invoiceDate, $zone, 'zoho_invoice'),                 // as the source wrote it
        posting: AccountingDate::ofInstant($event->occurred_at, $zone, 'shop_refund'),  // never the current time
        correction: AccountingDate::ofInstant($event->occurred_at, $zone, 'shop_refund'),
    ),
    required: [AccountingDates::ISSUE],                   // a missing one waits; posting is always required
    refusesLocked: true,                                  // only when the system is known to refuse by itself
    adjustable: true,                                     // you can post it on another day, and the ledger's rules permit it
    deadlines: [new DocumentDeadline('correct_by', $correctBy, $zone, $basis)],
    documentId: $documentId,
    orders: [$order],
));

// 3. Right before the write.
$posting = $periods->begin($posting->id);

if ($posting->done()) {
    return DeliveryOutcome::succeeded(['id' => $posting->reference]);
}

if (!$posting->sending()) {                               // a decision or an opened period wakes it
    return DeliveryOutcome::park($posting->reviewCode, 'The posting waits for its period.', $order->toArray(),
        wakeAt: isset($posting->heldUntil) ? new DateTimeImmutable($posting->heldUntil) : null); // not set on an older aFina
}

// 4. Write under the key of the posting, on its day.
$result = app(OperationRunner::class)->run(
    new OperationRequest("zoho/post/{$posting->key}", OperationClass::NORMAL_WRITE, ['date' => $posting->postingDate->date], 'postings',
        recovery: RecoveryStrategy::QUERY),
    function ($op) use ($api, $posting) {
        try {
            return $api->createCreditNote($posting->postingDate->date, adjusts: $posting->adjusts(), key: $op->idempotencyKey);
        } catch (PeriodLockedByProvider) {
            throw new OperationRejectedException('PERIOD_REFUSED');
        }
    },
    $findByKey,
);

// 5. Tell the outcome. Unknown: say nothing, the next attempt finds the same key.
if ($result->succeeded()) {
    $periods->posted($posting->id, $posting->key, $result->result['id']);
} elseif ($result->state === OperationState::FAILED) {
    str_contains((string) $result->error, 'PERIOD_REFUSED')
        ? $periods->rejected($posting->id, $posting->key, 'PERIOD_REFUSED')   // the next attempt parks at step 3
        : $periods->notPosted($posting->id, $posting->key, (string) $result->error);
}
```

- **The posting day is stable.** Take it from the event or the source document. A day from the current time would differ
  at a retry after midnight, and `plan()` refuses it with `PeriodException` and the reason `dates_changed`.
- **Give only dates you have.** Leave the others out; do not fill one with another or with today. Missing dates can be
  added by a later `plan()`.
- **The zone is that of the books**, the same for the posting day and the report.
- **`refusesLocked`** is a promise about the remote system. Leave it false while that is not verified: an unknown period
  then asks a person instead of writing into closed books.
- **`adjustable`** offers the operator a later day. The entry must then say that it adjusts an earlier one
  (`adjusts()`), and the document keeps its legal dates.
- **An entry handed to the accountant** comes back as `done()` with the status `PostingRecord::EXTERNAL`. Keep its
  reference, for reconciliation; do not post it. A person can undo a link that an agent made: the posting then waits
  again, so ask `begin()` at every attempt and never rely on a reference you stored.
- **An adjustment an agent decided is held first** ([Decided by agents](../accounting-periods.md#decided-by-agents)): `begin()`
  leaves it `waiting` with the code `DECISION_HELD` until `heldUntil`. Pass that time as `wakeAt`; without it the delivery
  runs at its next safety recheck, up to `delivery.park.recheck_max_minutes` later. A release wakes it at once.
- **Two ledgers** locked by themselves, such as sales and VAT, are two `Ledger` objects and two postings.
- In a transaction that also publishes an event, publish first. Make the remote call outside of any transaction.

## Reading orders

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
- `shippingMethod` with the code `ShippingMethod::ELECTRONIC`: nothing is shipped and something is delivered
  electronically. `electronicReason` on a line says why (`ElectronicReason::ALL`: `gift_card`, `subscription`,
  `digital`), also in a mixed order. The delivery country of such lines is `electronicCountry()`, the payer's, also `electronic_delivery.country`. To tell a
  changed order, compare `lines` and `shipping_method` of `toArray()`, not `electronic_delivery`. See [Electronic
  delivery](../scommerce-adapter.md#electronic-delivery).
- `paymentSchedule`: a list of `PaymentInstallment` (`id`, `kind`, `amount`, `due`, `label`), `null` for an order
  paid in one payment.
- `meta` (allowlisted, non-personal keys only), `lang` and `domain`.
- `paymentMethod` (`PaymentMethod`: `code`, `kind`, `provider`, `label`): the method the buyer chose, `null` when
  the order stored none. `kind` is one of `PaymentMethod::KINDS` (`bank_transfer`, `card`, `cash_on_delivery`,
  `cash`, `wallet`, `other`), or `null` when the site did not classify the code. Not personal data.
- On lines: `variantSku` (the effective SKU when it differs from the product SKU), `unitPriceNet`, `unitPriceGross`,
  `taxNet` and `taxGross`.

Line `gtin` is the item's EAN/GTIN (digits), `shippingMethod` is `{code, name, tax_code}` of the delivery method and
`totals.discount_net` is the order discount without tax. A line's `unit_price` is before any discount and
`discount_amount` is positive, in the line's price mode. Every field is optional: read it as `null` when a source does
not give it. `Commerce\OrderSources::names()` lists the order sources of the site, for validating a mapping `source`.

Where each field comes from in sCommerce, and which ones it never stores, is in [Order snapshot
fields](../scommerce-adapter.md#order-snapshot-fields). After upgrading to the release that added `gtin`,
`discount_net` and `shippingMethod`, every existing order whose snapshot carries one of them emits exactly one
`OrderUpdated` the next time it is mapped; in practice nearly every sCommerce order, because the shipping method is
filled. Handle `OrderUpdated` idempotently. Likewise an order stored before the payment method that has one gets one
`OrderUpdated` on its next save, carrying the method. Other orders whose content is otherwise unchanged publish none.

### What an event did to the order status

`OrderUpdated` says that the order changed, not what changed. An order cancelled a month ago sends one too when its
note is edited. Before an action you cannot take back, such as a credit note, ask `OrderStatusHistoryInterface`. aFina
binds it on every site, also without a shop. Do not read the `afina_source_journal` table yourself.

```php
<?php

use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;

$history = $app->make(OrderStatusHistoryInterface::class);
$cancelled = [6]; // the shop's own codes, from your settings

$change = $history->change($event);

if ($change->entered($cancelled) === true) {
    // This event cancelled the order, at $change->at (UTC).
} elseif ($change->entered($cancelled) === null) {
    // Not known: leave it to a person.
}

// Without an event, e.g. in a reconcile; $order is an OrderSnapshot.
$last = $history->lastEntered($order->source, $order->environment, $order->localId, $cancelled);
```

- `change(IntegrationEvent)` always returns an `OrderStatusChange`: `before` and `after` (the shop's own status
  codes), `at`, `eventId`, `environment` and `revision`. It does not read the payload, so it works with a minimised
  event.
- `before` is `null` for the first change aFina recorded of an order. `before` and `after` are `null` after a subject
  erasure. Every field is `null` for an event without a recorded change: one that is not about an order, or one from a
  source that keeps no journal.
- `entered($statuses)` is `true` when the change took the order from a status outside the list into it, `false` when it
  did not, and `null` when that is not known. Do not treat `null` as `false`.
- `lastEntered($source, $environment, $localId, $statuses)` returns the order's latest such change, or `null` when the
  records do not show it. A change from one listed status to another does not count. The order may have left the
  statuses since, so check its current status too. An erased change that could be a later one also gives `null`, not an
  older cancellation. It looks at the newest 1,000 changes of the order.
- `at` is when aFina recorded the change. For a write that only the scan sees, that is up to a minute or more after it,
  and several changes between two scans are one change. Entries written before this interface existed hold only the
  site's local time: their `at` can be an hour off when the clocks went back, and is off by the difference if the
  site's time zone was changed since.
- A soft-deleted order keeps its status: look at `deleted` in the snapshot.
- Missing data never throws. A failing database does, so let the delivery retry.
- Another order source gets both methods by writing its changes to the journal as the bundled adapter does
  (`aggregate_key` `order:<local id>`, snapshots with `status`, the time in UTC in `recorded_at`), or by binding its own `OrderStatusHistoryInterface`.

## Reference

- [Delivery to consumers](../delivery.md)
- [Parked deliveries](../delivery.md#parked-deliveries)
- [Operations with an external service](../operations.md#operations)
- [Document register](../legal-documents.md)
- [Foreign exchange](../foreign-exchange.md)
- [Taxes](../taxes.md)
- [Accounting periods](../accounting-periods.md)
- [Service periods](../service-periods.md)

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](../videos.md):

- [A failed delivery with a remedy](../videos.md#a-failed-delivery-with-a-remedy)
- [Retry with a reason](../videos.md#retry-with-a-reason)
- [Close without delivery](../videos.md#close-without-delivery)
- [A mapping fixes the export](../videos.md#a-mapping-fixes-the-export)
- [Consumers](../videos.md#consumers)
- [ERP outage: export paused](../videos.md#erp-outage-export-paused)
- [ERP outage: the agent's view](../videos.md#erp-outage-the-agents-view)
- [ERP back: exported once](../videos.md#erp-back-exported-once)
- [An agent finds an unmapped product](../videos.md#an-agent-finds-an-unmapped-product)
- [An agent saves a mapping](../videos.md#an-agent-saves-a-mapping)

Coming soon: Legal document issued (Fakturoid); eFaktura document and deadline; aZoho export of an order.
