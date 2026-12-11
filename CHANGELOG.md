# Changelog

## Unreleased

- Added: subject find, export and erase list the rows that hold an id of the subject without a typed match as
  `needs_review` (location, primary key and a reason: `bare_local_id`, `short_external_id` or `not_json`; never the
  row content), at most 200 per location plus an overflow count. Those rows are never erased. The console commands
  print them, the admin and MCP subject tools return them, and an erasure keeps them in the new nullable JSON column
  `afina_erasures.needs_review` for an operator to check later.
- Fixed: a subject erasure or export no longer takes any stored JSON string equal to a short id of the subject
  (erasing customer 1 tombstoned other events holding "1"). Local ids now match in JSON only under their typed key
  (`"customer_id":"42"` at any depth and in any JSON layout, compared on the decoded value; an `evo_user` also as the
  `customer_id` of an order snapshot; an order also as the `order_local_id` of a payment allocation or document, as
  every `<x>_local_id` member of the event and document contracts, within the sibling `commerce_source` when the
  subject names its source) and through typed columns (event entity, source
  state, journal `aggregate_key` `type:id`); external ids match as whole JSON values from 6 characters (emails always).
  A payload that names the subject only by a bare local id under another key, as a JSON number, or in text that is not
  valid JSON, or by an external id shorter than that, is not erased but listed for review (`needs_review`). The opaque subscription `local_ref` has no type and
  matches only when passed as an external id of 6 or more characters.
- Fixed: a subject erasure or export no longer takes the source state of another entity type with the same local id;
  `afina_source_state` rows are matched by local type, id and, when known, source.
- Fixed: a subject erasure or export no longer takes the external refs of another entity type that shares a
  local or external id with the subject (erasing customer 42 kept the refs of order 42); refs are matched by type and id.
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
