# Finance

`Elcreator\aFina\Finance` is an optional layer for payment providers, with its own service provider. The kernel
never references it. It covers opening payments, the capture a payment owes once its payer approved it at the
provider, and recording verified captures and refunds. Authorize/void and deposit operations come later.

## Payment providers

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
  never replaced while it stands. A provider with `ReportsPaymentStatus` is asked first about a payment still
  `awaiting_customer`, so a checkout it reports expired or canceled fails and is replaced (see **Pending payments**). A refused create stores the provider's error code as the payment's `failure_code` and publishes
  one `PaymentFailed` with `outcome` `rejected` (see **Failure facts**; `provider_ref` is null). After
  `finance.max_failed_attempts` declined or refused attempts (5 by default; 0: no limit) within the last
  `finance.failed_attempts_window_minutes` (1440) the intent opens no more: `initiate()` throws
  `TooManyAttemptsException` (`AFINA_TOO_MANY_ATTEMPTS`) before storing anything or calling the provider, so a
  checkout cannot be used to try card after card. Only outcomes `failure` and `rejected` count (kept in
  `afina_payments.failure_outcome`); an expired or canceled checkout never locks an order.
- **Payer contact.** A provider that implements `Finance\Contracts\NeedsPayerContact` names the contact fields
  (`email`, `name`, `phone`) a method needs. A caller passes the order's contact as `PaymentInitiation::$payer`
  (`Finance\Data\PayerContact`); `PaymentInitiator` hands the provider `PaymentRequest::$payer` with only the
  declared fields (an empty contact when the order has none), and null when the method declares no field or the
  provider has no such interface. The contact is not part of the operation body, the payment row,
  `PaymentRequest::toArray()` or any event, so a contact changed between retries keeps the same payment. A missing
  field is the provider's to refuse; Finance never refuses or fills one in. See [privacy](privacy.md#payer-contact-for-payment-providers).

- **The payer's address.** Once the [address rule](scommerce-adapter.md#the-address-every-order-needs) is on, `initiate()`
  throws `AddressRequiredException` (`AFINA_ADDRESS_REQUIRED`) instead of opening a new attempt for an order without the
  payer's complete address; nothing is stored in the payment tables and the provider is not called. The address is
  `PaymentInitiation::$billingAddress`, or else the order snapshot's `billingAddress`. An order of a source without an order
  provider has no address unless the caller passes it. A payment that is already open goes on, and its capture, refunds and
  notifications never ask for an address. A payment without an order is not checked.
- **The address of a subscriber.** `RecurringPayments::checkout()` takes the payer's `PostalAddress` as its last argument and
  hands it to the provider as `SubscriptionCheckoutRequest::$billingAddress`. Once the address rule is on, an incomplete one
  is refused with the same `AddressRequiredException` before anything is stored or sent. Without the argument nothing is
  checked, so ask for the address before you call it. Like the payer's contact it is not part of the operation, the
  metadata, `toArray()` or any event, and dumps hide it: the same key with another address, also an
  incomplete one, returns the first checkout.

## Webhook receipts

- **Webhooks.** Providers post to `POST /afina/finance/webhooks/{public connection id}`. The route sits outside the
  session and CSRF middleware, and its token only selects the connection. The provider verifies the raw body. A
  request that fails verification is rejected and nothing is stored. A verified one is stored, encrypted, as a
  receipt before the 200 response. If the secret cannot be read or storage fails, the answer is 503 so the provider
  retries. A fact links to its payment by remote payment id, or by its own payment reference when the remote id is
  another object of that payment. The same event id with a different body, a notification for another environment
  or account, and an unknown payment are quarantined, never matched by amount.
