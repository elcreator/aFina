# Operations and background jobs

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

### A change of the website's time zone

`afina_operations` keeps three moments as whole seconds since 1970 UTC, so a change of `site_timezone` or the hour the
clocks repeat in autumn cannot end them early: `created_ts`, `last_dispatched_ts` and `lease_until_ts`. A refund that may still be in
flight stays `unknown`, and no second one can be made. `created_at`, `last_dispatched_at` and `lease_until`
stay beside them in the website's local time for packages that read them; aFina itself reads the seconds
(`Operations\OperationTimes`).

Deliveries and background jobs keep `lease_until_ts` the same way, and parked deliveries `parked_ts` and `parked_until_ts`.
So do the claim of a document service on an order (`claimed_ts` of `afina_document_issuers`: until it ends, nobody can give the order
to another service) and the leases of payment webhook receipts (`lease_until_ts` of `afina_finance_webhook_receipts`).

The lease of a poller (`afina_checkpoints`) is written by the package that polls. aFina reads its `lease_until_ts`, but a
change of the zone cannot end the lease early only if the package writes both columns: `EventTime::columns('lease_until', $until, EventTime::LATER)`.

- **The two disagree** after a change of the zone, or when a worker of an older version wrote only the older column. The later
  moment counts for a lease and a dispatch, so nothing is sent twice. After a move to the west an open operation
  may therefore wait longer, by the difference of the zones at most. The start and deadline of a park are read by the
  seconds alone, so they do not move.
- **Upgrade.** Stop the workers, update, run the migrations, start the workers. Until the migration
  `2027_01_18_000002_add_afina_lease_and_dispatch_seconds` ran, operations, deliveries and jobs fail before anything is sent, and the
  manager cannot list deliveries. The migration reads earlier rows in
  the website's present zone. If that was changed while operations were open, settle those first.
- **Rows it cannot tell.** A local time in the repeated hour has two moments. The seconds of such a row stay empty, the row is
  named in the log, and the safe moment of the two counts. To list them later:
  `SELECT id, state, created_at, last_dispatched_at FROM afina_operations WHERE created_ts IS NULL OR (last_dispatched_at IS NOT NULL AND last_dispatched_ts IS NULL)`.
- **Claims and receipts** came later, with the migrations `2027_01_20_000001_add_afina_claim_and_poll_lease_seconds` and
  `2027_01_20_000002_add_afina_finance_receipt_lease_seconds`. Until they ran, no
  service gets an order to issue for (`ISSUER_NOT_READY`), payment webhook receipts are stored but not processed, and a connection
  cannot be deleted or its polling handed over. They name the rows of the repeated hour in the log; the later moment counts for them.
- **Refund requests** keep when they were made and decided the same way (`created_ts`, `decided_ts` of `afina_refund_requests`),
  with the zone of the request in `day_zone`: migration `2027_01_21_000001_add_afina_finance_refund_request_seconds`. Until it
  ran, requests work as before.
- **Webhook receipts** keep when they arrived and were quarantined, replayed and dismissed the same way, with their zone:
  migration `2027_01_22_000001_add_afina_finance_receipt_times`. Stop the workers for the update: an older one changes only the
  older column. Until it ran, receipts work as before.
- **Payments** keep when they were opened, captured late, stopped by a capture error, asked to be canceled and reviewed the same
  way, with their zone: migration `2027_01_25_000001_add_afina_finance_payment_times`. Stop the workers for the update. Until it ran,
  payments work as before. A payment whose seconds are empty counts as the younger of what its local time allows, so it is looked up
  or replaced later, never earlier.
- **Refunds** keep when they were recorded the same way, with their zone: migration
  `2027_01_26_000001_add_afina_finance_refund_times`. Stop the workers for the update. Until it ran, refunds work as before. A refund
  pending at the provider whose seconds are empty counts as the younger too, so it goes to an operator later, never earlier.
- **Orders of the shop** store their creation time without a zone. aFina keeps the one it first recorded an order with, and the shop's
  own text of it to notice an edit (migration `2027_01_21_000002_add_afina_source_state_local_created_at`), so the change
  publishes nothing and does not choose another document service. An erasure removes that time with the order's
  stored copy; such an order is read in the website's zone of now again.
