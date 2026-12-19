# Legal basis

Rules of aFina that follow from a law, with the source text. This is not legal advice: aFina decides no VAT and no place
of supply, and an accountant confirms what applies to your shop.

| Id | Where aFina uses it |
| --- | --- |
| LB-EU-INVOICE-ADDRESS | [The address every order needs](scommerce-adapter.md#the-address-every-order-needs), `Addresses\AddressCheck` |
| LB-EU-CUSTOMER-LOCATION | nothing yet: aFina has the billing address, one item of evidence, and collects no other |
| LB-EU-OSS-RECORDS | nothing yet |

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
