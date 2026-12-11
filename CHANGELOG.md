# Changelog

## Unreleased

- Docs: the README shows the drawn architecture diagram (SVG); its Mermaid version moved to
  `docs/architecture.md`.
- Changed: a pending payment status lookup (`ReportsPaymentStatus`) now applies `APPROVED` from a provider with
  `CapturesApproval`, queueing one capture, so an approval whose notification was lost is still captured before the
  provider reverses it. A lookup repeating the approval leaves a queued capture and its backoff as they are. A lookup
  also applies `CAPTURE_REVERSED` naming its capture for a partially captured payment.
- Added: operator cancel of a pending payment. Optional `Finance\Contracts\CancelsPayment` (`cancelPayment()`,
  answers `PaymentCancelResult::canceled()`, `alreadyFinal()` or `unknown()`) lets a provider close a payment still
  open; `Finance\Payments\PaymentCancels` calls it once per payment through the `OperationRunner` (financial write,
  recovery through `ReportsPaymentStatus`), only on an operator's request (Payments tab or MCP `afina.payment.cancel`,
  `afina_manage`, reason and confirm required, audited; columns `afina_payments.cancel_requested_at`,
  `cancel_requested_by`, `cancel_reason`). Refused while an approval capture is queued or in flight; a queued
  capture in turn waits until a sent cancel is settled (`PaymentCancels::settleSent()`): a status lookup proving the
  payment open and `APPROVED` 15 minutes after the dispatch ends the cancel as not effective, and a provider without
  a lookup flags the payment `capture_error = cancel_unresolved` for an operator. Kernel contract
  `Payments\PaymentCancellations`. `MockPaymentProvider` implements it.
- Fixed: connection settings are compared without regard to the key order of nested objects, so a database that
  reorders stored JSON keys (MySQL) no longer makes a repeated config sync or an unchanged manager form save look like
  a change and raise the config revision.
- Fixed: a wake that finds a matching delivery running is no longer lost. `Parking::wake()`, `DeliveryOperations::wake()`
  and `wakeParked()` mark it (column `afina_deliveries.wake_pending_at`, cleared at each claim and by any outcome), and a
  park returned under that lease is due at once instead of at its safety recheck. Operator and kernel wakes record
  the marked deliveries as a `wake_deferred` action.
- Fixed: a `Parking::wake()` of a subject that a running delivery parks on only later in that run, such as a review
  item it opened and an operator closed, is no longer left to the safety recheck; nor is a `DeliveryOperations::wake()`
  by subject. Non-event wakes leave a signal
  (table `afina_wake_signals`, counter `wake_signals` in `afina_sequences`), and a park under a lease claimed before
  the signal is due at once. The worker deletes signals older than its lease plus a day. In a transaction that both
  publishes and wakes, publish first.
  the marked deliveries as a `wake_deferred` action. A first park on a subject the running delivery is not yet
  indexed on still relies on the recheck or `$wakeAt`.
- Added: review actions. Optional `Review\ResolvesWithAction` (`find`, `resolveWith`) and optional `ReviewItem`
  arguments `actions` (`Review\ReviewAction`: key, label, confirm warning) and `closableBy` (`any` or
  `actions_only`). The Reviews tab shows each action as a button (route `reviews/act`), MCP gets the destructive
  `afina.review.act` (`afina_manage`), and the digest counts reviews waiting for a decision. aFina refuses an action
  the review does not offer and Resolve or Dismiss of an `actions_only` review without calling the source. Sources
  without the interface work as before.
- Changed: `afina.review.act` takes `reason` as optional, so an agent can skip it when the owner says so instead of
  inventing text; the source then gets an empty reason. `confirm=true` stays required, and the manager screen still
  requires a reason.
