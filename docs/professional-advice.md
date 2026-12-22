# About examples and settings

Notice version 1. The same text ships in `lang/en/global.php` (`advice_notice_*`) and is shown in the manager on the
connections, mappings and reviews tabs.

These examples explain how the software works. Rules vary and can change. Confirm your settings with a qualified
accountant or tax lawyer who knows your business.

The examples, labels and help in aFina and its connected packages are educational. They explain how the software
behaves, not what applies to your business.

The material may be incomplete or out of date. Rules differ between countries, products and kinds of customer, and they
change. It is not legal, tax or accounting advice.

Before you apply a setting, check the requirements that apply to you with a qualified accountant or tax lawyer who knows
your business. A connection that works or a test that passes shows that the software and the service talk to each
other, not that a setting suits your case.

Reading this notice changes no setting and records no approval. Where an example uses made-up rates or amounts, it
says so.

A person who has read it can [acknowledge it](decision-evidence.md#seeing-it-before-confirming) for the site or one
connection. The acknowledgment is recorded with the version of this notice. It is no waiver, no approval of a setting and
no permission to move money, and viewing the notice alone records nothing.

## For connector authors

```php
$notice = \Elcreator\aFina\Support\AdviceNotice::for($translator); // null: English
$notice->summary();   // beside a decision
$notice->plain();     // full text with its version, for an exported questionnaire
$notice->anchor();    // id of the full text on the manager page
```

Show `summary()` next to each decision of your own that depends on a tax, legal or accounting rule, and link to this
file from your documentation. Change `AdviceNotice::VERSION` here only when the meaning of the text changes.
