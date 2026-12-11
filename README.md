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
- [Integrating a package](docs/integration.md): the guide for provider and consumer packages.
- [Integration by case](docs/integration/README.md): shop, payment provider, accounting and ERP, subscriptions, analytics, operator.

### Legal documents
- [Document register](docs/legal-documents.md): one history per invoice, receipt or fiscal document; issued evidence never changes.
- [Document deadlines](docs/legal-documents.md#deadlines): what is due, and when.

### Connections and OAuth
- [Connections](docs/connections.md#creating-connections): created in the manager, per environment and account.
- [Connecting with OAuth](docs/connections.md#connecting-with-oauth): the provider's consent flow, no secrets typed by hand.
- [Status and throttling](docs/connections.md#connection-status-and-throttling): a failing service pauses itself.
- [Secrets](docs/connections.md#secrets): stored encrypted, never shown again.

### Operator
- [Manager module](docs/manager.md): overview, deliveries, mappings, payments and retries without a console.
- [AI agents (MCP)](docs/mcp.md): the same actions as tools for an agent, with scoped tokens.
- [Permissions](docs/permissions.md): view, manage, refund and capture are separate.
- [Optional transport](docs/transport.md): a signed hosted transport; local direct mode needs none.

### Privacy
- [Data minimisation](docs/privacy.md): a consumer sees only the fields it needs.
- [Data subjects](docs/integration/analytics-edge.md#data-subjects): export and erasure requests.

## Requirements

- PHP 8.3+ with `ext-json`, `ext-mbstring`, `ext-openssl` and `ext-pdo`
- Evolution CMS 3.5.9+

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
composer require elcreator/afina
php artisan migrate
```

## Quick start

1. Add the scheduler cron line (see below), and give `afina:deliver` its own cron line or a supervisor.
2. Open **Modules → aFina** in the manager: the Overview tab shows whether the workers run.
3. Install a provider or consumer package and create its connection under [Connections](docs/connections.md#creating-connections).
4. Package authors start with [Integrating a package](docs/integration.md).

The CMS scheduler must run every minute, and `afina:deliver` needs its own cron line or a supervisor. The commands and cron lines
are in [Scheduled tasks](docs/operations.md#scheduled-tasks).

## Documentation

- [Integrating a package](docs/integration.md), [Integration by case](docs/integration/README.md)
- [Events](docs/events.md), [Payment events and facts](docs/payment-events.md)
- [Delivery](docs/delivery.md), [Operations and background jobs](docs/operations.md)
- [Connections and secrets](docs/connections.md)
- [Finance](docs/finance.md), [Legal documents](docs/legal-documents.md)
- [Manager module](docs/manager.md), [AI agents (MCP)](docs/mcp.md), [Permissions](docs/permissions.md)
- [Data minimisation and data subjects](docs/privacy.md)
- [sCommerce adapter](docs/scommerce-adapter.md), [Optional transport](docs/transport.md)
- [Development](docs/development.md): running the tests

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
Animated walkthroughs of the main flows are in [Videos](docs/videos.md#architecture-walkthroughs).

```mermaid
%%{init: {"flowchart": {"wrappingWidth": 170}}}%%
flowchart LR
    subgraph site["Evolution CMS site"]
        manager["`**Manager module** connections, deliveries, reviews`"]
        agents["`**AI agents** through eMCP tools (optional)`"]
        cron["`**CMS scheduler** and the afina:deliver worker`"]
        shop["`**sCommerce shop** orders, customers, SKUs (optional)`"]
    end

    subgraph providers["Payment providers"]
        kofi["`**aFinaKoFi** Ko-fi support, memberships, shop orders`"]
        bmc["`**aFinaBuymeacoffee** Buy Me a Coffee support and memberships`"]
        stripe["`**aFinaStripe** card and SEPA Direct Debit payments, refunds, subscriptions`"]
        paypal["`**aFinaPayPal** PayPal Checkout orders, captures and refunds`"]
    end

    subgraph kernel["aFina kernel"]
        subgraph surfaces["Surfaces"]
            admin["Admin operations"]
            mcp["MCP tools"]
            console["Console commands"]
        end

        subgraph governance["Governance"]
            security["Permissions and secret masking"]
            privacy["Minimisation, data subjects, retention"]
            reviews["Reviews and digest"]
        end

        subgraph intake["Intake"]
            facts["Facts: canonical, deduplicated"]
            webhooks["Webhooks: verified receipts"]
            connectors["Connectors"]
            commerce["Commerce and sCommerce adapter: order snapshots"]
        end

        subgraph finance["Finance layer"]
            refunds["Refunds"]
            subs["Subscriptions"]
            payments["Payments and captures"]
            receipts["Provider webhooks: verified receipts"]
            internal["Internal payments"]
        end

        subgraph core["Durable core"]
            delivery["Delivery: consumers, leases, parking"]
            jobs["Jobs: task queue"]
            events["Events and outbox"]
            operations["Operations: idempotent remote calls, recovery"]
        end

        subgraph state["State"]
            refs["References and mappings"]
            documents["Legal documents"]
            connections["Connections: secrets, OAuth"]
            checkpoints["Checkpoints"]
        end

        transport["Optional hosted transport"]
    end

    subgraph books["Invoicing and accounting"]
        fakturoid["`**aFinaFakturoid** Czech invoices, proformas, tax documents in Fakturoid`"]
        efaktura["`**aFinaEfaktura** Slovak Peppol e-invoices via efaktura.sk`"]
        zoho["`**aZoho** Zoho Books accounting (early development)`"]
        dolibarr["`**aDolibarr** paid orders as Dolibarr sales orders`"]
    end
    subgraph addons["Shop add-ons"]
        subscriptions["`**aFinaSubscriptions** memberships and recurring plans`"]
        voucher["`**aVoucher** gift cards and promo codes`"]
        paywall["`**aPaywall** paid access to content and digital products`"]
    end

    manager --> admin
    agents --> mcp
    cron --> console
    shop <--> commerce
    kofi --> connectors
    bmc --> connectors
    stripe <--> finance
    paypal <--> finance
    commerce --> finance

    surfaces --> governance
    connectors --> webhooks --> facts
    intake <--> core
    finance --> core
    governance <--> core
    surfaces --> core
    finance --> state
    intake --> state
    surfaces --> state

    core <--> state
    core <--> transport
    core --> books
    books <--> state
    core --> paywall
    finance <--> subscriptions
    finance <--> voucher
```

An arrow from A to B means that A sends B requests or data at runtime; a two-way arrow means both do.
