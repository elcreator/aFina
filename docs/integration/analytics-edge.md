# Analytics and edge consumers

## Who this is for

Developers of consumers that only read: analytics, edge caches, connectors that receive signed webhooks without a checkout.

## Steps

1. Receive only the fields you need: [Minimisation: what your consumer sees](#minimisation-what-your-consumer-sees).
2. Answer export and erasure requests: [Data subjects](#data-subjects).
3. Record what you learn as facts: [Facts](#facts) and [Reading kernel state](#reading-kernel-state).
4. Receive signed notifications: [Connector webhooks](#connector-webhooks).
5. Consume payment events: [Consuming payment events](#consuming-payment-events).

## Minimisation: what your consumer sees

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
guessing. See [Data minimisation and data subjects](../privacy.md#data-minimisation-and-data-subjects).

A statistics consumer needs no list of paths: the preset `Minimiser::ANALYTICS` (`'mode' => 'analytics'`) is the
observe view plus `method_code` and the order link of each allocation (`commerce_source`, `order_local_id`). That is
enough to count conversions with their value, and says nothing about the payer or the provider account. It is meant
for a statistics consumer such as aAnalytics; see
[Consuming payment facts for analytics](../payment-events.md#consuming-payment-facts-for-analytics).

The observe and analytics views keep the `backfill: true` marker of orders loaded from the shop's history (see
[Orders from before aFina](scommerce-shop.md#orders-from-before-afina)). An allowlist policy needs `/backfill` in its list to see it.
They also keep an order's `payment_method` (`code`, `kind`, `provider`, `label`), which is not personal data; an
allowlist policy lists `/payment_method`.

### Data subjects

When the owner looks up, exports or erases the data of one person with `afina:subject:find|export|erase`, aFina
covers its own tables: events, deliveries, facts, webhook receipts, source copies and external references. It
expands the subject through external references, so bind your remote ids to local ones with
`ExternalReferenceRepository::attach()`: then a local customer leads to its id in your service and back. After an
erasure aFina refuses to bind an erased identifier again (`ReferenceErasedException`), so a replayed import cannot bring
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

See [Data minimisation and data subjects](../privacy.md#data-minimisation-and-data-subjects).


## Facts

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
`PaymentEvents` instead of your own type (see [Publishing payment events](payment-provider.md#publishing-payment-events)). See
[Events](../events.md#events) and [Facts and connector webhooks](../payment-events.md#facts-and-connector-webhooks). To find a recorded fact later, such as the capture a refund
belongs to, use `FactQueries` ([Reading kernel state](analytics-edge.md#reading-kernel-state)).

## Reading kernel state

Packages never query `afina_*` tables, not even to read them: the columns are the kernel's to change. Everything a
package needs to show or decide comes from these services. Resolve them from the container or take them in your
constructor; they return read-only objects and change nothing.

| What you need | Call |
| --- | --- |
| Deliveries of your consumer by status | `Delivery\DeliveryQueries::statusCounts($consumerId)`: every `DeliveryStatus` value, 0 when none |
| Your delivery of one event | `DeliveryQueries::find($consumerId, $eventId, $withPayload)`: a `DeliveryRecord` or null |
| Your delivery of one event, locked while you store a decision it waits for | `Delivery\Parking::hold($consumerId, $eventId)` in your transaction, then `wakeHeld($delivery)`. See [Hold a delivery](../delivery.md#hold-a-delivery) |
| Whether another consumer has done its part for an event | `DeliveryQueries::statusOf($consumerId, $eventId)`: the status only, or null |
| Your deliveries by status, event type, source, entity or error text | `DeliveryQueries::list(DeliveryFilter, $limit, $offset)` |
| Whether your consumer is paused | `DeliveryQueries::pause($consumerId)`: a `ConsumerPauseState` |
| A fact recorded earlier | `Facts\FactQueries::find(...)` or `findByAlias(...)`: a `StoredFact` or null |
| The local side of many remote ids | `References\ExternalReferenceRepository::reverseMany(...)`: live bindings only |
| The live references of one scope, page by page | `ExternalReferenceRepository::page($provider, $entityType, $connectionId, $environment, $afterId)`: by id, at most 500 a page. See [External references](accounting-erp.md#external-references) |
| Whether a connection holds external references | `ExternalReferenceRepository::existsForConnection($connectionId)`: detached ones too |
| The payments of an order (Finance) | `Finance\Payments\PaymentQueries::forOrder($orderId, $environment)`, optionally with `commerceSource`, `orderLocalType` and `offset` for paging: none without Finance. `PaymentRecord::$pendingStage` tells a pending payment the customer has finished (`processing`) from one only opened (`awaiting_customer`). `$methodCode` is the payment method, `$orderLocalType` the kind of order, and `$treatment` how a voucher payment is treated now, with its role ([Treatment](../payment-events.md#treatment)) |
| The money of an order that was submitted or captured but is not in the shop's ledger yet (Finance) | `PaymentQueries::onItsWay(new OrderIdentity(...))`, inside the transaction that takes other money for the order: a `MoneyOnItsWay`. See [Money of an order on its way](../finance.md#money-of-an-order-on-its-way) |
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

## Connector webhooks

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
  secret. aFina then refuses an event for another environment than the connection's. If the body carries a secret
  (a verification token, say), also pass `storedBody`: a copy without it, which aFina stores (with
  `webhooks.store_body`) and hands to the processor instead of the raw body.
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

  See [Events for external listeners](../events.md#events-for-external-listeners).

This is the connector route. Payment providers use Finance's own webhook route and contract (section 9).


## Consuming payment events

Finance publishes `PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` through the outbox
(`Finance\Events\PaymentCaptured::TYPE` and so on), and other packages publish them under the same contract.
Subscribe to them like any event. Their payloads carry `provider`, `ledger_kind`, `method_code`, `environment`,
`allocations` (`commerce_source`, `order_local_id`) and `fees`, which is what a connector usually needs to find the
order; the README lists every member. Read the common members only, and `extras` only for a source you know. Your
consumer gets a minimised view, so read it with `PaymentFact::fromEvent($event, lenient: true)`, which never throws
on a missing member. Test payments reach only consumers that declared the test environment.

## Reference

- [Data minimisation](../privacy.md)
- [Payment events and facts](../payment-events.md#payment-events)
- [Status and throttling](../connections.md#connection-status-and-throttling)

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](../videos.md):

- [Consumers](../videos.md#consumers)

Coming soon: Consuming payment facts for analytics; Data subjects and minimisation; Connection throttling and status.
