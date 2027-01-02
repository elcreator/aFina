<?php

/**
 * Public defaults, merged under `cms.settings.aFina`.
 *
 * Never put secrets here: credentials live in encrypted connection storage.
 */
return [
    // Master switch for the integration kernel.
    'enabled' => true,

    // Residency label stored with every event record (1 to 32 characters).
    'residency' => 'local',

    // afina:deliver. A partial override keeps the defaults of the keys it leaves out.
    'delivery' => [
        // Attempts before a failing delivery goes dead.
        'max_attempts' => 8,
        // Retry delay: base * 2^(attempt-1), capped, with jitter down to half of it.
        'backoff_base_seconds' => 30,
        'backoff_max_seconds' => 21600,
        // How long a claim lasts; a subscriber call must finish well within it.
        'lease_seconds' => 300,
        // Rows read per claim round.
        'batch_size' => 50,
        // Service outages. An inactive transport, a deferral or a missing receipt costs no attempt: the delivery
        // waits. An inactive transport pauses its consumer at once; `after_waits` waits in a row without a success
        // pause it too. A paused consumer gets one probe delivery every `probe_minutes`; a success lifts the pause.
        // Any other answer to a probe, such as an error of that one event, lifts the pause too. A deferral summary
        // is logged at most every `log_minutes` per consumer.
        'pause' => [
            'after_waits' => 10,
            'probe_minutes' => 5,
            'log_minutes' => 5,
        ],
        // A service outage (inactive) never costs attempts, however long. Waits of one delivery while the service is up
        // (deferred, no receipt) are free only up to `waits` of them and `hours` after the first (0: no limit), counted
        // since it was last queued. Past either, such a wait uses up an attempt like an error and does not pause the
        // consumer; a delivery that runs out of attempts this way goes dead with the code `waits_exhausted`.
        'wait_limit' => [
            'waits' => 50,
            'hours' => 24,
        ],
        // Parked deliveries (DeliveryOutcome::park()): waiting for a known business condition, such as a payment
        // another consumer has not recorded yet. They cost no attempt, never count for the wait limit or the pause, and
        // wake when an event of a subject they wait on is published. A safety recheck runs after 1 minute, doubling up
        // to `recheck_max_minutes`. A delivery parked longer than `max_days` (or the consumer's own deadline, if sooner)
        // goes dead with the code `parked_expired`. `max_days_by_consumer` overrides it per consumer id; a key ending
        // in `*` matches a prefix, e.g. 'azoho:*' => 120.
        'park' => [
            'max_days' => 90,
            'recheck_max_minutes' => 360,
            'max_days_by_consumer' => [],
        ],
        // Log channel for delivery logs (pauses, probes, dead deliveries) and Finance failures (receipts, webhook
        // storage, refund recovery); empty uses the site's default logger.
        'log_channel' => '',
    ],

    // Optional hosted transport; without one bound, nothing here has an effect.
    'transport' => [
        // Most `remote` deliveries afina:deliver pushes at once, capped by the transport's own maximum.
        // 1 pushes each event alone.
        'batch_size' => 100,
        // afina:deliver holds a partial batch of live events until it is full or its oldest event has been
        // ready this long, so the service does not get many small requests. 0 sends at once.
        'linger_seconds' => 30,
        // Events published while the transport was off get `remote` history deliveries once it is on again,
        // looking back at most `max_events` events (0 turns this off) and `max_days` days (0: no age limit).
        'backfill' => [
            'max_events' => 10000,
            'max_days' => 30,
        ],
        // Older events go through a slow history lane: only after the site owner's decision
        // (RemoteBackfill::decideHistory()), at most `max_days` back, never more than `max_per_minute` per
        // minute, in batches between which the lane waits, created `chunk` at a time. Progress is logged at
        // most every `log_minutes`.
        'history' => [
            'max_days' => 30,
            'max_per_minute' => 60,
            'chunk' => 200,
            'log_minutes' => 5,
        ],
    ],

    // Recoverable operations (OperationRunner).
    'operations' => [
        // How long a claim lasts. Longer than the slowest remote call: a lease that runs out
        // mid-call turns the operation unknown until recovery settles it.
        'lease_seconds' => 300,
    ],

    // afina:jobs:drain, scheduled every minute. Attempts and backoff are set per job.
    'jobs' => [
        // How long a claim lasts unless the handler sends a heartbeat.
        'lease_seconds' => 300,
        // Rows read per claim round.
        'batch_size' => 50,
    ],

    // Payments opened through Finance.
    'finance' => [
        // Declined or refused attempts (PaymentFailed outcome failure or rejected; an expired or canceled checkout
        // never counts) within the last `failed_attempts_window_minutes` after which one payment intent, such as one
        // order installment with one method and amount, opens no further payment (AFINA_TOO_MANY_ATTEMPTS at
        // checkout). 0: no limit.
        'max_failed_attempts' => 5,
        'failed_attempts_window_minutes' => 1440,
        // afina:finance:recover looks up an unclear refund again 1 minute after a lookup that settled nothing, then
        // twice as long each time, up to this many minutes.
        // The same pause caps the status lookups of pending payments (providers with ReportsPaymentStatus).
        'recover_max_minutes' => 360,
        // A pending payment is first looked up at its provider (ReportsPaymentStatus) once it is this many minutes old,
        // by afina:finance:recover or when the checkout retries its intent.
        'pending_poll_after_minutes' => 10,
        // A refund the provider reported pending that aFina did not send (e.g. one started in the provider's dashboard)
        // is looked up only at a provider with ReportsRefunds; after this many days afina:finance:recover marks it unknown for the operator, amount kept.
        'provider_pending_max_days' => 30,
        // afina:finance:recover asks a provider with ReportsRefunds for refunds no notification reported, until this many
        // days after the payment's last capture. 0: never.
        'refund_scan_days' => 30,
        // Hours after a capture of the first such question; then a pause of 1, 2, 4 ... days, at most refund_scan_max_days.
        'refund_scan_first_hours' => 24,
        'refund_scan_max_days' => 3,
        // A refund request waiting longer than this many days is marked old in the Payments tab and afina.refund_request.list:
        // a customer kept waiting may open a chargeback instead.
        'refund_request_old_days' => 7,
        // Business days a refund usually takes to reach the buyer's account after it is sent (bank and card practice,
        // not a legal term). RefundRequestDecided carries it as `bank_days` for the buyer's email.
        'refund_bank_days' => 10,
        // A payment webhook verified before the connection's account key is bound waits this many days for the
        // binding (then it is processed once); after that it is quarantined as binding_timeout for the operator.
        'awaiting_binding_days' => 7,
    ],

    'subscriptions' => [
        // Provider subscriptions in a free trial are kept as `trialing`. On: SubscriptionChanged and
        // SubscriptionStates::find() show them as `active` (with `trial` true), as before the trialing status. Off:
        // consumers see `trialing` itself.
        'trialing_as_active' => true,
    ],

    // Optional sCommerce adapter; it also needs sCommerce itself (PHP 8.4).
    'scommerce' => [
        'enabled' => true,
        // Where a hosted payment page (Stripe Checkout and the like) sends the customer back: a path or an
        // absolute URL on this site, where {identifier} becomes the order identifier. Empty: the start page with
        // ?order={identifier}&payment=success (or cancel). Point cancel at a page with the order's pay buttons.
        'return_urls' => [
            'success' => '',
            'cancel' => '',
        ],
        // Absolute site URL the paths are resolved against, e.g. https://shop.example.com/. Empty: the
        // site_url of Evolution CMS.
        'site_url' => '',
        // Payments sCommerce records itself (an order marked paid, cash, a transfer, its own gateways) reach the
        // accounting and ERP connectors like payments taken through aFina.
        'shop_payments' => true,
        // An order marked paid (its payment status set to Paid, or "Paid" for several orders) records no method, day or
        // reference. `review`: it waits in Reviews until a person says how and when the money came, or that none did.
        // `capture`: it counts as paid at once with the order's method, as earlier versions did.
        'paid_status' => 'review',
        // Methods a manager can choose for money received on an order, besides the active methods of sCommerce: codes,
        // or code => label. Map them in the connectors like any other method code. One the shop has is not repeated.
        'manual_methods' => ['cash', 'card', 'cheque'],
        // An order with nothing to ship gets the delivery method "Electronically" (code `electronic`) instead of an
        // empty one: `auto`, or `off` to leave such orders as sCommerce stores them.
        'electronic_delivery' => 'auto',
        // Products of the type Service are done on site, so they are not electronic. True when yours are online.
        'electronic_services' => false,
    ],

    // Order snapshots of any shop adapter.
    'commerce' => [
        // `user_info` keys the sCommerce adapter reads the customer's ids from, tried in order (the first non-empty
        // one wins). An id left out keeps its default list; e.g. 'company_id' => ['ico'] for a Slovak checkout field.
        'customer_fields' => [
            'company_id' => ['company_id', 'ico', 'company_code', 'registration_number'],
            'tax_id' => ['tax_id', 'dic'],
            'vat_id' => ['vat', 'vat_id', 'ic_dph', 'vat_number'],
        ],
        // Kind of each payment method code of the snapshot's `payment_method`: bank_transfer, card, cash_on_delivery,
        // cash, wallet or other; null for none. A code is the sCommerce checkout key (`bank_invoice`) or the method code
        // of an aFina row (`card`). Entries replace the defaults one by one; e.g. 'cash' => 'cash_on_delivery' where
        // cash is paid to the courier. An unknown code has no kind.
        'payment_kinds' => [
            'bank_invoice' => 'bank_transfer',
            'cash' => 'cash',
            'card' => 'card',
            'bank_transfer' => 'bank_transfer',
            'paypal' => 'wallet',
            'apple_pay' => 'wallet',
            'google_pay' => 'wallet',
        ],
    ],

    // Accounting obligations: what still has to happen on the accounting side (the Obligations tab and the digest's reminder).
    'obligations' => [
        // Linked entities not read back from the accounting service for this many days, or whose last read failed, show as
        // an obligation of unknown outcome. The reconciliation poll reads an entity again after 7 days unless told otherwise.
        'poll_stale_days' => 7,
    ],

    // Where the daily review digest goes (afina:reviews:digest); empty sends none. Counts only, no review content.
    'operator_email' => '',

    // Reviews that packages hand over with Review\ReviewSource: the Reviews tab, the digest and health.
    'reviews' => [
        // The digest also reminds about reviews open longer than this many days.
        'overdue_days' => 3,
        // When the scheduler runs afina:reviews:digest (HH:MM, server time).
        'digest_at' => '08:00',
        // true: the manager asks for a confirmation on every review action. false: only on actions the source flagged
        // (a warning text, or `confirm: true`). The reason stays mandatory; afina.review.act keeps its explicit confirm.
        'confirm_all_actions' => true,
    ],

    // The automatic, read-only test of connections (afina:connections:check). A failed one changes no status.
    'connection_checks' => [
        'enabled' => true,
        // Days from a test that worked to the next one (1 to 365). A failed test is repeated after 1 hour, 6 hours, then daily.
        'interval_days' => 7,
    ],

    // The checks of the accounting setup (the Setup tab, afina:setup:check). They read this site's data only.
    'setup' => [
        // The scheduler runs them after a setting changed, and at least this often.
        'every_minutes' => 15,
        // Older answers are shown as unknown.
        'outdated_minutes' => 60,
        // How long a check of a connection or of its permissions by the service is relied on.
        'evidence_days' => 30,
        // Deliveries due for longer than this and not tried count as late.
        'late_minutes' => 60,
    ],

    // Exchange-rate evidence that packages record with Fx\FxRegistry.
    'fx' => [
        // Minor units a converted amount may differ from its rate, or a reported difference from the calculated one,
        // before a review opens. It shows as rounding either way. A net amount must always add up exactly.
        'tolerance_minor' => 1,
        // A settlement valued this many percent away from the entry it settles opens a review: usually a rate read the
        // wrong way round or a misplaced decimal point. 0 turns the check off.
        'max_drift_percent' => 15,
    ],

    // Accounting periods that packages report and check their postings against with Periods\PeriodRegistry.
    'periods' => [
        // How long an `open` answer of the accounting system is relied on. Older than this the period is unknown until
        // the package asks again. A locked period stays locked until a newer answer says otherwise.
        'open_valid_minutes' => 60,
        // Hours an adjustment that an agent decided is held before it is sent, so that a person can undo it. A person can
        // release it at once. 0 holds none, 720 is the most. Counted from the decision: a change is for later ones.
        'agent_adjustment_hold_hours' => \Elcreator\aFina\Periods\PeriodRegistry::AGENT_HOLD_HOURS,
        // One address that gets an e-mail when such an adjustment is held: that it waits, until when and where to look,
        // nothing else. Empty: set in the manager (Settings tab), where it is checked when saved; without either, none.
        'agent_adjustment_notice_email' => '',
    ],

    // Which service issues the invoices of an order when several packages do (aZoho, aFinaFakturoid,
    // aFinaEfaktura). Easier in the manager (Invoicing tab); an environment with rules there does not use these.
    // Rules per environment, the first match wins:
    //     ['match' => ['country' => ['SK'], 'buyer' => 'business'], 'provider' => 'efaktura'],
    //     ['provider' => 'fakturoid'],
    // Fields: country (the payer's, else the delivery country), billing_country (the payer's only), delivery_country
    // (the payer's when nothing is shipped), buyer (business or consumer), currency, domain; a value, a list or '*'.
    // Not needed with one such package. The rules choose only who issues, never VAT, OSS, the place of supply or a
    // duty to issue; a service that has to issue by law goes before them. See docs/document-issuers.md.
    'document_issuers' => [
        'rules' => [
            'live' => [],
            'test' => [],
        ],
    ],

    // Guidance beside settings (docs/guidance.md). It changes no setting and decides no tax treatment.
    'guidance' => [
        // Where your company is registered and as what, as your accountant confirms it, for example
        // ['jurisdiction' => 'SK', 'registration' => 'vat_payer']. List every registration. Empty: the manager says
        // that it is not stated and shows what is available. It is never taken from a language, currency or address.
        'registrations' => [],
    ],

    // Legal documents (invoices, credit notes, receipts) that packages record with Documents\DocumentRegistry.
    'documents' => [
        // Filesystem disk of their files (XML, PDF). Never a public disk: files leave only through the manager's
        // permission-checked download. `storage` is the core's disk under core/storage.
        'disk' => 'storage',
        // Folder on that disk.
        'path' => 'afina/documents',
        // Largest file accepted, in bytes.
        'max_bytes' => 10485760,
        // How long a document is kept: `years` after the end of the calendar year it relates to (its supply or
        // tax point, else the payment it records, else its issue date; a service period can move it later),
        // per jurisdiction (ISO country) or per jurisdiction and kind (`SK.fiscal_receipt`), else `default`.
        // `years` null keeps it with no end date. The basis is recorded on each document.
        // LB-SK-VAT-76 and LB-CZ-VAT-35 in docs/legal-basis.md.
        'retention' => [
            'default' => ['years' => null, 'basis' => 'legal_obligation'],
            'SK' => ['years' => 10, 'basis' => 'SK 222/2004 Z. z. § 76 and § 85o(14)'],
            'CZ' => ['years' => 10, 'basis' => 'CZ 235/2004 Sb. § 35'],
        ],
        // Watching the deadlines packages record (`afina:documents:deadlines`, from the CMS scheduler). aFina
        // computes no deadline and never says one is legally right; the package gives the date and its basis.
        'deadlines' => [
            // How often the watcher runs, in minutes (1 to 60).
            'every_minutes' => 5,
            // Hours before the end of the last day that DocumentDeadlineApproaching is published, per deadline
            // kind (`report_by`, `issue_by`, ...), else `default`. 0: no warning, only DocumentDeadlineMissed.
            'warn_before' => [
                'default' => 24,
            ],
        ],
    ],

    // The aFina module under Modules in the manager (afina_view to read, afina_manage to act).
    'manager' => [
        'enabled' => true,
    ],

    // Connecting with OAuth: the Connect button of connections whose package declares an OAuth profile.
    'oauth' => [
        // The redirect URI providers send the browser back to. Empty: the public `afina/oauth/callback`
        // under EVO_SITE_URL, which passes the browser on, without the provider's Referer, to the aFina
        // module's `oauth/callback`. Set it when the site is reached under another host than the
        // provider should use; never taken from the request's Host header.
        'callback_url' => '',
        // Renew an access token this many seconds before it expires, once for all processes.
        'refresh_before_seconds' => 300,
        // Seconds a call to a token, registration or revocation endpoint may take.
        'timeout_seconds' => 20,
    ],

    // AI agents through eMCP (evolution-cms/emcp), when it is installed.
    'mcp' => [
        'enabled' => true,
        // eMCP server handle the tools join.
        'server' => 'content',
        // Personal data tools (afina.subject.find|export|erase). They send customers' personal
        // data to the AI provider. Ask your data-protection adviser first on which basis you may share it. Off by default.
        'subject_tools' => false,
        // Let agents enter connection secrets (afina.connection.save with credentials). They then pass through
        // the AI provider. Off by default: the tool answers where to enter them instead.
        'connection_secrets' => false,
    ],

    // Connections kept in config, applied by `php artisan afina:connections:sync` (by hand or on deploy; not
    // scheduled). Each entry:
    //   ['key' => 'erp-main', 'provider' => 'dolibarr', 'type' => 'erp', 'environment' => 'live',
    //    'account_key' => 'acme', 'config' => ['base_url' => 'https://erp.example.com'],
    //    'credentials_env' => ['api_key' => 'DOLIBARR_API_KEY']]
    // Secrets are named here by environment variable only and read at sync time. A removed entry disables
    // its connection; the manager shows these connections read-only.
    'connections' => [],

    // Connector webhooks (POST afina/webhooks/{connection public id}).
    'webhooks' => [
        // Larger bodies are refused with 413 before any processing.
        'max_body_bytes' => 262144,
        // Time limit for one request, in seconds.
        'max_seconds' => 20,
        // Accepted clock difference for schemes with a signed timestamp.
        'replay_tolerance_seconds' => 300,
        // Keep the body in the receipt (the verifier's sanitised copy when it gives one) until the receipt is
        // processed or quarantined. Off: only its hash and size are kept.
        'store_body' => false,
        // A stored body still unsettled (received, failed) is dropped this many hours after receipt by
        // afina:webhooks:purge-bodies (hourly). Keep it longer than your queue can stall.
        'body_retention_hours' => 24,
        // sync: process within the request. queued: on afina:jobs:drain; needs store_body.
        'handoff' => 'sync',
    ],

    // Per-consumer payload minimisation, applied before a subscriber sees an event.
    'minimisation' => [
        // observe: opaque id, status, amount, currency, time. allowlist: only `allow` JSON Pointers
        // (`*` matches one segment; `mask` keeps the last 4 characters). full: the whole payload.
        // analytics: observe plus method_code and allocations[].commerce_source|order_local_id.
        'default' => ['mode' => 'observe'],
        // 'consumer-id' => ['mode' => 'allowlist', 'allow' => ['/amount_minor', '/currency'], 'mask' => []],
        'recipients' => [],
        // Payload keys an erased event keeps; everything else is replaced by a tombstone.
        'erase_keep' => ['amount_minor', 'currency', 'status'],
    ],

    // Data subject requests across packages (the string event evo.SubjectData).
    'privacy' => [
        // afina:subject:export and afina:subject:erase also ask every package that listens to export or
        // erase its data about the subject. Off: only afina:subject:find asks them (counts only).
        'shared_subject' => false,
    ],

    // Retention per data category. `days` are proposals, not legal advice; null keeps the data until
    // you set a period. Nothing is deleted automatically until `auto_delete` is on AND an approval
    // is recorded, and a category without days is never deleted.
    'retention' => [
        'auto_delete' => false,
        'approval' => ['approved_by' => '', 'approved_at' => '', 'policy_version' => ''],
        'categories' => [
            // Event records, canonical facts. Ask your accountant how long they must be kept.
            'financial_evidence' => ['days' => null],
            // Legal documents and their files. Each document also carries its own last day and the provision it
            // follows, from `documents.retention` above. An erasure never deletes them.
            'legal_documents' => ['days' => null],
            // Aliases, idempotency keys, operation records.
            'replay_safety' => ['days' => null],
            // Raw webhook receipts kept as evidence. Connector webhook bodies go sooner: webhooks.body_retention_hours.
            'raw_receipts' => ['days' => 30],
            // Optional diagnostic payloads and provider raw objects.
            'diagnostic_payloads' => ['days' => 7],
            // Source snapshots and journal copies of customer data.
            'personal_copies' => ['days' => 365],
            // Delivery errors, heartbeats.
            'operational_logs' => ['days' => 90],
            // Expired states and rate-limit windows.
            'security_state' => ['days' => 30],
        ],
    ],
];
