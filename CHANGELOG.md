# Changelog

## Unreleased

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
