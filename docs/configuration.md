# Configuration reference

Every option of aFina in one place. Each option is also described in the page it belongs to; this page only
collects them and says where each one is set.

## Where options live

| Place | What is set there |
| --- | --- |
| **Site config file** `core/custom/config/cms/settings/aFina.php` | Every option named below with a dotted key such as `delivery.max_attempts`. The file returns a PHP array with only the keys you change. |
| **Environment** | The encryption key and its rotation (`AFINA_SECRET`, `AFINA_SECRET_PREVIOUS`), and any variable you name in a connection's `credentials_env`. |
| **Key file** `core/custom/afina.secret` | The encryption key, when `AFINA_SECRET` is not set. |
| **Manager module** (Modules, aFina) | Data, not options: connections (settings and credentials), mappings, consumer pauses and resumes, review and document decisions, refund request decisions, the sCommerce backfill. |
| **Manager roles** | The permissions `afina_view`, `afina_manage`, `afina_documents_view`, `afina_refund`, `afina_capture`, `afina_advice_answer`, `afina_release` (see [Permissions](permissions.md)). |

Only `periods.agent_adjustment_notice_email` and `document_issuers.rules` can be set in the manager instead of the config file. The package defaults are in `config/aFina.php` of the
package; you never edit that file. Do not put secrets in either file, except through `credentials_env`, which names
an environment variable. The [time zone of the business](business-time-zone.md) is set in the manager only.

## Precedence and when a change applies

- Package defaults are merged under `cms.settings.aFina`; the site config file wins over them.
- `AFINA_SECRET` wins over `core/custom/afina.secret`.
- A connection listed under `connections` in the config file is managed by `afina:connections:sync`. The manager
  shows it read-only. A connection created in the manager, with `afina:connection:create` or by an agent is stored
  in the database and is not touched by the sync.
- `oauth.callback_url`, when set, replaces the redirect URI derived from the site URL.
- Where the config file comments say a partial group keeps the defaults of the keys left out (`delivery`), you may
  give only the keys you change. For any other group, give the keys you change and check the result in the
  affected page; do not rely on a partial override of a nested array.
- Config values are read when the application boots. Restart a long-running `afina:deliver` (and any other
  supervised worker) after a change, and clear the site's configuration cache if it keeps one. `afina:jobs:drain`
  and the other scheduled commands start fresh every minute and pick the change up on their own.
