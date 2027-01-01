# Help beside settings

A setting can be valid and still surprise the owner on an invoice. A package can explain each of its settings where it
is chosen: what it decides, what each choice does, and what to ask an adviser. The manager shows the question closed
under the field. It opens by click, touch or keyboard, without a script or a request, so choices that are not saved yet
stay as they are. Follow the [wording guide](wording.md) for every text.

## Explaining a field

```php
<?php

use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Guidance\SettingHelp;

new ConnectionField(
    key: 'invoice_on',
    type: 'enum',
    options: ['ordered', 'paid'],
    label: 'aExample::global.field_invoice_on',
    guide: new SettingHelp(
        question: 'aExample::global.invoice_on_question',       // "When should the invoice be created?"
        why: 'aExample::global.invoice_on_why',
        choices: ['ordered' => 'aExample::global.invoice_on_ordered', 'paid' => 'aExample::global.invoice_on_paid'],
        advice: 'aExample::global.invoice_on_advice',           // what the software cannot know, and whom to ask
        consequences: 'aExample::global.invoice_on_change',     // what happens to invoices that exist already
        later: 'aExample::global.invoice_on_later',             // what goes on while the decision is open
        related: ['connection:example.prices_include_tax', 'mapping:example.tax_code'],
        examples: ['invoicing'],
        topics: ['invoice/sale'],                               // shows the guidance for it, see guidance.md
    ),
);
```

Texts are translation keys or plain text. Everything but the question is optional, and a text without a translation is
left out. The choices of a `bool` field are `1` and `0`. `help` stays the one-line hint and needs no `guide`.

In a `ConnectorManifest` or `ProviderManifest` the key `guide` of a field takes the same parts as an array. An older
aFina refuses a `ProviderManifest` with a key it does not know, so a package that supports one asks first:
`class_exists(SettingHelp::class)`. `topics` came later: ask for `class_exists(GuidanceLibrary::class)` before using it.

Help in fields of a list or object is shown below that field, one level deep.

## Setting ids

`Guidance\SettingId` names a setting the same way on every site:

| Setting | Id | Built with |
| --- | --- | --- |
| A field of a connection | `connection:dolibarr.invoice_on` | `SettingId::connection('dolibarr', 'invoice_on')` |
| A field inside an object or list | `connection:dolibarr.routes.tax_code` | `SettingId::connection('dolibarr', 'routes', 'tax_code')` |
| The mappings of one domain | `mapping:zoho.payment_account` | `SettingId::mapping('zoho', 'payment_account')` |
| A question of a package | `question:aexample.gift_card_tax` | `SettingId::question('aexample', 'gift_card_tax')` |

The second part is the provider or connector id, for a question the package. The id names the definition, not one
connection: whoever records a value or a check keeps the connection id beside it. Do not rename a key once it is
released. A provider id with other characters than lowercase letters, digits and `_` makes no id, and its fields show no help. Other parts of aFina and other packages refer to the setting by it.

## Mappings and questions

Help for a mapping domain, for a decision that is no connection field, or for a field of a package that declares none,
is added in a service provider:

```php
<?php

use Elcreator\aFina\Guidance\SettingHelp;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;

$this->callAfterResolving(SettingHelps::class, static function (SettingHelps $helps): void {
    $helps->add(
        SettingId::mapping('example', 'payment_account'),
        new SettingHelp('aExample::global.account_question', examples: ['payment_accounts']),
        'aExample::global.account_label',
    );
});
```

The mappings tab shows the help of the chosen connection's domains. A package shows help on a page of its own with the
data of `SettingHelps::view($id)` and the view `aFina::manager.partials.setting-help` (it takes `$ui` and `$guide`). Put
it outside a `<label>`, which would pass a click to its input, and include `aFina::manager.partials.advice-notice` once on
the page: each help links to it.

## Rules of a country

`topics` names what a setting decides as an accounting area and a transaction type, such as `invoice/sale` or
`adjustment/refund`. The help then also shows the guidance that the installed packages have for it, by country and
registration, each with its sources. See [Guidance by country and registration](guidance.md).

## Worked examples

| Type | Shows | Arguments |
| --- | --- | --- |
| `pricing` | The same amount as a price with tax and without it | `amount`, `currency`, `rate` |
| `invoicing` | One order invoiced when placed, paid or shipped | `amount`, `currency` |
| `refund` | Net and tax of a part given back, and what is left | `amount`, `currency`, `rate`, `refund` |
| `payment_accounts` | A payment less the provider's fee, booked to the bank or to a clearing account | `amount`, `currency`, `fee` |

A type alone uses 120 EUR, 20 %, a refund of 30 and a fee of 3. For other numbers give an array of decimal strings:
`['type' => 'pricing', 'amount' => '1200', 'currency' => 'JPY', 'rate' => '10']`. With a made-up rate of 20 %, a price of
120.00 EUR that includes tax contains 20.00 EUR tax, and a price of 120.00 EUR without tax costs the customer 144.00 EUR.

The numbers come from the declaration alone. aFina never reads them from a connection or an order, and never offers them
as a value or a default. Each example says that its numbers are made up.

`Guidance\TaxSplit` computes them in whole minor units: the net part of a price with tax is the price divided by
(1 + rate / 100), rounded to the smallest unit of the currency with halves away from zero, and the tax is the rest. This is
the formula and the rounding of the sCommerce checkout for prices with tax. On PHP 8.4 or newer sCommerce rounds
a few exact halves down, so its net can be one cent lower. sCommerce itself rounds to two decimal places in every currency,
so its amounts can differ from an example in a currency with none or three. What is left after a refund is subtracted, so
the parts add up to the sale.

## A decision that stays open

Help never makes a setting optional and stores no answer. It says what goes on meanwhile (`later`, or a general text) and
gives the question to take along. Leaving the page without saving keeps every setting as it is.
