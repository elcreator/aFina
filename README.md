# aFina

aFina helps Evolution CMS shop owners and package authors move payments, refunds and legal documents reliably between the
site and payment, invoicing and accounting services by storing every change as a durable event and delivering it through
retried, idempotent operations.

[Evolution CMS](https://github.com/evolution-cms/evolution) 3.5.9+ is required. aFina is a finance integration kernel, not a
general-purpose integration bus: everything it carries relates to money and its records.

> **Status: early releases (0.1.x).** APIs can still change between minor versions; pin a version.

[![Card payment on a demo shop](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.mp4)

A card payment on the demo shop: the signed webhook reaches aFina and the order turns paid. More clips: [docs/videos.md](docs/videos.md).

## Features

### Payments
- [Payment providers](docs/finance.md#payment-providers): plug in a provider, open payments, record verified captures.
- [Webhook receipts](docs/finance.md#webhook-receipts): signed notifications stored first, settled by a worker, never recorded twice.
- [Quarantine of unmatched receipts](docs/finance.md#quarantine-of-unmatched-receipts): unknown payments and accounts wait for an operator, never matched by amount.
- [Internal payment sources](docs/finance.md#internal-payment-sources): gift cards and other non-provider payments.
- [Payment events and facts](docs/payment-events.md#payment-events): one event stream for every payment, for listeners and analytics.

### Refunds
- [Refunds](docs/finance.md#refunds): recorded once, with their own permission.
- [Refund recovery](docs/finance.md#refund-recovery): refunds with an unknown or pending outcome are resolved automatically.

### Subscriptions
- [Recurring payments](docs/finance.md#recurring-payments): one order per period, tied to the subscription.

### Deliveries and integrations
- [Durable events](docs/events.md#events): every change is stored before anyone is told.
- [Delivery to consumers](docs/delivery.md): retries, ordering and per-service lanes.
- [Parked deliveries](docs/delivery.md#parked-deliveries): wait for a business condition, wake up on change.
- [Operations with an external service](docs/operations.md#operations): at most once per idempotency key, recoverable when the outcome is unknown.
- [Background jobs](docs/operations.md#background-jobs): a queue drained from the CMS scheduler.
- [sCommerce adapter](docs/scommerce-adapter.md): orders of an existing shop, optional.
- [Architecture](docs/architecture.md), [Integrating a package](docs/integration.md): the guide for provider and consumer packages.
- [Integration by case](docs/integration/README.md): shop, payment provider, accounting and ERP, subscriptions, analytics, operator.

### Legal documents
- [Document register](docs/legal-documents.md): one history per invoice, receipt or fiscal document; issued evidence never changes.
- [Document deadlines](docs/legal-documents.md#deadlines): what is due, and when.
- [Accounting capabilities](docs/accounting-capabilities.md): what a connection does for the books as it is set up, with evidence; unknown is never supported.
- [Guidance by country and registration](docs/guidance.md): dates of invoices and corrections for Slovak and Czech VAT payers, with sources, beside the settings. Nobody has reviewed these texts yet.
- [An address for every order](docs/scommerce-adapter.md#the-address-every-order-needs): the checkout, payments and invoices ask for the payer's country and address, also for digital goods.
- [One invoicing service per order](docs/document-issuers.md): several invoicing packages on one shop, chosen by the buyer's country, never two invoices for one order.
- [Obligations](docs/obligations.md): what still has to happen on the accounting side, apart from what was delivered.
- [Foreign exchange](docs/foreign-exchange.md): the rate of every event as quoted, the realized difference apart from fees, reviews for what is missing.
- [Provider settlements](docs/settlements.md): fees, refunds, chargebacks, reserves, conversions and payouts against the provider's balance, to the cent.
- [Money recorded in an accounting service](docs/external-money.md): a payment, credit or write-off the accountant booked first is adopted once, never sent back.
- [Reconciliation](docs/reconciliation.md): what an accountant changed in the service is found, kept and decided by a person, never overwritten.
- [Taxes](docs/taxes.md): several taxes per line, withheld ones and equal zero rates kept apart; unknown is never zero.
- [Service periods](docs/service-periods.md): the time a subscription is supplied in, with upgrades, cancellations and credits; exported for the accountant, never spread over months by aFina.
- [Accounting periods](docs/accounting-periods.md): posting dates apart from legal ones, locked periods, corrections decided by a person.

### Connections and OAuth
- [Connections](docs/connections.md#creating-connections): created in the manager, per environment and account.
- [Connecting with OAuth](docs/connections.md#connecting-with-oauth): the provider's consent flow, no secrets typed by hand.
- [Status and throttling](docs/connections.md#connection-status-and-throttling): a failing service pauses itself.
- [Secrets](docs/connections.md#secrets): stored encrypted, never shown again.
- [Versions of settings](docs/settings-history.md): who changed which accounting setting and why; changes are previewed, dated and taken back.
- [Approved settings profiles](docs/setting-profiles.md): which settings an accountant approved, and whether the approval still covers them.
- [Who decided what](docs/decision-evidence.md): acknowledgments, owner decisions, advice, approvals and activations, each recorded apart.

### Operator
- [Manager module](docs/manager.md): overview, deliveries, mappings, payments and retries without a console.
- [Setup checks](docs/setup-checks.md): what is missing for the accounting work, who can settle it and what goes on meanwhile.
- [AI agents (MCP)](docs/mcp.md): the same actions as tools for an agent, with scoped tokens.
- [Permissions](docs/permissions.md): view, manage, refund and capture are separate.
- [Optional transport](docs/transport.md): a signed hosted transport; local direct mode needs none.

### Privacy
- [Data minimisation](docs/privacy.md): a consumer sees only the fields it needs.
- [Data subjects](docs/integration/analytics-edge.md#data-subjects): export and erasure requests.

## Requirements

- PHP 8.3+ with `ext-json`, `ext-mbstring`, `ext-openssl` and `ext-pdo`
- Evolution CMS 3.5.9+
- A database Evolution CMS runs on: MySQL, MariaDB or PostgreSQL

Optional, never required:

- `ext-sodium`: signing for the optional [hosted transport](docs/transport.md). Without it, that capability stays disabled and local
  direct mode keeps working.
- sCommerce ^1.4.2 (needs PHP 8.4; older versions are not supported): an optional adapter loads only when the sCommerce order model exists; see
  [sCommerce adapter](docs/scommerce-adapter.md). The kernel does not require sCommerce.
- Finance providers: the kernel installs and runs without any of them.

## Installation

aFina is a Composer package that you install into an Evolution CMS core. Its service provider registers itself
through Laravel package discovery. Public defaults live in `config/aFina.php`
and are merged under `cms.settings.aFina`. Credentials never go into configuration files.

```
cd /path/to/site/core
php artisan package:installrequire elcreator/afina "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

`migrate` also creates the encryption key file `core/custom/afina.secret` when no key is configured; run it as the user
the site and its cron run as. `php artisan afina:secret:create` does the same later. See
[Secrets](docs/connections.md#secrets).

## Quick start

1. Add the scheduler cron line (see below), and give `afina:deliver` its own cron line or a supervisor.
2. Open **Modules → aFina** in the manager: the Overview tab shows whether the workers run.
3. Install a provider or consumer package and create its connection under [Connections](docs/connections.md#creating-connections).
   If the service sends webhooks, copy the webhook address from the connection's *Edit* page.
4. Package authors start with [Integrating a package](docs/integration.md).

The CMS scheduler must run every minute, and `afina:deliver` needs its own cron line or a supervisor. The commands and cron lines
are in [Scheduled tasks](docs/operations.md#scheduled-tasks).

## Documentation

- [Integrating a package](docs/integration.md), [Integration by case](docs/integration/README.md)
- [Events](docs/events.md), [Payment events and facts](docs/payment-events.md)
- [Delivery](docs/delivery.md), [Operations and background jobs](docs/operations.md)
- [Connections and secrets](docs/connections.md), [Versions of accounting settings](docs/settings-history.md),
  [Approved settings profiles](docs/setting-profiles.md), [Who decided what](docs/decision-evidence.md)
- [Finance](docs/finance.md), [Legal documents](docs/legal-documents.md), [Foreign exchange](docs/foreign-exchange.md), [One invoicing service per order](docs/document-issuers.md)
- [Taxes](docs/taxes.md), [Accounting periods](docs/accounting-periods.md), [The time zone of the business](docs/business-time-zone.md), [The time zone a service works in](docs/provider-time-zones.md), [Service periods](docs/service-periods.md), [Accounting capabilities](docs/accounting-capabilities.md), [Legal basis](docs/legal-basis.md)
- [Manager module](docs/manager.md), [AI agents (MCP)](docs/mcp.md), [Permissions](docs/permissions.md)
- [Data minimisation and data subjects](docs/privacy.md)
- [sCommerce adapter](docs/scommerce-adapter.md), [Optional transport](docs/transport.md)
- [Configuration reference](docs/configuration.md): every option and where it is set
- [Development](docs/development.md): running the tests
- [Wording](docs/wording.md): how to write about tax, law and money without claiming what the software cannot know
- [Help beside settings](docs/settings-help.md): explaining a setting with worked examples
- [Guidance by country and registration](docs/guidance.md): versions, sources, reviews and how to update them
- [About examples and settings](docs/professional-advice.md): the notice that examples are not professional advice

## Videos

Clips of the demo shop are collected in [docs/videos.md](docs/videos.md).

## No guarantees

aFina is a technical integration tool. It does **not** certify or guarantee compliance with any law, regulation or
standard, including tax, accounting, payment-services, data-protection or card-industry rules. Whether a setup
meets the obligations that apply to you is for you and your advisers to decide.

The software is provided without warranty. See [LICENSE](LICENSE) for details.

See also [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

## License

[GPL-3.0-or-later](LICENSE)

## Architecture

How the kernel is built and how the public aFina packages plug into it. The packages are installed separately; aFina
runs without any of them.

[![aFina architecture](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/architecture.svg)](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/architecture.svg)

An arrow from A to B means that A sends B requests or data at runtime; a two-way arrow means both do.

The same diagram as text is in [Architecture](docs/architecture.md); animated walkthroughs of the main flows are in
[Videos](docs/videos.md#architecture-walkthroughs).
