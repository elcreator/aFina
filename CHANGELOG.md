# Changelog

## Unreleased

- Order snapshot: optional line `gtin`, `totals.discount_net` and `shipping_method` `{code, name, tax_code}`; the
  discount semantics are part of the contract. Orders without the new fields stay unchanged for consumers; an order
  whose source fills any of them publishes one `OrderUpdated` after upgrading.
- `Commerce\OrderSources`: the order sources of the site; mapping save refuses an unknown `source`.
