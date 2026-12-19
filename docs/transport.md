# Optional transport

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
  `transport.history.max_days` (30 by default). aFina does not check whether older data may be
  shared: that is a question for the owner's data-protection adviser. There is no silent default: until a
  decision is recorded, no older event is sent, while current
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
