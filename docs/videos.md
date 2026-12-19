# Videos

Clips recorded on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand: a shop with sCommerce, aFina and a local Stripe mock; no real money moves. Click a clip for the MP4. The full set is in [elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/evo-shop-demo). Clips of the agent tools were recorded before the tools were renamed and show their former names.

## Payment methods at checkout

Card and SEPA Direct Debit come from aFina, in the order the admin set.

[![Payment methods at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.mp4)

## Card payment

The signed webhook reaches aFina, the worker books it and the order turns paid.

[![Card payment](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.mp4)

## SEPA Direct Debit

The debit is processing until the bank confirms it; then the order is paid.

[![SEPA Direct Debit](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/04-sepa-debit.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/04-sepa-debit.mp4)

## The order's payments ledger

One captured row, recorded by aFina from the signed webhook.

[![The order's payments ledger](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/11-order-payments-ledger.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/11-order-payments-ledger.mp4)

## Two payments, one order

A gift card and a card, two ledger rows, balance due 0.00.

[![Two payments, one order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.mp4)

## Overview

Workers running, queue empty, nothing failed.

[![Overview](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/15-afina-overview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/15-afina-overview.mp4)

## Connections without secrets

Credentials present, never shown.

[![Connections without secrets](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/16-afina-connections.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/16-afina-connections.mp4)

## A failed delivery with a remedy

Orders that cannot be exported because a product has no mapping.

[![A failed delivery with a remedy](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/17-afina-failed-deliveries.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/17-afina-failed-deliveries.mp4)

## Retry with a reason

A dead delivery is queued again, recorded with the reason.

[![Retry with a reason](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/18-afina-retry-delivery.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/18-afina-retry-delivery.mp4)

## Close without delivery

The irreversible way out asks for a reason and a confirmation.

[![Close without delivery](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/19-afina-close-without-delivery.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/19-afina-close-without-delivery.mp4)

## A mapping fixes the export

Saving the missing mapping lets the waiting orders through.

[![A mapping fixes the export](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/20-afina-mapping-fix.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/20-afina-mapping-fix.mp4)

## Payments of an order

Provider facts per payment; no customer data.

[![Payments of an order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/21-afina-payments-by-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/21-afina-payments-by-order.mp4)

## Consumers

One per connected service; a lane pauses itself when a service is down.

[![Consumers](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/22-afina-consumers.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/22-afina-consumers.mp4)

## The shop manager

The same module with a narrower role.

[![The shop manager](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/23-shop-manager-repairs.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/23-shop-manager-repairs.mp4)

## Role permissions

View and manage are separate from refunds and captures.

[![Role permissions](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/24-role-permissions.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/24-role-permissions.mp4)

## The stack's tools for AI agents

The manager's token lists the tools of the module.

[![The stack's tools for AI agents](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/26-mcp-tools-list.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/26-mcp-tools-list.mp4)

## Shop health

`afina.health`: workers running, queue empty, nothing dead.

[![Shop health](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/27-mcp-health.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/27-mcp-health.mp4)

## Payments of an order (MCP)

`afina.payment.list`: captured payments, no customer data.

[![Payments of an order (MCP)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/29-mcp-payments-by-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/29-mcp-payments-by-order.mp4)

## Switch a payment method off

Switched off, the checkout no longer offers it; the method is not deleted.

[![Switch a payment method off](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/13-disable-payment-method.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/13-disable-payment-method.mp4)

## Rename a payment method

Title and brand text change in the shop.

[![Rename a payment method](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/14-rename-payment-method.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/14-rename-payment-method.mp4)

## Site without sCommerce

The module answers with `ORDER_SOURCE_MISSING` and the remedy.

[![Site without sCommerce](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/25-no-scommerce.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/25-no-scommerce.mp4)

## An order in the ERP (MCP)

`adolibarr.order`: an exported order and its ERP document.

[![An order in the ERP (MCP)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/28-mcp-order-in-erp.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/28-mcp-order-in-erp.mp4)

## Payment methods (MCP)

`afina.scommerce.payment_method.list`: added methods and their availability.

[![Payment methods (MCP)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/30-mcp-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/30-mcp-payment-methods.mp4)

## A manager token cannot write

A write tool answers HTTP 403 `scope_denied`.

[![A manager token cannot write](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/32-mcp-manager-write-denied.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/32-mcp-manager-write-denied.mp4)

## History pause by an agent

An agent pauses the history lane; resumed after the clip.

[![History pause by an agent](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/33-mcp-history-pause.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/33-mcp-history-pause.mp4)

## No secrets in agent answers

`has_credentials: true`, never a key.

[![No secrets in agent answers](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/35-mcp-no-secrets.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/35-mcp-no-secrets.mp4)

## The destructive gate

Irreversible tools need `mcp:destructive`, `confirm` and `expected_revision`.

[![The destructive gate](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/36-mcp-destructive-gate.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/36-mcp-destructive-gate.mp4)

## An agent finds an unmapped product

`adolibarr.unmapped` lists what blocks the export.

[![An agent finds an unmapped product](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/40-mcp-diagnose-unmapped.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/40-mcp-diagnose-unmapped.mp4)

## An agent saves a mapping

The ref is refused with a suggestion, then the id is saved.

[![An agent saves a mapping](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/41-mcp-agent-saves-mapping.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/41-mcp-agent-saves-mapping.mp4)

## ERP outage: export paused

The export waits while the ERP is stopped; the wait is cut from the clip.

[![ERP outage: export paused](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/42-dolibarr-outage-paused.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/42-dolibarr-outage-paused.mp4)

## ERP outage: the agent's view

`state: paused` for the order during the outage.

[![ERP outage: the agent's view](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/43-mcp-order-paused.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/43-mcp-order-paused.mp4)

## ERP back: exported once

One sales order after the ERP returns.

[![ERP back: exported once](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/44-dolibarr-back-exported-once.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/44-dolibarr-back-exported-once.mp4)

## Architecture walkthroughs

Animated from the [architecture diagram](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/architecture.svg), not recorded on a stand. The SVG and the clips are in [elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/aFina).

### Tour

Each area in turn, from the payment providers to the packages that receive events.

[![Tour](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/01-overview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/01-overview.mp4)

### Card or PayPal payment to accounting

Checkout, an idempotent payment request, the signed webhook kept as a verified receipt, the PaymentCaptured event, delivery to invoicing and ERP packages, and the issued document in the register.

[![Card or PayPal payment to accounting](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/02-card-payment-to-accounting.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/02-card-payment-to-accounting.mp4)

### Ko-fi and Buy Me a Coffee webhooks

Connector, verified receipt, one deduplicated fact, references and the event.

[![Ko-fi and Buy Me a Coffee webhooks](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/03-support-webhooks.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/03-support-webhooks.mp4)

### Reliable delivery

A failing service is retried with backoff or parked, an unknown outcome is recovered, and the idempotency key keeps the retry from being applied twice.

[![Reliable delivery](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/04-reliable-delivery.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/04-reliable-delivery.mp4)

### Operators and AI agents

The manager, eMCP agents and the scheduler act through the same operations, under permissions, secret masking, confirmations and data minimisation.

[![Operators and AI agents](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/05-operators-and-agents.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aFina/05-operators-and-agents.mp4)