- Added: setting `reviews.confirm_all_actions` (default `true`, today's behaviour). Set to `false`, the manager asks
  for a confirmation only on review actions the source flagged (a `confirm` warning, or `confirm: true`; new
  `ReviewAction::$needsConfirm`, also in `toArray()` as `needs_confirm`) and the server refuses a flagged action posted
  without it. The reason, Resolve, Dismiss and `afina.review.act` (explicit `confirm=true`) are unchanged.
- Fixed: a cancelled remote history delivery that a later history decision queues again starts with a fresh wait
  budget (`waits`, `first_wait_at` and the park columns are reset), like an operator redelivery.
- Fixed: `afina:deliver` claims a batch consumer's deliveries only when their batch is sent, so a slow single
  delivery of another consumer in the same round no longer lets a claimed batch run past its lease.
- Fixed: the synchronous connector webhook handoff claims a receipt (`received`/`failed` -> new state `processing`)
  before running the processor, so concurrent deliveries of one event are processed once; the other is answered 503 and
  comes back later. `WebhookReceipts::mark()` only moves a receipt from an expected prior state, so a late `failed` no
  longer overwrites `processed`. A claim older than `WebhookReceipts::CLAIM_LEASE_SECONDS` (600) counts as abandoned
  and a redelivery takes it over. The queued `WebhookJobHandler` claims the receipt the same way: one held by another
  run is retried after the lease, and an abandoned claim is reclaimed instead of being reported as done.
  Each claim carries a token (new column `afina_webhook_receipts.claim_token`) that settling the receipt requires, so an
  owner whose claim was taken over after the lease can no longer overwrite the new owner's outcome.
  A queued job that finds the receipt claimed waits for that claim's lease with the new `Jobs\JobOutcome::deferred()`,
  which spends no attempt, so its last attempt no longer goes `dead` while the claim is still live.
  Only a settled receipt ends such a job: one found back in `received`/`failed` after a lost claim or a takeover is run
  again, instead of the job reporting success over an unprocessed event.
  A redelivery also stores again the purged body of a receipt still `processing`, leaving its claim token and lease
  as they are, so the job that reclaims it later finds the body; an erased receipt's body is never restored.
- Changed: a connector webhook verifier crash (database outage, bug) is logged with the provider and exception class
  and answered 503 `verification_failed`, so the sender retries; only `Webhooks\MalformedWebhookException` answers 400
  `bad_request`.
- Fixed: `ConnectionManager::update()` saves the settings and the secrets in one transaction; a secrets revision
  conflict no longer leaves the new settings saved behind the reported failure.
- Added: `Connections\RevisionConflictException` (a `ConnectionException`), thrown by `ConnectionRepository` for a
  stale config or credentials revision; `ConnectionManager` no longer recognises conflicts by the message text.
- Fixed: the observe view now lists in `transport.redactions` every payload value it drops, also a malformed `status`, `amount_minor`, `currency`, `environment` or `backfill` and the unused keys of `money`.
- Changed: the minimiser masks an int or float on a masked path as a string (last 4 characters visible) instead of passing it through unmasked.
- Fixed: the minimiser's `mask` works on characters, not bytes, so a masked multibyte value (Cyrillic, emoji) is no longer cut mid-character and the delivery no longer fails on invalid UTF-8.
- Fixed: admin operations (agent tools and module) refuse a malformed `expected_revision` (anything but digits) on
  mapping save and delete instead of reading it as 0, and an unknown `lane` filter of the delivery list instead of
  showing the live lane. The count of dead deliveries on a saved mapping key no longer treats `%` and `_` in the key
  as wildcards (`sku_1` no longer matches `skuX1`).
- Changed: `MappingException`, `DeliveryException` and the new `InvalidOrderBackfillFilter` carry a typed `reason` /
  `field`; the admin operations classify failures by it, not by message text (messages unchanged). The Deliveries tab
  reads consumer ids with `Operations::consumerIds()` instead of the full per-consumer view. Removed
  `Operations::errorCode()` (unused) and `Manager\Tabs::PAGE_SIZE` (use `Operations::PAGE_LIMIT`).
- Added: Finance logs a warning with the exception class (never the payload) when a webhook receipt fails to process,
  a verified webhook cannot be stored (the 503 answer) or a refund recovery attempt fails, on `delivery.log_channel`.
- Fixed: recording a refund's status after the provider answered is retried on a database deadlock (3 attempts, as the
  journal write is) instead of failing the refund call with a raw database error.
- Fixed: a refund replayed with its idempotency key returns the same refund after the payment gained another capture,
  instead of being refused with `capture_required`; a capture named on the replay must still be the refund's own.
