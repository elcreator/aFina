# One invoicing service per order

A shop may need several invoicing services at once: efaktura.sk for Slovak companies, Fakturoid for Czech and other
Slovak buyers, Zoho Books for the rest of the world. Each of them issues an invoice when an order is paid. aFina decides
which one does it for each order, so a buyer never gets two invoices for one purchase.

- **One invoicing package installed:** nothing to set. It issues for every order, as before.
- **Several:** set the rules below. Until then no invoice is issued for a new order, and each paid order waits in the
  **Reviews** tab.

aFina chooses the service, nothing more. It does not calculate VAT, does not decide where a sale is taxed (OSS
included) and does not check whether your choice is right for your country: ask your accountant which service has to
issue for which buyers.

## Rules

In the site config file `core/custom/config/cms/settings/aFina.php`, separately for live and test orders:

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

The rules are read from the top and the first one that matches the order is used. All conditions of a rule must hold.

| Condition | Values |
| --- | --- |
| `country` | Country of the payer (billing address), or the delivery country when the order has no payer's country. Two-letter codes such as `SK`. |
| `delivery_country` | Country the goods go to. For an order where nothing is shipped (digital goods, services), the country of the payer. An order with both kinds of goods has the country its shipped part goes to. |
| `buyer` | `business` or `consumer`. Business is an order with a company name, a company id or a VAT id. It is what the order says, not a check. |
| `currency` | Three-letter codes such as `EUR`. |
| `domain` | The site or domain key the shop stores on its orders. |

With rules set, an order without a known country always waits for you, also when no rule looks at the country. A country
the shop stored as text (`Slovensko`) counts as unknown; the delivery country is not used in its place. The same holds
for a digital order without the payer's country. When the shop does not say whether anything is shipped, the order is
not taken for a digital one: a rule on `delivery_country` then needs a delivery address.

A condition takes one value, a list of values, or `*` for any known value. A rule without `match` matches every order.
The rules after it get only the orders its service never issues for, so this is "efaktura.sk for everyone it accepts,
otherwise Fakturoid":

```php
['provider' => 'efaktura'],
['provider' => 'fakturoid'],
```

A service that issues for anyone belongs at the end: no order gets past its rule without `match`. Naming the same
service again after such a rule is a mistake, because it would refuse the same orders again.

`provider` is the id of the package: `efaktura`, `fakturoid`, `zoho`. `php artisan afina:documents:issuers` lists the
ones your site has and every mistake in the rules. **A mistake stops all rules of that environment,** not only the wrong
one: leaving it out would send its orders to another service without a word.

What happens when the chosen service cannot take the order:

- **It never issues for such an order** (efaktura.sk and a buyer it is not meant for): the next matching rule is used.
- **It is down, paused or needs a new login:** the order waits for it. It never goes to another service because of a
  failure.
- **Its connection is missing or disabled, or the package cannot tell:** the order waits for you in Reviews.

### When a change applies

Waiting orders are decided again within a minute after you change the rules, connect or disable a service. Restart a
long-running `afina:deliver` after a change of the config file, then run `php artisan afina:documents:issuers --wake`:
the old process may have looked at the waiting orders with the old rules.

A change never touches an order that already has its service.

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
| `ISSUER_NO_COUNTRY` | The order has no country of the buyer as a two-letter code, or a rule needs a delivery country it does not have. |
| `ISSUER_FACT_MISSING` | Another condition (buyer, domain) is not known for the order. |
| `ISSUER_UNCLEAR` | The service cannot tell whether it takes the order. |
| `ISSUER_NOT_CONNECTED` | The service of the rule has no connection that issues documents. |
| `ISSUER_CHECK_FAILED` | A package could not answer. It is asked again by itself. |
| `ISSUER_CONFLICT` | Two services have documents of the order. |

Choose a service, or **No service issues** when the order needs no invoice or has one from elsewhere. You do not have to
decide order by order: once the rules are right, the waiting orders leave the list by themselves.

For a conflict, decide with your accountant which document counts, cancel the other one in its own service, then choose
the service that keeps the order.

## Giving an order to another service

```
php artisan afina:documents:issuer 1042
php artisan afina:documents:issuer 1042 --to=zoho --actor=jana --reason="Fakturoid account closed"
```

The first line shows the service of the order, the second changes it. Add `--environment=test` for a test order.
`--to=nobody` stops automatic invoices for the order. Who, when and why is kept.

It is refused while the present service has a document that is not cancelled or has not finished creating one, and for
about 15 minutes after that service last started to issue, because the document may be on its way. The new service
then issues by itself if the order is already paid. If nothing comes, for example because the order is very old, issue
the invoice by hand in the new service's package.

## For package authors

[Issuing documents for orders](integration/document-issuer.md) describes what an invoicing package does to take part.