- **Not covered.** These still use the website's local time, so a change of the zone moves them by the difference:
  - The claim of a connector webhook (`afina_webhook_receipts`, counted from `updated_at`). After a move to the east a webhook that is still
    being processed can be started a second time. Change the zone while no webhook is being processed.
  - When aFina wrote the record of a document (`created_at`, `updated_at`), waived its deadline or erased its personal data
    (`waived_at`, `restricted_at`, `erased_at`). Only what is shown moves; issue dates, statuses and deadlines are kept in UTC.
  - Times of the next attempt or check (`next_at`, `available_at`, `poll_next_at`, `recover_next_at` and the like). They come early or late.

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
- **Bringing a retry forward.** A hint with news, such as a person's decision, can set `JobRequest::$bringForward`.
  A job of its scope that waits to retry then runs at the request's `availableAt` (now, by default) instead of after
  its backoff; so does the retry of a running job that ends in one. A Retry-After or a deferral of the last outcome is
  never cut short. The retry still spends an attempt, so routine hints such as repeated webhooks leave the flag off.
  The hint itself runs after that retry, as any hint does. A retry that was already waiting when the migration ran
  keeps its time. Seconds given to `JobOutcome::retry()` count as a Retry-After: a handler that wants news to cut the
  wait short retries without them.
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
- **Deferral.** `JobOutcome::deferred($reason, $seconds)` runs the job again after that wait without spending an
  attempt, for a handler waiting on a lock held under someone else's lease. A job cannot wait on subjects as a parked
  delivery does; one that meets an order without a chosen invoicing service hands the wait to a delivery, see
  [Background jobs](integration/document-issuer.md#background-jobs).

- **No handler.** A job whose type has no handler in this process (its package is switched off) is not taken by the
  worker, and one claimed anyway waits through a deferral without spending an attempt. It stays queued and runs once
  the handler is registered. Health (`afina.health`, Manager overview) lists them as `jobs_unhandled`, per type.

The lease length and batch size are in the `jobs` section of `config/aFina.php`.

### Connector webhook receipts

A connector webhook receipt is claimed (`processing`, with a claim token) before its processor runs, inline or from
the queued `WebhookJobHandler`; only the claim's owner can settle it. Known limits:

- The claim has no heartbeat. A processor that runs longer than `WebhookReceipts::CLAIM_LEASE_SECONDS` (600) can be
  taken over by a redelivery or another job run. The first run's outcome write is then refused, but its effects have
  already happened, so processors must be idempotent.
- A queued webhook job whose final attempt loses its own job lease is buried `dead` by the worker and leaves the
  receipt `processing`. Nothing reruns it on its own: a redelivery by the sender after the claim lease reclaims and
  processes it.

## Scheduled tasks

Lease and batch options of jobs and operations are in the [Configuration reference](configuration.md#delivery-and-jobs).

aFina adds these commands to the CMS scheduler, each every minute without overlapping:

| Command | Registered | What it does |
| --- | --- | --- |
| `afina:jobs:drain` | always | runs queued background jobs (see [Background jobs](#background-jobs)) |
| `afina:scommerce:scan` | with the sCommerce adapter | publishes order changes no other path reported (see [sCommerce adapter](scommerce-adapter.md)) |
| `afina:finance-receipts` | with Finance | settles stored payment webhook receipts that are due (by hand also lists, replays and dismisses quarantined ones, see [Finance](finance.md)) |
| `afina:finance:recover` | with Finance | resolves refunds whose outcome is unknown or pending, looks up pending payments, runs owed captures and finds refunds no notification reported |
| `afina:setup:check --due` | always | checks the accounting setup after a setting changed, and every `setup.every_minutes` minutes (see [Setup checks](setup-checks.md)) |
| `afina:documents:issuers` | always | checks the rules for who issues invoices and decides waiting orders again after a change (see [One invoicing service per order](document-issuers.md)) |
| `afina:periods:notices` | always | mails that an adjustment an agent decided is held, when an address for it is set (see [Decided by agents](accounting-periods.md#decided-by-agents)) |
| `afina:buyer-mails:send` | always | sends the [e-mails to buyers](integration/buyer-mail.md) that are due, when they are turned on, and hands lost ones to Reviews |
| `afina:settings:activate` | always | applies planned changes of settings that are due, records settings changed outside aFina (see [Versions of accounting settings](settings-history.md)) and what changed since each [approved settings profile](setting-profiles.md) |
| `afina:connections:check` | always, every 5 minutes | tests the connections whose [automatic test](connections.md#automatic-tests) is due, at most `--limit` (10) in a run and none begun after `--seconds` (60); says how many are still due |
| `afina:webhooks:purge-bodies` | always, hourly | drops stored connector webhook bodies older than `webhooks.body_retention_hours` |

Run by hand, for those who keep guidance: `php artisan afina:guidance:report` lists guidance that is overdue, withdrawn or
unverified and translations that lag it, offline (see [Outdated guidance](guidance.md#outdated-guidance)).

They run only if the server's cron calls the CMS scheduler every minute, for example:

```
* * * * * cd /path/to/site/core && php artisan schedule:run >> /dev/null 2>&1
```

Run by hand: `php artisan afina:orders:address-rule` shows whether every order needs the payer's address and what the
newest orders lack; `--on --actor=jana --reason="checkout tested"` switches the rule on for good (see
[The address every order needs](scommerce-adapter.md#the-address-every-order-needs)).

Also by hand: `php artisan afina:service-periods:export periods.csv --from=2026-01-01 --to=2026-12-31` writes the service
periods of subscriptions for the accountant (see [Service periods](service-periods.md#export-for-the-accountant)).

`afina:deliver` is not scheduled: give it its own cron line or keep it running under a supervisor (see [Delivery](delivery.md)).

While no encryption key is configured, or its file cannot be read by the cron user, `afina:finance-receipts` and
`afina:finance:recover` skip each run with one line instead of failing; Overview and `afina.health` report the missing
key, and `php artisan afina:secret:create` creates one (see [Secrets](connections.md#secrets)).

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [Overview](videos.md#overview)
