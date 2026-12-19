# Legal basis

Values in aFina that follow a law or an official code list, so that a change there can be traced to every place that
depends on it: search for the entry ID. aFina applies no tax rule. Which treatment a sale has is decided by the shop,
the issuing system or an accountant.

**unverified** marks an entry, or a part of one, that was not checked against the official text. No article is given
for it rather than a guessed one.

## LB-SK-VAT-76: retention of invoices in Slovakia

- **Jurisdiction:** SK
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 76 ods. 1 písm. a)
- **Quote:** "po dobu desiatich rokov nasledujúcich po roku, ktorého sa týkajú"
- **Summary:** a VAT payer keeps copies of the invoices it issued, and the invoices it received, for ten years
  following the year they relate to. Invoices for capital assets (písm. b) and customs documents (písm. c) have periods
  of their own, which aFina does not handle.
- **Version relied on:** text in force on 2026-01-01
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **unverified:** § 85o(15), which the setting also names, and the accounting act's own retention periods.
- **Used in:** `documents.retention` `SK` in `config/aFina.php`; `KernelCapabilities`. aFina counts from the year of the
  legal issue date. An invoice issued in the year before the one it relates to needs a year more.

## LB-CZ-VAT-35: retention of tax documents in the Czech Republic

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 35 odst. 2
- **Quote:** "Daňové doklady se uchovávají po dobu 10 let od konce zdaňovacího období, ve kterém se plnění uskutečnilo."
- **Summary:** tax documents are kept for 10 years from the end of the tax period in which the supply took place.
- **Version relied on:** consolidated text as published on the day of the check
- **Checked:** 2026-12-19
- **Source:** https://www.zakonyprolidi.cz/cs/2004-235
- **unverified:** the accounting act's own retention periods.
- **Used in:** `documents.retention` `CZ` in `config/aFina.php`; `KernelCapabilities`. aFina counts from the end of the
  year of the legal issue date, which is later than the law's period unless the supply took place in a later year.

## LB-EU-TAX-CATEGORY: categories of a tax component

- **Jurisdiction:** the names follow the VAT categories of European e-invoices. They are used for other taxes by
  meaning only.
- **Source:** "Duty or tax or fee category code (Subset of UNCL5305)", D.16B, Peppol BIS Billing 3.0, May 2026
  release: https://docs.peppol.eu/poacc/billing/3.0/codelist/UNCL5305/
- **Checked:** 2026-12-19, the code list only.
- **Summary:**

  | Category | Code | Name in the list |
  | --- | --- | --- |
  | `standard` | `S` | Standard rate |
  | `zero_rated` | `Z` | Zero rated goods |
  | `exempt` | `E` | Exempt from Tax |
  | `reverse_charge` | `AE` | Vat Reverse Charge |
  | `intra_community` | `K` | VAT exempt for EEA intra-community supply of goods and services |
  | `export` | `G` | Free export item, VAT not charged |
  | `out_of_scope` | `O` | Services outside scope of tax |

  The list's `L` (IGIC), `M` (IPSI) and `B` (transferred VAT, Italy) have no category of their own. A source keeps
  them in `source_code`, with `standard` and the jurisdiction for `L` and `M`.
- **unverified:** the conditions under which the law gives a sale one of these treatments (Council Directive
  2006/112/EC and the national acts), and that `standard` covers reduced rates.
- **Used in:** `Tax\TaxComponent::CATEGORIES`.

## LB-TAX-WITHHOLDING: taxes the customer withholds

- **Jurisdiction:** any; the category names no act.
- **Summary:** `withholding` is a tax the customer keeps back from the payment and pays to the authority. Rates,
  thresholds and who must withhold are not in aFina.
- **unverified:** no act was read.
- **Used in:** `Tax\TaxComponent::WITHHOLDING`, `Tax\TaxTotals`.
