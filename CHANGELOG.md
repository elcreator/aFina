# Changelog

## Unreleased

- Delivery: `ContextAwareSubscriberInterface::handleInContext()` hands a subscriber its `DeliveryContext` (attempts,
  waits, first wait, park start); existing subscribers are called as before.
- Delivery: `DeliveryOutcome::park(..., wakeAt: ...)` runs a parked delivery again at a given time instead of the
  safety recheck.
- Delivery: `DeliveryOutcome::park(..., release: ParkRelease::when(...))` ends a park as done once the awaited
  subject reaches a final state, such as an order status; new column `afina_deliveries.park_release`.
- OAuth: `GrantVetoingConnectionSource::acceptGrant()` lets a package refuse a new grant before it is stored; the
  old grant stays and the connect ends with `grant_refused`.
- Connections: a schema with `deferredAccount: true` creates connections without an account key under a provisional
  one, which the provider's package binds once with `ConnectionManager::bindAccountKey()`; rows recorded under the
  provisional key move with it. New column `afina_connections.account_key_bound_at`; existing connections count as
  bound.
- Manager: `Manager\PackageTabs` lets other packages add tabs (key, permission, render callback) to the aFina module;
  the built-in tabs stay as they are.
- Order snapshot: optional line `gtin`, `totals.discount_net` and `shipping_method` `{code, name, tax_code}`; the
  discount semantics are part of the contract. Orders without the new fields stay unchanged for consumers; an order
  whose source fills any of them publishes one `OrderUpdated` after upgrading.

### Upgrade notes

- `OrderUpdated` wave: after upgrading, every existing order whose snapshot now carries one of the new fields (line
  `gtin`, `totals.discount_net`, `shipping_method`) publishes exactly one `OrderUpdated` the next time it is mapped
  (its next save or re-ingest). In practice that is nearly every sCommerce order, since `shipping_method` is filled
  from the delivery method. The upgrade itself publishes nothing. Subscribers must already treat `OrderUpdated`
  idempotently; make sure yours do before upgrading.
- `Commerce\OrderSources`: the order sources of the site; mapping save refuses an unknown `source`.
