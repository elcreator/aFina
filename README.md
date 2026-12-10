# aFina

The finance integration kernel for [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5.9+. It moves a
shop's money and its records (payments, refunds, invoices and other legal documents, accounting entries) reliably
between the site and payment, invoicing and accounting services, through durable events, connections and
recoverable operations. It is not a general-purpose integration bus: everything it carries relates to finances.

> **Status: early releases (0.1.x).** APIs can still change between minor versions; pin a version.

Integrating a package: [docs/integration.md](docs/integration.md). The `afina_` table prefix belongs to the kernel:
packages name their tables with their own prefix (`bmc_`, `avoucher_`, `adolibarr_`) and never read or write
`afina_*` tables, only through the kernel's services and [read APIs](docs/integration.md#reading-kernel-state).

## Requirements

- PHP 8.3+ with `ext-json`, `ext-mbstring`, `ext-openssl` and `ext-pdo`
- Evolution CMS 3.5.9+

Optional, never required:

- `ext-sodium`: signing for the optional hosted transport. Without it, that capability stays disabled and local
  direct mode keeps working.
- sCommerce (needs PHP 8.4): an optional read adapter loads only when the sCommerce order model exists; see
  "sCommerce adapter". The kernel does not require sCommerce.
- Finance providers: the kernel installs and runs without any of them.

## Installation

aFina is a Composer package that you install into an Evolution CMS core. Its service provider registers itself
through Laravel package discovery. Public defaults live in `config/aFina.php`
and are merged under `cms.settings.aFina`. Credentials never go into configuration files.

### Scheduled tasks

aFina adds these commands to the CMS scheduler, each every minute without overlapping:

| Command | Registered | What it does |
| --- | --- | --- |
| `afina:jobs:drain` | always | runs queued background jobs (see "Background jobs") |
| `afina:scommerce:scan` | with the sCommerce adapter | publishes order changes no other path reported (see "sCommerce adapter") |
| `afina:finance-receipts` | with Finance | settles stored payment webhook receipts that are due (by hand also lists, replays and dismisses quarantined ones, see "Finance") |
| `afina:finance:recover` | with Finance | resolves refunds whose outcome is unknown or pending |

They run only if the server's cron calls the CMS scheduler every minute, for example:

```
* * * * * cd /path/to/site/core && php artisan schedule:run >> /dev/null 2>&1
```

`afina:deliver` is not scheduled: give it its own cron line or keep it running under a supervisor (see "Delivery").

## Documentation

- [Integrating a package](docs/integration.md)
- [Events](docs/events.md): Events and external listeners
- [Payment events and facts](docs/payment-events.md): Payment events, facts and connector webhooks, analytics
- [Delivery](docs/delivery.md): Delivery and parked deliveries
- [Operations and background jobs](docs/operations.md): Operations and background jobs
- [Connections and secrets](docs/connections.md): Creating connections, OAuth, status and throttling, secrets
- [Finance](docs/finance.md): Refunds, recurring payments, receipts quarantine
- [Legal documents](docs/legal-documents.md): Legal documents and deadlines
- [Manager module](docs/manager.md): The manager module
- [AI agents (MCP)](docs/mcp.md): AI agents (MCP)
- [Permissions](docs/permissions.md): Permissions
- [Data minimisation and data subjects](docs/privacy.md): Data minimisation and data subjects
- [sCommerce adapter](docs/scommerce-adapter.md): The sCommerce adapter
- [Optional transport](docs/transport.md): Optional transport
- [Development](docs/development.md): Running the tests

## No guarantees

aFina is a technical integration tool. It does **not** certify or guarantee compliance with any law, regulation or
standard, including tax, accounting, payment-services, data-protection or card-industry rules. Whether a setup
meets the obligations that apply to you is for you and your advisers to decide.

The software is provided without warranty. See [LICENSE](LICENSE) for details.

## License

[GPL-3.0-or-later](LICENSE)
