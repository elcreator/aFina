# Legal basis

Values in aFina that follow a law or an official code list, so that a change there can be traced to every place that
depends on it: search for the entry ID. aFina applies no tax rule. Which treatment a sale has is decided by the shop,
the issuing system or an accountant.

**unverified** marks an entry, or a part of one, that was not checked against the official text. No article is given
for it rather than a guessed one.

The guidance names who publishes each source. The Slovak acts are read in Slov-Lex, the legal portal of the Ministry of
Justice of the Slovak Republic, and the Czech acts in e-Sbírka, the legal portal of the Ministry of the Interior of the
Czech Republic (`authority` in `KernelRequirements`). The authority publishes the text; it is not the legislator. **unverified:** the
operators of the two portals are named from general knowledge, not from an official page read on a day: both portals
are scripts that show no imprint without a browser.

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
- **E-invoices:** § 85o ods. 14 in the text in force on 2027-01-01
  (https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html): "Platiteľ je povinný uchovávať elektronickú
  faktúru po dobu desiatich rokov od skončenia kalendárneho roka, ktorého sa elektronická faktúra týka." Documents
  recorded before this correction keep § 85o(15) as their basis, the number this rule had before it was renumbered.
- **unverified:** the accounting act's own retention periods.
- **Used in:** `documents.retention` `SK` in `config/aFina.php`; `KernelCapabilities`. aFina counts from the
  year of the supply or the tax point, whichever is later, else of the payment the document records, else of its issue
  date. A service period the document states moves the end later when it ends in a later year. A credit note counts from
  its year of issue when that is later.
- **unverified:** that the year an invoice relates to is the year of its supply, tax point or service period, and that a
  credit note relates to the year it was issued in, are aFina's reading. § 76 does not define the year.

## LB-CZ-VAT-35: retention of tax documents in the Czech Republic

- **Jurisdiction:** CZ
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 35 odst. 2
- **Quote:** "Daňové doklady se uchovávají po dobu 10 let od konce zdaňovacího období, ve kterém se plnění uskutečnilo."
- **Summary:** tax documents are kept for 10 years from the end of the tax period in which the supply took place.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://e-sbirka.gov.cz/sb/2004/235/2026-01-01
- **unverified:** the accounting act's own retention periods.
- **Used in:** `documents.retention` `CZ` in `config/aFina.php`; `KernelCapabilities`. aFina counts from the end of the
  year of the supply or the tax point, whichever is later, as for [Slovakia](#lb-sk-vat-76-retention-of-invoices-in-slovakia).
  The end of the year is never before the end of the tax period in it.

## LB-SK-VAT-72: who makes out an invoice in Slovakia

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 72 ods. 1 písm. a)
- **Quote:** "Platiteľ je povinný vyhotoviť faktúru podľa tohto zákona pri a) dodaní tovaru alebo služby s miestom dodania v
  tuzemsku inej zdaniteľnej osobe alebo právnickej osobe, ktorá nie je zdaniteľnou osobou"
- **Summary:** domestic supplies to businesses and to legal persons. The guidance uses no other letter of ods. 1.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same. The text from 2030-07-01 adds
  that some recipients may get the invoice in another form
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-SK-VAT-73-1A: period of an invoice in Slovakia until 2030-06-30

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 73 ods. 1 písm. a)
- **Quote:** "Faktúra podľa § 72 musí byť vyhotovená do 15 dní a) odo dňa dodania tovaru alebo služby, ak odsek 2 neustanovuje
  inak"
- **Summary:** 15 days from the day of supply. Ods. 2 is about sellers who still wait for their VAT number. § 85o ods. 1 keeps § 73
  in the text in force until 2030-06-30 for 2027-01-01 to 2030-06-30.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-SK-VAT-73-1A-2030: period of an invoice in Slovakia from 2030-07-01

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 73 ods. 1 písm. a)
- **Quote:** "Faktúra podľa § 72 musí byť vyhotovená do desiatich dní a) odo dňa dodania tovaru alebo služby, ak odsek 2
  neustanovuje inak"