- A change of `AFINA_SECRET` or `AFINA_SECRET_PREVIOUS` needs a restart of long-running workers
  (see [Secrets](connections.md#secrets)).
- `scommerce.enabled`, `manager.enabled` and `mcp.enabled` decide at boot what is registered (commands, routes,
  tools). Restart workers and clear the route and configuration caches after changing them.

## Kernel

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `enabled` | config file | `true` | Master switch of the integration kernel. |
| `residency` | config file | `local` | Residency label stored with every event record (1 to 32 characters). |
| `operator_email` | config file | empty | Address of the daily review digest. Empty sends none. Counts only. See [Manager module](manager.md). |
| `manager.enabled` | config file | `true` | Registers the aFina module in the manager. |

## Delivery and jobs

See [Delivery](delivery.md) and [Operations and background jobs](operations.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `delivery.max_attempts` | config file | `8` | Attempts before a failing delivery goes dead. |
| `delivery.backoff_base_seconds` | config file | `30` | Base of the retry delay. |
| `delivery.backoff_max_seconds` | config file | `21600` | Cap of the retry delay. |
| `delivery.lease_seconds` | config file | `300` | How long a delivery claim lasts. |
| `delivery.batch_size` | config file | `50` | Rows read per claim round. |
| `delivery.pause.after_waits` | config file | `10` | Waits in a row without a success that pause a consumer. |
| `delivery.pause.probe_minutes` | config file | `5` | Interval of the probe delivery to a paused consumer. |
| `delivery.pause.log_minutes` | config file | `5` | Longest interval between deferral summaries in the log. |
| `delivery.wait_limit.waits` | config file | `50` | Free waits of one delivery while its service is up. |
| `delivery.wait_limit.hours` | config file | `24` | Hours after which such a wait costs an attempt. 0: no limit. |
| `delivery.park.max_days` | config file | `90` | Days a parked delivery waits before it goes dead. |
| `delivery.park.recheck_max_minutes` | config file | `360` | Longest interval of the safety recheck of a parked delivery. |
| `delivery.park.max_days_by_consumer` | config file | empty list | Per consumer id override of `max_days`; a key ending in `*` matches a prefix. |
| `delivery.log_channel` | config file | empty | Log channel of delivery logs. Empty uses the site's default logger. |
| `operations.lease_seconds` | config file | `300` | How long an operation claim lasts. |
| `jobs.lease_seconds` | config file | `300` | How long a job claim lasts unless the handler sends a heartbeat. |
| `jobs.batch_size` | config file | `50` | Rows read per claim round. |

Pausing and resuming a consumer is done in the manager (Consumers tab), not in the config file.

## Transport

Only has an effect when a hosted transport is bound. See [Optional transport](transport.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `transport.batch_size` | config file | `100` | Most `remote` deliveries pushed at once. |
| `transport.linger_seconds` | config file | `30` | How long a partial batch of live events is held. 0 sends at once. |
| `transport.backfill.max_events` | config file | `10000` | Most events looked back at when the transport is switched on. 0 turns it off. |
| `transport.backfill.max_days` | config file | `30` | Most days looked back at. 0: no age limit. |
| `transport.history.max_days` | config file | `30` | How far back the slow history lane goes. |
| `transport.history.max_per_minute` | config file | `60` | Most history events pushed per minute. |
| `transport.history.chunk` | config file | `200` | History deliveries created at a time. |
| `transport.history.log_minutes` | config file | `5` | Longest interval between progress log lines. |

## Finance

See [Finance](finance.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `finance.max_failed_attempts` | config file | `5` | Declined or refused attempts after which one payment intent opens no further payment. 0: no limit. |
| `finance.failed_attempts_window_minutes` | config file | `1440` | Window in which those attempts are counted. |
| `finance.recover_max_minutes` | config file | `360` | Longest pause between lookups of an unclear refund or a pending payment; a provider may shorten it for payments with the manifest limit `poll_max_minutes`. |
| `finance.pending_poll_after_minutes` | config file | `10` | Age at which a pending payment is first looked up at its provider. |
| `finance.provider_pending_max_days` | config file | `30` | Days after which a refund started at the provider is marked unknown. |
| `finance.refund_scan_days` | config file | `30` | Days after the last capture during which the provider is asked for refunds no notification reported. 0: never. |
| `finance.refund_scan_first_hours` | config file | `24` | Hours after a capture before it is first asked. |
| `finance.refund_scan_max_days` | config file | `3` | Longest pause in days between these questions. |
| `finance.refund_request_old_days` | config file | `7` | Days after which a refund request is marked old in the Payments tab. |
| `finance.refund_bank_days` | config file | `10` | Business days a refund usually takes; sent to the buyer's email as `bank_days`. |
| `finance.awaiting_binding_days` | config file | `7` | Days a verified webhook waits for the account key binding before it is quarantined. |
| `subscriptions.trialing_as_active` | config file | `true` | Shows a trialing subscription as `active` with `trial` true. |

The refund and capture permissions are manager roles, not config options.

## Webhooks

Connector webhooks (`afina/webhooks/...`). See [Finance](finance.md#webhook-receipts) and
[Integrating a package](integration.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `webhooks.max_body_bytes` | config file | `262144` | Larger bodies are refused with 413. |
| `webhooks.max_seconds` | config file | `20` | Time limit of one request. |
| `webhooks.replay_tolerance_seconds` | config file | `300` | Accepted clock difference for signed timestamps. |
| `webhooks.store_body` | config file | `false` | Keeps the body in the receipt until it is processed or quarantined. |
| `webhooks.body_retention_hours` | config file | `24` | Hours after which an unsettled stored body is dropped. |
| `webhooks.handoff` | config file | `sync` | `sync` processes in the request; `queued` on `afina:jobs:drain` and needs `store_body`. |

## Connections and OAuth

See [Connections and secrets](connections.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `connections` | config file | empty list | Connections applied by `afina:connections:sync`. Each entry names its secrets by environment variable (`credentials_env`). |
| Connection settings and credentials | manager (Connections tab), `afina:connection:*` commands | none | Per connection, per environment and account. Credentials are stored encrypted and never shown again. |
| Connection secrets from a variable | environment, named in `credentials_env` or `--secret-env` | none | Read when the sync or the command runs. An unset variable keeps the stored secret. |
| `oauth.callback_url` | config file | empty | Redirect URI sent to providers. Empty: the public `afina/oauth/callback` under the site URL, which passes the browser on to the module's `oauth/callback`. |
| `oauth.refresh_before_seconds` | config file | `300` | Renews an access token this long before it expires. |
| `oauth.timeout_seconds` | config file | `20` | Time limit of a call to a token, registration or revocation endpoint. |
| OAuth client id and secret | manager (connection form) | none | Entered per connection for providers without dynamic registration. |

The manager's own base URL comes from the CMS constant `EVO_MANAGER_URL` (or `MODX_MANAGER_URL`), not from the
request.

## Documents

See [Legal documents](legal-documents.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `documents.disk` | config file | `storage` | Filesystem disk of the document files. Never a public disk. |
| `documents.path` | config file | `afina/documents` | Folder on that disk. |
| `documents.max_bytes` | config file | `10485760` | Largest file accepted. |
| `documents.retention` | config file | Slovakia and Czechia 10 years, otherwise none | Retention years and legal basis per jurisdiction or `JURISDICTION.kind`, else `default`. |
| `documents.deadlines.every_minutes` | config file | `5` | How often the deadline watcher runs (1 to 60). |
| `documents.deadlines.warn_before` | config file | `default` 24 hours | Hours before a deadline that the warning event is published, per deadline kind. 0: no warning. |

Deadline waivers are decided in the manager (Documents tab).

## Foreign exchange

See [Foreign exchange](foreign-exchange.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `fx.tolerance_minor` | config file | `1` | Minor units a value may differ from its rate, or a reported difference from the calculated one, without a review. It shows as rounding. |
| `fx.max_drift_percent` | config file | `15` | A settlement valued further than this from the entry it settles opens a review. 0: off. |

## Guidance

See [Guidance by country and registration](guidance.md).

| Option | Where | Default | Meaning |
| --- | --- | --- | --- |
| `guidance.registrations` | config file | empty | Where your company is registered and as what, for example `['jurisdiction' => 'SK', 'registration' => 'vat_payer']`. One entry per registration. Selects which guidance is shown and nothing else. |

## Accounting periods

See [Accounting periods](accounting-periods.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `periods.open_valid_minutes` | config file | `60` | How long an `open` answer of the accounting system is relied on. Later the period is unknown until the package asks again. Locked stays locked. |
| `periods.agent_adjustment_hold_hours` | config file | `24` | How many hours an adjustment that an agent decided is held before it is sent, so that a person can [undo it](accounting-periods.md#decided-by-agents). `0` holds none, `720` is the most. A change is for later decisions. |
| `periods.agent_adjustment_notice_email` | config file, or manager (Settings tab) | empty | One address that gets an e-mail when such an adjustment is held. While the file sets it, the manager shows it and cannot change it. The manager checks it when it is saved; a wrong one in the file gets no mail and is shown on Overview. |

## Document issuers

See [One invoicing service per order](document-issuers.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `document_issuers.rules.live` | config file | empty list | Ordered rules for which service issues the documents of a live order when several packages can. Needed only with more than one. |
| `document_issuers.rules.test` | config file | empty list | The same for test orders. |

These rules count until the manager (Invoicing tab) has its own for that environment; the two are never mixed.

The rules choose only who issues. They do not decide VAT, OSS, the place of supply or a legal duty to issue; a service
that has to issue by law goes before them.

The service of a single order is chosen in the manager (Reviews tab, or Invoicing once it has one) or with `afina:documents:issuer`.

## Obligations

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `obligations.poll_stale_days` | config file | `7` | Linked entities not read back from the accounting service for this many days, or whose last read failed, show as an obligation of unknown outcome. See [Obligations](obligations.md). |

## Automatic tests of connections

See [Automatic tests](connections.md#automatic-tests).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `connection_checks.enabled` | config file | `true` | Tests every connection in use by itself, read-only. `false`: only the test by hand. |
| `connection_checks.interval_days` | config file | `7` | Days from a test that worked to the next automatic one, 1 to 365. Keep it below `setup.evidence_days`. |

## Setup checks

See [Setup checks](setup-checks.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `setup.every_minutes` | config file | `15` | How often the checks run while no setting changes. After a change they run within a minute. |
| `setup.outdated_minutes` | config file | `60` | An answer older than this is shown as out of date, and "passed" as unknown. |
| `setup.evidence_days` | config file | `30` | How long a successful test of a connection, or a list of its permissions, is relied on. |
| `setup.late_minutes` | config file | `60` | Deliveries that are due for longer than this and were not tried count as late. |

## Reviews

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `reviews.overdue_days` | config file | `3` | The digest also reminds about reviews open longer than this. |
| `reviews.digest_at` | config file | `08:00` | Server time when `afina:reviews:digest` runs. |
| `reviews.confirm_all_actions` | config file | `true` | The manager asks for a confirmation on every review action; `false` asks only where the source flagged the action. The reason stays mandatory, and `afina.review.act` keeps its own confirm. See [Manager](manager.md). |

Resolving or dismissing a review is done in the manager (Reviews tab). The digest address is `operator_email`.

## sCommerce adapter

Needs sCommerce itself. See [sCommerce adapter](scommerce-adapter.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `scommerce.enabled` | config file | `true` | Registers the adapter. |
| `scommerce.return_urls.success` | config file | empty | Where a hosted payment page sends the customer back after paying. `{identifier}` becomes the order identifier. |
| `scommerce.return_urls.cancel` | config file | empty | The same after a cancel. |
| `scommerce.site_url` | config file | empty | Absolute site URL the paths are resolved against. Empty: the CMS `site_url`. The [webhook address](connections.md#creating-connections) of a connection starts with it too. |
| `scommerce.shop_payments` | config file | `true` | Payments sCommerce records itself reach the connectors as `PaymentCaptured`. See [Payments the shop takes itself](scommerce-adapter.md#payments-the-shop-takes-itself). |
| `scommerce.paid_status` | config file | `review` | An order marked paid without a recorded receipt: `review` waits for a person to say how and when the money came; `capture` counts it at once with the order's method, for a person to [check later](scommerce-adapter.md#checking-earlier-captures). See [A paid status](scommerce-adapter.md#a-paid-status). |
| `scommerce.manual_methods` | config file | `cash`, `card`, `cheque` | Methods a manager can choose for money received on an order, besides the shop's own: codes, or code => label. See [Choosing how it was paid](scommerce-adapter.md#payments-the-shop-takes-itself). |
| `scommerce.electronic_delivery` | config file | `auto` | `auto`: an order with nothing to ship gets the delivery method `electronic`. `off`: it stays as sCommerce stores it. See [Electronic delivery](scommerce-adapter.md#electronic-delivery). |
| `scommerce.electronic_services` | config file | `false` | Products of the type Service count as electronic too, for a shop whose services are online. |
| `commerce.customer_fields` | config file | built-in lists | `user_info` keys read for `company_id`, `tax_id` and `vat_id`, tried in order. |
| `commerce.payment_kinds` | config file | built-in map | Kind of each payment method code (`bank_transfer`, `card`, `cash_on_delivery`, `cash`, `wallet`, `other`). |
| Payment methods of the checkout | manager (Connections tab) | none | "Add payment method to sCommerce" for each live payment connection. |
| Backfill of existing orders | manager (sCommerce tab) | none | Start and cancel; see "Existing orders" in the adapter page. |

## Privacy and retention

See [Data minimisation and data subjects](privacy.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `minimisation.default` | config file | `observe` mode | Payload view a consumer gets unless it has its own entry. |
| `minimisation.recipients` | config file | empty list | Per consumer id policy: `observe`, `allowlist` (with `allow` and `mask`), `analytics` or `full`. |
| `minimisation.erase_keep` | config file | `amount_minor`, `currency`, `status` | Payload keys an erased event keeps. |
| `privacy.shared_subject` | config file | `false` | Export and erase also ask every package that listens to the subject data event. |
| `retention.auto_delete` | config file | `false` | Deletes data automatically, only together with a recorded approval. |
| `retention.approval.approved_by` | config file | empty | Who approved the retention policy. |
| `retention.approval.approved_at` | config file | empty | When it was approved. |
| `retention.approval.policy_version` | config file | empty | Version of the approved policy. |
| `retention.categories.financial_evidence.days` | config file | none | Days to keep event records. None keeps them. |
| `retention.categories.legal_documents.days` | config file | none | Days to keep legal documents; erasure never deletes them. |
| `retention.categories.replay_safety.days` | config file | none | Days to keep aliases, idempotency keys and operation records. |
| `retention.categories.raw_receipts.days` | config file | `30` | Days to keep raw webhook receipts. |
| `retention.categories.diagnostic_payloads.days` | config file | `7` | Days to keep diagnostic payloads and provider raw objects. |
| `retention.categories.personal_copies.days` | config file | `365` | Days to keep source snapshots and journal copies of customer data. |
| `retention.categories.operational_logs.days` | config file | `90` | Days to keep delivery errors and heartbeats. |
| `retention.categories.security_state.days` | config file | `30` | Days to keep expired states and rate-limit windows. |

A category without days is never deleted.

## MCP and AI agents

Needs eMCP. See [AI agents (MCP)](mcp.md).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `mcp.enabled` | config file | `true` | Registers the tools. |
| `mcp.server` | config file | `content` | eMCP server handle the tools join. |
| `mcp.subject_tools` | config file only | `false` | Registers the personal data tools. They send customers' data to the AI provider. |
| `mcp.connection_secrets` | config file only | `false` | Lets agents enter connection secrets. They then pass through the AI provider. |

## Security and secrets

See [Secrets](connections.md#secrets).

| Option | Where | Default | What it does |
| --- | --- | --- | --- |
| `AFINA_SECRET` | environment | none | The key that encrypts credentials, also the key of the hashes of subject references. Missing: fails closed. |
| `core/custom/afina.secret` | key file | created by `migrate` | The same key as 32 random bytes in base64 or hex, used when `AFINA_SECRET` is not set. `php artisan migrate` (or later `php artisan afina:secret:create`) creates it when no key is configured and no encrypted values are stored; it never overwrites one. |
| `AFINA_SECRET_PREVIOUS` | environment | none | Old keys to read while rotating, comma-separated, at most three. `php artisan afina:secret:rotate` encrypts the stored values with the current key ([Secrets](connections.md#secrets)). |
