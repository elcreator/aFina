# Sending your package's own e-mails

## Who this is for

Developers of packages that write e-mails themselves, such as a gift card code or a notice about a subscription. aFina sends
them with the site's mail settings, tells a lost answer from a refusal, and shows each attempt on its E-mail tab. What you
send, when and how often stays your decision. An e-mail about an invoice or a payment is another matter: ask aFina
[whether it goes out at all](buyer-mail.md).

## Steps

1. Send with [one call](#the-call), and guard it for [an older aFina](#an-older-afina).
2. Act on [the outcome](#the-outcome).
3. Give your e-mails [a label](#the-label).
4. Remove [an address](#erasure) when your package erases a person by itself.
5. Test the list at the end: [Checklist](#checklist).

## The call

```php
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\PackageMail;
use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;

final class ExampleMailer
{
    public function deliver(ExampleDelivery $delivery, string $code): void
    {
        $outcome = app(PackageMails::class)->send(new PackageMail(
            package: 'aExample',
            kind: 'card_delivered',
            audience: PackageMail::RECIPIENT,
            environment: $delivery->environment, // live or test, the one of the order
            recipient: $delivery->email,
            subject: 'A gift card for you',
            html: '<p>Your code: <b>' . htmlspecialchars($code, ENT_QUOTES) . '</b></p>',
            order: new OrderIdentity($delivery->environment, 'scommerce', (string) $delivery->order_id),
            reference: (string) $delivery->id, // the row, never the code
        ));

        match ($outcome->status) {
            BuyerMail::SENT => $delivery->markSent(),
            BuyerMail::FAILED => $delivery->markFailed($outcome->code, tryAgain: $outcome->retry),
            BuyerMail::UNCONFIRMED => $delivery->retryLater($outcome->code), // or stop: your decision
        };
    }
}
```

- **Nothing holds the e-mail back:** no setting, no earlier e-mail, no erasure, and no failure of the log. Calling twice sends twice.
- **The HTML is sent as it is.** Escape your values. The plain-text part is made from it. Neither gets into the EVO Event Log.
- **`audience`** says who gets it: `PackageMail::BUYER`, `RECIPIENT` (a third person the buyer named), `MEMBER` (such as a subscriber)
  or `OPERATOR` (who runs the site).
- **`order`** and **`reference`** are optional. Both find the e-mail on the tab. `OrderIdentity` throws for an empty
  or malformed order, before anything is sent: leave `order` out when you have none.
- An `InvalidArgumentException` comes from the constructor only, before anything is sent, for a package, kind, audience or environment that
  your code should not name. A bad address is an outcome.
- A mailer class the site put in place of EVO's is not used, and neither is a class bound to `BuyerMailTransport`: that one gets aFina's
  own e-mails, without a text.

`send()` may be called inside a database transaction. A failure of the log does not break it, on PostgreSQL either. If you roll back, the
record is gone while the e-mail is sent; so commit what you know about the outcome.

## The outcome

| `status` | `code` | Meaning |
| --- | --- | --- |
| `sent` | | The mail server took it. |
| `failed` | `SENDMAIL_FAILED` | Nothing was sent; `retry` is true, the cause may pass. |
| `failed` | `ADDRESS_NOT_SUPPORTED`, `NO_TEXT` | Nothing was sent, and trying again does not help. |
| `unconfirmed` | `SMTP_NO_ANSWER`, `SENDMAIL_EXCEPTION` | It may have been sent. |

For `unconfirmed`, weigh a second e-mail against none. A code somebody paid for, or a confirmation the law asks for, is better sent
twice. aFina asks nobody and repeats nothing here.

## The label

The tab shows the kind by the translation `<package>::global.mail_kind_<kind>`, so name the package as your translations do. Without one, or with a composer name, it shows the code.

```php
return ['mail_kind_card_delivered' => 'Gift card delivered']; // lang/en/global.php of aExample
```

## What is stored

One row per attempt in `afina_package_mails`: package, kind, audience, environment, order, reference, the address masked
(`j***@example.com`) and as a keyed hash, keyed hashes of the order by which an erasure finds it, the outcome with its code, and the time with its zone. Never the subject, the text or a link.

A reference is kept only when it is a plain code or id of at most 191 characters. One of 8 or more letters and digits that also stands in the
e-mail is not kept, as a gift card code or the token of a link would. That is a safety net: give the number of your row.

## Erasure

`afina:subject:find|export|erase` cover these rows as `package_mails`, by the address and by the order, and an erasure removes the masked address and
the hash. An address or order that was erased before gets into no new row. When aFina cannot read its erasure pepper, the e-mail is sent
and its row has no address. See [Data subjects](../privacy.md).

When your package erases a person by itself, such as the recipient of a gift who has no account and no order, remove the address here too:

```php
app(\Elcreator\aFina\BuyerMail\PackageMails::class)->forget($email); // the number of rows changed
```

It covers the rows of all packages and marks nobody as erased. It throws `ErasurePepperException` when the address cannot be looked for:
do not report the erasure as done then. Call it after your own transactions that send to the address have ended.

## An older aFina

```php
if (class_exists(\Elcreator\aFina\BuyerMail\PackageMails::class)) {
    return $this->throughAfina($delivery, $code);
}

return $this->bySendmail($delivery, $code); // what you did before
```

Before aFina's migration has run, e-mails are sent and not recorded; each leaves a warning in the log.

## Checklist

- The mail server refuses: your package tries again, or shows the failure.
- The answer is lost: your package does what you decided, and the tab shows the attempt as unclear.
- The table `afina_package_mails` is missing: the e-mail is sent, and your transaction commits.
- The reference on the tab is a row number, not the code.
- After an erasure of the person no address is left on the tab.

## Video

Coming soon: a gift card e-mail on the E-mail tab.
