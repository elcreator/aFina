# One invoicing service per order

A shop may need several invoicing services at once: efaktura.sk for Slovak companies, Fakturoid for Czech and other
Slovak buyers, Zoho Books for the rest of the world. Each of them issues an invoice when an order is paid. aFina decides
which one does it for each order, so a buyer never gets two invoices for one purchase.

- **One invoicing package installed:** nothing to set. It issues for every order that has the buyer's address. Such an
  order waits for you only when the package cannot tell whether [a legal duty](#what-the-rules-decide) applies.
- **Several:** set the rules below. Until then a new order gets an invoice only from a service that has to issue by
  law; every other paid order waits in the **Reviews** tab.

aFina chooses the service, nothing more. It does not calculate VAT, does not decide where a sale is taxed (OSS
included) and does not check whether your choice is right for your country: ask your accountant which service has to
issue for which buyers.

## What the rules decide

Only **who issues**: which of your services makes the invoice. They are your preference, not a legal check.

- They do not decide VAT rates, the place of supply, exemptions, reverse charge or OSS.
- They do not decide whether you have to issue an e-invoice. The payer's country alone does not say it.
- **A legal duty goes first.** A service that has to issue for an order by law gets it, whatever the rules say. When it
  may have to but cannot tell, because the order lacks something, the order waits for you, also when the rules pick
  another service and also when it is your only service. Each package knows its own duties and describes them; aFina
  knows none. Only connected services are asked.

Set up the tax settings and the duties of your shop with your accountant. You stay responsible for correct invoices
issued in time, for reporting and for keeping them.

## Rules

Set them in **Modules > aFina > Invoicing**, separately for live and test orders. The tab shows the services that can
issue, the rules in their order, and warns while several services have no rules: new orders then get no invoice. Add,
change, move and delete rules there; every change needs `afina_manage` and a reason, and the tab keeps who changed
what and when.

Before it saves, aFina refuses a rule with a mistake and asks you to confirm a change that

- leaves buyers without a rule who had one, such as every buyer from CZ: their orders would wait for you;
- makes orders wait that lack a value, such as the domain or the buyer, because a rule now asks for it;
- makes the buyer's address required with every order from now on, as the first live rule does in a shop that ran before
  aFina had this requirement. It cannot be switched off again, so make sure that your checkout asks for the address;
- makes a rule useless, because the rules above it already offer the same orders to the same service;
- cannot be checked for this, because the list has too many rules and values. The tab then says so for the saved rules too.

**Or keep them in the site config file** `core/custom/config/cms/settings/aFina.php`:

```php
'document_issuers' => [
    'rules' => [
        'live' => [
            ['match' => ['country' => 'SK', 'buyer' => 'business'], 'provider' => 'efaktura'],
            ['match' => ['country' => ['SK', 'CZ']], 'provider' => 'fakturoid'],
            ['provider' => 'zoho'],
        ],
    ],
],
```

An environment uses one of the two places, never a mix. As long as nothing was saved in the manager, the config file
counts and the tab shows its rules read-only. *Copy from the config file* takes them over; from then on the file is
not used for that environment, also when you delete every rule in the manager. *Use the config file again* goes back.

The rules are read from the top and the first one that matches the order is used. All conditions of a rule must hold.

| Condition | Values |
| --- | --- |
| `country` | Country of the payer (billing address), or the delivery country when the order has no payer's country. Two-letter codes such as `SK`. |
| `billing_country` | Country of the payer only. An order without one waits for you, also when the delivery country is known; the Invoicing tab warns about these orders. |
| `delivery_country` | Country the goods go to. For an order where nothing is shipped (digital goods, services), the country of the payer. An order with both kinds of goods has the country its shipped part goes to. |
| `buyer` | `business` or `consumer`. Business is an order with a company name, a company id or a VAT id. It is what the order says, not a check. |
| `currency` | Three-letter codes such as `EUR`. |
| `domain` | The site or domain key the shop stores on its orders. |

An order always waits for you when its `country` is not known, also when no rule looks at the country, when only one
service is installed or when a legal duty applies. A country the shop stored as text is known when the text is the name
of exactly one country (`Slovakia`). Any other text (`Congo`, `EU`) is not known, and the delivery country is not used
in its place. The rest of the address is needed too once
[the address rule](scommerce-adapter.md#the-address-every-order-needs) is on; setting live rules, here or in the config file, switches it on. When
the shop does not say whether anything is shipped, the order is not taken for a digital one: a rule on
`delivery_country` then needs a delivery address.

A condition takes one value, a list of values, or `*` for any known value. A rule without `match` matches every order.
The rules after it get only the orders its service never issues for, so this is "efaktura.sk for everyone it accepts,
otherwise Fakturoid":

```php
['provider' => 'efaktura'],
['provider' => 'fakturoid'],
```

A service that issues for anyone belongs at the end: no order gets past its rule without `match`. Naming the same
service again after such a rule is a mistake, because it would refuse the same orders again.

`provider` is the id of the package: `efaktura`, `fakturoid`, `zoho`. The Invoicing tab and `php artisan afina:documents:issuers`
list the ones your site has and every mistake in the rules. **A mistake stops all rules of that environment,** not only the wrong
one: leaving it out would send its orders to another service without a word. Only a legal duty still decides then.

What happens when the chosen service cannot take the order:

- **It never issues for such an order** (efaktura.sk and a buyer it is not meant for): the next matching rule is used.
- **It is down, paused or needs a new login:** the order waits for it. It never goes to another service because of a
  failure.
- **Its connection is missing or disabled, or the package cannot tell:** the order waits for you in Reviews.

### When a change applies

Rules saved in the manager apply at once, and the waiting orders are decided again. After a change of the config file,
or when you connect or disable a service, that takes up to a minute. Restart a long-running `afina:deliver` after a
change of the config file, then run `php artisan afina:documents:issuers --wake`: the old process may have looked at the
waiting orders with the old rules.

A change never touches an order that already has its service.

**Which rules decide an order.** Every version of the rules is kept (see below). An order is decided by the rules in
force when it was placed, also when its invoice is due only later. An order that was asked about once and waits for a
decision is decided by the rules of now: a change of the rules is one of the answers it waits for. The version stays with
the decision of the order.

| Order | Rules |
| --- | --- |
| Has its service | Keeps it, and the version that decided it. Issued documents are never changed or moved. |
| Waits for a decision | The rules of now, when it is asked again. Saving or planning a change wakes it. |
| Placed before a change, not asked about yet | The rules in force when it was placed. When those rules decide nothing for it, it waits, and at its next check (a minute or so) it is decided by the rules of now. |
| Placed on or after the date of a planned change that could not be applied | Waits in Reviews (`ISSUER_RULES_PLAN_OPEN`) until you withdraw the plan or apply the rules you want. |
| Placed before the versions began | The first recorded version, marked as assumed. |

### Preview, plan and take back

A change made at once while a change of the same rules is planned is asked about first: the planned one could then not
be applied on its date. Each change form of the Invoicing tab has **Preview**: it shows the rules before and after, when it applies and what it
affects (orders waiting, orders placed but not asked about yet, orders with a service), and saves nothing. Confirm it
there. If the rules changed since the preview, it is refused and nothing is saved.

**Apply on a later date** plans the change: it applies from the first moment of that date in the time zone you name, such
as `Europe/Bratislava`. It is previewed first. Planned changes are listed with their date, who planned them and why, and
can be withdrawn. A plan that cannot be applied on its date, for example because the rules were changed at once
meanwhile, is not applied and appears under *Reviews*; orders placed on or after its date wait until you decide.

**Changes of the rules** lists every version: when it applied, who made it and why, and how (saved at once, previewed, from
the config file, found changed past aFina). *Take this version back* restores an earlier list of the tab as a new version,
through a preview. Copying the config file and going back to it are done at once, as before, and are versions too.

The versions are those of [Versions of accounting settings](settings-history.md) (kind `document_issuers`, one setting per
environment). Changes from before this version are kept below the list as *Changes before versions were kept*.

### Check an order

*Check an order* in the Invoicing tab takes the order id and says which service issues for it and why: the only one, a
rule with its number and conditions as they were in the version that decided it, a legal duty with its reason, a document it already has, or an operator's choice. For
an order nobody asked about yet it says who would get it now. It also shows the six facts the rules see. It changes
nothing.

## The decision stays

The service is fixed the first time an invoicing package is about to issue something for the order: an invoice, a
proforma or a draft, by itself or by hand. From then on that service also makes the final invoice, the corrections and
the credit notes. Changing the rules, the buyer's address or the connections does not move the order.

Orders from before this version go to the service that already has a document for them. If two services have one, aFina
shows a conflict: both keep what they issued, neither issues anything new, and nothing is cancelled for you.

## Orders that wait for you

An undecided order is one item in **Modules > aFina > Reviews**, however many packages wait for it. The item says why
and offers the services that can issue:

| Code | What is wrong |
| --- | --- |
| `ISSUER_NOT_CHOSEN` | Several services, no rules. |
| `ISSUER_RULES_INVALID` | The rules have a mistake. |
| `ISSUER_NO_RULE` | No rule matches, or every service that matches refused. |
| `ISSUER_NO_COUNTRY` | The country of the buyer is not known, or a rule needs a delivery country the order does not have. Write the address in the order's other review, *Address of an order*. |
| `ISSUER_NO_ADDRESS` | The street, city or postal code of the buyer is missing. Write it in the same place. |
| `ISSUER_FACT_MISSING` | Another condition (buyer, domain) is not known for the order. |
| `ISSUER_UNCLEAR` | The service cannot tell whether it takes the order. |
| `ISSUER_MAY_BE_REQUIRED` | A service may have to issue by law, but the order does not say enough. The item names the service and what is missing. |
| `ISSUER_SEVERAL_REQUIRED` | Several services have to issue by law. |
| `ISSUER_NOT_CONNECTED` | The service of the rule has no connection that issues documents. |
| `ISSUER_CHECK_FAILED` | A package could not answer. It is asked again by itself. |
| `ISSUER_CONFLICT` | Two services have documents of the order. |
| `ISSUER_RULES_PLAN_OPEN` | A planned change of the rules was due by the time of the order and could not be applied. Withdraw the plan in the Invoicing tab, after applying the rules you want. |
| `ISSUER_RULES_GONE` | The version of the rules for the order cannot be read back. Choose the service. |

Choose a service, or **No service issues** when the order needs no invoice or has one from elsewhere. You do not have to
decide order by order: once the rules are right, the waiting orders leave the list by themselves.

For a conflict, decide with your accountant which document counts, cancel the other one in its own service, then choose
the service that keeps the order.

## Giving an order to another service

Check the order in the Invoicing tab and open *Give the order to another service*, or use the console:

```
php artisan afina:documents:issuer 1042
php artisan afina:documents:issuer 1042 --to=zoho --actor=jana --reason="Fakturoid account closed"
```

The first line shows the service of the order and why it was chosen: `rule:2`, `only`, `document` (it already had one),
`operator`, or `required` with the legal duty. The second changes it. Add `--environment=test` for a test order.
`--to=nobody` stops automatic invoices for the order. Who, when and why is kept.

**When the present service has to issue by law,** both show why and change nothing until you confirm that you still
give the order away (`--against-duty` in the console). Ask your accountant first: a required invoice may be missing
otherwise. The duty stays in the history of the order, next to your reason.

It is refused while the present service has a document that is not cancelled or has not finished creating one, and for
about 15 minutes after that service last started to issue, because the document may be on its way. The new service
then issues by itself if the order is already paid. If nothing comes, for example because the order is very old, issue
the invoice by hand in the new service's package.

## For package authors

[Issuing documents for orders](integration/document-issuer.md) describes what an invoicing package does to take part.
