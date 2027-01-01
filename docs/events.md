# Events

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

Besides the payment, document and subscription contracts aFina publishes events about what people decided:
[`PaymentTreatmentDecided`](payment-events.md#a-treatment-decided-later) and
[`CorrectionDecided`](legal-documents.md#the-event-of-a-decision). Each has an entity of its own, so it never waits for the
events of the payment or document.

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
| `afina.PaymentCapturedAfterFailure` | aFina fires | `{payment_id, connection_id, provider, environment, commerce_source, order_local_id, failure_outcome, replaced, at}` |
| `afina.ExternalMoneyDecided` + `.<source>` | aFina fires | `{source, connection_id, environment, organization, kind, remote_id, allocation_id, movement_id, decision, state, commerce_source, order_local_type, order_local_id, payment_id, ledger_kind, at}` |
| `evo.SubjectData` | aFina fires, packages answer | see **Data minimisation and data subjects** |

- **`afina.WebhookRejected`** comes from both webhook routes. `route` is the URI template
  (`afina/finance/webhooks/{connection}` or `afina/webhooks/{publicId}`); `provider` is null when no connection was
  found. Reasons: `too_large` (413, also for a declared length), `unknown_connection` (404: unknown, disabled or
  unusable connection, or no provider for it), `signature` (401: bad signature or wrong environment) and `replay`
  (connector webhooks whose signed time is outside `webhooks.replay_tolerance_seconds`). Finance providers report a
  stale signature as a failed verification, so those count as `signature`. Requests answered 400 `bad_request`, 409
  or 503 fire nothing; a verifier crash other than `MalformedWebhookException` is logged and answered 503.
- **`afina.PaymentAttemptRefused`**: `too_many_attempts` when `PaymentInitiator` refuses an intent that failed too
  often, whoever called it; from the sCommerce checkout, `method_unavailable` (method switched off or unusable,
  currency not supported, no live connection) and `nothing_due`. `order_local_id` is null when the order was not read
  yet, and listing or rendering payment methods never fires it.
- **`afina.PaymentCapturedAfterFailure`**: money was captured for a payment that had failed (`failure_outcome`
  `expired`, `canceled`, `failure` or `rejected`); `replaced` is true when a newer attempt of the same intent exists,
  so the order may be paid twice. Fired once per such capture, after it is stored; the money is recorded and
  `PaymentCaptured` published as usual. A listener is optional: the capture also opens a durable review of the source
  `late_capture` (see **Pending payments** in docs/finance.md).
- **`afina.FinanceReceiptQuarantined`**: a verified payment notification went into quarantine (see **Webhooks** under
  "Finance"), so a mailer or chat package can tell the operator. Fired once when a receipt moves into quarantine, after
  that is stored, from the webhook route or a receipts worker; it carries no IP. `code` is the reason,
  such as `unknown_payment`, `binding_mismatch`, `binding_timeout`, `body_hash_mismatch`, `processing_failed` or a
  provider's own code; no notification content, payment or customer. A receipt waiting for its connection's account
  binding (`awaiting_binding`) fires nothing until it times out.
- **`afina.ExternalMoneyDecided`**: a person decided a review of money recorded in an accounting service. The name
  fired ends with the source of the movement, such as `afina.ExternalMoneyDecided.zoho`, so a package listens to its own
  source and is never called for another. Fired once per decision, after it is committed. It never names the person or
  their reason. It is a hint; see
  [Telling the package](external-money.md#telling-the-package) for the fields and how to use it.
- **IP rule.** The IP comes from `request()->ip()` and nothing else: never from `ClientIp::fromServer()`, `REMOTE_ADDR`
  or forwarded headers read directly. Behind a proxy or CDN, the trusted proxy setup (aCloudflare does it for
  Cloudflare) makes `request()->ip()` correct. Outside a request, such as a console worker, `ip` is null. Code
  contributed to aFina follows the same rule.
- `at` is the UTC time of the refusal in the protocol format (`2026-12-07T10:00:00.000Z`).
