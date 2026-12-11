# Architecture

How the kernel is built and how the public aFina packages plug into it. The packages are installed separately; aFina
runs without any of them. The drawn version of this diagram is
[architecture.svg](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/architecture.svg); animated walkthroughs of the main flows are in
[Videos](videos.md#architecture-walkthroughs).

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
