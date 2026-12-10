# Changelog

## Unreleased

- Order snapshot: optional line `gtin`, `totals.discount_net` and `shipping_method` `{code, name, tax_code}`; the
  discount semantics are part of the contract. Fingerprints stored before are still matched.
- `Commerce\OrderSources`: the order sources of the site; mapping save refuses an unknown `source`.