- **Webhook URL and client IP.** `Finance\Webhooks\PaymentWebhookUrls::for($connection)` gives the absolute URL of
  that route for providers that send it with each payment (null without a public id or an absolute site URL). The
  route passes `request()->ip()` to `verify()` as `WebhookRequest::$clientIp` (null when unknown) for providers that
  whitelist source IPs; it is never stored. See [Connection helpers](integration/payment-provider.md#connection-helpers).
## Quarantine of unmatched receipts

- **Quarantine.** A quarantined receipt waits for an operator; nothing was recorded from it. A receipt still failing
  after ten attempts goes there too (`processing_failed`). Each move into quarantine stamps `quarantined_at` (the lists tell the receipt's time zone as `zone` and `zone_from`) and fires
  `afina.FinanceReceiptQuarantined`. The Payments tab lists them by metadata only (provider, environment, connection,
  event type and id, code, time), the newest 50 with the total. `php artisan afina:finance-receipts --list` (with
  `--all`, dismissed ones too) lists them all, oldest first, 100 per page (`--limit`, at most 500); while more follow
  it prints the cursor of the next page, `--after=<id>`. `--replay=<id>` processes one again at once with fresh attempts, after the cause is fixed: facts
  are deduplicated, so a replay never records money twice, and a receipt that still cannot be applied returns to
  quarantine with its replay counted. A notification for another environment or account (`binding_mismatch`) is never
  replayed, nor one that waits for its connection's account binding (`awaiting_binding`, or any receipt while the
  key is provisional; see "Account key bound after connect" in connections.md). `--dismiss=<id> --reason="..."` closes one without processing (status `dismissed`) and keeps who
  (`--actor`, default `console`), when and why; no receipt or payload is ever deleted. Both act only on a receipt
  that is quarantined at that moment, so a repeat changes nothing.
## Facts and events

- **Facts and events.** Each receipt's facts are applied in one transaction: the journal row in
  `afina_transactions`, the payment projection and a canonical `PaymentCaptured` through the outbox. Fees the
  provider reports on a capture or refund fact (`ProviderFact` argument `fees`, a list of `PaymentFee`) or with a
  confirmed refund answer (`RefundResult::confirmed()` argument `fees`) go into the event's `fees` and the journal
  row's metadata. A fee the provider gives back has the direction
  `PaymentFee::RETURNED`, never a negative amount. A fact repeated later is a duplicate, so report fees with the first fact that records the money. Facts are
  deduplicated by provider fact id, so repeated, replayed or out-of-order notifications give one fact and one
  event. A capture id journaled for another payment (`capture_fact_conflict`) or for another amount or currency
  (`capture_mismatch`) is quarantined, never read as a duplicate; when a status lookup reports it, the payment keeps
  the code in `afina_payments.capture_error` and opens a `capture_error` review. Payment status never moves back, except that a provider failure fails a `pending` payment.
  `php artisan afina:finance-receipts` retries receipts that are due; the CMS scheduler runs it every minute.
- **Pending stage.** A `pending` payment also has `pending_stage` (`afina_payments.pending_stage`, in
  `afina.payment.list` and on the Payments tab). It is `awaiting_customer` once the provider opened the payment: the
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
  needed. Only a `pending` payment fails, and an `unknown` create when the fact names it by its payment reference and
  its provider has no `RecoversCreate` (the remote payment that create opened failed, e.g. a GoPay create that timed
  out and later reports `CANCELED`), and a `created` one the fact names by its payment reference (its create call is
  still in flight, for any provider): a captured one, an `unknown` one linked only by remote id, or one its provider's recovery settles on the next attempt stays as it is. A create answer that arrives after such a failure never revives the payment. The payment keeps `failure_code`, `failure_outcome`, `failure_fact_id` and `failed_at`, a later `pending` notice does not
  revive it, and money that arrives after all is still captured; it also fires `afina.PaymentCapturedAfterFailure`
  (see [events](events.md)), since the order may now be paid twice. Each failure publishes one `PaymentFailed`
  through the outbox: `payment_id`, `status` (`failed`), `outcome` (the fact kind, `rejected` for a refused
  create, or `canceled` with reason `create_never_arrived`), `reason`, `provider`, `provider_ref` (the fact id; null for `rejected` and `create_never_arrived`), `amount_minor`, `currency`,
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

## Refunds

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
  A refund a person recorded elsewhere before the provider reported it, such as one made in the provider's dashboard
  and recorded in the shop, counts too: a package reports it with `PaymentRefunder::countOutside()` until Finance has it.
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
  quarantined (`over_refund`). `afina:finance:recover` looks such a refund up only at a provider with `ReportsRefunds` (see **Refund
  reconciliation**), since aFina did not send it;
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
  fact alone, such as one made in the dashboard), `createdAt` (UTC), `errorCode` (such as `refund_recorded_elsewhere`),
  `idempotencyKey` (the key the caller gave `PaymentRefunder`, so a package finds its own refund after a crash; null for
  a provider refund and one requested before the upgrade that added it) and `invoiceRef` (the subscription invoice the payment paid).
  `RefundQueries::forInvoice($invoiceRef, ?$connectionId)` lists the refunds of a subscription period's payment, a
  dashboard refund included. A provider also gets
  `RefundRequest::$recordedRefundRefs` with `refund()` and `findRefund()`: the provider refund ids aFina already holds
  for the payment's other refunds that keep their amount. A dashboard refund missing from it is not recorded yet, so
  the provider may answer a site refund of the same money with it instead of refunding again; one listed there is
  never such an answer.
- **Order lines.** `RefundInstruction::$lines` optionally names the order lines a refund returns money for
  (`PaymentLine`: `line_key`, amount, optional quantity), each line key once, together at most the refund amount. They
  are kept with the refund, passed to the provider as `RefundRequest::$lines` and published in `PaymentRefunded`; the
  same key with other lines is a `conflict`.
- **Event.** `PaymentRefunded` carries `refund_id`, `payment_id`, `fact_id`, `parent_fact_id`, `provider`,
  `provider_ref` (the provider refund id), `parent_provider_ref` (the capture), `amount_minor`, `currency`,
  `refund_of` (`fact_id` and `provider_ref` of the capture), `refunded_at`, `reason`, `ledger_kind`, `method_code`,
  `environment`, `allocations`, `lines` (the lines the refund named, else empty), `invoice_ref` (only for the payment of a
  subscription invoice) and `fees`; no customer data. An
  observer sees only id, status, amount, currency and time.

## Refund requests

A refund the customer asks for (a withdrawal, a trial that did not suit), or one the system or a package proposes, is a
request that a manager decides; nothing is approved automatically. `Finance\Refunds\RefundRequests` keeps them in
`afina_refund_requests`.

- **Create.** `RefundRequests::create($paymentId, $amountMinor, $reasonCode, $requestedBy, $source, $requestKey, $note, $evidence)`:
  the payment uuid, an amount (null: everything left to refund now, refunds in progress counted as gone), a reason code
  (`withdrawal`, `trial`, `goodwill`, `other`), who asks (`customer`, `system`, `package`), the requesting package id, the
  requester's stable key, a short note for the manager and evidence (a small map of names to scalars, such as
  `waiver_acknowledged` or the time the customer withdrew). The same key of the same package returns the stored request;
  the same key with another payment, amount, reason or requester is refused (`RefundRequestException` `conflict`). An
  amount over what is left is `invalid`. Note and evidence are shown to managers: keep customer data out of them and
  refer to the package's own records instead. `RefundRequests::cancel($source, $requestKey)` withdraws a waiting request.
