# Videos

Clips recorded on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand: a shop with sCommerce, aFina and a local Stripe mock; no real money moves. Click a clip for the MP4. The full set is in [elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/evo-shop-demo).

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

`afina.payments`: captured payments, no customer data.

[![Payments of an order (MCP)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/29-mcp-payments-by-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/29-mcp-payments-by-order.mp4)