- Changed: erasure marks are keyed: HMAC-SHA256 of the identifier's SHA-256 digest under a new erasure pepper
  (`AFINA_ERASURE_PEPPER`, else `core/custom/afina-erasure.pepper`), so an erased email or id cannot be confirmed by
  guessing. A migration creates the pepper file when none is configured and converts existing marks in place (new
  column `afina_erasure_marks.keyed`); it fails, leaving them unchanged, when old marks exist and no pepper is
  available, or when a configured pepper is malformed; on a fresh install where no pepper can be created it only logs a
  warning, and erasing is refused until one is set. The pepper must be backed up with the database and never rotated; without it, erasing fails closed and
  so does checking marks, except that checks answer "not erased" while no pepper is configured at all and `afina_erasure_marks` is empty
  (a configured but unusable pepper always fails closed). `Erasures::hash()` and `Erasures::scopedHash()` are now instance methods; `Erasures` takes an
  optional `ErasurePepper`. Run the migration with web processes and workers on the new code, or in maintenance
  mode, not during a rolling deploy where old processes keep serving. See docs/privacy.md.
- Breaking: a `financial_write` connector operation (manifest or `OperationDescriptor`) must declare the money it
  moves, `'money' => 'refund'` or `'capture'`; `afina.operation.run` takes the agent permission from that kind instead
  of looking for "refund" or "capture" in the operation name or scope, and refuses money operations without one.
  An unknown kind, or a kind on a non-financial operation, is an invalid manifest.
- Breaking for MCP callers: `afina.operation.run` of a money operation needs `confirm: true`; without it the call is
  refused (`invalid`, `errors.confirm`) with a message that says which operation, scope and arguments would run.
  The message shows the arguments whole and verbatim as JSON; only values under secret-like key names (token, password,
  api_key, ...) are masked, so a free-text value that holds a secret is shown. Arguments over 1000 bytes of JSON are
  refused instead.
- Breaking for MCP callers: a money operation through `afina.operation.run` is a destructive call and needs eMCP's
  destructive permission (`security.enable_destructive_tools`, `mcp:destructive`); normal writes are unchanged.
- Fixed: the connection view sorts connector check details by key before keeping the first 20, so MySQL's reordered JSON keys show the same checks as SQLite and PostgreSQL.
- Fixed: `afina_events.correlation_id` and `afina_transactions.correlation_id` are `varchar(64)` (were `char(36)`), so a
  correlation id of up to 64 bytes fits and is not padded on PostgreSQL.
- Changed: README states PostgreSQL support next to MySQL and MariaDB.
- Fixed: on MySQL and MariaDB a job heartbeat or progress report within the same second as the previous renewal
  counted as a lost lease (the update changed no row), so a long job such as the order backfill gave up and retried.
- Fixed: subject export, erasure and the subject lookups failed on PostgreSQL (no LIKE on json columns); they search
  the columns' text there.
- Fixed: on PostgreSQL the delivery list's error filter matches case-insensitively (ILIKE), as it does on MySQL, MariaDB
  and SQLite. Subject lookups stay exact there for identifiers; only email identifiers match in any case, as erasure
  marks do.
- Fixed: on PostgreSQL, columns that may hold an empty connection id, hash or refund id are varchar, so an empty
  value no longer reads back as spaces (internal gift card payments were not recognised as such, events carried a
  blank connection). New migrations; MySQL, MariaDB and SQLite are unchanged.
- Fixed: on PostgreSQL the delivery worker's wake index sync waits for locks at most 3 seconds (`lock_timeout`), as on
  MySQL and MariaDB, and a wait that gives up makes the park due at once instead of failing the completion.
- Fixed: an enqueue that loses the race for a job's active key inside a caller's transaction no longer aborts that
  transaction on PostgreSQL.
- Added: the test suite can run on PostgreSQL or MySQL with `AFINA_TEST_DB=pgsql|mysql` (see docs/development.md);
  in-memory SQLite stays the default.
- Added: pending payment lifecycle. Optional `Finance\Contracts\ReportsPaymentStatus` lets a provider report what
  became of a pending payment; `afina:finance:recover` asks it with a backoff (config
  `finance.pending_poll_after_minutes`, default 10; columns `afina_payments.poll_attempts`, `poll_next_at`), and a
  checkout retry asks it about a payment still awaiting the customer, so an expired or canceled checkout is replaced
  by the next attempt. `PaymentQueries::pending()` lists a connection's pending payments with remote ids and age. A
  failure fact naming an `unknown` create by payment reference fails it when the provider has no `RecoversCreate`, and one naming a create still in flight fails it for any provider. A capture of a failed or replaced payment
  fires `afina.PaymentCapturedAfterFailure`.