- **Decide.** Only a manager with `afina_refund` (the module or MCP; `RefundRequestException` `permission_denied`
  otherwise). `RefundRequests::approve($requestId, $actorId, $amountMinor, $reason)` may lower the requested amount,
  never raise it. The approval is stored first, then `PaymentRefunder` refunds with the key
  `afina.refund_request:<request uuid>`, so approving again (or after a crash) repeats the same refund and never
  returns money twice; a later call's amount and reason are ignored. A refusal of `PaymentRefunder` (nothing reserved,
  such as `exceeds_refundable` after a direct refund) puts the request back to `requested` with the refusal as its error
  code (`RefundRequestException` `refused`). The refund is reserved only while the request still holds the decision
  the call was built from: a call whose decision was reset, rejected or changed meanwhile reserves nothing
  (`conflict`). `RefundRequests::reject($requestId, $actorId, $reason)` needs a reason and
  refunds nothing. A rejected or cancelled request takes no other decision; an approved one cannot be rejected.
- **Statuses.** `requested` → `approved` → `refunded` or `failed`, or `requested` → `rejected` or `cancelled`. An
  approval whose refund is pending or unknown stays `approved`; `afina:finance:recover` moves it on with
  `RefundRequests::sync()` once its refund is confirmed or failed (the refund's error code is kept). `sync()` also links
  an approval whose approving call died after the refund was reserved, once that refund was sent or failed, and a
  refusal never puts such an approval back to `requested`. A `failed` request stays failed: the manager refunds directly if the money should still go back.
- **Audit.** The request row keeps who decided, when, the approved amount and the reason; the refund row names the same
  actor. The module and MCP also log `aFina refund request decision` (request, decision, actor, amount, reason, outcome).
- **Events.** `RefundRequested` (on create) and `RefundRequestDecided` (on a rejection, and on an approval once its
  refund was sent or failed, never while it is only reserved) through the outbox, entity `refund_request`:
  `request_id`, `payment_id`, `currency`, `reason_code`, `source`, `environment`; `RefundRequested` adds `amount_minor`, `full` and `requested_by`; `RefundRequestDecided` adds
  `decision` (`approved` or `rejected`), `amount_minor` (the approved amount, or the requested one for a rejection),
  `reason` (the manager's, for the customer), `decided_by` and, for an approval, `refund_id`, `refund_status` (the
  refund's status when it was sent: `failed` means the provider refused it and no money goes back) and `bank_days`
  (`finance.refund_bank_days`, 10: business days a refund usually takes to reach the buyer, a bank and card practice,
  not a legal term; `aFina::global.refund_bank_delay` words it). Packages send the buyer's emails from them; neither
  carries the note or the evidence. The money itself is the refund's own `PaymentRefunded`.
- **Without a request.** A manager's direct refund (the sCommerce order screen) and a refund made in the provider's
  dashboard work as before and create no request.
- **Kernel contract.** The manager module and MCP reach approve and reject through `Payments\RefundRequestDecisions`,
  which Finance binds, so the kernel never imports Finance.

## Refund recovery

What happens to a refund whose outcome is `unknown` (or `pending`) until the provider settles it:

- **What the provider sees.** `RefundRequest` carries `operationCreatedAt`, when the refund operation was first
  recorded, and `operationLastDispatchedAt`, when `refund()` was last called for it (in `refund()` itself: now). Both
  come from the operation (`OperationContext`, or the `afina_operations` row for a `pending` refund). Read back from
  the database the creation may be up to a second earlier and the dispatch up to a second later than in `refund()`, so a provider keeps
  a clock margin. Neither moves when the [time zone of the website](operations.md#a-change-of-the-websites-time-zone) changes. Both are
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
  whatever the pause. The Payments tab and `afina.payment.list` show when an unsettled refund is checked next.
- **Payments.** An `unknown` payment create is looked up on the checkout's next attempt with the same intent (see
  **Payments** above). `afina:finance:recover` also looks up pending payments (see **Pending payments** below) and
  runs the captures approved payments owe (see **Capture after approval** below).

## Refund reconciliation

A refund made in the provider's dashboard reaches aFina only through its notification. When that is lost for good
(PayPal gives up after three days), `refunded_minor` stays too low and the site may try to return the money again.

- **What is asked.** `afina:finance:recover` asks a provider that implements the optional
  `Finance\Contracts\ReportsRefunds` which refunds a captured or partially captured payment has
  (`refundsOf(RefundScanRequest): ProviderFacts`). A fully refunded payment, one recorded without a provider and one
  whose connection is no longer active and bound as the payment was are not asked about.
- **When.** First `finance.refund_scan_first_hours` (24) after a capture, then after 1 day, 2, 4 and so on, at most
  `finance.refund_scan_max_days` (3) apart; a refund found starts the pauses over (`afina_payments.refund_scan_attempts`,
  `refund_scan_next_at`). No more than `--limit` payments per run, those never asked first. The next question is
  scheduled before the provider is called, so two runs never ask about one payment at once, and a provider that throws is
  asked again after the pause (a warning is logged).
- **The limit of 30 days.** Asking stops `finance.refund_scan_days` (30) after the payment's last capture. A refund made
  later whose notification is lost as well is not found: record it by replaying the notification at the provider, or
  raise the setting. 0 turns the questions off.
- **Recording.** `REFUND`, `REFUND_PENDING` and `REFUND_FAILED` facts go through the same journal as notifications, under
  the payment's row lock, so a refund found here and its late notification, in either order, give one journal row and
  one `PaymentRefunded`. One aFina sent whose answer was lost confirms its own refund (`refundRef`). Other kinds
  and facts of another payment are skipped. A refund that cannot be recorded safely, such as one over the captured
  amount (`over_refund`), changes nothing and logs a warning with the reason; the payment stays in the schedule.

## Pending payments

Some providers notify only on success (Przelewy24) or say nothing when an unpaid checkout expires (PayPal). A pending
payment of such a provider would wait for ever, and the order could not be paid again with the same method and amount.

- **Status lookups.** A provider that implements the optional `Finance\Contracts\ReportsPaymentStatus` reads the
  remote state of one pending or partially captured payment: `paymentStatus(PaymentStatusRequest): ProviderFacts`. The facts go through
  the same journal as notifications, each under the payment's row lock, so a lookup and a notification of one state
  record it once (same `providerFactId`). A fact that names another payment, a refund or invoice fact, and one that
  cannot be applied safely are skipped; the provider still holds the state, so the next lookup reports it again.
  `APPROVED` is taken only from a provider with `CapturesApproval` and queues the capture (see **Capture after
  approval**); a lookup repeats it on every ask, so for a payment already queued it changes nothing (neither the
  capture's backoff nor the lookup's). `CAPTURE_REVERSED` is taken only when it names a capture (`captureRef`) recorded
  for the payment, including one the same answer reports: reversals are applied after the answer's captures.
  Deduplicated by `providerFactId` like the notification. One answer is applied in one transaction, so a capture never
  commits without the reversals reported with it; when a reversal cannot be applied safely and the answer would leave
  the payment captured (no longer asked about), the whole answer is left unapplied and a warning is logged, so the
  next lookup retries both. A reversal of a
  fully captured payment comes only from a notification, as captured payments are not asked about.
- **When.** `afina:finance:recover` asks about pending payments at least `finance.pending_poll_after_minutes` (10)
  old, and about partially captured ones until the rest is captured (also after a failure; an expiry or
  cancel reported for one leaves it partially captured and changes nothing, so it is asked ever more rarely), no more than `--limit` per run, those never
  asked first. A lookup that changed nothing waits 1 minute, then 2,
  4 and so on up to the smaller of `finance.recover_max_minutes` (360) and the provider's manifest limit `poll_max_minutes`
  (a new limit applies from the next scheduling; lookups already scheduled keep their time); a change starts over (`afina_payments.poll_attempts`,
  `poll_next_at`). The next lookup is scheduled before the provider is called, so of a poll and a checkout retry
  that read the same payment due only one asks. A provider that throws or a connection no longer active and bound as the payment was is asked
  again after the pause.
- **Replacing an abandoned checkout.** When a checkout retries an intent whose payment is still `awaiting_customer`
  and old enough, `PaymentInitiator` asks the provider first (at most once a minute per payment). If it reports the
  payment `EXPIRED`, `CANCELED` or failed, the payment fails and the retry opens the next attempt. A payment the
  customer finished (`processing`) is never asked about or replaced there. Expired and canceled attempts do not count
  towards `finance.max_failed_attempts`. aFina never decides alone that a checkout is abandoned.
- **Late success.** Money for a failed or replaced attempt that arrives after all is recorded like any capture, with
  its `PaymentCaptured`, and fires `afina.PaymentCapturedAfterFailure` (`replaced: true` when a newer attempt of the
  intent exists). The order may now be paid twice, so the capture also stamps `afina_payments.late_captured_at` and
  opens a review of the source `late_capture` (Reviews tab, `afina.review.list`, the daily digest and health): code
  `captured_after_replace` when a newer attempt exists, else `captured_after_failure`, with the payment, order,
  provider, remote id, failure outcome and the captured and refunded amounts. Check the order at the provider, refund
  one payment if it is paid twice, then resolve the review with what you did, or dismiss it when the second payment
  is wanted. The decision, actor and reason stay on the payment (`late_capture_review`, `late_capture_reviewed_by`,
  `late_capture_review_reason`, `late_capture_reviewed_at`). A later capture of the same payment (another partial
  capture) clears `late_capture_reviewed_at` and so opens the review again; the last decision stays shown. The review
  id is `<payment uuid>@<captured_minor>`, so a decision on an id listed before a later capture is refused as a
  conflict and the operator reloads the review. Late captures stored before this column are backfilled from the payment's last
  change. `afina.payment.list` and the Payments tab show the mark (`late_capture`: when, outcome, `replaced`, `open`
  and the review) and, for a pending or partially captured payment, its lookups (`poll`: `attempts` in a row that
  changed nothing and `next_at`). Times are in UTC; `zone` is the time zone kept with the payment, or with each of its `refunds`, and `zone_from` tells whether it was
  `recorded` or `assumed`.
- **Operator cancel.** A payment still open at a provider that implements the optional
  `Finance\Contracts\CancelsPayment` can be canceled by an operator, e.g. when the customer wants to pay another way
  or a PayPal order was never approved: Payments tab (*Cancel payment*), by a person with
  `afina_capture`, a mandatory reason and `confirm`. An agent reads the state and never ends a payment:
  `afina.payment.cancel` only answers who can. Only a pending payment collected by aFina with a remote id; refused
  (`capture_in_progress`) while an approval capture is queued (`capture_due_at`) or its operation is running,
  unknown or succeeded (money taken whose facts could not be recorded, `capture_error`), since the money may be taken
  already. A capture operation that is only `pending` was never dispatched
  (the payer had not approved) and does not block; a capture dispatched while a cancel's provider call is on its way
  waits in the queue until that cancel has an outcome. `Payments\PaymentCancels` calls `cancelPayment()` through the
  `OperationRunner` (financial write, key `afina.payment.cancel:<connection>:<payment uuid>`), so a repeated or
  concurrent request reaches the provider once and replays its answer. A cancel fails the payment once (outcome
  `CANCELED`, one `PaymentFailed`) and the next checkout opens a new attempt; when the provider gives no fact,
  aFina records `operator_cancel:<uuid>` with reason `canceled_by_operator`. When the provider had captured or
  failed the payment already, that is recorded instead (deduplicated with its notification by `providerFactId`) and
  nothing is canceled; a capture whose id is recorded on another payment is recorded nowhere and leaves
  `capture_error = capture_fact_conflict` on the payment for an operator. An unclear answer keeps the payment pending and the operation unknown: a repeated request only
  looks it up with `ReportsPaymentStatus` (if the provider has it) and never sends the cancel again; status lookups
  and notifications settle it as usual. A capture notified after the cancel goes to the late capture review above.
  The first request's operator, time and reason stay on the payment (`cancel_requested_by`, `cancel_requested_at`,
  `cancel_reason`; `cancel` in `afina.payment.list`, which also gives `can_cancel`); every call is logged. aFina never
  cancels on its own, also not when a checkout replaces an attempt.
- **A create without a known outcome.** A payment stays `created` or `unknown` when the answer to its create was lost.
  A person with `afina_capture` can look it up in the Payments tab (*Look it up*, with a reason and `confirm`; `Payments\PaymentSettlements::settle()`): aFina runs the payment's own
  create operation, with the provider's `RecoversCreate` built from the stored payment, and never sends the create.
  Only the provider's proof ends a payment, never the word of a person:
  - *found*: the payment gets its remote id and state as from the checkout, and can then be canceled as above; one the
    provider refused, or that can no longer be paid, fails with the provider's code as before;
  - *never arrived* (the provider proves the create absent, or aFina never handed it over): the payment fails with
    `failure_code` `create_never_arrived` and one `PaymentFailed` of outcome `canceled`, which does not count towards
    `finance.max_failed_attempts`; the next checkout opens a new attempt;
  - *nothing proven*: nothing changes. So it is while the checkout or another lookup works on the create (at the
    longest until its lease ends), for a payment younger than 5 minutes whose create was not sent yet, for a provider
    without `RecoversCreate`, for a create whose operation record is gone, and without the active connection.

  A payment ended this way stays ended (`failure_fact_id` `create_never_arrived:<uuid>`): a late pending or approved
  notice does not revive it, and an approval is not captured, since the order may have a new attempt by then. Nothing
  is hidden either: a create answer that comes later leaves its remote id on the failed payment, and a capture that
  arrives after all is recorded and goes to the late capture review above.

  **PayPal** has no lookup by request id: its package repeats the create under the same id, which needs the buyer's
  return URLs and works only as long as PayPal keeps the id. A person's lookup therefore proves nothing there, only the
  buyer's own retry does in time. After that the payment stays unclear for good. The buyer's next checkout with
  the same method and total asks about the same payment again and fails; another method or another total opens a new one.
- **Check now.** For a `pending` payment of a provider with `ReportsPaymentStatus`, a person with `afina_capture` can run
  the status lookup at once (*Check now*, `PaymentSettlements::check()`), at most once a minute. It only reads the
  provider; what it proves is recorded as by the scheduled lookup, and it counts as one: when nothing changed, the
  next scheduled lookup waits longer.
- **Why a payment cannot be ended.** The Payments tab and `afina.payment.list` give a stable code in `cancel_blocked` with
  its text in `cancel_blocked_text`:

  | Code | Meaning |
  | --- | --- |
  | `provider_cannot_cancel` | The provider has no `CancelsPayment`; the payment ends by itself. `payable_until` tells about when, if the package implements `TellsPaymentDeadline`: an assumption, never used to end a payment |
  | `bank_processing` | The same, but the customer finished and the bank processes the money (`pending_stage` `processing`). A provider that can cancel is still asked in this stage |
  | `capture_in_progress` | An approval capture is queued, in flight or sent |
  | `connection_unavailable` | The connection the payment was opened with is not active |
  | `provider_missing` | The provider's package is not installed or does not load |
  | `not_afina` | aFina does not collect the payment |
  | `create_unclear` | The create has no known outcome; `can_look_up` is true |
  | `create_in_progress` | The checkout or a lookup works on the create; `look_up_after` tells until when |
  | `create_no_lookup` | The create has no known outcome and nobody can look it up |

  `can_check` tells whether *Check now* applies. An agent reads all of this and acts on none of it.
- **For packages.** `PaymentQueries::pending($connectionId, olderThanMinutes: 30)` lists a connection's pending
  payments, oldest first, as `PendingPayment` (uuid, remote id, stage, amount, created time, `ageSeconds()`), for a
  package that sweeps its own; it never reads `afina_payments` itself. Before a package takes other money for an order it
  asks `PaymentQueries::onItsWay()`, see [Money of an order on its way](#money-of-an-order-on-its-way).

## Capture after approval

Some providers move money only after the merchant's server captures a payment the payer approved at the provider. A
PayPal order is one. Such a provider implements the optional `Finance\Contracts\CapturesApproval` (see
[the provider contract](integration/payment-provider.md#a-payment-provider)).

- **Triggers.** A `FactKind::APPROVED` fact is recorded like `PENDING` (stage `processing`, no event). It also queues
  the payment's capture in the same transaction: `afina_payments.capture_due_at`. The provider's return route may call
  `Payments\ApprovalCaptures::captureReturned()` when the payer comes back. `afina:finance:recover` runs the queued
  captures that are due (`sweep()`, up to `--limit`). Only a `pending` payment of a provider connection with no
  `capture_error` is captured; a failed one, such as an approval the provider reversed, is never queued.
- **Once.** Under the payment lock the payment is checked and committed. `captureApproval()` then runs through the
  `OperationRunner` as a financial write, with one key per payment (`afina.payment.capture:<connection>:<payment uuid>`)
  and query recovery. Repeated and concurrent triggers therefore call the provider once. An unclear outcome is looked
  up with `findApprovalCapture()` and sent again with the same key only when the provider proves it absent.
- **Money from the answer.** The facts of a captured answer are journaled, and the payment taken off the queue, in
  one transaction under the payment lock. They are deduplicated with the provider's notification by `providerFactId`,
  so either order gives one journal row and one `PaymentCaptured`. A refused capture fails the payment once, with the
  provider's code (outcome `failure`, one `PaymentFailed`).
- **Waiting.** Not approved yet and unknown outcomes are tried again after 1 minute, then 2, 4 and so on, up to 60
  minutes (`capture_attempts`). After 24 not-approved answers in a row
  (`capture_not_approved`) the entry is dropped; an unknown outcome or an `APPROVED` fact restarts that count, and a
  later `APPROVED` fact queues a dropped one again. An `APPROVED` fact recorded while a try is in flight
  (`capture_approvals` counts them) keeps the capture due at once instead of taking that try's backoff. This holds
  for notifications (each verified receipt is a new approval); an `APPROVED` read by a status lookup leaves a queued
  payment as it is and only queues one that is not queued, including one dropped after 24 not-approved answers.
- **Errors.** An answer that names another payment, or that the journal refuses (such as `over_capture`), records
  nothing. The payment keeps the code in `afina_payments.capture_error` and is not queued again; it opens a review
  (see **Capture errors** below). A capture or failure recorded otherwise (by a notification) takes the payment off
  the queue.
- **Capture errors.** Every payment with a `capture_error` is listed by the review source `capture_error`
  (`Finance\Payments\CaptureErrors`: Reviews tab, `afina.review.list`, health and the daily digest) with its connection,
  provider, environment, remote id, status, amounts, the code and since when (`capture_error_at`). The codes:
  - `capture_fact_conflict`: the capture id is already journaled for another payment of the provider account;
  - `capture_mismatch`: the capture id is already journaled with another amount or currency;
  - `capture_fact_mismatch`: the capture answer describes another payment;
  - `capture_unsupported`: the payer approved, but the provider has no `CapturesApproval`;
  - a journal reason such as `over_capture`, `currency_mismatch`, `remote_payment_mismatch` or
    `environment_mismatch`, as for a quarantined notification.

  Both decisions need a reason and keep it on the payment with the actor and time (`capture_error_review` `retried`
  or `dismissed`, `capture_error_reviewed_by`, `capture_error_review_reason`, `capture_error_reviewed_at`).
  **Resolve** retries: it clears `capture_error`, makes the status lookup due at once (`poll_next_at`) and, when an
  approval was recorded, a capture was started or the code is `capture_unsupported`, the capture too
  (`capture_due_at`), unless a newer error stopped the payment meanwhile. A capture answer the provider already gave is stored by
  the operation and journaled again, so fix its cause first (such as the journal of the other payment); otherwise
  the payment stops anew and the review opens again. **Dismiss** leaves the payment stopped as it is, for money
  settled by hand at the provider. A new error (from none, or another code) stamps `capture_error_at`, counts
  `capture_error_seq` and opens the review again, in the same statement that stores the code; the same code written
  again by a later lookup does not. The review
  id is `<payment uuid>@<capture_error_seq>`, so a decision on an id listed before a newer error is refused.
- **Reversals.** A `FactKind::CAPTURE_REVERSED` fact (the provider took back captured money, such as a chargeback)
  is recorded like a refund made in the provider's dashboard:
  - one `refund` row with effect `reversed`, `refunded_minor` and one `PaymentRefunded` with `reason` `capture_reversed`;
  - more than the capture, or a capture not recorded yet, is quarantined (`over_refund`, `refund_parent_unknown`).

## Internal payment sources

Some money is taken without a gateway: a gift card, later store credit or cash at pickup. Such a source has no
manifest, connection, credentials or webhook, and it never appears among the providers or the sCommerce payment
methods. Its package registers it with `app(ProviderRegistry::class)->registerInternalSource('giftcard')`. The id has
2 to 27 lowercase letters, digits or underscores and must not be a provider id.

aFina records the payment, not its tax treatment. For gift cards, ask your accountant when tax is recorded (when the card
is sold or when it is spent) and which account holds the unused balances. Payments are recorded either way. A source
that knows the treatment passes it with the capture (see below); aFina carries it and decides none.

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
        treatment: new CaptureTreatment(       // optional, see below
            role: 'payment',                   // payment, discount, or review for an unknown treatment
            voucherTreatment: 'multi_purpose', // single_purpose, multi_purpose, promotional, customer_credit, unknown
            movementRef: $movement->uuid,      // the source's movement behind the capture
        ),
    ));
});
```

- The capture is a captured payment, a journal row and a `PaymentCaptured`, written through the outbox in the
  caller's transaction. A rollback leaves none of them. Without an open transaction, or with an outbox on another
  database connection, the call is refused.
- `dayZone` names the time zone the source tells its days in, when it is not the website's
  ([Times and their zone](integration.md#times-and-their-zone)). It is kept with the money and not published.
- One capture per source and reference. A repeat with the same arguments returns the first capture
  (`duplicate`). A repeat with another amount, currency, environment, kind, order or method throws.
- The event has the gateway shape: `provider` is the source id, `provider_ref` the reference, `provider_account` is
  empty and the envelope has no `connection_id`. Consumers only need a mapping for the method code, e.g.
  `giftcard`.
- The sCommerce ledger consumer writes the row as provider `<source>-<environment>` (e.g. `giftcard-live`) with the
  reference as `providerRef`. A source that already wrote that row in its own transaction gets no second row.
- `PaymentRefunder` refuses internal payments: no provider takes the money back. The source returns the money itself
  and records it with `InternalPayments::refund()`, in the same transaction (see below).
- **Treatment.** An optional `CaptureTreatment` says how the source treats the money: its role, the voucher treatment
  and the movement behind it. It is kept in the journal row's metadata and published as `PaymentCaptured.treatment`
  ([what a consumer does with each value](payment-events.md#treatment)). Without one, the event and the journal row are
  exactly as before. A repeat with another treatment, with one where the first had none or without one where the first
  had one throws. The values are checked against fixed lists, and an unknown voucher treatment has the role `review`:
  `unknown` means "ask the accountant", never a default. The sCommerce ledger consumer copies it into the row's metadata
  (`treatment_role`, `voucher_treatment`, `treatment_movement`); a `discount` is still a ledger row of the order.
  An unknown treatment opens one review per payment, and `InternalPayments::decideTreatment()` answers it when the source
  learns it first ([A treatment decided later](payment-events.md#a-treatment-decided-later)).
- A source whose money is already in the order source's own ledger passes `shopRecorded: true`: the capture then does
  not wait for the lock of the next section. Only for a row the shop wrote itself before the capture.

### Refunds of internal payments

Money of an internal capture that went back to its source, or that the source took back, is recorded as a refund
inside the transaction that returns it, e.g. the card reload:

```php
DB::transaction(function () use ($reload, $redemption) {
    // ... reload the card ...
    app(InternalPayments::class)->refund(new InternalRefund(
        source: 'giftcard',
        reference: $reload->uuid,               // the source's id of this refund
        captureReference: $redemption->uuid,    // the reference the capture was recorded with
        money: new Money(1000, 'EUR'),          // minor units, at most what the capture still holds
        reason: 'card reloaded',                // optional, at most 255 bytes; consumers see it
    ));
});
```

- The refund is a confirmed `afina_refunds` row, a journal `refund` row whose parent is the capture, `refunded_minor`
  raised on the payment and a `PaymentRefunded`, all in the caller's transaction. The same rules as for a capture
  apply to the transaction and the outbox connection.
- The event has the shape of a gateway refund: `provider` is the source id, `provider_ref` the refund reference,
  `parent_fact_id` and `parent_provider_ref` name the capture, `refund_id` is the `afina_refunds` row, and the envelope
  has no `connection_id`. The sCommerce ledger consumer writes a `refund` row against the capture row, as for a gateway
  refund, except for the source `scommerce`, whose refund is a row of the shop already.
- One refund per source and reference. A repeat with the same arguments returns the first refund (`duplicate`); a
  repeat with another capture, amount or currency throws. A refund in parts is allowed; more than the capture still
  holds, counting refunds that are still on their way, is refused with `InternalRefundExceedsCapture`, a
  `FinanceException`, so the caller can tell the amount from a setup problem.
- The [external money ledger](external-money.md#later-changes) uses it to take a payment the accounting service
  reversed out of Finance.

### Money of an order on its way

Before a gift card pays an order, its package has to know what else is coming for it: a payment the customer submitted
(a SEPA debit) and a capture the shop's ledger does not show yet. `PaymentQueries::onItsWay()` tells both and locks the
order's money until the caller's transaction ends:

```php
DB::transaction(function () use ($orderId, $environment, $currency) {
    $order = /* the shop's order row, locked */;
    $due = /* what the shop's own ledger leaves open, read after that lock */;
    $coming = app(PaymentQueries::class)->onItsWay(new OrderIdentity($environment, 'scommerce', $orderId))->minor($currency);

    if ($coming === null || $due <= $coming) {
        return; // unknown, or nothing is left: take nothing now
    }

    // ... debit at most $due - $coming, then InternalPayments::capture() ...
});
```

- **The answer** is a `MoneyOnItsWay`. `submitted` lists the payments at stage `processing` with the amount not captured
  yet. `unrecorded` lists the captures the order source does not show, each whole, whatever was refunded since. A
  payment page that was only opened is not on its way.
- **Unknown is not zero.** `unknown` lists payments aFina cannot judge: the create has no answer or an unclear one, the
  payment was pending before stages were stored, or only a part of it arrived and nothing says the rest will.
  `unrecorded` is null when the order has captures and its source does not tell which of them it recorded. Then
  `known()` is false and the sum is null, as it is when a part is in another currency. It can stay so: a create that was
  never answered or an unclear part keeps the order unknown until the provider's fact or a retry settles it.
- **Opening a payment takes no lock.** One opened while the caller's transaction runs may be missing from the answer. Its
  customer has not paid yet as far as anybody told aFina; when that changes, the record waits for the caller's commit.
- **One of the two always sees the other.** Whoever records that a payment was submitted or captured (a notification, a
  status lookup, a capture after approval, an internal source, an allocated subscription invoice) takes the same lock.
  What was recorded first is in the answer, also when the caller's transaction began earlier (MySQL `REPEATABLE READ`).
  What comes later waits for the caller's commit. Money that arrives after it is recorded as always: nothing can refuse it.
- **Lock order**: the shop's order row, the invoice row of a subscription payment, the order's money
  (`afina_order_money`), the remote payment id, the payment row, its refunds, the outbox counter. A
  notification about several payments locks the money of all their orders first. So ask after locking
  the shop's order row, and before you lock rows of your own or publish an event. Do not call a provider until the
  commit: notifications for the order wait meanwhile.
- **Order sources** tell what they recorded through `Commerce\CaptureRecordsInterface`, registered with
  `OrderSources::registerCaptureRecords()`. The sCommerce adapter answers from the sCommerce payments ledger.

## Recurring payments

A provider that bills subscriptions itself declares the capability `recurring` (it needs `webhooks`) and implements
`Finance\Contracts\RecurringProvider`. aFina adds the mechanics only: plans, grace periods, access levels and e-mails
belong to a subscriptions package.

- **Calls.** `Finance\Subscriptions\RecurringPayments` opens a hosted checkout (`checkout()`), changes the price now
  with a prorated invoice (`changePriceNow()`), schedules a price change at the period end (`schedulePriceChange()`),
  cancels at the period end or now (`cancel()`), takes a cancel back (`resume()`) and reads the subscription
  (`subscription()`). `SubscriptionCheckout::$expiresAt` tells when the provider closes the page on its own (null when it
  did not say); `expireCheckout()` closes it early for a provider with the optional `ExpiresCheckout` capability
  (`canExpireCheckout()`), so a new checkout can open at once. Each call checks that the connection is active and that the caller's `ExecutionContext` names
  its environment and account. Mutations run through the `OperationRunner` as financial writes, once per caller key.
- **Upgrades only once paid.** `changePriceNow(..., whenPaid: true)` moves the price only once the prorated top-up is
  paid (Stripe `pending_if_incomplete`), for a provider with the optional `ChangesPriceWhenPaid` capability
  (`canChangePriceWhenPaid()`); any other provider is refused, never asked for an unpaid upgrade. The result is
  pending; until the invoice is paid the state still bills the old price and `SubscriptionChanged` carries
  `pending_update` (`invoice_id`, `price_ref`). The new price then arrives as an ordinary change.
- **Trials.** A trial is kept as `trialing` (between `incomplete` and `active` in the lifecycle), with
  `SubscriptionState::$trialEndsAt`. While `subscriptions.trialing_as_active` is on (the default), `SubscriptionChanged`,
  `SubscriptionStates::find()` and the states `RecurringPayments` returns show it as `active`, as before; off, they show
  `trialing`. `SubscriptionChanged` always carries `trial` (true during the trial) and `trial_ends_at` when known, so the
  first payment (trialing to active) is an ordinary change, even when both show `active`.
- **Downgrades.** A price change at the period end is applied by the provider (e.g. a Stripe Subscription Schedule),
  never by a timer of the site, so the renewal is always billed at the right price. Until then the state carries it
  as `pending_change` (`price_ref`, `effective_at`).
- **State.** Every state a notification reports, or a call answers with, is kept per connection and subscription
  (`afina_subscriptions`) and ordered by its provider time. At the same instant a higher `SubscriptionState::$sequence`
  wins when both states carry one (a counter the provider raises with every change, such as an object version), and
  the same sequence keeps the stored state.
  Otherwise a fresh answer to a call of this site (`SubscriptionState::ORIGIN_CALL`, set by `RecurringPayments`) wins,
  so the site's own changes of one second follow each other, such as a cancel and a resume. A notification wins such
  a tie only with a status further in the lifecycle (`incomplete`, `trialing`, `active`, `past_due`, `canceled`); with the same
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
  is published once per invoice. Where the provider states them, it carries the service intervals of the invoice lines
  as `service_periods` ([Service periods](service-periods.md)).
  A failed attempt (`FactKind::FAILURE` with the invoice) publishes
  `SubscriptionInvoiceFailed` once per attempt number, in whatever order attempts arrive, and touches no payment.
- **One order per period.** The capture's `PaymentCaptured` is held until the invoice is allocated to the order of
  its period: `SubscriptionInvoices::allocate($connectionId, $invoiceRef, 'scommerce', 'order', $orderId)` writes the
  order onto the payment and publishes it. The call is idempotent by the provider invoice id: the same order again is
  a duplicate, another order throws `AllocationConflictException`. An allocation made before the invoice is paid is
  reserved, and the capture then publishes at once. The allocation and the paid notification lock the invoice row
  before the payment, so neither misses the other; a retried `allocate()` applies a reserved order its payment lacks.
  Without a shop, `allocateToSubscriptions()` allocates to
  `commerce_source = subscriptions`. `SubscriptionInvoices::held($limit, $afterId, $commerceSource)` lists paid invoices
  still waiting, a page at a time (pass the last `id` as `$afterId`); `$commerceSource` `''` keeps those not allocated
  yet, a source those reserved to it whose payment still waits.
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

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [The order's payments ledger](videos.md#the-orders-payments-ledger)
- [Two payments, one order](videos.md#two-payments-one-order)
- [Payments of an order](videos.md#payments-of-an-order)