- **Summary:** ten days from the day of supply.
- **Version relied on:** text in force on 2030-07-01, as published on 2026-12-19
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20300701.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-SK-VAT-85O-6: period of a mandatory e-invoice, 2027-01-01 to 2030-06-30

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 85o ods. 6 písm. a) and c)
- **Quote:** "Platiteľ podľa odseku 2 je povinný vyhotoviť elektronickú faktúru do pätnástich dní a) odo dňa dodania tovaru
  alebo služby podľa odseku 2, … c) od konca kalendárneho mesiaca, v ktorom nastala skutočnosť rozhodná pre vykonanie
  opravy základu dane podľa § 25 ods. 1."
- **Summary:** 15 days from the day of supply; for a correction 15 days from the end of the month of the event that decides it.
  Ods. 2 and 3 name the sales, ods. 1 the days of the regime.
- **Earlier invoices:** ods. 22 lets a document that changes an invoice for a supply until 2026-12-31 follow the
  conditions of the original. Ods. 23, read in the text from 2030-07-01, does so for supplies until 2030-06-30, with
  exceptions. The guidance names both as limits.
- **Version relied on:** text in force on 2027-01-01
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20270101.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-SK-VAT-25-1: when the tax base is corrected in Slovakia

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 25 ods. 1
- **Quote:** "Základ dane pri dodaní tovaru alebo služby … sa opraví a) pri úplnom alebo čiastočnom zrušení dodávky tovaru alebo
  služby a pri úplnom alebo čiastočnom vrátení dodávky tovaru, b) pri znížení ceny tovaru alebo služby po vzniku daňovej
  povinnosti, c) pri zvýšení ceny tovaru alebo služby."
- **Summary:** cancelled supplies, returned goods and changed prices. Which event decides when an order is refunded is a question
  for an adviser.
- **Version relied on:** text in force on 2026-01-01; the texts from 2027-01-01 and 2030-07-01 read the same
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-SK-VAT-73-1E: period of a corrective invoice in Slovakia until 2030-06-30

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 73 ods. 1 písm. e)
- **Quote:** "Faktúra podľa § 72 musí byť vyhotovená do 15 dní … e) od konca kalendárneho mesiaca, v ktorom nastala skutočnosť
  rozhodná pre vykonanie opravy základu dane podľa § 25 ods. 1."
- **Summary:** 15 days from the end of the month of the event that decides the correction.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-SK-VAT-73-1E-2030: period of a corrective invoice in Slovakia from 2030-07-01

- **Jurisdiction:** SK, VAT payer
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 73 ods. 1 písm. e)
- **Quote:** "Faktúra podľa § 72 musí byť vyhotovená do desiatich dní … e) odo dňa, v ktorom nastala skutočnosť rozhodná pre
  vykonanie opravy základu dane podľa § 25 ods. 1"
- **Summary:** ten days from the day of the event itself, no longer from the end of its month.
- **Version relied on:** text in force on 2030-07-01, as published on 2026-12-19
- **Checked:** 2026-12-19
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20300701.print.html
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-CZ-VAT-28-1: who makes out a tax document in the Czech Republic

- **Jurisdiction:** CZ, VAT payer
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 28 odst. 1 písm. a)
- **Quote:** "Plátce je povinen vystavit daňový doklad v případě a) dodání zboží nebo poskytnutí služby osobě povinné k dani nebo
  právnické osobě nepovinné k dani, s výjimkou plnění osvobozených od daně bez nároku na odpočet daně"
- **Summary:** supplies to businesses and to legal persons. The guidance uses no other letter of odst. 1.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://e-sbirka.gov.cz/sb/2004/235/2026-01-01
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-CZ-VAT-28-8: period of a tax document in the Czech Republic

- **Jurisdiction:** CZ, VAT payer
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 28 odst. 8
- **Quote:** "Daňový doklad musí být vystaven do 15 dnů ode dne, kdy vznikla povinnost přiznat daň, nebo přiznat plnění."
- **Summary:** 15 days from the day the duty to declare arose; LB-CZ-VAT-21 says which day that is.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://e-sbirka.gov.cz/sb/2004/235/2026-01-01
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-CZ-VAT-21: day of the taxable supply in the Czech Republic

