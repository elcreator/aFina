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

## LB-EU-INVOICE-ADDRESS

- **Act:** Council Directive 2006/112/EC (VAT Directive), Article 226, point (5); consolidated version of 1 January 2024.
- **Quote:** among the details required on invoices: "the full name and address of the taxable person and of the
  customer".
- **What aFina does with it:** an order needs the country, street, city and postal code of the payer before a payment
  is opened and before a document is issued. Asking them for every order, also where an invoice is not required or a
  simplified one is enough (Article 226b), is a choice of aFina and stricter than the Directive. Each member state has
  its own act; the packages that issue documents name theirs.
- **Source:** <http://publications.europa.eu/resource/celex/02006L0112-20240101>, read 2026-12-19.

## LB-EU-CUSTOMER-LOCATION

For telecommunications, broadcasting and electronically supplied services sold to a non-taxable person, VAT is due where
that person is established, has a permanent address or usually resides (Directive 2006/112/EC, Article 58(1)).

- **Act:** Council Implementing Regulation (EU) No 282/2011, Articles 24b and 24f, consolidated version of 1 July 2022.
  Implementing Regulation (EU) 2025/518, Article 1, points (5) and (7), changes only their introductory wording (streamed
  activities are added).
- **Two items of evidence.** Article 24b, point (d): outside the cases of a fixed land line, a SIM card, a decoder and
  Article 24a, the customer's place is the one "identified as such by the supplier on the basis of two items of
  non-contradictory evidence as listed in Article 24f".
- **What counts.** Article 24f: "(a) the billing address of the customer; (b) the internet Protocol (IP) address of the
  device used by the customer or any method of geolocation; (c) bank details such as the location of the bank account used
  for payment or the billing address of the customer held by that bank; (d) the Mobile Country Code (MCC) of the
  International Mobile Subscriber Identity (IMSI) stored on the Subscriber Identity Module (SIM) card used by the
  customer; (e) the location of the customer's fixed land line through which the service is supplied to him; (f) other
  commercially relevant information."
- **One item for small sellers.** Article 24b, second paragraph (added by Implementing Regulation (EU) 2017/2459): while
  such supplies from one member state do not exceed EUR 100 000 without VAT in the current and the preceding calendar
  year, one item is enough, "provided by a person involved in the supply of the services other than the supplier or the
  customer", from points (a) to (e) of Article 24f. Whether a payment
  provider's answer about the card or account is such an item is `unverified`: ask your accountant.
- **What it means for a shop:** the billing address that aFina requires is one item. A shop that sells digital services
  to consumers in other member states needs a second one, or one from a third party under the threshold. aFina does not
  collect, compare or store it, so keep it elsewhere, for example in the payment provider's records.
- **Sources:** <http://publications.europa.eu/resource/celex/02011R0282-20220701>,
  <http://publications.europa.eu/resource/celex/32017R2459>,
  <http://publications.europa.eu/resource/celex/32025R0518>, read 2026-12-19.

## LB-EU-OSS-RECORDS

- **Act:** Council Implementing Regulation (EU) No 282/2011, Article 63c(1), point (k), consolidated version of
  1 July 2022; for sellers in the one-stop shop schemes of Articles 369 and 369k of Directive 2006/112/EC.
- **Quote:** the records contain "in respect of services, the information used to determine the place where the customer
  is established or has his permanent address or usually resides".
- **What it means for a shop:** the evidence itself is kept, not only the country. aFina keeps no such record.
- **Source:** <http://publications.europa.eu/resource/celex/02011R0282-20220701>, read 2026-12-19.
