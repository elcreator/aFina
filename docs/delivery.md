# Delivery

`php artisan afina:deliver` hands queued deliveries to the subscribers registered in that process. A subscriber
implements `Elcreator\aFina\Delivery\EventSubscriberInterface` and is added with `SubscriptionRegistry::register()`.
Its `handle()` returns a `DeliveryOutcome`. It throws `RetryableIntegrationException` for transient failures and
`PermanentIntegrationException`, with a remedy, for failures a retry cannot fix. When its service is down (cannot be
reached, timed out, answers that it is unavailable) it throws `ServiceUnavailableException`, a retryable exception
that waits and pauses the consumer instead (see **Service outages**). Any other throwable counts as transient. A
delivery can run more than once, so subscriber effects must be idempotent on the event id.

- **Bounded runs.** Each run attempts every due delivery at most once, up to `--limit` (default 100). Deliveries it
  cannot claim, because they are held or another worker took them, do not count: the run goes on to the ones behind. With
  `--max-seconds=N` it keeps polling for N seconds. The CMS scheduler does not run it: give it its own cron line
  or keep it running under a supervisor.
- **Planned settings.** A change of accounting settings whose date has come is applied before each pass. While that fails
  for the moment, the pass takes no delivery and says so, for 15 minutes at most; see
  [Versions of accounting settings](settings-history.md#a-later-date).
- **Leases and fencing.** A claim moves the row to `running` with a random lease token and `lease_until`. The
  outcome write matches that token, so after a lease runs out and another worker reclaims the row, the first worker
  cannot complete, retry or bury it. The end is also kept as seconds since 1970 UTC (`lease_until_ts`), which a change of the
  website's [time zone](operations.md#a-change-of-the-websites-time-zone) does not move.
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
  exactly one worker. A worker that can claim no delivery for it (held, or taken by another) leaves the probe due.
  Any answer to the probe other than a wait lifts the pause: a success, but also an error of that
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
- **Delivery context.** A subscriber implementing `ContextAwareSubscriberInterface` gets
  `handleInContext(EventRecord $record, DeliveryContext $context)` instead of `handle()` or `handleRecord()` for
  single deliveries. `DeliveryContext` carries `deliveryId`, `attempts` (this send, counted from 1), `waits` (counted
  waits before this send), `firstWaitAt`, `parkedAt`, `parkChecks` and `lane`, so a package can keep its own window,
  such as a lookup retry period, shorter than `delivery.wait_limit`. Batch calls carry no context.
- **Checkpoints.** `Checkpoints\CheckpointRepository` reads and moves `afina_checkpoints` cursors per
  `CheckpointScope`. `advanceWatermark()` and `locked()` hold the scope's row lock, and a watermark never moves back.

The defaults live in the `delivery` section of `config/aFina.php`.

## Parked deliveries

A subscriber that has to wait for a known business condition returns
`DeliveryOutcome::park(string $code, string $reason, array $wakeOn, ?\DateTimeInterface $until = null, ?string $remedy = null, ?\DateTimeInterface $wakeAt = null, ?ParkRelease $release = null)`:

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
  for publishers (and non-event wakes, see **Wake signals**) still in their transaction. On MySQL and MariaDB it
  waits at most 3 seconds for each of those two counter rows, its session's
  `innodb_lock_wait_timeout` for that step only (`lock_timeout` on PostgreSQL), and a park whose wait gives up is
  made due at once. So while a shop
  transaction that has published runs long, parks on any subject run again every few seconds, and a batch of parks
  waits up to 3 seconds for each. A package whose condition is not an event, such as an
  invoice it created itself, calls `Delivery\Parking::wake($subject, $consumerId)`.
- **A wake is not lost while the delivery runs.** A wake that finds a matching delivery being handled does not
  interrupt it: it sets `wake_pending_at`, and a park returned under that lease is due at once instead of at its
  recheck. Each claim clears the mark, so a wake before the claim (which the run sees anyway) or under an older
  lease that ran out does not carry over, and any outcome clears it. `Parking::wake()` matches the deliveries in the
  wake index, so it covers a delivery that runs again after a park on the subject. For a subject the running
  delivery is not parked on yet, such as a review item it opens during this run and an operator closes before the
  park, `Parking::wake()` also leaves a signal (see **Wake signals**), and a park on that subject under a lease
  claimed before the wake is due at once. `DeliveryOperations::wake()` also matches running deliveries of the
  subject's own events, and `wakeParked()` the consumer's running deliveries. An empty `$wakeOn` relies on the
  recheck alone.
- **Wake signals.** Each `Parking::wake()` and `DeliveryOperations::wake()` (and a kernel wake of an order subject
  when a document changes; never an outbox event, which the stream position covers) adds a row to `afina_wake_signals`, numbered by the
  `wake_signals` row of `afina_sequences`. A claim records that counter; after a park writes its wake rows, the
  worker makes the park due at once if one of its subjects has a signal numbered after the claim, for its consumer or
  for any. Call `wake()` after the change it announces, in the same transaction or after its commit. In a
  transaction that also publishes events, publish first: the publisher locks the stream counter, the wake then the
  signal counter, and the reverse order can deadlock. The signal counter row is held by each waker until its commit,
  so non-event wakes are serialised the way publishers are. The worker deletes signals older than its lease plus a
  day, checking at most hourly; a park that comes later than that after the wake relies on the recheck.

  Why no wake falls between the park and the check, under READ COMMITTED on MySQL/InnoDB and PostgreSQL: the waker
  increments the counter row (an exclusive row lock until its transaction commits), inserts its signal, and only then
  reads the wake rows. A `wake()` outside a transaction numbers the signal in a short transaction of its own, so the
  signal is committed before that read. The parker commits the `parked` status, then its wake rows, then takes a shared
  lock on the counter row and reads the signals in a new statement. If the waker's read of the wake rows came after
  the parker committed them, the waker finds the delivery parked and makes it due itself. Otherwise the waker
  already held the counter row when the parker asked for it, so the parker waits until the waker commits and then
  sees its signal. Both waits are on a row that exists, not on a row another transaction inserted: PostgreSQL's
  `FOR SHARE` does not see, and so does not wait for, an uncommitted insert. A signal numbered at or below the
  claim's value was committed before the claim read the counter, so the run saw the change it announces; one
  numbered above it was committed after, which is the case the check is for.
- **Safety recheck.** A parked delivery is also tried again after 1 minute, then 2, 4 and so on, up to
  `delivery.park.recheck_max_minutes` (360). A wake does not reset that interval.
- **Wake time.** A future `$wakeAt` replaces the safety recheck: the delivery runs again at that time, such as after
  a daily cut-off, sooner on a wake, and never after the deadline. It costs no attempt and does not count for the
  wait limit, unlike a deferred wait. A past `$wakeAt` is ignored and the recheck applies.
- **Release as done.** `$release` names a condition that ends the park as `succeeded` without calling the
  subscriber: `ParkRelease::when($subject, ['OrderUpdated'], 'status', $finalStatusIds, 'ORDER_CLOSED')` releases it
  when the latest event of those types of the subject, also one from before the delivery's own event, has one of
  the values at that payload field (dots reach nested fields). An order reopened since does not release it. The
  subject also wakes the park. The worker checks the condition at each claim and when the subscriber parks. A released
  delivery keeps its park code and reason (its wake rows go), `park_release` holds the condition, `answer` is `not_held`, and `remote_receipt`
  is `{"released": {"code", "event_id", "event_type"}}`. The service is not called, so the consumer's pause state
  does not change.
- **Deadline.** The deadline is `$until`, but never later than `delivery.park.max_days` (90) after the delivery was
  first parked. `delivery.park.max_days_by_consumer` overrides this per consumer id, where a key ending in `*`
  matches a prefix. A later park can bring the deadline forward, never push it back. The last check runs at the
  deadline. A delivery woken before its deadline gets its run even when the worker reaches it later, and so does one
  woken during a run that began before the deadline and parked after it: it stays `parked` and due, for one more run.
  If the subscriber parks again then, the delivery goes `dead` with the error code `PARKED_EXPIRED`
  (logged as `parked_expired`) and a remedy. It keeps its park code, reason and subjects, so it does not disappear
  quietly, and a retry by code filtered by one of those subjects still finds it. Any other outcome ends the park. A later park counts from scratch.
- **Held for a decision.** A package that stores a person's decision for a parked delivery holds the delivery
  meanwhile, so the worker cannot expire it in between: see [Hold a delivery](#hold-a-delivery).
- **Shown.** `afina_deliveries` keeps `park_code`, `park_reason`, `wake_on`, `parked_at`, `parked_until` (as UTC seconds in `parked_ts` and `parked_until_ts`) and
  `park_checks` (and `wake_pending_at` while a running delivery has a pending wake), and `error_code` holds the park code while the delivery is parked. The Deliveries tab,
  `afina.delivery.list` (`status=parked`, field `park`) and health (`queue.parked`) show them. A `$remedy` (a
  translation key of the package or plain text) is kept in `remedy` while the delivery stays parked and shown as
  "what to do"; a park without one, or any other outcome, clears it. An expired park gets the kernel's remedy.
- **Operators.** All of these are idempotent: they change only deliveries that are not due yet, or dead ones, and
  a wake marks matching running ones once per lease (see above). Each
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
    the subject and the waiting deliveries of its own events. Matching running deliveries are marked instead (see
    above), not counted, and recorded as a separate `wake_deferred` action with their number in `affected`;
    `wakeParked()` does the same.
  - `wakeParked(string $consumerId, ?string $connectionId = null, ?string $reason = null, ?string $actorId = null): int`
    makes due the consumer's parked deliveries, for a change that is not an event, such as a routing mapping. With
    `$connectionId`, only those of events of that connection or of none (the shop's). Parked ones only (running
    ones are marked), at most 500 of each per call (`WAKE_PARKED_BATCH`); call again for the rest. aFina calls it itself after a mapping is saved and after
    a connection is created, changed or enabled, for the consumers bound to that connection and those bound to none
    in its environment; such calls, without an actor, are recorded as `afina` only when they woke something. MCP:
    `afina.delivery.wake` with `consumer`.
  - The same actions are in the manager module, MCP (`afina.delivery.retry`, `afina.delivery.retry_by_code`,
    `afina.delivery.wake`) and `php artisan afina:deliveries retry-now|retry|wake` (`--delivery`, `--code`,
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

### Hold a delivery

`Parking::hold($consumerId, $eventId)` locks one delivery of your consumer until your transaction ends, and returns its
`DeliveryRecord` as it is now, or null when there is none. `Parking::wakeHeld($delivery)` then makes that delivery run
again. Both throw a `LogicException` outside a transaction on the kernel's connection.

```php
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Parking;
use Illuminate\Support\Facades\DB;

$stored = DB::transaction(function () use ($parking, $consumerId, $eventId, $reviewId, $decision) {
    $review = DB::table('example_reviews')->where('id', $reviewId)->lockForUpdate()->first(); // 1. your own rows
    $delivery = $parking->hold($consumerId, $eventId);                                        // 2. the delivery, last

    if ($review?->status !== 'open' || !in_array($delivery?->status, [DeliveryStatus::PARKED, DeliveryStatus::RUNNING], true)) {
        return false; // expired, cancelled or finished meanwhile: say so instead of storing a decision nothing reads
    }

    DB::table('example_reviews')->where('id', $reviewId)->update(['status' => 'closed', 'decision' => $decision]);

    return $parking->wakeHeld($delivery);
});
```

- **While it is held** the worker can neither claim the delivery nor record an outcome for it, so it cannot expire. The
  worker goes on with other deliveries on PostgreSQL 9.5, MySQL 8.0.1 and MariaDB 10.6 or later, whose claims skip locked
  rows; elsewhere it waits for the lock. Only a later event of the same aggregate waits for a held delivery that was
  settled already. A worker that has just run the held delivery waits to record the outcome, on
  every database. SQLite locks the whole database. So keep the transaction short, with no remote call in it.
- **`wakeHeld()`** makes a parked delivery due now. A running one is not interrupted: if it parks, it is due at once, also
  when its deadline has passed, even if its last check had begun. That is one run per wake: when that run parks past
  the deadline, the delivery ends `PARKED_EXPIRED`. A subscriber that wakes its own delivery during its run earns
  none past the deadline; a batch call runs all its deliveries, so waking any of them counts the same. It returns false for any other status and changes nothing.
- **Order of locks.** Your own rows first, then any events you publish (the stream counter), then the held delivery as the
  last lock. The kernel's own calls lock the stream counter, the wake signal counter, the wake rows and the delivery in
  that order, and the worker takes no package row while it holds a delivery, so a holder that takes nothing after the
  delivery cannot deadlock with them. After `hold()`, do not publish, lock another row, hold a second delivery or
  call `Parking::wake()` or `DeliveryOperations` in the same transaction. `wakeHeld()` writes only the held row. If
  other deliveries wait for the same decision, call `Parking::wake($subject)` after the commit.

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [Retry with a reason](videos.md#retry-with-a-reason)
- [ERP outage: export paused](videos.md#erp-outage-export-paused)
- [ERP back: exported once](videos.md#erp-back-exported-once)
