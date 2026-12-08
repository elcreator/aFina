# aFina

The finance integration kernel for [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5.9+. It moves a
shop's money and its records (payments, refunds, invoices and other legal documents, accounting entries) reliably
between the site and payment, invoicing and accounting services, through durable events, connections and
recoverable operations. It is not a general-purpose integration bus: everything it carries relates to finances.

> **Status: early releases (0.1.x).** APIs can still change between minor versions; pin a version.

Integrating a package: [docs/integration.md](docs/integration.md). The `afina_` table prefix belongs to the kernel:
packages name their tables with their own prefix (`bmc_`, `avoucher_`, `adolibarr_`) and never read or write
`afina_*` tables, only through the kernel's services and [read APIs](docs/integration.md#reading-kernel-state).

## Requirements

- PHP 8.3+ with `ext-json`, `ext-mbstring`, `ext-openssl` and `ext-pdo`
- Evolution CMS 3.5.9+

Optional, never required:

- `ext-sodium`: signing for the optional hosted transport. Without it, that capability stays disabled and local
  direct mode keeps working.
- sCommerce (needs PHP 8.4): an optional read adapter loads only when the sCommerce order model exists; see
  "sCommerce adapter". The kernel does not require sCommerce.
- Finance providers: the kernel installs and runs without any of them.

## Installation

aFina is a Composer package that you install into an Evolution CMS core. Its service provider registers itself
through Laravel package discovery. Public defaults live in `config/aFina.php`
and are merged under `cms.settings.aFina`. Credentials never go into configuration files.

### Scheduled tasks

aFina adds these commands to the CMS scheduler, each every minute without overlapping:

| Command | Registered | What it does |
| --- | --- | --- |
| `afina:jobs:drain` | always | runs queued background jobs (see "Background jobs") |
| `afina:scommerce:scan` | with the sCommerce adapter | publishes order changes no other path reported (see "sCommerce adapter") |
| `afina:finance-receipts` | with Finance | settles stored payment webhook receipts that are due (by hand also lists, replays and dismisses quarantined ones, see "Finance") |
| `afina:finance:recover` | with Finance | resolves refunds whose outcome is unknown or pending |

They run only if the server's cron calls the CMS scheduler every minute, for example:

```
* * * * * cd /path/to/site/core && php artisan schedule:run >> /dev/null 2>&1
```

`afina:deliver` is not scheduled: give it its own cron line or keep it running under a supervisor (see "Delivery").

## Secrets

Connection credentials are encrypted with AES-256-GCM (`ext-openssl`). The key comes from the `AFINA_SECRET`
environment variable, or else from `core/custom/afina.secret`: 32 random bytes encoded as base64 or hex. Keep that
file out of version control and web-readable backups. A missing key fails closed. To rotate, set the new key in
`AFINA_SECRET` and the old one in `AFINA_SECRET_PREVIOUS` (comma-separated, at most three); values are rewritten
under the new key when read or by the rotation run, after which the old key can be removed. Changing keys needs a
restart of long-running workers.

## Events

`Elcreator\aFina\Events` holds the protocol v1 envelope (`IntegrationEvent`), the stored form with transport
metadata (`EventRecord`), RFC 8785 canonical JSON (`Jcs`) and `Money` in minor units. Optional envelope members are
present with a value or omitted, never null. The canonical payload is limited to 256 KiB. The protocol vectors used by
the tests live in `tests/fixtures/protocol`.

`EventPublisher::publish()` is a transactional outbox. It writes the event and one queued delivery per subscribed
consumer (`SubscriptionRegistry`) on the kernel database connection. Called inside an open transaction on that same
connection, it joins it, so a rollback leaves nothing behind. `stream_seq` is taken from a locked counter row, so
positions follow commit order without gaps. The cost is that concurrent publishers wait for each other's commit, so
publish late in the source transaction. `aggregate_seq` counts per `(source, source_entity_type, source_entity_id)`.
Each record carries the residency label from the `residency` setting.

## Payment events

`PaymentCaptured`, `PaymentRefunded` and `PaymentFailed` share one payload contract, version 1, whatever their
`source`: Finance, a donation connector or any other package. The JSON Schema is
[resources/schemas/payment-events.v1.json](resources/schemas/payment-events.v1.json); the PHP side is
`Events\Payments\PaymentContract`. The outbox refuses such an event that breaks the contract before it writes
anything, with an `InvalidEventException` that names every offending member (`/payload/fees is required`).

| Member | Type | Notes |
| --- | --- | --- |
| `amount_minor` | integer ≥ 1 | Minor units of `currency`. Required. |
| `currency` | ISO 4217 code | Required. |
| `ledger_kind` | `deposit`, `final` or `manual` | Required. A refund keeps the kind of its capture. |
| `provider` | lowercase id | Required. The provider or internal source, e.g. `stripe`, `giftcard`. |
| `provider_ref` | string | Required. The provider's id of this money movement; null only in a `PaymentFailed` whose create the provider refused. |
| `environment` | `live` or `test` | Required. Fan-out follows it. |
| `allocations` | list | Required, empty when the money pays no order (a donation). Items: `commerce_source`, `order_local_id`, optional `amount_minor` and `allocation_id`; together never more than `amount_minor`. |
| `fees` | list | Required, empty when the provider reported none. Items: `amount_minor`, `currency` (may differ from the payment's) and `kind` (`processing`, `platform` or another lowercase code). |
| `method_code` | string | Optional. |
| `fact_id` | string | Optional. The canonical fact of this money movement. |
| `refund_of` | object | `PaymentRefunded` only: the capture by `fact_id`, `provider_ref` or both. |
| `lines` | list | `PaymentRefunded` only: `line_key`, `amount_minor`, optional `quantity` (decimal string). |
| `backfill` | `true` | Optional history marker. |
| `extras` | object | Optional, omitted when empty: everything only one source knows. |

The other members are named by the schema per type and are optional: `payment_id`, `provider_account` and, Finance's,
`transaction_id`, `context`, `captured_at` (`PaymentCaptured`, which also keeps `parent_fact_id: null`),
`refund_id`, `parent_fact_id`, `parent_provider_ref`, `refunded_at`, `reason` (`PaymentRefunded`), and `status`
(`failed`), `outcome`, `reason`, `failed_at` (`PaymentFailed`). Any other member is refused: source-specific data
goes into `extras`.

- **Consumers** (aDolibarr, aZoho, aAnalytics) read the common members only, and `extras` only for a source they
  know. Minimisation keeps `extras` away from them: observe and analytics drop it with `fees`, and an allowlist keeps
  it only when a pointer names `/extras` (a `*` in an allowlist never matches it; masks such as `/*/email` still
  apply inside an allowed `extras`).
- **Orders without a commerce source.** A Finance payment stored before initiation required a commerce source
  may name an order without one. Its money is still recorded, but the events carry no allocation for it: the order
  id is in `extras.unallocated_order` (`order_local_id`, `reason: no_commerce_source`), so no consumer acts on an
  order of an unknown system.
- **Typed reading.** `PaymentFact::fromEvent()` returns the typed payload (`money()`, `allocations`, `fees`,
  `feesIn()`, `refundOf`, `lines`, `extras`, and the type's other members in `details`) and refuses a payload that
  breaks the contract. With `lenient: true` it never throws: use it for a minimised view and for history stored
  before the contract. Missing members get neutral defaults (no `environment` reads as live), unreadable items are
  skipped, unknown members land in `extras` under their own name and every problem is listed in `violations`.

  ```php
  use Elcreator\aFina\Events\Payments\PaymentFact;

  $fact = PaymentFact::fromEvent($event, lenient: true);
  $fee = $fact->feesIn($fact->currency);  // fees reported in the payment's currency
  $orders = array_map(static fn ($a) => $a->orderLocalId, $fact->allocations);
  ```

- **Publishing.** Build the event with `PaymentEvents::captured()`, `refunded()` or `failed()`, which throw at once
  for a payload that breaks the contract (see
  [Publishing payment events](docs/integration.md#publishing-payment-events)).

## Delivery

`php artisan afina:deliver` hands queued deliveries to the subscribers registered in that process. A subscriber
implements `Elcreator\aFina\Delivery\EventSubscriberInterface` and is added with `SubscriptionRegistry::register()`.
Its `handle()` returns a `DeliveryOutcome`. It throws `RetryableIntegrationException` for transient failures and
`PermanentIntegrationException`, with a remedy, for failures a retry cannot fix. When its service is down (cannot be
reached, timed out, answers that it is unavailable) it throws `ServiceUnavailableException`, a retryable exception
that waits and pauses the consumer instead (see **Service outages**). Any other throwable counts as transient. A
delivery can run more than once, so subscriber effects must be idempotent on the event id.

- **Bounded runs.** Each run attempts every due delivery at most once, up to `--limit` (default 100). With
  `--max-seconds=N` it keeps polling for N seconds. The CMS scheduler does not run it: give it its own cron line
  or keep it running under a supervisor.
- **Leases and fencing.** A claim moves the row to `running` with a random lease token and `lease_until`. The
  outcome write matches that token, so after a lease runs out and another worker reclaims the row, the first worker
  cannot complete, retry or bury it.
- **Retries.** A transient failure retries after `base * 2^(attempt-1)` seconds, capped and with jitter down to half
  of that. A permanent failure goes `dead` at once, and so does a delivery that runs out of `max_attempts`. If the
  final attempt loses its lease, for example because the subscriber crashed the worker, the row also goes `dead`
  instead of running again. The last error keeps the exception class and message only, with credentials masked,
  and is capped at 1000 bytes. The remedy of a permanent failure is kept apart in `afina_deliveries.remedy`: a
  translation key such as `aDolibarr::global.error_order_source_missing` as it is, or plain text. It is translated
  only when shown (`Delivery\Remedy::text()`, in the current language with English as the fallback; an unknown key
  is shown as it is), and `afina:deliver` lists the deliveries it buried with their remedy. The code at the head of
  the error (`UNMAPPED_PRODUCT` in `PermanentIntegrationException: UNMAPPED_PRODUCT: ...`) is stored in the indexed
  `afina_deliveries.error_code`; rows from before that column have it null and are parsed when shown.
- **Order.** A consumer receives event n+1 of an aggregate only after its delivery of event n is `succeeded` or
  `ignored`. A failing or dead delivery holds back later events of that aggregate for that consumer only. Other
  consumers and other aggregates carry on. This applies to the `live` lane; see **Lanes**.
- **Lanes.** Each delivery is `live` (fan-out when the event is published) or `history` (older events created by a
  catch-up, see **History** under Optional transport). A claim round takes live deliveries first. History deliveries
  go only with what is left of the round, one batch per consumer at a time, at most `transport.history.max_per_minute`
  rows a minute across all workers, with a pause between batches. History keeps stream order but not aggregate order:
  a live delivery never waits for a history one, and a history delivery never waits for a live one. The service drops
  duplicates by event id. A consumer pause (see **Service outages**) stops both lanes.
  `DeliveryOperations::pauseHistory($consumerId, $actorId, $reason)` stops only the history lane until
  `resumeHistory()`, and both actions are recorded in `afina_delivery_actions`.
- **Operators.** `DeliveryOperations::redeliver()` queues a `dead` or `ignored` delivery again, on the same row and
  event id, with a fresh attempt budget and wait limit. `ignore()` settles a `queued`, `retry`, `parked` or `dead` delivery
  without running it. Both require an operator id and a reason, which are recorded in `afina_delivery_actions`.
- **Sends and answers.** Each claim counts one send in `afina_deliveries.sends`; unlike `attempts`, a wait gives
  none back, so `sends > 0` means the event was handed out at least once. `answer` (`DeliveryAnswer`) says what the
  last send got: `held` (succeeded), `not_held` (rejected, deferred, or nothing sent because the service was
  inactive) or `unknown` (being sent, a push that threw, no receipt, or a worker that died); null means never sent.
- **Health.** Each run writes a heartbeat with its counters to `afina_heartbeats` (`Heartbeat::isFresh()`), including
  `waiting` (deliveries that waited for free in this run), `probes`, `history` (history deliveries claimed), `paused`
  (paused consumers handled by the process) and `paused_pending` (their queued, retrying or parked deliveries), and
  `parked` (deliveries parked or parked again in this run).
- **Service outages.** A subscriber can return `DeliveryOutcome::wait()` (`inactive`, `deferred` or `no_receipt`) when
  its service is not taking events. Throwing `ServiceUnavailableException` (with an optional Retry-After) is the same
  as returning an `inactive` wait: connectors throw it for connection failures, timeouts and 503 answers of their
  service, and keep plain `RetryableIntegrationException` for errors of one event, which must never stop the whole
  consumer. The delivery stays `retry` without using up an attempt (see **Wait limit** below), and is due again
  after the service's Retry-After or one probe interval. Only real errors (exceptions, invalid answers) use up
  attempts, and only a permanent failure or running out of attempts makes a delivery `dead`, so a consumer that only
  throws retryable errors during an outage keeps running and spends its attempts. An `inactive` answer pauses the
  consumer at once, and so do `delivery.pause.after_waits` waits in a row without a success. No worker claims a paused
  consumer's deliveries, except one probe delivery every `delivery.pause.probe_minutes` (5 by default), taken by
  exactly one worker. Any answer to the probe other than a wait lifts the pause: a success, but also an error of that
  one event, such as an unmapped product. The probe delivery then retries or goes dead as usual, and the other
  deliveries go on. The pause state lives in `afina_consumer_pauses` and is shared by every worker.
  `ConsumerPauses::all()` shows it. `DeliveryOperations::resume($consumerId, $actorId, $reason)` lifts a pause at once
  and records it in `afina_delivery_actions` with an empty `delivery_id` and the `consumer_id`. A delivery still waits
  for its own due time. With batches, waits are counted per push: a push of ten deferred deliveries is one wait. When
  the service takes part of a push and defers the rest, the consumer is not paused. Instead, none of its deliveries
  are claimed until the longest Retry-After has passed. After a history push, only the history lane waits.
- **Wait limit.** An `inactive` wait (the service is down, `ServiceUnavailableException`) never costs an attempt and
  never counts for the limit, however long the outage lasts, also as the answer to a probe. Waits of one delivery
  while the service is up (`deferred`, `no_receipt`) are free only up to `delivery.wait_limit.waits` of them (50 by
  default) and `delivery.wait_limit.hours` after the first of them (24 by default), both counted since the delivery
  was last queued (0 turns a limit off). Past either, such a wait is a plain retry: it uses up an attempt, retries
  with the backoff (or the Retry-After), does not count for the consumer's pause, and as the answer to a probe it
  lifts the pause. A delivery that runs out of attempts this way goes `dead` with the log code `waits_exhausted`; its
  error ends with "Gave up after N attempts and M waits". `afina_deliveries.waits` and `first_wait_at` keep the count
  and the time.
- **Logs.** Delivery logs go to the site's PSR-3 logger, the `log` service in EVO, or to the channel named in
  `delivery.log_channel`. Without a logger nothing is logged. Each record is a fixed message with a context of
  ids, codes, counts and durations only. Service texts, errors and payloads are never logged:
  - warning `aFina delivery consumer paused`: `consumer_id`, `reason`, `waits`, `probe_seconds`, `event_id`;
  - info `aFina delivery consumer resumed`: `consumer_id`, `reason`, `paused_seconds`, `via` (`probe`, `delivery`
    or `operator`);
  - debug `aFina delivery probe`: `consumer_id`, `delivery_id`, `event_id`, `result`, `code`;
  - info `aFina delivery deferred by the service`: at most every `delivery.pause.log_minutes` per consumer, with
    `deferred` (the count since the last summary), `since_seconds` and `retry_after_seconds`;
  - warning `aFina delivery dead`: `consumer_id`, `delivery_id`, `event_id`, `code` (`rejected`, `permanent`,
    `attempts_exhausted`, `waits_exhausted`, `parked_expired`, `lease_expired`, `event_missing`, `event_unreadable` or
    `card_data`) and
    `attempts`;
  - info `aFina delivery history lane paused`: `consumer_id`; info `aFina delivery history lane resumed`:
    `consumer_id`, `paused_seconds`;
  - info `aFina history decided`: `consumer_id`, `decision` (`none` or `days`), `days`, `from_seq`, `to_seq`,
    `events` (in the shared range) and `cancelled` (unsent history deliveries a `none` decision cancelled);
  - info `aFina history catch-up started`: `consumer_id`, `kind` (`history` or `reconnect`), `from_seq`, `to_seq`,
    `events`, and `since` and `until`, the oldest and newest event times in the range;
  - info `aFina history catch-up progress`: at most every `transport.history.log_minutes`, with `kind`, `created`,
    `pending`, `remaining` (stream positions still to scan) and `seconds`;
  - info `aFina history catch-up finished`: `kind`, `from_seq`, `to_seq`, `created`, `seconds` and `stopped`.
- **Views.** `DeliveryWorker::view($eventId, $consumerId)` returns the record exactly as that consumer gets it,
  after its minimisation policy, for example to send the same bytes again.
- **Batches.** A subscriber implementing `BatchRecordSubscriberInterface` gets its claimed deliveries of one claim
  round in a single `handleBatch()` call, up to its `maxBatchSize()`. A live batch never holds two events of one
  aggregate, and each delivery keeps its own lease and outcome. A claim round reads at least the largest batch size
  of the consumers it serves. A `LaneSubscriberInterface` subscriber gets its history deliveries in separate
  `handleHistoryBatch()` calls. `afina:deliver` also holds a partial live batch of such a subscriber until it is full
  or its oldest ready delivery has waited `lingerSeconds()`. A plain `DeliveryWorker::run()` sends whatever is due,
  unless its third argument asks it to linger.
- **Checkpoints.** `Checkpoints\CheckpointRepository` reads and moves `afina_checkpoints` cursors per
  `CheckpointScope`. `advanceWatermark()` and `locked()` hold the scope's row lock, and a watermark never moves back.

The defaults live in the `delivery` section of `config/aFina.php`.

### Parked deliveries

A subscriber that has to wait for a known business condition returns
`DeliveryOutcome::park(string $code, string $reason, array $wakeOn, ?\DateTimeInterface $until = null, ?string $remedy = null)`:

```php
return DeliveryOutcome::park(
    'AWAITING_PAYMENT_RECORD',
    "The shop has not recorded payment {$paymentId} of order {$orderId} yet.",
    ['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $orderId], // or a list of subjects
    remedy: 'aExample::global.remedy_resend_ledger', // optional: what the operator can do meanwhile
);
```

- **Costs nothing.** A park gives the attempt back, never counts for `delivery.wait_limit` and never pauses the
  consumer. The delivery is `parked`, an unsettled status, so later events of the same aggregate still wait for this
  consumer (**Order**). Other aggregates and other consumers carry on.
- **Wakes on events.** `$wakeOn` names the subjects (event `source`, `entity_type`, `entity_id`) whose news may
  change the answer. When any event of such a subject is published, from any source, the outbox makes the delivery
  due in the same transaction (`afina_delivery_wakes` is the index), without polling. An event that arrives while
  the delivery is being handled makes the park due at once. To see such an event, the worker waits after the park
  for publishers still in their transaction. On MySQL and MariaDB it waits at most 3 seconds, its session's
  `innodb_lock_wait_timeout` for that step only, and a park whose wait gives up is made due at once. So while a shop
  transaction that has published runs long, parks on any subject run again every few seconds, and a batch of parks
  waits up to 3 seconds for each. A package whose condition is not an event, such as an
  invoice it created itself, calls `Delivery\Parking::wake($subject, $consumerId)`. Such a call misses a delivery
  that is being handled at that moment, and the recheck then picks it up. An empty `$wakeOn` relies on the recheck
  alone.
- **Safety recheck.** A parked delivery is also tried again after 1 minute, then 2, 4 and so on, up to
  `delivery.park.recheck_max_minutes` (360). A wake does not reset that interval.
- **Deadline.** The deadline is `$until`, but never later than `delivery.park.max_days` (90) after the delivery was
  first parked. `delivery.park.max_days_by_consumer` overrides this per consumer id, where a key ending in `*`
  matches a prefix. A later park can bring the deadline forward, never push it back. The last check runs at the
  deadline. If the subscriber parks again then, the delivery goes `dead` with the error code `PARKED_EXPIRED`
  (logged as `parked_expired`) and a remedy. It keeps its park code, reason and subjects, so it does not disappear
  quietly, and a retry by code filtered by one of those subjects still finds it. Any other outcome ends the park. A later park counts from scratch.
- **Shown.** `afina_deliveries` keeps `park_code`, `park_reason`, `wake_on`, `parked_at`, `parked_until` and
  `park_checks`, and `error_code` holds the park code while the delivery is parked. The Deliveries tab,
  `afina.deliveries` (`status=parked`, field `park`) and health (`queue.parked`) show them. A `$remedy` (a
  translation key of the package or plain text) is kept in `remedy` while the delivery stays parked and shown as
  "what to do"; a park without one, or any other outcome, clears it. An expired park gets the kernel's remedy.
- **Operators.** All of these are idempotent: they change only deliveries that are not due yet, or dead ones. Each
  is recorded in `afina_delivery_actions` with the operator, the reason and the number changed (`affected`), and a
  bulk action also records its filters (`scope`). An action that changes a delivery and its wake rows locks the wake
  rows first, in the publisher's order, so the two cannot deadlock on InnoDB. A bulk action picks its deliveries
  with a plain read and changes them by id, with status, code and due time checked again; a delivery that only
  starts to match during the call is left to the next call.
  - `DeliveryOperations::retryNow($deliveryId, $actorId, $reason): bool` runs a `queued`, `retry` or `parked` delivery
    now and queues a `dead` one again.
  - `retryCode($code, $actorId, $reason, ?array $consumers = null, ?Subject $subject = null): int` retries every
    delivery whose `error_code` or `park_code` is `$code`. Dead ones are queued again with a fresh budget, waiting
    ones become due now, and ignored ones are left alone.
  - `wake(Subject $subject, $actorId, $reason, ?string $consumerId = null): int` makes due the deliveries parked on
    the subject and the waiting deliveries of its own events.
  - `wakeParked(string $consumerId, ?string $connectionId = null, ?string $reason = null, ?string $actorId = null): int`
    makes due the consumer's parked deliveries, for a change that is not an event, such as a routing mapping. With
    `$connectionId`, only those of events of that connection or of none (the shop's). Parked ones only, at most 500
    per call (`WAKE_PARKED_BATCH`); call again for the rest. aFina calls it itself after a mapping is saved and after
    a connection is created, changed or enabled, for the consumers bound to that connection and those bound to none
    in its environment; such calls, without an actor, are recorded as `afina` only when they woke something. MCP:
    `afina.deliveries.wake_parked`.
  - The same actions are in the manager module, MCP (`afina.delivery.retry_now`, `afina.deliveries.retry`,
    `afina.deliveries.wake`) and `php artisan afina:deliveries retry-now|retry|wake` (`--delivery`, `--code`,
    `--subject=source:entity_type:entity_id`, `--consumer`, `--environment`, `--actor`, `--reason`).
  - An environment filter is resolved to the consumers registered for it in that process.

**Which outcome to return:**

- `park`: you wait for a known event of a known record. For example, another consumer records the payment, the
  invoice does not exist yet, or the order is not fully paid yet. It may take days, and nothing is wrong.
- `wait(DEFERRED)`: the service holds this delivery back for a short while and you cannot say why, such as a rate
  limit or a lock. This is capped by the wait limit, so a wait that never ends is caught.
- `retry` (or a retryable exception): something failed. It costs an attempt and goes dead when the attempts run out.

Consumers to move to `park` in their own repositories:

- aDolibarr: `AWAITING_PAYMENT_RECORD`, which is now a retryable error that spends attempts, parked with a wake on
  the order.
- aZoho: the payment defer of up to 60 days while the invoice does not exist yet (§16).

## Operations

`Elcreator\aFina\Operations\OperationRunner::run($request, $effect, $recover)` runs a remote call, such as creating
an invoice or capturing a payment, at most once per idempotency key, and keeps track of it when the outcome is
unknown.

- **Request.** An `OperationRequest` carries the idempotency key, the class (`READ`, `NORMAL_WRITE`,
  `FINANCIAL_WRITE`, `IRREVERSIBLE`), scope, connection, environment, account, target, the canonical body, actor,
  correlation and causation ids, and the declared recovery strategy. Its hash covers class, scope, connection,
  environment, account, target and body. It does not cover actor, correlation or timestamps. Calling again with
  the same key and hash returns the recorded outcome, or the current state while it is still open, even from
  another worker or user. The same key with another hash throws `OperationConflictException`, so a caller cannot
  reuse a key with a lower class. Keys are case-sensitive. The body is stored with secrets masked; the hash is
  taken from the unmasked body.
- **States.** `pending`, `running`, then `succeeded`, `failed`, `unknown` or `cancelled`. The request is recorded
  as `pending` and committed before anything is sent, so a crash at that point only leaves work that is safe to
  run. A claim moves the row to `running` under a lease. The effect runs outside any transaction, and `run()`
  refuses to start inside one. Its outcome is written with a match on the lease token, so a worker whose lease
  was taken over cannot record anything.
- **Effect outcomes.** A return value is stored as the result. `OperationRejectedException` means a definite
  rejection and leads to `failed`. `OperationNotSentException` means the request provably never reached the
  remote, and the operation goes back to `pending`. Any other throwable, such as a timeout, leads to `unknown`.
- **Unknown outcomes.** A `running` operation whose lease runs out is never claimed again, because the remote may
  have applied it, so it becomes `unknown`. An unknown operation is never retried blindly. With
  `RecoveryStrategy::QUERY` the recovery callback asks the remote by natural key or provider idempotency key and
  returns a `Recovery`:
  - `found` settles the operation as succeeded without calling the effect;
  - `failed` settles it as failed;
  - `absent` proves the effect never happened and lets it run again;
  - `inconclusive`, or an exception, leaves it `unknown`.

  With `RecoveryStrategy::NONE`, an unknown operation waits for manual resolution.
- **Irreversible operations** run only with an explicit `LocalAuthorization` (an actor and a reason), which is
  stored with the request. They are refused before anything is recorded.
- **Provider idempotency.** The effect and the recovery callback get an `OperationContext` with the operation id,
  idempotency key, attempt number and `createdAt`, when the operation was first recorded (the same in every attempt;
  null only from a runner that does not know it). Pass the key on as the provider's idempotency key wherever the
  remote supports one, and let a recovery search the remote from `createdAt`, not from now.
- **Last dispatch.** Each time the runner hands an operation to the effect, it first stores the time as
  `afina_operations.last_dispatched_at`, in the same write that claims the row. `OperationContext::$lastDispatchedAt`
  carries it: the current dispatch in the effect, the latest one in a recovery. A request sent then may still be in
  flight for a while, so a provider that concludes "the remote never got it" from an empty search counts that window
  from `lastDispatchedAt`, or from `createdAt` when it is null (never dispatched), never from now. The migration
  that adds the column stamps every unfinished operation (`pending`, `running`, `unknown`) with the migration time:
  such a row may have been sent shortly before the upgrade, long after it was recorded, so its window starts at the
  upgrade, not at `createdAt`.

The lease length is `operations.lease_seconds` in `config/aFina.php` (default 300). Keep it longer than the
slowest remote call: a lease that runs out mid-call turns the operation `unknown` until recovery settles it.

## Background jobs

`Elcreator\aFina\Jobs\TaskQueue` runs background work: `enqueue(JobRequest)`, `requestCancel(JobId)` and
`status(JobId)`. A `JobRequest` names a job type registered in `JobHandlerRegistry`, with a schema version, a JSON
payload of at most 64 KiB, an `ExecutionContext` (source, connection, environment), a deduplication key, a start time,
a `RetryPolicy` and a `PrincipalReference`. A handler implements `JobHandlerInterface::execute()` and returns a
`JobOutcome`. Effects must be idempotent, because a job can run again after a lost lease.

- **Backend.** Evolution CMS 3.5 has no public API to enqueue a generic core task, so every job uses the fallback
  backend: rows in `afina_jobs`, run by `php artisan afina:jobs:drain` (`--limit`, `--max-seconds`). The command is
  registered with the CMS scheduler to run every minute without overlapping, so the CMS cron line is enough.
- **Deduplication.** While a job is queued, running or waiting for a retry, it holds the hash of type, source,
  connection, environment, principal and deduplication key. Enqueueing the same scope and key again returns the same
  job. A job that has not started takes the newer payload. A running or retrying job records it as the pending
  generation, which runs once after the current one settles. A handler that implements `MergesPendingPayload`
  decides how hints merge; otherwise the newest wins. A request with another schema version is refused while the
  job is unfinished. An empty key disables deduplication. Once a job settles, the same key starts a new job.
- **Leases and fencing.** Claims, retries and the burial of a lost final attempt work as for deliveries. A job whose
  lease ran out is claimed again, and every write matches the lease token, so a superseded worker can neither finish
  the job nor extend its lease. Handlers call `JobRuntime::heartbeat()` or `progress()` to extend the lease and
  check `cancellationRequested()`.
- **Cancellation.** A job that has not started is cancelled at once. A running job is asked to stop: any outcome
  other than success then ends as `cancelled`, and so does an expired lease. Hints known at the time of the request
  are dropped; a hint that arrives afterwards still runs.
- **Retries.** Transient failures retry with the job's backoff. A permanent failure, or the last attempt, goes `dead`.
  The remedy of a permanent failure is kept apart in `afina_jobs.remedy` and translated when shown, as for
  deliveries: `JobStatus::$remedy` holds it as stored, `remedyText()` translates it, and `afina:jobs:drain` lists the
  jobs it buried with their remedy.

The lease length and batch size are in the `jobs` section of `config/aFina.php`.

## Facts and connector webhooks

- **Facts.** `CanonicalFactRegistry::record(FactCandidate)` answers `created`, `existing` or `quarantined`. Identity is
  provider + account + environment + kind + receipt id. The same identity with a different amount, currency or account,
  or an alias claimed by another fact, is quarantined (stored as its own `quarantined` row), never accepted. Aliases are
  unique per scope and are resolved under row locks. The canonical event id is allocated here; publishing it is up to
  the caller.
- **Webhooks.** `POST afina/webhooks/{connection public id}` is outside `mgr` and exempt from CSRF for that route only. A
  connector registers a `ConnectorWebhookVerifierInterface` (signature over the raw body, bound to the connection's
  environment) and a processor in `WebhookRegistry`. A bad signature answers 4xx with no receipt; a verified event gets
  a durable receipt (body hash and size, no body unless `webhooks.store_body`) before the 2xx answer. Processing goes
  through `WebhookHandoff`: inline by default, or on the task queue with `webhooks.handoff = queued`, which needs
  `webhooks.store_body` and refuses to start without it. An authentic event that cannot be processed is answered 2xx
  and quarantined. If inline processing crashes, the receipt stays `failed` and the answer is 503, so the sender
  delivers again; a redelivery processes a `received` or `failed` receipt and only acknowledges a settled one. A
  redelivery that keeps its original signed timestamp is accepted past the replay window only when its receipt already
  exists; an unseen stale event is still refused. The queued handoff answers 2xx and leaves the retries to its job. A
  custom handoff reports a crash by also implementing `ReportingWebhookHandoff`; a plain `WebhookHandoff` is answered 2xx.

## Connection status and throttling

For connectors that notice, while working, that their connection needs attention. Both calls take the connection
row lock, leave config, credentials and `config_revision` as they are, and so never cause a revision conflict for an
owner who saves the connection form at the same time.

- **Status.** `ConnectionRepository::transitionStatus($id, $to, $reason = null, $expectFrom = null)` moves the
  connection to one of `Connection::STATUSES`, for example to `needs_reauth` when the provider answers `invalid_grant`
  or reports the token revoked, and back to `active` after a successful re-check. Pass `$expectFrom` with the statuses
  you are allowed to move from (`['active', 'degraded']`): from any other status, such as `disabled` set by the owner,
  it changes nothing and throws `StatusTransitionException` with `current`, `to` and `expected`. A connection already
  in `$to` is returned unchanged, so several workers that hit the same failure change it once and keep the first
  reason. An unknown status, also in `$expectFrom`, throws `InvalidArgumentException`.
- **Reason.** Give a short code or a plain sentence (`invalid_grant`, `Token revoked in Zoho`), never a provider
  response body. Every value stored in the connection's credentials is masked in it, however short, and other
  secret-looking text is scrubbed; if the credentials cannot be decrypted, no reason is kept. It is cut to 255
  bytes and shown to managers and AI agents as `status_reason` with `status_changed_at` (UTC). Keep codes under 32 characters: a longer run of letters, digits
  and underscores looks like a token and is masked. An `upsert()` that changes the status clears the reason.
- **Throttling.** `ConnectionRepository::throttle($id, $until)` records that the provider asked to wait until
  `$until`, for example after a daily rate limit or a 429 with a long Retry-After. The window only grows: an earlier
  `$until` than a stored one that has not passed yet changes nothing, so workers that got different Retry-After values
  keep the longest. `throttle($id, null)` lifts it. It is stored in UTC with milliseconds and read back as
  `Connection::throttledUntil()`; `Connection::isThrottled($now = null)` is true until that time.
- **What the kernel does with them.** Nothing on its own: it neither sets these values nor schedules a status change
  back. The delivery worker does not look at the connection status or the throttle window; a subscriber that finds
  its connection in `needs_reauth` or throttled answers `DeliveryOutcome::wait()` (`inactive`, or `deferred` with the
  seconds left as Retry-After, capped by `delivery.backoff_max_seconds`; see **Service outages** and **Wait limit**)
  or throws `ServiceUnavailableException`. Finance refuses new payments and refunds on a connection that is not
  `active`, the sCommerce checkout hides its payment methods, and Finance provider webhooks to a `disabled`
  connection are not processed. Connector webhooks (`afina/webhooks/...`) are answered 404 unless the connection is
  `active` or `degraded`, so a connection in `needs_reauth` or `paused` takes none. The status, its reason and a
  throttle window still in the future are shown on the Connections tab and in `afina.connections`.

## Data minimisation and data subjects

Each consumer sees only what its policy allows (`minimisation` in `config/aFina.php`). The default is
observe-only: an opaque id, status, amount, currency and time (plus the environment, a `backfill: true` marker and an order's
`payment_method`). `allowlist` keeps listed JSON Pointers
(optionally masked); `full` must be chosen per consumer. `analytics` is the observe view plus `method_code` and the
order link of each allocation (see **Consuming payment facts for analytics**). Removed paths are listed in the record's
`redactions`, and the view's `payload_hash` covers the filtered payload only. Payloads holding a card
number (Luhn) or a card key such as `cvv` are refused before they are hashed or stored.

`afina:subject:find|export|erase --local=customer:42 --external=cus_123` locate a subject through
external refs, webhook receipts, deliveries, facts, events and source copies. `erase` needs `--force`,
`--actor` and `--reason`: personal data is replaced by a tombstone and an audit row, and a replay,
redelivery or re-import cannot restore it.

`--email=jana@example.com` and `--user=42` name the subject to other packages as well. Here the email is matched like
an external id and the user as the local identity `evo_user:42`; `--local=evo_user:42` names the user to them too.
The event carries one user: while other packages would be asked, two different users in one run are refused before
anything changes. The commands also fire the string event
`evo.SubjectData {action: find|export|erase, subject: {email, user_id, external_ids[]}, dry_run}`. Each listening
package answers for its own data with `{package, locations[], found, exported?, erased?}`, or with null when it
holds nothing:

- **find** asks them every time and prints one line per package.
- **export** adds their answers to the archive under `packages`.
- **erase** without `--force` is a dry run (`dry_run: true`) that reports what they would erase. With `--force`,
  aFina erases first, then the packages get `dry_run: false` plus `actor`, `reason` and the aFina `erasure_id`.

Export and erase are shared only when the owner sets `privacy.shared_subject` to `true` (off by default). While it
is off, the commands say that other packages were not asked. A listener that throws is listed as `listener_failed`
with its exception class, never its message, and the other listeners still run. The MCP subject tools
(`afina.subject.*`) cover aFina's own data only and do not fire `evo.SubjectData`.

`retention` lists a period per data category. The values are proposals, not legal advice; nothing is
deleted automatically without an approval recorded in config.

## Consuming payment facts for analytics

An analytics package (aAnalytics) counts conversions with their value as an ordinary outbox consumer, not by hooking
sCommerce. Delivery is at least once, ordered per payment, and survives outages. The contract:

- **Consumer** `aanalytics/conversions.v1`, subscribed to `PaymentCaptured`, `PaymentRefunded` (lowers the value of
  the conversion) and `PaymentFailed` (input for card-testing detection).
- **View.** The minimisation preset `analytics`, set for that consumer id in `minimisation.recipients`. The consumer
  gets the observe view plus the order link, with no payer, provider account or execution context:

  ```json
  {"id": "<event id>", "status": "PaymentCaptured", "amount_minor": 4990, "currency": "EUR",
   "occurred_at": "2026-12-07T10:00:00.000Z", "environment": "live", "method_code": "card",
   "allocations": [{"commerce_source": "scommerce", "order_local_id": "813"}]}
  ```

  `status` is the event type for captures and refunds and `failed` for failures. Every dropped path is listed in the
  record's `redactions`. The beacon session is joined to the order by `order_local_id`.
- **Idempotency.** The same event can arrive more than once; deduplicate by its event id (`$record->event->event_id`,
  equal to `id` in the view).
- **Environments.** Registered without an environment, the consumer gets live events only, so test payments stay out
  of the statistics. `register($subscriber, '', SubscriptionRegistry::ALL)` receives both; tell them apart by
  `environment`.
- **Soft dependency.** Declare the subscriber only when aFina is installed, register it in every process that
  publishes, and install the policy before aFina builds its `Minimiser` (in `register()`, or early in `boot()`). The
  recipients map is written whole, because consumer ids contain slashes:

  ```php
  if (interface_exists(\Elcreator\aFina\Delivery\RecordSubscriberInterface::class)) {
      $recipients = (array) config('cms.settings.aFina.minimisation.recipients', []);
      $recipients['aanalytics/conversions.v1'] ??= ['mode' => 'analytics'];
      config(['cms.settings.aFina.minimisation.recipients' => $recipients]);

      // ConversionsSubscriber implements RecordSubscriberInterface; its file is loaded only here.
      $class = \Elcreator\aFina\Events\SubscriptionRegistry::class;
      $subscribe = static fn ($registry) => $registry->register(new ConversionsSubscriber());

      if ($this->app->resolved($class)) {
          $subscribe($this->app->make($class));
      }

      $this->app->afterResolving($class, $subscribe);
  }
  ```

## Events for external listeners

aFina fires and answers a few string events with array payloads for packages it does not depend on, such as an edge
cache (aCloudflare) or an analytics and security package (aAnalytics). They go through the site's event dispatcher
(`app('events')->listen('afina.WebhookRejected', fn (array $payload) => ...)`). Without listeners they cost nothing.
Each listener is called on its own: one that throws is skipped and changes neither the answer to the request nor the
other listeners. Payloads never carry request bodies, headers, secrets, card data or customer names and emails.

| Event | Direction | Payload or answer |
|---|---|---|
| `aCloudflare.CollectBypass` | aFina answers | `{paths: ["/afina/finance/webhooks/*", "/afina/webhooks/*"], cookies: [], query_params: [], waf_skip: true}`: the public webhook routes, under the site's base URL (`EVO_BASE_URL`), never cached, challenged or put behind the WAF |
| `afina.WebhookRejected` | aFina fires | `{route, provider, connection_public_id, reason, ip, at}` |
| `afina.PaymentAttemptRefused` | aFina fires | `{reason, order_local_id, method_code, ip, at}` |
| `afina.FinanceReceiptQuarantined` | aFina fires | `{receipt_id, connection_id, provider, environment, event_type, code, at}` |
| `evo.SubjectData` | aFina fires, packages answer | see **Data minimisation and data subjects** |

- **`afina.WebhookRejected`** comes from both webhook routes. `route` is the URI template
  (`afina/finance/webhooks/{connection}` or `afina/webhooks/{publicId}`); `provider` is null when no connection was
  found. Reasons: `too_large` (413, also for a declared length), `unknown_connection` (404: unknown, disabled or
  unusable connection, or no provider for it), `signature` (401: bad signature or wrong environment) and `replay`
  (connector webhooks whose signed time is outside `webhooks.replay_tolerance_seconds`). Finance providers report a
  stale signature as a failed verification, so those count as `signature`. Requests answered 400 `bad_request`, 409
  or 503 fire nothing.
- **`afina.PaymentAttemptRefused`**: `too_many_attempts` when `PaymentInitiator` refuses an intent that failed too
  often, whoever called it; from the sCommerce checkout, `method_unavailable` (method switched off or unusable,
  currency not supported, no live connection) and `nothing_due`. `order_local_id` is null when the order was not read
  yet, and listing or rendering payment methods never fires it.
- **`afina.FinanceReceiptQuarantined`**: a verified payment notification went into quarantine (see **Webhooks** under
  "Finance"), so a mailer or chat package can tell the operator. Fired once when a receipt moves into quarantine, after
  that is stored, from the webhook route or a receipts worker; it carries no IP. `code` is the reason,
  such as `unknown_payment`, `binding_mismatch`, `body_hash_mismatch`, `processing_failed` or a provider's own code;
  no notification content, payment or customer.
- **IP rule.** The IP comes from `request()->ip()` and nothing else: never from `ClientIp::fromServer()`, `REMOTE_ADDR`
  or forwarded headers read directly. Behind a proxy or CDN, the trusted proxy setup (aCloudflare does it for
  Cloudflare) makes `request()->ip()` correct. Outside a request, such as a console worker, `ip` is null. Code
  contributed to aFina follows the same rule.
- `at` is the UTC time of the refusal in the protocol format (`2026-12-07T10:00:00.000Z`).

## Finance

`Elcreator\aFina\Finance` is an optional layer for payment providers, with its own service provider. The kernel
never references it. It covers opening payments, recording verified captures and refunds. Capture and deposit
operations come later.

- **Providers.** A provider implements `Finance\Contracts\PaymentProviderInterface`. For notifications it also
  implements `WebhookPaymentProvider`: `verify()` turns the raw request into a `VerifiedNotification`, and
  `normalize()` accepts only that type. Register a provider with
  `app(ProviderRegistry::class)->registerProvider($manifest, $class)`. Registration checks the id, the SDK major
  version, the declared capabilities and the configuration schema. It makes no network call and enables no
  connection. `Finance\Testing\MockPaymentProvider` is a simulated provider for tests. It is never registered
  automatically. A manifest may restrict currencies per method with `methodCurrencies`, e.g.
  `['sepa_debit' => ['EUR']]`; a method it does not list takes the manifest's `currencies` (empty: any).
  `PaymentInitiator` refuses a currency the method does not take before anything is stored.
- **Payments.** `PaymentInitiator::initiate()` stores the payment and its immutable test/live context, then calls the
  provider through the `OperationRunner`. The idempotency key comes from the order and the business intent, so a
  retry never opens a second payment. A provider that also implements `RecoversCreate` gives a recovery callback, so
  a create that timed out is looked up on the next attempt instead of staying `unknown`. Money is recorded only from
  verified provider facts. Once the intent's payment has `failed` (its create was refused, or the provider failed
  it), the same intent opens a new payment under the key `<intent key>:attempt-<n>`; an `unknown` or `pending` one is
  never replaced. A refused create stores the provider's error code as the payment's `failure_code` and publishes
  one `PaymentFailed` with `outcome` `rejected` (see **Failure facts**; `provider_ref` is null). After
  `finance.max_failed_attempts` declined or refused attempts (5 by default; 0: no limit) within the last
  `finance.failed_attempts_window_minutes` (1440) the intent opens no more: `initiate()` throws
  `TooManyAttemptsException` (`AFINA_TOO_MANY_ATTEMPTS`) before storing anything or calling the provider, so a
  checkout cannot be used to try card after card. Only outcomes `failure` and `rejected` count (kept in
  `afina_payments.failure_outcome`); an expired or canceled checkout never locks an order.
- **Webhooks.** Providers post to `POST /afina/finance/webhooks/{public connection id}`. The route sits outside the
  session and CSRF middleware, and its token only selects the connection. The provider verifies the raw body. A
  request that fails verification is rejected and nothing is stored. A verified one is stored, encrypted, as a
  receipt before the 200 response. If the secret cannot be read or storage fails, the answer is 503 so the provider
  retries. A fact links to its payment by remote payment id, or by its own payment reference when the remote id is
  another object of that payment. The same event id with a different body, a notification for another environment
  or account, and an unknown payment are quarantined, never matched by amount.
- **Quarantine.** A quarantined receipt waits for an operator; nothing was recorded from it. A receipt still failing
  after ten attempts goes there too (`processing_failed`). Each move into quarantine stamps `quarantined_at` and fires
  `afina.FinanceReceiptQuarantined`. The Payments tab lists them by metadata only (provider, environment, connection,
  event type and id, code, time), the newest 50 with the total. `php artisan afina:finance-receipts --list` (with
  `--all`, dismissed ones too) lists them all, oldest first, 100 per page (`--limit`, at most 500); while more follow
  it prints the cursor of the next page, `--after=<id>`. `--replay=<id>` processes one again at once with fresh attempts, after the cause is fixed: facts
  are deduplicated, so a replay never records money twice, and a receipt that still cannot be applied returns to
  quarantine with its replay counted. A notification for another environment or account (`binding_mismatch`) is never
  replayed. `--dismiss=<id> --reason="..."` closes one without processing (status `dismissed`) and keeps who
  (`--actor`, default `console`), when and why; no receipt or payload is ever deleted. Both act only on a receipt
  that is quarantined at that moment, so a repeat changes nothing.
- **Facts and events.** Each receipt's facts are applied in one transaction: the journal row in
  `afina_transactions`, the payment projection and a canonical `PaymentCaptured` through the outbox. Fees the
  provider reports on a capture or refund fact (`ProviderFact` argument `fees`, a list of `PaymentFee`) or with a
  confirmed refund answer (`RefundResult::confirmed()` argument `fees`) go into the event's `fees` and the journal
  row's metadata. A fact repeated later is a duplicate, so report fees with the first fact that records the money. Facts are
  deduplicated by provider fact id, so repeated, replayed or out-of-order notifications give one fact and one
  event. Payment status never moves back, except that a provider failure fails a `pending` payment.
  `php artisan afina:finance-receipts` retries receipts that are due; the CMS scheduler runs it every minute.
- **Pending stage.** A `pending` payment also has `pending_stage` (`afina_payments.pending_stage`, in
  `afina.payments` and on the Payments tab). It is `awaiting_customer` once the provider opened the payment: the
  customer may only have seen the payment page. A provider fact of kind `FactKind::PENDING` moves it to `processing`:
  the customer finished on the provider's side and the money is on its way, such as a submitted SEPA mandate. A
  provider sends that fact only then, never for a page that was merely opened. The stage never goes back, a replayed
  fact changes nothing, and it is shown only while the status is `pending` (null for payments stored before it).
  No event is published for it.
- **Failure facts.** A provider reports that an opened payment failed for good with a `ProviderFact` of kind
  `FactKind::FAILURE` (e.g. a declined or returned debit), `EXPIRED` (e.g. an expired checkout session) or
  `CANCELED`. It gives a stable `providerFactId` (one per failure, e.g. `<event kind>:<session id>`), the remote
  payment id and/or the payment reference, the provider time and, as `reason`, a lowercase code of at most 64 bytes
  such as `insufficient_funds`, never message text (empty: `payment_failed`, `expired` or `canceled`). Money is not
  needed. Only a `pending` payment fails: a captured one, or one whose create is still `unknown` or `created`, stays
  as it is. The payment keeps `failure_code`, `failure_outcome`, `failure_fact_id` and `failed_at`, a later `pending` notice does not
  revive it, and money that arrives after all is still captured. Each failure publishes one `PaymentFailed`
  through the outbox: `payment_id`, `status` (`failed`), `outcome` (the fact kind, or `rejected` for a refused
  create), `reason`, `provider`, `provider_ref` (the fact id; null for `rejected`), `amount_minor`, `currency`,
  `failed_at`, `ledger_kind`, `method_code`, `environment`, `allocations` (`commerce_source`, `order_local_id`) and
  `fees`; no execution context, provider account or customer data.
  No journal row is written, because no money moved.
- **Refunds.** A provider that refunds declares the capability `refund` and implements
  `Finance\Contracts\Refundable`: `refund(RefundRequest): RefundResult` and `findRefund(RefundRequest): ?RefundResult`.
  `findRefund()` takes the operation's times from the request (`operationCreatedAt`, `operationLastDispatchedAt`),
  not from a second argument (see **Refund recovery** below).
  A provider that can return part of a capture also sets the manifest limit `partial_refund` to `true`; without it
  only the whole capture is refunded. `PaymentRefunder::refund(RefundInstruction)` refunds one capture of a payment
  (see **Refunds** below).
- **Test payments.** Fan-out follows `payload.environment`. A consumer that declares no environment counts as live,
  so test payments reach only consumers subscribed with `environment: 'test'`, or with
  `environment: SubscriptionRegistry::ALL`, which explicitly takes every environment.
- **Test connection.** `ConnectionTester::test()` runs a read-only health check, recorded as a READ operation. It
  changes no connection, credential or payment and does not switch the site to that connection.

### Refunds

`Finance\Refunds\PaymentRefunder` returns money of a captured payment to the payer. It never decides alone that
money went back: only a provider fact records a refund.

- **Checks.** It refuses before anything is stored, with a `RefundRefusedException` and a reason code: the manager
  needs `afina_refund` (an explicit grant, see **Permissions**); the payment must come from a provider connection,
  not an internal source; the connection must be active with the payment's environment and account; the provider
  must declare `refund` (and `partial_refund` for less than the whole capture); the currency and the requested
  environment must match the payment.
- **Reservation.** The amount is reserved in `afina_refunds` under a lock on the payment, and committed before the
  provider is called. Requested, pending, unknown and confirmed refunds all count, so the sum never exceeds the
  capture, even while an outcome is unclear. The caller's idempotency key becomes the provider's key: the same key
  returns the stored refund and never calls the provider twice; the same key with another amount is refused.
- **Unknown outcome.** A timeout or an unclear answer leaves the refund `unknown` and the amount reserved. A repeat
  with the same key, or `php artisan afina:finance:recover` (every minute from the CMS scheduler), asks the provider
  with `findRefund()` and never sends again. Found gives the refund; certainly not received fails it and releases the
  amount; still unclear keeps it reserved. A `pending` refund is resolved by the provider's notification or by the
  same command. A refund only reserved for more than 15 minutes and never sent is failed (`not_dispatched`) so its
  key can no longer send.
- **Facts.** A refund is recorded from a `ProviderFact` of kind `FactKind::REFUND`, from the provider answer, a
  notification, the recovery or a refund made in the provider dashboard: one `refund` row in `afina_transactions`
  naming the capture as parent, `refunded_minor` on the payment and one `PaymentRefunded` through the outbox. A
  notification that arrives before the answer and echoes the refund confirms the same refund; a dashboard refund gets
  its own confirmed row without an operation. A refund over the captured amount is quarantined (`over_refund`), never
  applied.
  `FactKind::REFUND_FAILED` releases a pending refund. The payment status stays `captured`.
- **Pending at the provider.** `FactKind::REFUND_PENDING` is a refund the provider holds as pending, such as a SEPA
  refund started in its dashboard: it reserves the amount on a `pending` refund (origin `provider`) without a journal
  row, `refunded_minor` or an event. Its later `REFUND` fact confirms that refund and publishes the one
  `PaymentRefunded`; `REFUND_FAILED` releases it. A pending refund that would hold back more than is left is
  quarantined (`over_refund`). `afina:finance:recover` never looks such a refund up, since aFina did not send it;
  one still pending after `finance.provider_pending_max_days` (30) becomes `unknown` with `provider_pending_expired`
  for the operator, keeps its amount, and its later `REFUND` or `REFUND_FAILED` fact still settles it. A replayed
  pending notice does not revive it. Those it looks at count against the run's `--limit`.
- **Failure before pending.** A `REFUND_FAILED` fact for a provider refund aFina has no refund for yet is kept as a
  tombstone on its claim (`afina_refund_claims.failed_at` and `error_code`). A later `REFUND_PENDING` of that id
  reserves nothing, and one echoing a site refund of the same payment fails that refund with the stored code; a
  refund of another payment never takes the tombstone over (`refund_mismatch`). A later `REFUND` of that id
  is still recorded, since money the provider reports returned wins; the claim keeps when it failed. A failure that
  echoes a refund but names another provider refund id than that refund's, or one another refund holds, changes
  nothing and is quarantined (`refund_mismatch`).
- **One provider refund, one refund.** A provider refund id belongs to one refund of the payment
  (`afina_refund_claims`, claimed under the payment lock before an id is stored or money is journaled). A
  notification that names one refund for a provider refund another refund holds is quarantined (`refund_mismatch`)
  and nothing is relinked. A provider answer to `refund()` or `findRefund()` that names such a provider refund records
  nothing: the refund becomes `unknown` with the code `refund_recorded_elsewhere` and keeps its amount; the order
  screen and the Payments tab say so. A lookup releases it (`failed`, same code) only when `findRefund()` answers
  `RefundResult::recordedElsewhere($id)` and aFina holds that id under another refund of the payment; from
  `refund()` that answer is a rejection like any other and releases at once, since nothing was refunded.
- **Reading refunds.** `Finance\Refunds\RefundQueries::forPayment($paymentUuid)` lists every refund of a payment,
  oldest first, as `RefundRecord`s: `uuid`, `providerRefundId`, `status` (`requested`, `pending`, `unknown`,
  `confirmed` or `failed`), `amountMinor`, `currency`, `origin` (`afina`, or `provider` for a refund recorded from a
  fact alone, such as one made in the dashboard), `createdAt` and `errorCode` (such as `refund_recorded_elsewhere`). A provider also gets
  `RefundRequest::$recordedRefundRefs` with `refund()` and `findRefund()`: the provider refund ids aFina already holds
  for the payment's other refunds that keep their amount. A dashboard refund missing from it is not recorded yet, so
  the provider may answer a site refund of the same money with it instead of refunding again; one listed there is
  never such an answer.
- **Event.** `PaymentRefunded` carries `refund_id`, `payment_id`, `fact_id`, `parent_fact_id`, `provider`,
  `provider_ref` (the provider refund id), `parent_provider_ref` (the capture), `amount_minor`, `currency`,
  `refund_of` (`fact_id` and `provider_ref` of the capture), `refunded_at`, `reason`, `ledger_kind`, `method_code`,
  `environment`, `allocations`, `lines` (empty) and `fees`; no customer data. An
  observer sees only id, status, amount, currency and time.

### Refund recovery

What happens to a refund whose outcome is `unknown` (or `pending`) until the provider settles it:

- **What the provider sees.** `RefundRequest` carries `operationCreatedAt`, when the refund operation was first
  recorded, and `operationLastDispatchedAt`, when `refund()` was last called for it (in `refund()` itself: now). Both
  come from the operation (`OperationContext`, or the `afina_operations` row for a `pending` refund). Read back from
  the database they may be up to a second earlier than in `refund()`, so a provider keeps a clock margin. Both are
  null for a request built by older code. A refund operation left unfinished by the upgrade that added
  `last_dispatched_at` gets the upgrade time as its last dispatch, so its window is never counted from creation.
- **When `unknown` becomes `not_received`.** Only when `findRefund()` returns null, which a provider does only once
  it is certain the request never arrived: its search found nothing, and a request sent at `operationLastDispatchedAt`
  (else `operationCreatedAt`) can no longer be in flight, that is the provider's own timeout and lease plus a clock
  margin have passed. Before that, or with both times null, it answers `UNKNOWN`. Then the refund is `failed` with
  `not_received`, its amount is released, and its key can never send again; a new request with a new key may refund.
  `MockPaymentProvider` behaves this way with `$refundWindowSeconds` (360).
- **Recorded elsewhere.** A refund left `unknown` with `refund_recorded_elsewhere` already has its provider answer, so
  `afina:finance:recover` asks `findRefund()` directly, as for a `pending` one. The answer
  `RefundResult::recordedElsewhere($providerRefundId)` releases it once `$providerRefundId` is held by another refund
  of the payment that keeps its amount; any other answer leaves it as it is.
- **How often.** `afina:finance:recover` runs every minute and looks at no more than `--limit` refunds (50). A refund
  whose lookup changed nothing is looked at again after 1 minute, then 2, 4 and so on up to
  `finance.recover_max_minutes` (360); any change of status starts over (`afina_refunds.recover_attempts` and
  `recover_next_at`). Refunds never looked at come first, then those due longest, so refunds that stay unclear for
  days cannot keep others from being checked. A repeat of the refund with the same key asks the provider at once,
  whatever the pause. The Payments tab and `afina.payments` show when an unsettled refund is checked next.
- **Payments.** `afina:finance:recover` handles refunds only. An `unknown` payment create is looked up on the
  checkout's next attempt with the same intent (see **Payments** above).

### Internal payment sources

Some money is taken without a gateway: a gift card, later store credit or cash at pickup. Such a source has no
manifest, connection, credentials or webhook, and it never appears among the providers or the sCommerce payment
methods. Its package registers it with `app(ProviderRegistry::class)->registerInternalSource('giftcard')`. The id has
2 to 27 lowercase letters, digits or underscores and must not be a provider id.

The source records a capture inside the same database transaction that takes the money, e.g. the card debit:

```php
DB::transaction(function () use ($redemption, $order) {
    // ... debit the card ...
    app(InternalPayments::class)->capture(new InternalCapture(
        source: 'giftcard',
        reference: $redemption->uuid,          // the source's id of this money movement
        money: new Money(2500, 'EUR'),         // minor units
        environment: 'live',                   // or 'test'
        ledgerKind: 'final',                   // deposit, final or manual
        commerceSource: 'scommerce',
        orderLocalId: (string) $order->getKey(),
        methodCode: 'giftcard',                // defaults to the source id
    ));
});
```

- The capture is a captured payment, a journal row and a `PaymentCaptured`, written through the outbox in the
  caller's transaction. A rollback leaves none of them. Without an open transaction, or with an outbox on another
  database connection, the call is refused.
- One capture per source and reference. A repeat with the same arguments returns the first capture
  (`duplicate`). A repeat with another amount, currency, environment, kind, order or method throws.
- The event has the gateway shape: `provider` is the source id, `provider_ref` the reference, `provider_account` is
  empty and the envelope has no `connection_id`. Consumers only need a mapping for the method code, e.g.
  `giftcard`.
- The sCommerce ledger consumer writes the row as provider `<source>-<environment>` (e.g. `giftcard-live`) with the
  reference as `providerRef`. A source that already wrote that row in its own transaction gets no second row.
- Refunds back to a source are not recorded through Finance: `PaymentRefunder` refuses internal payments, and the
  source refunds through its own package.

### Recurring payments

A provider that bills subscriptions itself declares the capability `recurring` (it needs `webhooks`) and implements
`Finance\Contracts\RecurringProvider`. aFina adds the mechanics only: plans, grace periods, access levels and e-mails
belong to a subscriptions package.

- **Calls.** `Finance\Subscriptions\RecurringPayments` opens a hosted checkout (`checkout()`), changes the price now
  with a prorated invoice (`changePriceNow()`), schedules a price change at the period end (`schedulePriceChange()`),
  cancels at the period end or now (`cancel()`), takes a cancel back (`resume()`) and reads the subscription
  (`subscription()`). Each call checks that the connection is active and that the caller's `ExecutionContext` names
  its environment and account. Mutations run through the `OperationRunner` as financial writes, once per caller key.
- **Downgrades.** A price change at the period end is applied by the provider (e.g. a Stripe Subscription Schedule),
  never by a timer of the site, so the renewal is always billed at the right price. Until then the state carries it
  as `pending_change` (`price_ref`, `effective_at`).
- **State.** Every state a notification reports, or a call answers with, is kept per connection and subscription
  (`afina_subscriptions`) and ordered by its provider time. At the same instant a higher `SubscriptionState::$sequence`
  wins when both states carry one (a counter the provider raises with every change, such as an object version), and
  the same sequence keeps the stored state.
  Otherwise a fresh answer to a call of this site (`SubscriptionState::ORIGIN_CALL`, set by `RecurringPayments`) wins,
  so the site's own changes of one second follow each other, such as a cancel and a resume. A notification wins such
  a tie only with a status further in the lifecycle (`incomplete`, `active`, `past_due`, `canceled`); with the same
  status the stored state stays, so a late notification of one second never undoes a change. An answer replayed for a
  repeated key counts as a notification. Neither the sequence nor the origin is published. Each change publishes `SubscriptionChanged` with a `revision`
  one higher; a late notification changes nothing, except that it fills a `local_ref` or customer the stored state
  lacks (a `local_ref` is published as a new revision). A state observed more than the five-minute event clock skew ahead
  of now is rejected (`invalid_event`), so it never outranks later reports.
- **Invoices.** A paid invoice arrives as a `FactKind::CAPTURE` fact carrying `ProviderFact::$invoice`. It needs no
  payment opened at checkout: the journal opens one payment per invoice, records the capture and publishes
  `SubscriptionInvoicePaid`. The invoice decides the payment; a payment reference the fact echoes that names another
  payment quarantines it (`invoice_payment_mismatch`). A capture already journaled, or whose remote payment id an
  existing payment has, uses that payment when it carries no order and pays no other invoice, and is quarantined the
  same way otherwise; when that payment's captures are announced already, the invoice takes no order. An invoice
  payment reported under another remote id is quarantined (`remote_payment_mismatch`). `SubscriptionInvoicePaid`
  is published once per invoice.
  A failed attempt (`FactKind::FAILURE` with the invoice) publishes
  `SubscriptionInvoiceFailed` once per attempt number, in whatever order attempts arrive, and touches no payment.
- **One order per period.** The capture's `PaymentCaptured` is held until the invoice is allocated to the order of
  its period: `SubscriptionInvoices::allocate($connectionId, $invoiceRef, 'scommerce', 'order', $orderId)` writes the
  order onto the payment and publishes it. The call is idempotent by the provider invoice id: the same order again is
  a duplicate, another order throws `AllocationConflictException`. An allocation made before the invoice is paid is
  reserved, and the capture then publishes at once. The allocation and the paid notification lock the invoice row
  before the payment, so neither misses the other; a retried `allocate()` applies a reserved order its payment lacks.
  Without a shop, `allocateToSubscriptions()` allocates to
  `commerce_source = subscriptions`. `SubscriptionInvoices::held()` lists paid invoices still waiting.
- **Refunds.** A period is refunded as its order through `PaymentRefunder`, like any payment; the other periods stay
  untouched. Before the allocation it refuses with `allocation_pending`. A refund made in the provider's dashboard
  for a held payment first allocates it to `subscriptions` / `subscription_invoice` / the invoice id, so
  `PaymentCaptured` always comes before `PaymentRefunded`.
- **Events.** `SubscriptionChanged`, `SubscriptionInvoicePaid` and `SubscriptionInvoiceFailed` follow contract v1
  (`resources/schemas/subscription-events.v1.json`), checked by the outbox. Their subject is the subscription
  (entity type `subscription`, id `<connection id>:<subscription_id>`). They carry provider references, `provider`,
  `provider_account` and `environment`, and the subscriber only as the opaque `local_ref` passed at checkout. An
  observer sees id, status, time and environment; a subscriptions package installs `SubscriptionContract::MINIMISATION`
  for its consumer id to see every member.
- **Orders of a period.** For the shop ledger and the Refund button, the order carries the invoice currency, the
  connection's environment in `meta.integration` and the connection's aFina payment method.

## Optional transport

aFina works fully offline. The kernel defines the contracts an optional hosted transport implements, and nothing
else: no wire format, signatures or HTTP.

- **`Transport\RemoteTransportInterface`**: `capabilities()`, `push(EventBatch): TransportAcknowledgement` with one
  `EventReceipt` per event (`accepted`, `duplicate`, `deferred`, `rejected`), and `health()`. The default binding is
  `NullRemoteTransport`: disabled, it sends nothing and acknowledges nothing. An adapter binds its own
  implementation in its ServiceProvider; aFina never replaces a binding made before its own.
- **The `remote` consumer** is registered only while the bound transport reports itself enabled. It gets each
  event through `afina:deliver` like any other consumer, as the minimised view its `minimisation` policy allows
  (observe-only by default), with the usual retries, dead letters and per-aggregate order. Only `accepted` or
  `duplicate` settles a delivery, and only `rejected` makes it dead at once. An inactive transport, `deferred` and a
  missing receipt wait without using up attempts, and pause the consumer during a long outage (see **Service
  outages** under Delivery). A push that throws retries with the normal backoff. Without a transport, `remote` rows
  from an earlier hosted period stay queued until a transport is enabled again or an operator cancels them.
- **Environments.** The `remote` consumer takes live, test and sandbox events. The service tells them apart by
  `payload.environment`, which the observe view keeps. Other consumers still take live events only, unless they
  declare otherwise.
- **Receipts.** `EventReceipt` may carry `receivedAt`, `remoteIdentity` and `protocolVersion`. They are kept in
  `remote_receipt` with the status, ledger index and entry hash. The ledger index and entry hash also go into the
  `ledger_index` and `entry_hash` columns, in the same fenced update that acknowledges the delivery. A value those
  columns cannot hold stays in `remote_receipt` only and never blocks the acknowledgement.
- **Batches.** `afina:deliver` pushes up to `transport.batch_size` (100 by default) ready `remote` deliveries in one
  `push()`, capped by the transport's `maxBatchSize`. To avoid many small requests, it holds a partial batch of
  live events until the batch is full or the oldest event has been ready for `transport.linger_seconds` (30 by
  default; 0 sends at once). History pushes carry `EventBatch::HISTORY` in `EventBatch::$lane` and are never mixed
  with live ones. They are always full, except the last one. A full history batch is the batch size, capped by
  `transport.history.max_per_minute`, so 60 by default. A batch size of 1 pushes each event alone.
- **History.** When the transport is connected, the adapter asks the site owner whether the service may have
  events from before the connection, and records the answer with `RemoteBackfill::decideHistory()`:
  `HistoryDecision::none($actorId)` or `HistoryDecision::days($n, $actorId)`, with `$n` at most
  `transport.history.max_days` (30 by default). The site owner decides whether sharing older data is lawful for
  their data. There is no silent default: until a decision is recorded, no older event is sent, while current
  events go as usual. `none` puts the start mark at the stream head at that moment. `days(N)` sends events recorded
  in the N days before it. The decision, actor and time are kept in `afina_checkpoints` (`RemoteBackfill::history()`)
  and in `afina_delivery_actions` (action `history`, the earlier decision in `from_status`). History rows are
  created `transport.history.chunk` (200) at a time, and only once fewer than that are unsent, so the backlog stays
  small. They go through the slow history lane (see **Lanes** under Delivery).
- **Catch-up.** Events published while the transport was off also go through the history lane once the transport
  is on again, after a decision is recorded. Before each claim round, `afina:deliver` creates the next portion of
  missing rows after the consumer's fan-out watermark in `afina_checkpoints`. The look-back is bounded by
  `transport.backfill.max_events` and `max_days`. Older events are skipped for good.
- **Stopping a catch-up.** `DeliveryOperations::pauseHistory('remote', $actorId, $reason)` holds it, and
  `resumeHistory()` lets it go on. To stop for good, record `HistoryDecision::none()` again: this moves the start
  mark to the stream head and cancels the history deliveries not yet acknowledged, including any being sent at that
  moment. A later `days()` decision starts over and queues the cancelled ones again, except those the service took.
- **In-flight cancel.** A delivery being sent when `none()` cancels it keeps its lease token and `lease_until`, so
  while the lease runs it is still in flight. Its worker's late completion keeps the status `cancelled` and its
  `completed_at`, but records `answer`, the receipt (`remote_receipt`, `ledger_index`, `entry_hash`) of a success and
  the error, and releases the lease. An adapter that reports counts to its service reads the cancelled row: `held`
  is with the service, `not_held` or no send is not, `unknown` may be.
- **Floor and first decision.** `decideHistory($decision, floor: $n)` creates no history at or below stream
  position `$n`, for example what an agent already reported to its service; the highest floor of all decisions is
  kept and shown by `history()['floor']`. `firstOnly: true` refuses a `days()` decision once any decision is
  recorded, with `HistoryAlreadyDecidedException`, checked under the checkpoint lock; `none()` always passes.
- **`Transport\RemoteManagementTransportInterface`**: `enroll()`, `hello()` and `disconnect()`. It is not bound by
  default.
- **Operation registry.** `Operations\OperationRegistry` lists every operation from the registered connector
  manifests (one entry per declared scope) and from packages, with its class, scope and connector. `operations()`,
  the source for hello, leaves out the local checkout scopes `payments.initiate` and `payments.authorize`. Listing
  an operation grants nothing.
- **Sync mode.** Each connection has `syncMode()` (`direct` or `hosted`) and `pollingOwner()` (`instance` or
  `service`). A local poller takes its checkpoint lease, then checks `pollsLocally()` (or takes the lease under
  the connection lock) and stops if polling has moved. `ConnectionRepository::switchSyncMode()` changes
  both under a row lock, and only with a `HandoverAcknowledgement` from the hosted side for that exact target and
  revision. Polling leaves the instance only while no local poller holds a live checkpoint lease, so two pollers
  are never active at once. Switching does not change the account, environment or financial authority.

## Creating connections

A connection is one account at one service (provider, environment, account key). Its fields come from the
provider's manifest: a connector's public and secret settings (`ConnectorManifest`), a payment provider's config
schema (`ProviderManifest`, `secret` fields). Every way of creating one goes through `Connections\ConnectionManager`,
so the rules are the same everywhere:

- Settings are checked against the schema: unknown fields, wrong types (`string`, `text`, `int`, `bool`, `enum` /
  `select`, and the structured `list` and `object`) and missing required settings are refused and nothing is stored.
  A structured setting is a JSON array or object (JSON text in forms and `--config`), typed item by item and key by key
  by its schema, at most 16 KiB; an empty one counts as left out. A provider's package may also refuse settings
  before they are stored (`ValidatingConnectionSource::validate()`); the answer names each field it objects to. Secret fields go to the encrypted
  credentials only; one passed as a setting is refused. A secret is never shown again, logged or answered.
- After each change the connection is checked where its provider can (a payment provider's `health()` through
  `ConnectionTester`, a connector's `health()`; its `status` or `ok` decides) and the outcome sets the status:
  `active`, `degraded`, `needs_reauth` or `error` with the reason. While a required setting or secret is not stored
  and the check fails, it is `pending_auth` with what is missing (the check still runs: a package may take a secret
  from elsewhere, such as an environment variable it names in its own settings). A check never changes a disabled
  or paused connection.
- Settings a package stored itself outside its schema are kept as they are by every update, config sync included.
- A field bound after connect (`boundAfterConnect`, such as the organization chosen after OAuth) is filled in by the
  package later, so it is never required up front; config sync never overwrites a stored value of it.
- Every change, create and enable makes the parked deliveries of the connection's consumers due at once, and those of
  consumers bound to no connection in its environment (`DeliveryOperations::wakeParked()`): a fixed connection may be
  what they wait for.
- Disabling and enabling only move the status, like `transitionStatus()`: the reason given is kept with the status
  and `config_revision` stays, so a form open meanwhile still saves; saving it keeps the status as it is then. An
  `expected_revision` given to disable or enable is compared under the same row lock as the status move.
- Deleting is refused while the connection's consumers have waiting deliveries, an operation on it is not settled,
  payments refer to it, external references link its records to the service's, or a poller holds its checkpoint
  lease; disable it instead. External references are never removed by a delete, so a connection that has synced
  records cannot be deleted at all: a new connection would not find them and could create the records again. A
  delete removes the connection's checkpoints with it. Its mappings stay (mappings are never deleted, only
  tombstoned) and so do its webhook receipts (raw evidence under `retention`; a queued one is quarantined as
  `no_connection`); nothing reaches either through the deleted id.
- Connections managed in config are read-only in the manager, the console and the agent tools.

Packages that are neither connectors nor payment providers declare their connection kinds with a
`Connections\ConnectionSource` (schemas, check, delete blockers); see
[Connection kinds of other packages](docs/integration.md#connection-kinds-of-other-packages) in the integration guide.

**Manager.** Modules > aFina > Connections > *Add connection*: pick a provider, fill in its form, *Create and check*.
*Edit* changes settings, replaces secrets (the field only says whether one is stored; empty keeps it), checks,
disables, enables or deletes. Needs `afina_manage`.

**Config.** `cms.settings.aFina.connections` lists connections kept in the site's config, applied by
`php artisan afina:connections:sync` (by hand or from the deploy script; it is not scheduled):

```php
'connections' => [
    ['key' => 'erp-main', 'provider' => 'dolibarr', 'type' => 'erp', 'environment' => 'live', 'account_key' => 'acme',
     'config' => ['base_url' => 'https://erp.example.com'], 'credentials_env' => ['api_key' => 'DOLIBARR_API_KEY']],
],
```

Secrets are named by environment variable only and read when the sync runs; an unset variable keeps the stored
secret and is reported by name. A new key creates the connection, a changed entry or secret updates it, an entry
that is gone disables its connection with the reason `removed_from_config` (never deletes it), and an entry that
returns takes it back by a status move, `config_revision` unchanged. Only connections of the providers that have
entries in the list are disabled, so removing the last entry of a provider needs
`php artisan afina:connections:sync --provider=<id>`; `--provider` (repeatable) also applies only the entries of
those providers and reports the others as `skipped`. A package that declares connections in its own config runs
`ConnectionConfigSync::sync($entries, 'config', [$provider])` on them, and the two never disable each other's.
An update keeps the settings the package stored outside its schema and a stored field bound after connect; a
config value that differs from such a field is reported as a warning and not written. Settings the package refuses
(`validate()`) fail the entry before anything is written. A status set meanwhile by a connector or a
worker is never overwritten by a settings change. A run without changes writes nothing. A key keeps its
binding: for another account or environment give the entry a new key.

**Console.** `afina:connection:create <provider> [--environment=] [--account=] [--config=key=value ...]`,
`afina:connection:update <id> [--config=key=value ...] [--unset=key ...]`, `afina:connection:credentials <id>`,
`afina:connection:disable|enable|test <id>` and `afina:connection:delete <id> --force`. Secrets are never arguments:
`--stdin` reads a JSON object or `key=value` lines from standard input, `--secret-env` / `--env=field=ENV_NAME`
reads an environment variable (`printf 'api_key=%s' "$KEY" | php artisan afina:connection:credentials <id> --stdin`).

**AI agents.** `afina.connections` lists the providers with their fields; `afina.connection.save` creates, updates,
disables, enables or deletes, `afina.connection.test` checks (see **AI agents (MCP)**).

### Connecting with OAuth

A connection kind whose package declares an OAuth profile (see
[OAuth connections](docs/integration.md#oauth-connections) in the integration guide) is connected in the manager:

1. Create the connection. For a provider without client registration, first create an app in the provider's
   developer console with the **redirect URI** shown on the connection's card (*Copy* puts it on the clipboard), and
   enter its client id and client secret in the connection's form. A provider with dynamic client registration
   (RFC 7591) needs nothing: aFina registers itself on the first connect.
2. *Connect* sends the browser to the provider, where the owner approves access. The provider sends the browser
   back to the redirect URI; aFina exchanges the code for tokens, checks the connection and shows the outcome on the
   card. The connection moves from `pending_auth` to `active` (or what the check says).
3. *Connect again* repeats it at any time, such as after the owner revoked access at the provider and the connection
   went to `needs_reauth`. A denied or failed approval changes nothing: a working connection keeps its tokens.

The redirect URI is the manager's module URL followed by `/oauth/callback` (built from the site URL, never from the
request), or `oauth.callback_url` when set. It must be reachable by the browser, and many providers refuse
`localhost` and plain `http`: for a local site use a host on nip.io, such as `shop.127.0.0.1.nip.io`, which resolves
to `127.0.0.1`, and set `oauth.callback_url` when the manager is behind a proxy. Changing the redirect URI needs the
provider's app changed too; with client registration, aFina registers again on the next connect and keeps the old
client and grant until that connect succeeds.

Only a manager with `afina_manage` starts a connect, and the provider's answer is accepted only in the same
manager's session, within 10 minutes and once (`afina_oauth_states` keeps a hash of each state, never the state).
A new start supersedes an older one of the same connection. The agent tools never connect, since the authorize URL
carries the state. Tokens are kept with the connection's encrypted credentials and are never shown, logged or
listed as stored secrets; refreshing them does not raise `credentials_revision`, so a form open meanwhile still
saves. aFina refreshes an access token 5 minutes before it expires (`oauth.refresh_before_seconds`), once for every
process; a refused refresh moves the connection to `needs_reauth`, and paused or disabled connections send nothing.

## Legal documents

Packages that issue legal documents (an efaktura.sk invoice sent through Peppol, a KSeF invoice, a fiscal receipt,
an ERP invoice) record them in aFina with `Documents\DocumentRegistry`, so the shop, the manager and other
packages see one history per document. aFina builds, numbers and validates nothing itself: it keeps what the
issuing package reports and refuses to let issued evidence change. See
[Recording legal documents](docs/integration.md#recording-legal-documents) for the calls.

- **Issued evidence is frozen.** A document is found again by provider, connection, environment and the issuing
  system's id, so recording the same report twice changes nothing. Once issued, its content (issuer, jurisdiction,
  series and number, kind, format, legal dates, totals, recipient) is hashed and a report with other content is
  refused with `DocumentConflictException`; so is a second original file or another value of a provider identifier.
  A correction or cancellation is a new document linked to the original (`corrects`, `cancels`); only a draft may
  change.
- **Numbering belongs to the issuer.** The legal number is stored with the issuer id, jurisdiction and series, unique
  per environment, issuer and series, apart from the order number, the issuing system's id and the ids other systems
  give it (`ksef_number`, `peppol_message_id`, `payment_reference`), which are set once per key.
- **Status has dimensions.** `lifecycle` (draft, issued, cancelled; never back to draft), `submission` to the
  provider, `delivery` to the recipient, `response` of the buyer and `reporting` to the tax authority, each with its
  own history (time, source, actor, reason, evidence). Outside the lifecycle any status may follow any other, so a
  failed delivery can be retried; delivered is not accepted. A report older than the current one of its dimension
  is kept in the history only.
- **Files** are stored on aFina's own private disk (`documents.disk`, `storage` by default; a disk with a URL or
  public visibility is refused), named by SHA-256, at most `documents.max_bytes`, and checked against the hash on
  every read. Roles: `original` (with its schema or profile), `visual`, `receipt`, `acknowledgement`,
  `delivery_evidence`, `other`. A URL at the package's service may be recorded beside a stored copy, without
  credentials or secret parameters.
- **Links, dates, money, recipient.** A document links any number of orders, payments (`payment`, `advance`,
  `refund`) and documents. Legal dates (issue, supply, tax point, payment) are calendar dates in the issuer's time
  zone, never cut from a UTC time. Totals keep the document currency, tax base, VAT total, the VAT breakdown per rate
  and, for a document in another currency, the VAT in the tax currency with the exchange rate (rate, source, date,
  method). Lines stay in the issuing system. The recipient keeps company id, tax id (DIČ), VAT id and Peppol scheme
  and id apart, with the latest Peppol discovery (`found`, `not_registered`, `unknown`) and VAT id validation
  (`valid`, `invalid`, `unavailable`) the package made. A recipient not registered is a state to act on: aFina never
  falls back to a PDF or issues a second document on its own. Packages may record deadlines (`issue_by`,
  `report_by`, `advance_document_by`), which aFina watches (see **Deadlines** below).
- **Events.** `DocumentIssued` (once, when the lifecycle reaches issued) and `DocumentStatusChanged` (one dimension
  changed), contract v1 in [resources/schemas/document-events.v1.json](resources/schemas/document-events.v1.json),
  checked by the outbox like payment events. Their subject is the document (`afina/legal_document/<id>`), so a
  document never holds back the events of its orders; each one wakes the deliveries parked on the linked orders.
  The payload is thin: ids, links, statuses, the total, legal issue date and file metadata, never the recipient,
  the legal number or reasons.
- **Retention and privacy.** On issue a document gets its retention basis and last day from
  `documents.retention`: 10 years after the end of the year of the legal issue date for SK and CZ, an open end
  elsewhere until configured. aFina deletes no document (`DocumentRetention::mayDelete()` is for whatever may
  later). A data subject erasure keeps the legal original, receipts and evidence (GDPR Art. 6(1)(c), 17(3)(b)),
  restricts the document (its files then need `afina_manage` too), blanks the recipient, the checks and status actors and
  reasons, and removes visual renderings.
- **Who sees what.** `afina_view` lists documents without the recipient; `afina_documents_view` adds the recipient
  and reasons on the manager pages and the downloads. Agents (`afina.documents`) never get recipient data or files.

### Deadlines

A package that knows a document must be issued, reported or delivered by a certain day records that as a
`DocumentDeadline`: a kind (`issue_by`, `report_by`, `deliver_by`, `advance_document_by` or its own code), the last
day as a calendar date in a time zone, and the rule it follows as `basis` (such as `SK 222/2004 § 85o`). **aFina
computes no deadline and does not claim that one is legally right:** the rules of each country stay in the package
that knows them, and so does the responsibility for the date. aFina keeps it, warns and publishes events.

- **The watch.** `afina:documents:deadlines` runs from the CMS scheduler every `documents.deadlines.every_minutes`
  minutes (5 by default). A deadline is `open` until it comes within `documents.deadlines.warn_before` hours of the
  end of its last day (per kind, else `default`, 24 by default; 0 turns the warning off): it becomes `warned` and
  `DocumentDeadlineApproaching` is published. When the last day ends (midnight in the deadline's own time zone) it
  becomes `overdue` and `DocumentDeadlineMissed` is published; a deadline recorded after its end publishes only the
  miss. Each move is a conditional update with its event in the same transaction, so two runs at once never publish
  an event twice.
- **Met or set aside.** The package reports a deadline met with `DocumentRegistry::fulfil()` (time and evidence), or
  names the statuses that meet it when recording it (`fulfilledBy`, such as reporting `reported`): the first of them
  that becomes current fulfils it, as of the status time, also when the status came first. A report older than the
  current status of its dimension fulfils nothing. A manager with `afina_manage` can **waive** a deadline on the
  Documents tab, with a reason. `fulfilled` and `waived` are final: neither the watcher nor a late report moves
  them again. Recording the same deadline again changes nothing; a new last day reopens a deadline still watched,
  and an end it had before comes back with what was announced for it, so no end is announced twice.
- **Events.** `DocumentDeadlineApproaching` and `DocumentDeadlineMissed` are contract v1 document events
  (`DocumentContract::DEADLINE_TYPES`, kept apart from `DocumentContract::TYPES`), with the document as their subject.
  The payload is the document's id, provider, kind, orders and statuses and the deadline (kind, last day, zone, end in
  UTC, basis), never a person, the legal number or the waiver's reason. aFina sends no e-mail: subscribers decide what
  an event means for them.
- **Where to look.** The Documents tab filters by approaching or overdue deadlines and shows each document's
  deadlines with their state; its tab carries the number of documents with an overdue one. `afina.documents` takes
  `deadline=approaching|overdue`. Both lists go by the clock, so they are right even before the watcher ran.
- **Privacy.** An erasure removes the reason of a waiver, and a waiver of a restricted document keeps none; the
  manager who waived (`manager:<id>`) stays. The reason and the manager show on the manager pages only, never to
  agents.

## Manager module

**Modules → aFina** in the EVO manager lets the shop owner see and fix the integrations without a console. It is a
routing module: its routes sit behind the manager's `mgr` middleware, so the identity is the signed-in manager and
every change is a POST that carries the session's CSRF token (the OAuth callback, a GET from the provider, is
checked by its one-time state instead). `manager.enabled = false` removes it. Tabs:

- **Overview**: delivery and job workers (with the cron line to add while one is not running: `afina:deliver` needs
  its own, `afina:jobs:drain` runs from the CMS scheduler), the queue, paused consumers and failures of the last
  24 hours by error code and consumer.
- **Connections**: provider, environment, status (with the last check's reason, the reason and time of its last
  change by the connector and the end of a rate-limit window still in the future), sync mode and whether
  credentials are present, never the credentials or settings. *Add connection* and *Edit* (see **Creating
  connections**); connections managed in config are read-only. An OAuth connection's card has *Connect* and the
  redirect URI (see **Connecting with OAuth**). With the sCommerce payment bridge active, the aFina
  payment methods of the checkout and
  "Add payment method to sCommerce" for each live payment connection.
- **Deliveries**: filters by consumer, status, error code and order; the error code and the connector's remedy in
  the manager's language; "Retry" for failed or closed deliveries and "Close without delivery" (confirmed,
  irreversible) for waiting or failed ones. Details show the event in its observe view and the action history.
  Parked deliveries show as *Waiting for a condition* with their code, reason, what they wake on, since when and
  when they give up. "Retry now" runs a waiting one at the next pass, "Retry all with code" (with an error code
  filter) retries every failed or waiting delivery with that code, and "Wake by order or payment" wakes a subject.
- **Mappings**: per connection, the keys failed deliveries wait for, the mappings with their revision; save (a
  replacement needs the revision shown) and delete (confirmed). A connector class implementing
  `Connectors\MappingValueValidator` checks a value before it is saved here or by `afina.mapping.save`: an invalid
  value is refused with the connector's translated reason (and a suggested value where it found one), a value it
  cannot check is not saved (the validator throws `MappingCheckFailed` with the reason `unavailable`,
  `permission_denied` or `failed`, which picks the message), and a normalized value is stored instead of the typed one.
- **Payments**: by order and status, with amounts, the pending stage, provider facts, refunds with their status
  (an `unknown` one keeps its amount reserved), environment and the ids connected services hold for the order; no
  customer data. Above them, payment notifications in quarantine by their metadata, with how to replay or dismiss
  them from the console; the tab shows how many wait.
- **Documents**: legal documents by order, number and approaching or overdue deadline, with the status of each
  dimension and its history, links, identifiers, deadlines with their state, the retention end and the files; the
  tab shows how many documents have an overdue deadline. "Waive" sets a deadline aside with a reason. With
  `afina_documents_view`, the recipient, the reasons and the download of each file (an attachment, checked against
  its hash).
- **Consumers**: subscriptions, live pauses (resume), a live lane retrying after errors (shown as *Retrying*, not
  paused) and the history lane (pause, resume), with their history.
- **sCommerce**: with the sCommerce order adapter, the backfill of existing orders: count, start (confirmed),
  progress and cancel (see "Existing orders").

`afina_view` shows the pages; actions need `afina_manage` and are not shown without it. Refunds are shown, not
started: they start from the sCommerce order screen. The pages and the MCP tools below are thin layers over the same `Admin\Operations`: the same permission
checks, field allowlist, reasons and audit trail, recorded as `manager:<user id>` (pages) or `mcp:<user id>` (tools).

## AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) (`evolution-cms/emcp` 0.4, EVO 3.5.2+) installed, an AI agent
can look after the shop's integrations through `afina.*` tools on eMCP's `content` server (`mcp.server` in
`config/aFina.php`), acting as the manager whose token it holds: the identity is that manager, never an argument.
Without eMCP nothing of `src/Mcp` is loaded; `mcp.enabled = false` switches the tools off. The `afina` skill in
`skills/afina/` teaches the agent the diagnosis order and what it must not do.

Every tool checks the manager's permission itself, on top of eMCP's gate. Answers never contain credentials, webhook
secrets, connection settings, raw payloads, receipts, payment context or customer data; events are shown in the
observe view of the minimisation policy only. Refusals are eMCP `ToolError` results (`forbidden`, `not_found`,
`invalid`, `refused`, `ambiguous`, `afina.conflict`, `afina.operation_failed`, `afina.requeue_failed`, `afina.listener_failed`). Every change
needs a `reason`, recorded with the manager (`mcp:<user id>`) in `afina_delivery_actions`, the mapping metadata or,
for a deleted mapping, `afina_mapping_actions`. Like eMCP's gate, the Administrator role (1) passes the `afina_view`,
`afina_manage` and `afina_documents_view` checks without an explicit grant; `afina_refund` and `afina_capture` stay
explicit even for it.

| Tool | Kind | Permission | Gate |
|---|---|---|---|
| `afina.health` | read | `afina_view` | |
| `afina.connections` | read | `afina_view` | credentials only as yes/no |
| `afina.deliveries` | read | `afina_view` | filters: order, status, consumer, code, event, lane; 50 per page |
| `afina.delivery.show` | read | `afina_view` | observe view of the event only |
| `afina.consumers` | read | `afina_view` | |
| `afina.mappings` | read | `afina_view` | with the keys deliveries failed on |
| `afina.payments` | read | `afina_view` | Finance tables; 50 per page |
| `afina.documents` | read | `afina_view` | no recipient data, reasons or files; `deadline` filter; 50 per page |
| `afina.operations` | read | `afina_view` | |
| `afina.scommerce.payment_methods` | read | `afina_view` | sCommerce payment bridge active |
| `afina.consumer.pause` | write | `afina_manage` | history lane only |
| `afina.consumer.resume` | write | `afina_manage` | |
| `afina.delivery.redeliver` | write | `afina_manage` | |
| `afina.delivery.retry_now` | write | `afina_manage` | idempotent |
| `afina.deliveries.retry` | write | `afina_manage` | by error or park code; consumer, environment, subject |
| `afina.deliveries.wake` | write | `afina_manage` | by subject; consumer |
| `afina.deliveries.wake_parked` | write | `afina_manage` | parked of one consumer; connection; 500 per call |
| `afina.mapping.save` | write | `afina_manage` | replacing needs `expected_revision` |
| `afina.operation.run` | write | `afina_manage` | plus `afina_refund` / `afina_capture` for money; see below |
| `afina.scommerce.payment_method.add` | write | `afina_manage` | sCommerce payment bridge active; live connection |
| `afina.connection.save` | write; delete and secrets destructive | `afina_manage` | secrets only with `mcp.connection_secrets`; `confirm=true` for delete and secrets |
| `afina.connection.test` | write (status) | `afina_manage` | |
| `afina.scommerce.backfill_status` | read | `afina_view` | sCommerce order adapter active |
| `afina.delivery.ignore` | destructive | `afina_manage` | `confirm=true` |
| `afina.mapping.delete` | destructive | `afina_manage` | `expected_revision`, `confirm=true` |
| `afina.scommerce.backfill` | destructive | `afina_manage` | sCommerce order adapter active; `reason`, `confirm=true` (not for `dry_run`) |
| `afina.subject.find` | read, personal data | `afina_manage` | `mcp.subject_tools` |
| `afina.subject.export` | read, personal data | `afina_manage` | `mcp.subject_tools` |
| `afina.subject.erase` | destructive, personal data | `afina_manage` | `mcp.subject_tools`, `confirm=true` |

Write tools need eMCP's write tools enabled and the `mcp:write` scope; destructive ones also the destructive switch
and `mcp:destructive`. On an eMCP too old to gate writes they are refused.

`afina.connection.save` is a write tool whose `delete` (and any call carrying secrets) is destructive: such a call
also needs eMCP's per-call permission (`CallPermissions::destructiveAllowed()`: destructive tools enabled and
`mcp:destructive`) and `confirm=true`. **Agents enter no secrets by default:** a call with `credentials` is refused,
nothing is saved, and the answer says where the owner enters them (manager, `afina:connection:credentials --stdin`,
or `credentials_env` in config). Setting `cms.settings.aFina.mcp.connection_secrets` to `true` lets agents send
them; they then pass through the AI provider. Every change is logged as `aFina connection change` (actor, action,
connection, secret field names, reason, outcome), never a value.

`afina.operation.run` starts a registered connector operation only if its package registered a runner for it in
`Operations\OperationHandlers` (an `OperationHandlerInterface`); listed operations without one are refused. Read and
normal-write operations need `afina_manage`; financial operations need `afina_refund` (refunds) or `afina_capture`
(captures), other money moves and irreversible operations are refused, and so are checkout-only scopes. The handler
gets a `LocalAuthorization` with the manager and the reason.

**Personal data tools are off by default.** Setting `cms.settings.aFina.mcp.subject_tools` to `true` (in the site's
`core/custom/config/cms/settings/aFina.php`; there is no settings screen) registers `afina.subject.find|export|erase`, which wrap `afina:subject:find|export|erase`. Turning it on
sends customers' personal data to the AI provider behind the agent; the shop owner decides whether that is lawful
and is responsible for it (GDPR). While it is off the tools are not listed and a direct call is refused. Every
call is logged (`aFina MCP subject tool`: tool, actor, a hash of the subject reference, reason, outcome), never the
data itself. The hash is an HMAC keyed with the aFina secret (`AFINA_SECRET` or `core/custom/afina.secret`), so small
customer ids cannot be found by hashing guesses; it changes when the secret is rotated, and without a secret the
tools refuse.

## Permissions

The migrations register the manager permissions `afina_view`, `afina_manage`, `afina_documents_view`,
`afina_refund` and `afina_capture` in an `aFina` group. The Administrator role gets view, manage and documents.
`afina_documents_view` downloads the files of legal documents and shows their recipients; viewing alone lists
documents without them. Refund and capture are not part of manage and are not assigned to any role by default. A refund from the sCommerce order screen needs both sCommerce's
`scommerce_payment_refund` and `afina_refund`.

## No guarantees

aFina is a technical integration tool. It does **not** certify or guarantee compliance with any law, regulation or
standard, including tax, accounting, payment-services, data-protection or card-industry rules. Whether a setup
meets the obligations that apply to you is for you and your advisers to decide.

The software is provided without warranty. See [LICENSE](LICENSE) for details.

## Development

The test suite has no vendor directory of its own. It borrows the autoloader of an Evolution CMS 3.5.x checkout that
has its dev dependencies installed, including Pest 4. Never run Composer inside that CMS checkout. The suite runs on
PHP 8.3 and 8.4.

```sh
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.4 $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage

# Optional runtime smoke on the PHP 8.3 baseline
EVO_CORE_PATH_TEST=/path/to/evolution/core php8.3 tests/smoke.php
```

`EVO_CORE_PATH_TEST` points at the `core` directory of that checkout; without it the suite looks for a sibling
`evolution/core`. Packages built on aFina (aDolibarr, aVoucher) use the same borrowed-core harness and also read
`AFINA_PATH_TEST`, the aFina checkout whose source they load, else a sibling `aFina/`. aFina's own suite does not
need it.

Tests use an isolated in-memory SQLite database, whose schema comes from the package's migrations as they are added. See
[CONTRIBUTING.md](CONTRIBUTING.md) before you send a change, and [SECURITY.md](SECURITY.md) to report a
vulnerability.

## License

[GPL-3.0-or-later](LICENSE)

## sCommerce adapter

`Elcreator\aFina\SCommerce` is loaded only on PHP 8.4+ when sCommerce is installed (`cms.settings.aFina.scommerce.enabled`
can switch it off); otherwise no class of it is touched and the kernel boots as before. It reads orders as
`OrderSnapshot` (stable `line_key`, effective and base SKU, `Money` in minor units), plus minimal customer, guest and
SKU lookups for ERP connectors.

Packages that read orders resolve `Elcreator\aFina\Commerce\OrderProviderInterface` from the container, not
`SCommerceAdapter`. With sCommerce the kernel binds the interface to the adapter, unless another order source bound
it first; the kernel does not replace that binding. Without an order source the interface is not bound, and a package
reports its own "order source missing" error.

Changes reach the outbox as `OrderCreated` and `OrderUpdated`. The main source is the sCommerce domain events
(`order-events`: `sCommerce.OrderCreated`, `OrderUpdated`, `OrderStatusChanged`, `OrderPaymentStatusChanged`,
`OrderCancelled`, `OrderDeleted`, `PaymentRecorded`, `PaymentStatusChanged`). They are dispatched after commit,
once per operation, with the committed order. Fallbacks are the model events of `sOrder` and `sOrderPayment`, the
legacy `sCommerceAfterOrderSave` hook, and `OrderScanner` (query-builder and bulk writes), which
`php artisan afina:scommerce:scan` (`--limit`, default 200) runs every minute from the CMS scheduler. It finds a
change by `updated_at`, so a write that does not move `updated_at` is seen only on the order's next change.
Its first run publishes nothing: it starts at the orders that exist at that moment (see "Existing orders"). Every path re-reads or passes the order row to `OrderIngest`. A change has one mutation identity
(`scommerce:<environment>:order:<id>:<revision>`, the unique `afina_source_journal.mutation_key`), so an event is
published once however many paths see it. The scan cannot see intermediate transitions or hard deletions. Source
state and the journal live in kernel tables.

### Existing orders

Orders that were in the shop before aFina are not sent by default. The first `afina:scommerce:scan` records a
baseline in its cursor (`baseline_at`, the time, and `baseline_id`, the highest order id then) and moves the cursor
to the newest order, publishing nothing; orders written in that same second are remembered by content, so a later
write in the same second still counts as a change. Orders created or changed after that are sent as usual; an old order that
changes later is sent then, as `OrderCreated` (aFina has not seen it before). A scan cursor saved before this version
has no baseline and keeps working as before.

To send the history, load it explicitly. `OrderBackfill` publishes `OrderCreated` for every order up to
`baseline_id` that has no revision in aFina (without a baseline: up to the highest id when the run starts);
soft-deleted orders are left out. Filters: creation period (`from`/`to`, whole days), status codes and order ids.
A dry run only counts the orders and lists the consumers that would get them (by the environments of those orders). A run is one background job
(`afina.scommerce.backfill`, run by `afina:jobs:drain`) that works in batches of 200 with its progress stored; it
continues in the next drain run after about 50 seconds. Only one run at a time: a second start is refused until
the first ends or is cancelled. A cancel stops it between two batches. An order already sent has a revision and is
skipped, so a repeated run sends nothing twice; an order that fails is counted as an error and left for the next run.

- **Manager**: **Modules → aFina → sCommerce**, "Load existing orders…": period, status codes, "Count" (the number
  and the consumers), then the reason and a confirmation; progress, the result and "Cancel backfill" are shown there.
  `afina_manage` only, through the same `Admin\Operations` write path as the other actions.
- **CLI**: `php artisan afina:scommerce:backfill --from=2025-01-01 --to=2025-12-31 --status=1 --status=2 --dry-run`;
  without `--dry-run` it asks and starts (`--force` skips the question, `--reason` is kept with the run), `--show`
  reports progress, `--cancel` stops it, `--id=` limits it to order ids.
- **AI agents**: `afina.scommerce.backfill` (destructive: `dry_run=true` counts; a start needs `reason` and
  `confirm=true`; `cancel=true` stops) and `afina.scommerce.backfill_status`.

What a consumer gets: one `OrderCreated` per order, with the usual snapshot payload plus `"backfill": true` at the
top level of the payload, so it can treat history apart (an ERP connector may skip customer emails or stock moves,
for example). It reaches every consumer subscribed to `OrderCreated` in the order's environment, on the live lane.
The observe-only view keeps `backfill`; a consumer with an `allowlist` policy needs `/backfill` in its list to see it.
Later changes of such an order are ordinary `OrderUpdated` events without the marker.

### Order queries

For backfill and reconcile the adapter also implements `Commerce\OrderQueryProviderInterface`, which extends
`OrderProviderInterface`. It is a separate interface so an order provider that implements only `get()` keeps
working. Check `instanceof OrderQueryProviderInterface` before using it. The kernel binds `OrderQueryProviderInterface`
to the adapter too, by the same rule: an order source bound to it first keeps it. All three methods return snapshots with
their stored revisions. Pages hold at most 200 orders (`limit`, default 50). Cursors are opaque. A `changes` cursor
and a `list`/`openOrders` cursor are not interchangeable: each is refused by the other.

- `list(OrderQuery)`: every order, deleted and cancelled ones included, by id. `OrderQuery` filters by `environment`
  (`live`/`test`, as the snapshot tells them), a creation period `[createdFrom, createdBefore)`, order `statuses`,
  `paymentStatuses` and `ids`. An empty list means no filter. `OrderPage::$nextCursor` is `null` on the last page.
- `openOrders(OrderQuery)`: like `list`, without soft-deleted orders. It keeps payment statuses of an order not paid in
  full (`SCommerceAdapter::OPEN_PAYMENT_STATUSES`: pending, awaiting confirmation, partially paid, failed, cancelled,
  rejected, authorized, pending verification, expired) and leaves out the order statuses deleted, cancelled, returned
  and failed (`CLOSED_ORDER_STATUSES`).
- `changes(ChangeQuery)`: orders changed after the cursor, by `(updated_at, id)`, which is the scan's keyset. Orders
  with equal `updated_at` are neither skipped nor repeated. `ChangePage::$nextCursor` always holds the position to
  continue from, also when nothing changed, and `hasMore` tells that more changes are already waiting. Like the
  scan, it sees only the current state. A write that does not move `updated_at` is not seen, and neither is a
  transaction that commits after a later change was read. Reconcile such cases with `list` over a period. Unlike the
  scan, it has no baseline: without a cursor it starts at the oldest change and walks every order, history included
  (revision 0 for orders aFina never sent).

### Order snapshot fields

Besides identity, contact, shipping, statuses, `total` and `lines`, a snapshot carries what the shop stored about
numbers and taxes. aFina computes no tax. A value the shop did not store, or stored in a wrong type, is `null`.
Amounts are `{amount_minor, currency}` in the order currency. Rates are percents as decimal strings, such as `"21"`
or `"8.5"`.

- `shipping`: the flat fields of `s_orders.delivery_info` (`method`, `cost`, ...), plus the address fields sCommerce
  nests under `delivery_info.address` or under the delivery method's own key (`delivery_info.courier`), also as
  `recipient_<key>`: `address`, `street`, `house`, `build`, `flat`, `room`, `city`, `region`, `zip`, `postcode`,
  `country` and `warehouse`. A flat field wins over a nested one. A nested street without a flat `address` also gives
  `address` (street and house or building number), the line consumers such as aDolibarr print. Recipient names, phones
  and carrier refs in the nested data are left out. An order whose nested address was not in its snapshot before gets
  it in one `OrderUpdated` on its next ingest (any save); orders with flat fields only keep their fingerprint.
- `reference`: the shop's business order number (`s_orders.reference`, without the integration prefix), or `null`.
  The pay link `identifier` is never sent.
- `totals` (`s_orders.totals`, written by `sCommerce.ResolveOrderTaxes` listeners), or `null`: `subtotal_net`,
  `subtotal_gross`, `shipping_net`, `shipping_gross`, `shipping_tax_rate`, `discount_gross`, `tax_total`,
  `grand_total` and `prices_include_tax`.
- On each line: `tax_rate`, `tax_code`, `tax_amount` (tax of the whole line), `prices_include_tax` and
  `discount_amount`. sCommerce keeps no per-line discount, so `discount_amount` is `null` for it.
  `requires_shipping` and `tracks_inventory` are `true` on lines of orders created before sCommerce 1.5.0.

None of these fields is personal data. Consumer minimisation policies are not widened automatically. The content
fingerprint now covers these fields. An order stored before them, whose content is otherwise unchanged, takes the new
fingerprint on its next ingest without a revision or an event, unless it has a payment method (see **Payment
method** below).

These fields are read from what sCommerce stores. A key sCommerce core never writes is read only when a site's
checkout adds it (through `sCommerce.CheckoutValidationRules`), and stays `null` otherwise.

| Field | sCommerce source |
|---|---|
| `customer.type` | `company` when `company`, `company_id` or `vat_id` is present, else `person`. A hint only (see below) |
| `customer.name` | `user_info.first_name`, `middle_name`, `last_name` (or a legacy `user_info.name`) |
| `customer.company` | `user_info.company`. Core does not store it, so it is `null` unless the checkout adds it |
| `customer.company_id` | The registration number (IČO, NIP or REGON, ЄДРПОУ, SIREN): the first non-empty of `user_info.company_id`, `ico`, `company_code`, `registration_number` |
| `customer.tax_id` | The tax number that is not the VAT id (Slovak DIČ): the first non-empty of `user_info.tax_id`, `dic` |
| `customer.vat_id` | The VAT id (IČ DPH, NIP-VAT, EU VAT): the first non-empty of `user_info.vat` (checkout field `user.vat`), `vat_id`, `ic_dph`, `vat_number` |
| `customer.vat_validated` | `user_info.vat_validated`, only a stored boolean. Core never writes it, and aFina validates nothing. Trust it only if the site sets it on the server, not from customer input |
| `customer.email`, `customer.phone` | `user_info.email` (lowercased), `user_info.phone` |
| `billing_address.name`, `.company` | the customer's name and company |
| `billing_address.line1`, `.city`, `.postcode`, `.region` | `user_info.address.street`, `city`, `zip`, `state` |
| `billing_address.line2` | `null`: not stored |
| `billing_address.country` | `user_info.address.country` when it is two letters (uppercased), else `null` |
| `billing_address.country_text` | `user_info.address.country` as entered (free text), for consumers that map country names |
| `delivery_required` | `delivery_info.required` when stored (`false` for a cart without shipped lines), else `true` with a delivery method, else whether a line requires shipping; `null` without lines |
| `payment_schedule` | `payment_info.schedule` (`payment-schedule`): `{id, kind, amount, due, label}` per item |
| `payment_method` | `payment_info.method`: `{code, kind, provider, label}`, or `null` when the order stored no method (payments switched off). See **Payment method** below. Besides `schedule` and `method`, no `payment_info` key is read: gateway replies merged into it at checkout stay out |
| `meta` | only `s_orders.meta.integration.source` (the checkout path, such as `storefront`). Test recipients, actor ids, resolver references and inventory state stay out |
| `lang`, `domain` | `s_orders.lang` and `s_orders.domain` (the site key) as stored, `null` where the column is missing |
| line `variant_sku` | the effective `sku` when it differs from `product_sku` |
| line `unit_price_net`, `unit_price_gross` | the line's `unit_price_net` and `unit_price_gross` (`line-tax-data`) |
| line `tax_net`, `tax_gross` | `null`: sCommerce stores unit prices, not line amounts, and aFina computes none |

**Company ids.** sCommerce core stores only `user.vat`; the other ids are read when a site's checkout adds them.
`commerce.customer_fields` in `config/aFina.php` names the `user_info` keys per id, tried in order, and the first
non-empty one wins. An id the setting leaves out keeps its default list, and without the setting the defaults above
apply. All three are written alike in the snapshot: trimmed, without whitespace inside, and the VAT id with its
two-letter country prefix in upper case (`sk 2020 123 456` becomes `SK2020123456`). aFina validates none of them,
as with `vat_validated`. `OrderCustomer::identifier()` and `vatIdentifier()` apply the same rules for other shop
adapters.

- `type` = `company` is a hint, not proof of VAT status, of a business purchase or of a legal person: a sole trader
  is a natural person with a company id. Never decide e-invoice duty on it alone, and never treat one national id
  as another: the Slovak DIČ, the routing identifier of eFaktúra, is not the IČO.
- An order stored before these fields whose content is otherwise unchanged takes the new fingerprint on its next
  ingest without an event. A VAT id with spaces or a lowercase prefix is now written differently, so such an order
  gets one `OrderUpdated` on its next ingest, as does an order whose checkout stored a company id or a payment
  method.

**Payment method.** `payment_method` (`Commerce\PaymentMethod`) tells which method the buyer chose, so a package
can tell "bank transfer, waiting for the money" from "card, waiting for the webhook":

- `code`: the checkout key sCommerce stores in `payment_info.method`, as is: the method name followed by the row
  identifier of `s_payment_methods` (`bank_invoice`, `cash`, `bank_invoice2` for a second row). An aFina method is
  `afina_<connection public id>_<method code>`.
- `kind`: one of the closed list below, from `commerce.payment_kinds` in `config/aFina.php` (code => kind). An aFina
  method is looked up by its whole code, then by its method code (`card`). A code that is not listed has no kind
  (`null`). aFina never guesses one.
- `provider`: for an aFina method, the provider of its connection (`stripe`, `mock`, ...); `null` for other methods
  and once the connection is deleted.
- `label`: `null` for sCommerce, which keeps no method title on the order. Reading the title from
  `s_payment_methods` would change the snapshot of every old order when an admin renames the method. Other shop
  adapters may fill it with a display name, never with personal data.

| `kind` | Meaning | Default codes |
|---|---|---|
| `bank_transfer` | the buyer pays to a bank account after ordering | `bank_invoice` (sCommerce), `bank_transfer` |
| `card` | a card payment through a gateway | `card` |
| `cash_on_delivery` | cash or card paid to the courier | none; map `cash` to it where that is how cash is paid |
| `cash` | cash in person | `cash` (sCommerce) |
| `wallet` | a wallet such as PayPal, Apple Pay or Google Pay | `paypal`, `apple_pay`, `google_pay` |
| `other` | any other known method (vouchers, direct debit, ...) | none |

```php
// config/aFina.php: entries replace the defaults one by one; null clears a kind.
'commerce' => [
    'payment_kinds' => [
        'cash' => 'cash_on_delivery',
        'bank_invoice2' => 'bank_transfer',
        'sepa_debit' => 'other',
    ],
],
```

A kind outside the list is read as `null`. `payment_method` is not personal data: the observe and analytics views
keep it (only the four keys, as strings), and an allowlist consumer lists `/payment_method`. An order stored before
it whose content is otherwise unchanged and that has no method takes the new fingerprint without an event. An order
that has a method gets one `OrderUpdated` on its next ingest (any save), since its method is news to consumers. The
deploy itself publishes nothing: unchanged orders are not read again. A changed method or kind (also by a change of
`payment_kinds`) is an `OrderUpdated` on the order's next ingest.

`customer` and `billing_address` are personal data, like `contact`. An observe-only consumer never gets them. An
allowlist consumer gets only the JSON Pointers it lists, such as `/customer/vat_id`. Erasure and subject export
cover them with the rest of the stored snapshot. The fingerprint covers the new fields, so a changed billing address
is an `OrderUpdated`. An order stored before them (`OrderSnapshot::priorFingerprints()`) whose content is otherwise
unchanged takes the new fingerprint on its next ingest without a revision or an event. So for such an order, a first
change after the deploy that touches only the new fields (billing address, schedule, `lang`, `domain`) is taken
without an event too. It reaches consumers with the order's next change. An order with a payment method is the
exception: it matches no earlier fingerprint and comes as `OrderUpdated`.

### Payment methods

When Finance is registered as well, each aFina payment connection can back sCommerce payment methods, one
`s_payment_methods` row per connection and method code (`card`, `paypal`, ... as the provider's manifest lists them).
The classes live in `Elcreator\aFina\SCommerce\Payments` and load only behind the same guard.

- **Adding.** `php artisan afina:scommerce-payment-method <connection id or public id> <method> [--inactive]
  [--position=N] [--title="Card"]`, or `PaymentMethodCatalog::add()` from code. A method is never added on its own.
  Repeating the command changes nothing: an existing row keeps its switch, position, title and settings. Only a live
  connection is accepted; a test order is paid through the test connection of the same provider.
- **Switching off.** The administrator turns a method on and off, orders it and names it in the sCommerce manager
  (`active`, `position`, `title`, `description`). A method that is off is not offered and takes no payment. Its row
  and its payments stay. The method is also unavailable while its aFina connection cannot take payments: the
  connection is not `active` (disabled, paused, degraded, ...), it has no credentials, or its provider is not
  installed. The reason is logged once per process. Unlike a method the admin switched off, which sCommerce leaves
  out by itself, such a method stays in `getPayments()` with `available: false` (sCommerce 1.4.2 lists every active
  row and does not ask `isActive()`). Checkout refuses it; themes should filter it out, as the partial below does.
  A method whose provider declares it for other currencies only (`methodCurrencies`, e.g. SEPA in euro) is
  unavailable for the storefront's current currency (reason `currency_not_supported`), refused at checkout for an
  order in another currency (`AFINA_CURRENCY_NOT_SUPPORTED`) before any payment is opened, and shows no pay button.
- **Styling the list.** Besides `id`, `key`, `name`, `title` and `description`, each entry of `sCheckout::getPayments()`
  carries `provider`, `method_code`, `icon`, `css_class`, `brand` and `available`. The administrator can override
  `icon`, `css_class` and `brand` in the method settings. A theme partial, for example:

  ```blade
  @foreach(sCheckout::getPayments() as $payment)
      @continue(($payment['available'] ?? true) === false)
      <label class="{{ $payment['css_class'] ?? 'payment' }}">
          <input type="radio" name="payment[method]" value="{{ $payment['key'] }}">
          @if(!empty($payment['icon']))<span class="payment-icon payment-icon--{{ $payment['icon'] }}"></span>@endif
          <span>{{ $payment['title'] }}</span>
          @if(!empty($payment['description']))<small>{{ $payment['description'] }}</small>@endif
      </label>
  @endforeach
  ```

- **Paying.** The method implements the installment marker, so it charges only the amount sCommerce computes on
  the server (`payment_request`: deposit or final). At checkout without a schedule, sCommerce passes none, and the
  same request is computed from the stored order. Client fields never set the amount. The order is found by its
  identifier. `PaymentInitiator::initiate()` runs with the intent
  `scommerce:<order>:<kind>:<installment>:<method key>:<amount minor><currency>`: the same method and amount reach the
  same payment, while another method or a changed total opens a new one, and so does the same method after the
  payment failed or expired. The answer is `{success: true, afina_payment_id, redirectTo?}`, or
  `{success: false, message, error_code}`; sCommerce stores it in `payment_info`. The provider gets only an opaque order
  reference (the order uuid), never a name or email. `payButton()` renders a form that posts the order identifier to
  the sCommerce pay link and shows the server-side amount.
- **Return URLs.** Hosted payment pages (Stripe Checkout and the like) need to know where to send the customer
  back. The provider gets `success_url` and `cancel_url` in the payment metadata: absolute URLs on this site from
  `scommerce.return_urls` in `config/aFina.php`, a path or an absolute URL on the site's host where `{identifier}`
  becomes the order identifier. sCommerce has no storefront order page of its own (its pay link takes only POST), so
  point `success` at the theme's thank-you page and `cancel` at a page that shows the order's pay buttons. Empty
  values use the start page with `?order=<identifier>&payment=success` (or `cancel`). Paths are resolved against
  `scommerce.site_url`, else the `site_url` of Evolution CMS. A URL on another host is ignored with a warning; without
  an absolute site URL no return URLs are sent, and a provider that needs them refuses the payment.
- **Thank-you page.** `CheckoutPayments::orderPayment($identifier)` gives the theme the latest aFina payment of the
  order with that identifier (the one the return URL carries): `payment_id`, `method`, `kind`, `status` and
  `pending_stage`, without amounts or customer data, or null. With it the page can tell a paid order (`captured`)
  from one whose SEPA debit is on its way (`pending`, `processing`) and from a payment page left before the end
  (`pending`, `awaiting_customer`):

  ```blade
  @php
      $payments = \Elcreator\aFina\SCommerce\Payments\CheckoutPayments::class;
      $payment = app()->bound($payments) ? app($payments)->orderPayment((string) request('order')) : null;
  @endphp
  @if(($payment['pending_stage'] ?? null) === 'processing')<p>Your payment is on its way.</p>@endif
  ```

- **Order list filter.** The sCommerce order list offers one payment method filter entry per method `name` and
  compares it with `payment_info.method`, which stores the method key (`name` + `identifier`, e.g.
  `afina_<connection>_card`). So every aFina row (one `name`, `afina`, many identifiers) appears as a single entry
  under the title of the last row, and that entry matches no order. Another `name` per method code would only split
  the titles: the stored key still carries the identifier, existing rows and orders would need a migration, and the
  payment intent key would change. The fix belongs in sCommerce (list the methods by `key` and filter by it); until
  then filter by order or use aFina's Payments tab.
- **Test mode.** The environment comes from the order's stored checkout context (`meta.integration`). A test order is
  paid only through an active test connection of the same provider, never a live one. Guest test orders and
  providers without a test connection are refused with a message.
- **Ledger.** Opening a payment writes nothing to the sCommerce payments ledger: sCommerce counts a `pending` row as
  allocated money, so an abandoned attempt would stop the customer from paying with another method. The consumer
  `afina/scommerce/ledger.v1` takes `PaymentCaptured` of every environment. It records each capture allocated to a
  sCommerce order as a `captured` row through `PaymentFlow` (provider `<aFina provider>-<environment>`, amount from
  minor units by the currency exponent, reference = the provider fact id, metadata without personal data), and
  sCommerce derives the order payment status from it. A replayed event adds no row. A late capture of an abandoned
  attempt, after another method paid the order, is recorded as well, because the money arrived: the ledger shows the
  overpayment and a warning with the code `AFINA_SCOMMERCE_OVERPAID` is logged, so a manager can refund it. Another currency than the order's, another environment and a ledger conflict fail permanently;
  an order not found yet is retried. The consumer installs an allowlist minimisation policy unless one is configured
  for its id.
- **Refunds.** On sCommerce 1.5 and later, the order screen offers *Refund* on a captured aFina row when the
  provider declares `refund`; capture and cancel are not offered. sCommerce checks `scommerce_payment_refund`,
  aFina checks `afina_refund`. The refund goes through `PaymentRefunder` against that capture. A confirmed refund is
  written to the ledger at once as a `refund` row (provider `<aFina provider>-<environment>`, reference = the
  provider refund id, parent = the capture row), and sCommerce sets the order to partially refunded (7) or refunded
  (6). The ledger consumer takes `PaymentRefunded` too, so a refund from a notification or the provider dashboard
  gets the same row, and a row already written is not repeated. An unclear outcome answers *pending* and keeps the
  amount reserved until it is resolved (see **Refunds** under Finance). Rows aFina did not write, such as a gift
  card, are refused. On an older sCommerce the method loads without refunds. Known limit: sCommerce picks the
  order's method from the order, so on an order paid with a gift card and a card, the card row shows no *Refund*
  button.