- Added: review source `late_capture` (`Finance\Payments\LateCaptures`). A capture of a failed or replaced payment
  stamps `afina_payments.late_captured_at` and stays on the Reviews tab (`captured_after_replace` or
  `captured_after_failure`) until an operator resolves or dismisses it with a reason (columns
  `late_capture_reviewed_at`, `late_capture_reviewed_by`, `late_capture_review`, `late_capture_review_reason`; a later
  capture opens it again and refuses a decision on the review id `<uuid>@<captured_minor>` listed before it; earlier
  late captures are backfilled). `afina.payments` and the Payments tab show the
  `late_capture` mark and, for pending and partially captured payments, the status lookups (`poll`).
- Added: capture after the payer approved at the provider. A new `FactKind::APPROVED` queues the payment's capture
  (`afina_payments.capture_due_at`, `capture_attempts`, `capture_not_approved`, `capture_approvals`, `capture_error`). The optional
  `Finance\Contracts\CapturesApproval` is called once per payment through the `OperationRunner`, from the provider's
  return route (`Payments\ApprovalCaptures::captureReturned()`) or `afina:finance:recover`, with query recovery. The
  facts of its answer record the money at once, deduplicated with the later notification. A refused capture fails the
  payment. `ProviderFact::toArray()`/`fromArray()`.
- Added: `FactKind::CAPTURE_REVERSED` for money the provider took back from a recorded capture. It is recorded like a
  dashboard refund (effect `reversed`, `PaymentRefunded` with reason `capture_reversed`); more than captured is
  quarantined as `over_refund`.
- Changed: README shortened to a pitch, feature list and links; the scheduled tasks moved to docs/operations.md.
- Changed: connector webhook receipts no longer keep a stored body (`webhooks.store_body`) after they are processed or
  quarantined; hashes and sizes stay. New config `webhooks.body_retention_hours` (default 24) and the hourly scheduled
  command `afina:webhooks:purge-bodies` drop the bodies of receipts still `received` or `failed` after it. A redelivery
  of such a receipt stores its body again, so a stalled queued job can still run: a queued job that finds no body
  leaves the receipt `failed` (`body_unavailable`) for that redelivery instead of quarantining it.
- Added: `VerifiedWebhook::$storedBody`, an optional sanitised body (e.g. without a verification token) that the
  kernel stores and hands to the processor instead of the raw one. Dedup and the conflict check stay on the raw bytes;
  new column `afina_webhook_receipts.stored_body_hash` lets the queued job check the stored copy.
  New column `afina_webhook_receipts.body_stored_at` starts a body's retention, also when a redelivery restores it.

- Added: connection helpers for providers. `Finance\Webhooks\PaymentWebhookUrls::for($connection)` and
  `Webhooks\WebhookUrls::connector($connection)` give a connection's absolute webhook URL (null without a public id
  or an absolute site URL); the optional `Connections\HasPublicId` exposes `publicId()` (`Connection` implements it,
  `ConnectionInterface` is unchanged). Both `WebhookRequest` classes carry `clientIp` from `request()->ip()` (null when
  unknown, never stored); `WebhookReceiver::receive()` takes it as an optional fourth argument.
  `PaymentRecord::$remotePaymentId` exposes the stored remote payment id.
- Added: optional payer contact for payment providers. A provider implementing `Finance\Contracts\NeedsPayerContact`
  names the fields a method needs (`email`, `name`, `phone`) and gets `PaymentRequest::$payer`
  (`Finance\Data\PayerContact`) with only those, read by the sCommerce bridge from the order snapshot. Other
  providers get null. The contact is never stored, logged or published, and is not part of the operation body.
- Added: the connector's check details (`checks`, e.g. the webhook URL to enter at Ko-fi) are shown on the connection's
  Edit panel and returned by `afina.connections`, `afina.connection.save` and `afina.connection.test`.
