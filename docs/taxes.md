# Taxes

One percentage per line cannot tell an exempt supply from a reverse charge, GST from the provincial tax beside it, or
a tax the customer withholds. `Tax\TaxComponent` holds each tax by itself. Order lines, order totals and document
totals can carry a list of them, next to the single rate, code and amount they had before. See [Passing on
taxes](integration/accounting-erp.md#passing-on-taxes) for the calls.

aFina decides no tax treatment and fills in no tax. The shop or the issuing system states the components; aFina keeps
them, adds them up and gives connectors exact arithmetic to check and spread what was stated.

## A tax component

| Member | Meaning | Unknown |
| --- | --- | --- |
| `category` | `standard` (taxed at the rate, reduced rates included), `zero_rated`, `exempt`, `reverse_charge`, `intra_community`, `export`, `out_of_scope`, `withholding`, `other` ([where they come from](legal-basis.md)) | `unknown` |
| `direction` | `added` to the price, or `withheld` by the customer | `unknown` |
| `jurisdiction` | country or subdivision (ISO 3166), such as `CA` or `CA-BC` | `null` |
| `basis` | what this tax is calculated on; for a tax on a tax it includes the other one | `null` |
| `rate` | percent as a decimal string, or `none` for a tax without a percentage | `null` |
| `amount` | the tax as the source rounded it | `null` |
| `included` | whether the price already contains it | `null` |
| `exemption` | `code`, printed `reason` and `evidence`, a reference to where the proof is kept | `null` |
| `source_code` | the source's own code of the tax | `null` |

- **Unknown is never zero.** A missing fact stays unknown, and so does every sum that needs it. A list that is absent
  means that nobody told; an empty list means that no tax applies.
- **The jurisdiction is never guessed**, from the currency least of all. CAD does not say which province.
- **Contradictions are refused:** a reverse charge with an amount, a withheld tax inside the price, two currencies.
- **Amounts are signed.** A discount or a correction inside an order or document is negative. A credit note is told by
  its kind and keeps the signs it prints.

## Amounts kept apart

`TaxTotals::of()` takes a price and its components and gives five amounts, each `null` when it depends on an unknown:

| Amount | Meaning |
| --- | --- |
| `net` | the price without the added taxes |
| `taxes` | the added taxes, whether or not the price contained them |
| `gross` | `net` and `taxes` together |
| `withheld` | what the customer keeps back |
| `payable` | `gross` less `withheld` |

The taxable base belongs to each tax (`basis`): two taxes on one line both have it, so bases of different taxes are
not added together. `TaxTotals::merge()` sums the lists of all lines per tax. Only components alike in everything but
the amounts are summed, so two taxes at 0 % with different treatments stay two. The signed originals are not touched.

Components are summed only when the source said which tax they are: category, direction, jurisdiction, rate, inclusion
and source code are all known (`TaxComponent::identified()`). With one of them unknown, two taxes can look alike, such
as a county's and a city's at the same rate. Each then stays an entry of its own, so the result can list several
look-alikes. A shop that wants one sum per tax gives its tax codes and jurisdictions. A missing exemption does not
prevent a sum: the source code tells the treatments apart.

## Rounding

`Tax\TaxMath` works on minor units (JPY 0, EUR 2, KWD 3 decimals) without floats. Halves round away from zero, so a
correction mirrors what it corrects.

- **By line** (`TaxMath::LINE`): every line's tax is rounded and the document's tax is their sum.
- **By document** (`TaxMath::DOCUMENT`): the tax is rounded once from the summed bases. `allocate()` spreads it over
  the lines in proportion to their bases: shares are rounded down, and the minor units left go to the largest
  remainders, the earlier line first. The shares always add up to the whole.
- `difference()` tells by how much a stated amount differs from its basis and rate.
- `split()` takes the taxes out of a price that contains them, also a tax on a tax. The net is rounded once and the
  taxes share the rest, so nothing is lost.

`tax_rounding` (`line` or `document`) says how the source rounds, when the source says so.

## What a connector cannot pass on

A connector declares with `Tax\TaxSupport` which categories, jurisdictions and combinations it maps, and names the
manual route for the rest. `map()` then gives each component a target or a gap; none is merged, dropped or sent as
zero. A gap has a code for the delivery error:

| Code | Meaning |
| --- | --- |
| `TAX_FACT_UNKNOWN` | a fact the connector needs is unknown |
| `TAX_CATEGORY_UNSUPPORTED` | the category is not supported |
| `TAX_DIRECTION_UNSUPPORTED` | withheld taxes are not supported |
| `TAX_JURISDICTION_UNSUPPORTED` | the jurisdiction is not supported |
| `TAX_STACKED_UNSUPPORTED` | the line has more taxes than the target takes |
| `TAX_INCLUSION_MIXED` | one tax is in the price, another on top of it |
| `TAX_UNMAPPED` | supported, but no mapping names its counterpart |

The declaration describes the connector. It does not say what a law requires.

## Data recorded before

The new members are in a payload only when the source gave them. Orders and documents without them keep their payload,
fingerprint and content hash, and connectors that do not read them work as before. No component is made up from the
single rate. An order publishes one `OrderUpdated` when components first appear in it.

An issued document stays as it was recorded. A package that begins to send the tax detail, or ceases to, can repeat
the report of an older document: the rest must be the same, and the recorded detail is neither added nor removed. `DocumentResult::$document` shows what is recorded.

## Personal data

Write no buyer name or id into an exemption: an order carries it to every consumer that may read the order's lines
or totals. On documents, `reason` and `evidence` are shown only with
`afina_documents_view`; lists for others and for agents name them under `hidden`. They stay with the document after an
erasure, as the rest of its totals does.