- **Jurisdiction:** CZ, VAT payer
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 20a odst. 1, § 21 odst. 1 písm. a) and odst. 3
- **Quote:** § 20a odst. 1: "Povinnost přiznat daň při dodání zboží nebo poskytnutí služby vzniká ke dni uskutečnění zdanitelného
  plnění."; § 21 for goods: "dnem dodání tohoto zboží"; for a service: "dnem jejího poskytnutí nebo dnem vystavení
  daňového dokladu s výjimkou splátkového nebo platebního kalendáře nebo dokladu na přijatou úplatu, a to tím dnem, který
  nastane dříve."
- **Summary:** the day of delivery, or for a service the earlier of the two days. A payment received before the supply has a day of
  its own (§ 20a odst. 2), which the guidance leaves out.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://e-sbirka.gov.cz/sb/2004/235/2026-01-01
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-CZ-VAT-42: when the tax base is corrected in the Czech Republic

- **Jurisdiction:** CZ, VAT payer
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 42 odst. 1 písm. a)
- **Quote:** "Plátce opraví základ daně, pokud a) ode dne uskutečnění zdanitelného plnění nastala skutečnost, na základě které
  dojde ke změně základu daně"
- **Summary:** a fact after the supply that changes the tax base. Which fact that is when an order is refunded is a question for an
  adviser.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://e-sbirka.gov.cz/sb/2004/235/2026-01-01
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

## LB-CZ-VAT-42-5: period of a corrective tax document in the Czech Republic

- **Jurisdiction:** CZ, VAT payer
- **Act:** Zákon č. 235/2004 Sb., o dani z přidané hodnoty, § 42 odst. 3 písm. a), odst. 4 and odst. 5
- **Quote:** odst. 3: "dnem, kdy nastaly skutečnosti rozhodné pro provedení opravy základu daně"; odst. 5: "Plátce je povinen
  vystavit opravný daňový doklad a vynaložit úsilí, které po něm lze rozumně požadovat, k tomu, aby se tento daňový
  doklad dostal do dispozice příjemce plnění do 15 dnů ode dne uvedeného v odstavci 3."
- **Summary:** 15 days from the day of those facts, for the document and for the effort to deliver it. Odst. 4 písm. b): the
  correction is made in the VAT records where no tax document had to be issued or the recipient is not known well enough.
- **Version relied on:** text in force on 2026-01-01; the text from 2027-01-01 reads the same
- **Checked:** 2026-12-19
- **Source:** https://e-sbirka.gov.cz/sb/2004/235/2026-01-01
- **Used in:** `KernelRequirements`, `KernelGuidance` (see [its versions](guidance.md#what-afina-ships))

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

## LB-VOUCHER-SPV: single-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. b) and § 9a ods. 2
- **Summary:** a single-purpose voucher is one where the place of supply and the tax due are known when it is issued.
  Each transfer of it, the sale included, is the supply itself, so handing over the goods or services for it is not
  taxed again.
- **EU basis:** Council Directive 2006/112/EC as amended by Council Directive (EU) 2016/1065. **unverified:** the
  articles of the directive.
- **Version relied on:** text in force on 2026-01-01
- **Checked:** **unverified** for aFina. The summary follows the entry of the same id in aVoucher's legal basis, which
  quotes the act as read on 2026-12-22; aFina did not read the act again.
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `PaymentContract::VOUCHER_TREATMENTS` (`single_purpose`), `Finance\Internal\CaptureTreatment`,
  `Finance\Internal\TreatmentDecisions` (a choice offered to a person);
  [Payment events](payment-events.md#treatment), what a consumer does with it.

## LB-VOUCHER-MPV: multi-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. c) and § 9a ods. 5
- **Summary:** any voucher other than a single-purpose one. Its transfers before the goods or services are handed over
  are not taxed; the supply is taxed when the voucher is redeemed.
- **EU basis:** as LB-VOUCHER-SPV (**unverified**).
- **Version relied on:** text in force on 2026-01-01
- **Checked:** **unverified** for aFina, as LB-VOUCHER-SPV.
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Used in:** `PaymentContract::VOUCHER_TREATMENTS` (`multi_purpose`), `Finance\Internal\CaptureTreatment`,
  `Finance\Internal\TreatmentDecisions` (a choice offered to a person);
  [Payment events](payment-events.md#treatment).

`promotional`, `customer_credit` and `unknown` follow no law in aFina: they name what happened to the voucher, and
their tax follows the order or the correction they belong to. Other countries' rules are not covered.