- Removed: the probe for the `s_orders.meta` column; the sCommerce 1.4.2 migration `add_meta_to_orders` is required.
- Removed: support for sCommerce older than 1.4.2. `AFinaPaymentMethod` is one class with refunds (no plain variant);
  without the delegated payment operations the sCommerce bridge stays off and a warning is logged ("sCommerce ^1.4.2 is
  required"). composer `conflict` on `seiger/scommerce <1.4.2`. A site without sCommerce is unchanged.

- Operator review inbox: optional `Review\ReviewSource` (registered in `Review\ReviewSources`) lets a package hand over
  cases a person must look at. A Reviews tab in the module (filter by source and code, Resolve and Dismiss with a
  reason and confirmation under `afina_manage`), `reviews_open` in `afina.health`, the read-only MCP tool
  `afina.reviews`, and the daily command `afina:reviews:digest` mailing counts to the new `operator_email` (new
  table `afina_review_digests`; config `reviews.overdue_days`, `reviews.digest_at`).
- Finance webhooks verified before a connection's account key is bound wait as `awaiting_binding` (no alert) instead of
  `binding_mismatch`; `bindAccountKey()` releases them in its transaction and the receipts run processes each once,
  checking the reported account against the real key. Config `finance.awaiting_binding_days` (default 7): after it,
  `afina:finance-receipts` moves them to `binding_timeout` for an operator replay or dismissal.
- Finance refund requests: `RefundRequests::create()` records a customer's, the system's or a package's request
  (withdrawal, trial, goodwill, other) once per requester key; a manager with `afina_refund` approves (refunds through
  `PaymentRefunder`, never twice) or rejects it in the Payments tab or over MCP (`afina.refund_requests`,
  `afina.refund_request.approve`, `afina.refund_request.reject`). Events `RefundRequested` and `RefundRequestDecided`;
  new table `afina_refund_requests`; config `finance.refund_request_old_days` and `finance.refund_bank_days`. Direct
  and dashboard refunds work as before.
- Finance refunds: `RefundInstruction::$lines` (optional order lines) reach the provider (`RefundRequest::$lines`) and
  `PaymentRefunded.lines`; `PaymentRefunded.invoice_ref` names the subscription invoice of the refunded payment.
  `RefundRecord::$idempotencyKey` (the caller's key) and `$invoiceRef`; `RefundQueries::forInvoice()`.
- `SubscriptionInvoices::held($limit, $afterId, $commerceSource)` pages by id and filters by allocation source; rows
  carry `id`.
- Recurring payments: `SubscriptionCheckout::$expiresAt`; optional provider capabilities `ExpiresCheckout`
  (`RecurringPayments::expireCheckout()`) and `ChangesPriceWhenPaid` (`changePriceNow(whenPaid: true)`: the price
  moves only once the top-up is paid; `SubscriptionChanged.pending_update` names the unpaid invoice meanwhile).
  Existing providers keep working unchanged.
- Subscription status `trialing` with `SubscriptionState::$trialEndsAt`. Config `subscriptions.trialing_as_active`
  (default on) shows it as `active` to consumers as before; `SubscriptionChanged` always carries `trial` and, when
  known, `trial_ends_at`. New members are optional: events of earlier versions stay valid.
- Docs: the required package pattern for a provider cancel that fails after a refund.
- Delivery: `ContextAwareSubscriberInterface::handleInContext()` hands a subscriber its `DeliveryContext` (attempts,
  waits, first wait, park start); existing subscribers are called as before.
- Delivery: `DeliveryOutcome::park(..., wakeAt: ...)` runs a parked delivery again at a given time instead of the
  safety recheck.
- Delivery: `DeliveryOutcome::park(..., release: ParkRelease::when(...))` ends a park as done once the awaited
  subject reaches a final state, such as an order status; new column `afina_deliveries.park_release`.
- OAuth: `GrantVetoingConnectionSource::acceptGrant()` lets a package refuse a new grant before it is stored; the
  old grant stays and the connect ends with `grant_refused`.
- Connections: a schema with `deferredAccount: true` creates connections without an account key under a provisional
  one, which the provider's package binds once with `ConnectionManager::bindAccountKey()`; rows recorded under the
  provisional key move with it. New column `afina_connections.account_key_bound_at`; existing connections count as
  bound.
- Manager: `Manager\PackageTabs` lets other packages add tabs (key, permission, render callback) to the aFina module;
  the built-in tabs stay as they are.
- Order snapshot: optional line `gtin`, `totals.discount_net` and `shipping_method` `{code, name, tax_code}`; the
  discount semantics are part of the contract. Orders without the new fields stay unchanged for consumers; an order
  whose source fills any of them publishes one `OrderUpdated` after upgrading.

### Upgrade notes

- `OrderUpdated` wave: after upgrading, every existing order whose snapshot now carries one of the new fields (line
  `gtin`, `totals.discount_net`, `shipping_method`) publishes exactly one `OrderUpdated` the next time it is mapped
  (its next save or re-ingest). In practice that is nearly every sCommerce order, since `shipping_method` is filled
  from the delivery method. The upgrade itself publishes nothing. Subscribers must already treat `OrderUpdated`
  idempotently; make sure yours do before upgrading.
- `Commerce\OrderSources`: the order sources of the site; mapping save refuses an unknown `source`.
