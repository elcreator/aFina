# E-mailing the buyer

## Who this is for

Developers of packages whose service can e-mail the buyer about an invoice, a proforma, a correction or a payment. aFina
decides whether such an e-mail goes out and who sends it, so two packages, or a service and aFina, never send the same one.

## Steps

1. Say what your service can send: [The sender](#the-sender).
2. Tell aFina what happened: [A document or a payment](#a-document-or-a-payment).
3. Claim the e-mail right before your service sends it: [Sending](#sending).
4. Report how it ended: [The end](#the-end).
5. Test the list at the end: [Checklist](#checklist).

A package that does none of this sends as before. aFina does not control its e-mails: the shop's settings do not apply to
them, and the buyer may get the same one from another sender. Switch off e-mails the service sends by itself, such as
receipts set in its own account; aFina does not see them.

An e-mail your package writes itself and that is not about an invoice or a payment, such as a gift card, goes [another way](package-mail.md).

## The settings

The setting `buyer_mail` ([versions of settings](../settings-history.md)), one for `live` and one for `test`, has for each purpose
whether it is on and who sends. Everything is off by default, and only a person applies a change.

| Purpose | For |
| --- | --- |
| `invoice` | `LegalDocument::INVOICE`, final invoices too |
| `proforma` | `LegalDocument::ADVANCE_INVOICE` |
| `correction` | `LegalDocument::CREDIT_NOTE` |
| `payment_thanks` | a captured payment without an e-mailed invoice |

The sender is `afina` (the site's mail), `service` (yours) or none. The settings are read once, when the e-mail is decided;
a later change does not touch it. With `afina`, the command `afina:buyer-mails:send` sends what is due every minute; it needs
the [CMS scheduler](../operations.md) and the shop's order source, and sends only about orders of the type `order`.

## The texts

What aFina sends itself is written in the setting `buyer_mail_template`, one per purpose and language, the same for `live` and `test`:

```php
new SettingKey(MailTemplateSetting::KIND, 'invoice.en'); // ['subject' => 'Invoice {{ params.INVOICE_NUMBER }}', 'body' => '<p>...</p>']
```

- The body is HTML of at most 100 KB (`MailTemplateSetting::MAX_BODY`); the plain-text part is made from it. Values are escaped.
- Every buyer gets the text, so the history of settings shows it as it is. Do not write a password or a key into it.
- `{{ params.NAME }}` is replaced by a value. `{% if params.NAME %}...{% endif %}` stays only when there is one. There is no else, no nesting and
  no code, and a name the purpose does not have is refused when the text is saved.
- The language is the one of the order, else the site's, else `en`. Without a saved text the one in `lang/<language>/buyer_mail.php` counts.

| Name | In | Value |
| --- | --- | --- |
| `ORDER_NUMBER`, `CUSTOMER_NAME`, `SHOP_NAME` | all | |
| `INVOICE_NUMBER` | `invoice`, `correction` | of a correction: the invoice it corrects |
| `PROFORMA_NUMBER`, `CORRECTION_NUMBER` | their own | |
| `TOTAL`, `ISSUE_DATE` | documents | as the language of the text writes them: `123,00 €`, `15. 1. 2027` in Slovak |
| `DUE_DATE` | `invoice`, `proforma` | likewise |
| `DOCUMENT_URL` | documents | the [buyer's link](../legal-documents.md), only when no PDF is attached |
| `ATTACHED` | documents, in `{% if %}` only | the PDF is attached |
| `PAID` | `invoice`, in `{% if %}` only | your package said so, see [below](#a-document-or-a-payment) |

Without PHP's `intl`, or for a language it does not know, they are `123.00 EUR` and `2027-01-15`.

A document with neither a PDF nor a link waits for one, up to 3 days after its issue. aFina can [ask your package for the PDF](#the-pdf).

## The sender

```php
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailSender;

final class ExampleMailSender implements BuyerMailSender
{
    public function __construct(private ExamplePlans $plans)
    {
    }

    public function provider(): string
    {
        return 'example'; // the provider of your documents
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        return match (true) {
            $purpose === BuyerMail::PAYMENT_THANKS => 'NOT_SUPPORTED',
            !$this->plans->canMail($connectionId) => 'PLAN_TOO_LOW',
            default => null, // it can
        };
    }
}
```

Answer from local data. Register it in `register()`, through the `whenResolved()` helper of the
[package skeleton](../integration.md#service-provider):

```php
use Elcreator\aFina\BuyerMail\BuyerMailSenders;

$this->whenResolved(BuyerMailSenders::class, static fn (BuyerMailSenders $senders, $app) => $senders->register($app->make(ExampleMailSender::class)));
```

aFina can also call your service when an e-mail is due, so you need not come back for it. Implement `SendsBuyerMail` instead:

```php
public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome
{
    $answer = $this->client->sendInvoice($this->externalId($claim->mail->occasion), to: $claim->recipient);

    return $answer->ok() ? MailOutcome::sent() : MailOutcome::refused('SERVICE_REFUSED', retry: $answer->busy());
}
```

The e-mail is claimed already and aFina reports the end. An exception counts as a lost answer.

Answer `MailOutcome::notWanted($reason)` when your service shows that the e-mail is not wanted any more: `BuyerMail::PAID_ALREADY` for a
proforma that was paid, `BuyerMail::SENT_ELSEWHERE` when somebody e-mailed the document already, or a code of your own. The log shows it as not sent, not as failed.

### The PDF

When aFina is to send and your document has neither a PDF nor a link, aFina can ask for it, for the first e-mail and for one sent again. Let the
registered sender also implement `ProvidesDocumentFile`:

```php
public function provideFile(BuyerMail $mail): void
{
    $this->jobs->enqueue(FetchPdf::of($mail->connectionId, $mail->occasion)); // only queue it
}
```

It is called outside transactions and again about every 15 minutes until there is a file or a link, or the e-mail is given up, so queue the same work once. aFina does not ask for a
restricted document or one with a file an erasure removed.

aFina uses the site's mail settings but not a mailer class the site put in place of EVO's. To send aFina's own e-mails in another
way, such as a mail service that keeps the texts itself, bind your class to `BuyerMailTransport`. It gets
the purpose, the languages, the values above, the recipient and the PDF, and answers with the same `MailOutcome`. Its dates and
amounts are plain (`2027-01-15`, `123.00 EUR`): `MailFormat::params($message->params, $language)` writes them for the language of your text.

When the shop chose `service` and yours cannot send, the e-mail is `failed` with your code. aFina never sends instead.

An issuer that delivers its documents in another way and wants no e-mails about its orders also implements
`DeclaresBuyerMail` on its [`DocumentIssuer`](document-issuer.md#the-issuer) and answers false. `efaktura` counts as such an issuer unless it says otherwise.

## A document or a payment

```php
use Elcreator\aFina\BuyerMail\BuyerMails;

$mails = app(BuyerMails::class);

// After DocumentRegistry::record(), with the id of the aFina document:
$mail = $mails->documentIssued($document->id, $order, backfill: $isBackfill, causedAt: $paidAt, awaitsPayment: $onPayment && !$paid);

// Before a payment is written to a service that thanks by a flag on it:
$mail = $mails->paymentCaptured($payload['payment_id'], $order, 'example', $connectionId, $capturedAt, backfill: $isBackfill);
```

- **Call it outside database transactions,** on every attempt. The first decision stays.
- **The order** is the first one the document is linked to. Its own address is the recipient.
- **`madeByPerson: true`** for a document you found in the service and did not ask for. One your package had asked for, found
  again after a lost answer, is your own.
- **`awaitsPayment: true`** for an invoice issued because of a payment that the service does not show as paid yet. It waits up to an
  hour after the issue; call again with `false` once it is paid.
- **`paid: true`** when the service shows the invoice as paid. The e-mail thanks for the payment only then. Give it also in a later
  call; `paid: false` with `awaitsPayment: false` means that you stopped waiting.
  For a proforma, `paid: true` closes an e-mail that still waits: the buyer is not asked for the money again. It cannot be sent again either.
- **`sentElsewhere: true`** when the service shows that somebody e-mailed the document without aFina. An e-mail that still waits is closed. One that
  is being sent goes on, but is not tried again when the sender refuses it for a passing cause. One that was sent or is unclear stays as it is, and so does one
  a person has [sent again](#sending-again). Do not say it of a document your package itself
  marked as sent.
- **`payment_id`** is the one of the `PaymentCaptured` event. Two packages that name another id thank twice.
- **`invoiceFollows`** says whether an invoice for this payment is still to come. Leave it out when you do not know: with invoice
  e-mails on, aFina then expects one if a service issues for the order.
  An invoice of the order recorded within the last 3 days for which nobody called `documentIssued()` yet counts as one to come, whatever you say here.

`$mail->status` is `waiting` when the e-mail is to be sent. `$mail->isFor('example')` tells that your service is to send it,
`$mail->dueAt` from when: come back yourself then, unless aFina [calls your service](#the-sender). Otherwise do not send; `$mail->reason` tells why:

| `reason` | Meaning |
| --- | --- |
| `off`, `no_sender` | The purpose is off, or nobody is chosen to send. |
| `made_by_person` | A person made the document. |
| `history` | Imported, or its cause is more than 7 days old. |
| `too_late` | Not sent within 3 days: of the issue of a document, or of the first call about a payment. |
| `issuer_bars` | The order's issuer wants no e-mails to buyers. |
| `invoice_covers` | The invoice of the order is or will be e-mailed, so there is no separate thanks. |
| `sent_elsewhere` | You said that somebody e-mailed the document without aFina. |
| `paid_already` | The proforma is paid. |
| `not_wanted` | The sender answered so, with its code in `errorCode`. |
| `order_cancelled` | An invoice or a proforma of an order that is cancelled or deleted now, see below. |
| `service_cannot` | Your `problem()`, in `errorCode`. Call again when it is solved. |
| `no_address`, `erased`, `document_gone` | The order has no valid address, the buyer was erased, the document was cancelled or restricted. |
| `retry` | It could not be sent yet and is tried again; `errorCode` tells why. |
| `not_issued`, `not_mailed_kind`, `not_ready` | Nothing was recorded (`$mail->id` is empty): a draft, a kind that is never e-mailed such as a tax document for a received payment, or aFina's migrations have not run. |

A waiting e-mail without a reason but with `errorCode` `order_unknown` or `OTHER_ORDER` is about an order this shop does not have. It stays due for
another shop with the same database, and is given up in time when none has it.

An e-mail about an invoice or a proforma is not sent while its order is deleted (`OrderSnapshot::$deleted`) or, in sCommerce, has the status deleted (0), cancelled (9) or
failed (13), whoever the sender is: `claim()` answers null. It is looked at again every 15 minutes, goes out if the order comes back, and is given up as any other. While it also waits for a payment, `reason` stays
`awaits_payment` and `errorCode` is `order_cancelled`. The statuses of another shop system are not known to aFina, only `deleted` counts there. Corrections and thanks for a payment are sent.

With `afina` as the sender, do not mail. If sending is also what finalizes the document in your service, mark it as sent there.

## Sending

```php
if ($mail->isFor('example') && ($claim = $mails->claim($mail->id, 'example', $order)) !== null) {
    $store->keep($document->id, $claim->id, $claim->token); // before the call
    $answer = $client->sendInvoice($externalId, to: $claim->recipient);
}
```

`claim()` gives the e-mail to one caller. `null` means: do not send. Name `$claim->recipient` to the service, and neither store nor
log it. Load the order anew, so that a corrected address counts.

## The end

| Call | When |
| --- | --- |
| `sent($id, $token)` | The service took it. |
| `refused($id, $token, 'CODE', $retryAt)` | It refused for certain, nothing was sent. With `$retryAt` you may claim it again from then on; without, it is `failed`. |
| `notWanted($id, $token, $reason)` | Nothing was sent and nothing is to be, with a reason as [above](#the-sender). It is `skipped`. |
| `unknown($id, $token, 'CODE')` | The answer was lost. It becomes `unconfirmed` and is never handed out again. |

A claim not reported within 15 minutes becomes `unconfirmed` too. A person then says in Reviews whether it was sent, or has it [sent again](#sending-again); aFina does not send it again by itself. If you find proof later, `sent()` with the same token still counts.
Codes hold no personal data; free text is stored as `UNREADABLE_CODE`.

## Sending again

A person can have an e-mail sent again in the E-mail tab or in Reviews, also one that failed, was too late, was history, had no
address, was sent elsewhere or was not wanted. An agent only proposes it. It is a new e-mail with an id of its own, and `$mail->resendOf` names the first; `documentIssued()` and
`paymentCaptured()` keep answering with the first. Who sends is what the settings say now.

If your service is to send, aFina [calls it](#the-sender) (`SendsBuyerMail`); a package that only comes back by itself is not asked. Do
not refuse it because the document was e-mailed before: tell the two apart by the id of the claim.

Not sent again: a proforma known as paid, an e-mail about a cancelled document, an order whose issuer wants no e-mails, a document a person made in the
service, an e-mail decided while its purpose was off, a thanks for a payment whose invoice is e-mailed, and any after an erasure.

aFina keeps the address masked and as a keyed hash, only for e-mails that are to be sent or were claimed, and
[an erasure](../privacy.md) removes both. An erased buyer gets no e-mail about a later document or payment of an order
placed before the erasure either; an order placed after it is e-mailed about as any other. When erasures exist and aFina
cannot read its erasure pepper, these calls throw `ErasurePepperException` and decide nothing: do not send, and try again later.

## Checklist

- Everything off: no e-mail, and none later for the same document when the purpose is turned on.
- Two workers with the same document: one request to the service.
- A timeout: `unknown()`, and no second e-mail on the next attempt.
- A process that ends after the claim: no second e-mail.
- An import of old orders: no e-mail.
- Sender `afina`: no request that mails.
- An order cancelled before the claim: no e-mail, and one after it is restored.
- A document e-mailed by hand in the service, or a proforma paid before its e-mail: no second e-mail, no request to pay.

## Video

Coming soon: an invoice and a payment, one e-mail.
