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
- **Deferral.** `JobOutcome::deferred($reason, $seconds)` runs the job again after that wait without spending an
  attempt, for a handler waiting on a lock held under someone else's lease.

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

## Switching a package off

Every package that plugs into aFina has an `enabled` key in its config and an environment variable
`<PACKAGE>_ENABLED` (for example `AFINAFAKTUROID_ENABLED`; each package README gives the exact name). The kernel has
no such switch: aFina itself stays active while its packages are off. Off means the package registers nothing: no
routes, commands, consumers, job handlers, manager screens or MCP tools. The one exception is its data-subject
erasure and export handlers, which stay registered so a subject can still be erased (see
[Erasure and switched-off packages](privacy.md#erasure-and-switched-off-packages)). aPaywall is the exception to the
exception: switched off, it keeps its access gate, credit route, downloads and the aFina consumers that grant or
revoke access, so paid content stays available to entitled users and its consumers keep receiving events. Only selling
stops: the checkout guard refuses paywall orders (see the table).

| Situation | What to do | Turn it back on? |
| --- | --- | --- |
| A staging or dev copy of a live database | Set `<PACKAGE>_ENABLED=false` in that copy's `.env`, so it cannot create real invoices, charges or exports | Never |
| The package is installed but no connection is set up yet | Keep it off | Once, when ready |
| You moved away from a provider (for example Efaktura to Fakturoid) | Turn the old package off; its data stays for audit and erasure | Usually not |
| Incident: the package itself breaks the site or sends bad data out | Emergency switch, without `composer remove` | Yes, after the fix |
| aPaywall: stop selling for a while | Off: what was paid stays available to entitled users (gate, credit route, downloads, access consumers stay on), visitors without access still see the teaser, new paywall orders are refused | Yes |

To stop a package for a while without losing anything, do not use the flag. The Manager pause of a consumer
(Deliveries) stops only its history lane (older events created by a catch-up); live deliveries keep going. Live
deliveries pause by themselves while the consumer's service is down and resume after a probe gets an answer (see
[Delivery](delivery.md)); an operator cannot pause them. The one lossless stop is to stop both workers, `afina:deliver`
and `afina:jobs:drain` (and whatever restarts them), plus the scheduler entries: the consumers stay registered in the
web process, so new events keep being queued and wait until the workers run again. Stopping `afina:deliver` alone
leaves package jobs queued for `afina:jobs:drain` and scheduled work (for example Fakturoid tax-document jobs) running.
The full stop affects every package and every consumer, not one. A package without a consumer of its own
(Stripe, Ko-fi, Buy Me a Coffee) has no lossless stop.

### What is lost between off and on

- **Events.** `OutboxPublisher` creates deliveries only for the consumers registered when the event is published. An
  event published while the package is off is never queued for it and does not arrive after the switch-on. The sCommerce backfill
  ([Existing orders](scommerce-adapter.md#existing-orders)) does not recover them: it skips every order that already
  has a revision in aFina, and an order seen before the switch-off has one. No kernel command replays missed events
  to a consumer (`DeliveryOperations::redeliver()` only requeues existing `dead` or `ignored` deliveries); an order
  changed later is published as a new revision and reaches the consumer then. Send the rest by hand, or avoid the
  gap with the worker stop above. A paused consumer, by
  contrast, keeps its queue.
- **Provider webhooks.** With the package off no verifier is registered for its provider, so the webhook endpoint
  answers a bare 404, as it does for a connection that is not `active` or `degraded`. Stripe retries for up to three
  days; Ko-fi and Buy Me a Coffee may not retry at all.
- **Jobs already queued.** The worker finds no handler for a job type of an off package, spends one attempt per run
  on "no handler" and buries the job `dead` after the last one; it does not continue after the switch-on. This is a
  known limitation. Drain or cancel such jobs first, or keep the package on until its queue is empty.

## Scheduled tasks

Lease and batch options of jobs and operations are in the [Configuration reference](configuration.md#delivery-and-jobs).

aFina adds these commands to the CMS scheduler, each every minute without overlapping:

| Command | Registered | What it does |
| --- | --- | --- |
| `afina:jobs:drain` | always | runs queued background jobs (see [Background jobs](#background-jobs)) |
| `afina:scommerce:scan` | with the sCommerce adapter | publishes order changes no other path reported (see [sCommerce adapter](scommerce-adapter.md#existing-orders)) |
| `afina:finance-receipts` | with Finance | settles stored payment webhook receipts that are due (by hand also lists, replays and dismisses quarantined ones, see [Finance](finance.md)) |
| `afina:finance:recover` | with Finance | resolves refunds whose outcome is unknown or pending |
| `afina:webhooks:purge-bodies` | always, hourly | drops stored connector webhook bodies older than `webhooks.body_retention_hours` |

They run only if the server's cron calls the CMS scheduler every minute, for example:

```
* * * * * cd /path/to/site/core && php artisan schedule:run >> /dev/null 2>&1
```

`afina:deliver` is not scheduled: give it its own cron line or keep it running under a supervisor (see [Delivery](delivery.md)).

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [Overview](videos.md#overview)
