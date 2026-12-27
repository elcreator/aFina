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
a later change does not touch it. This version of aFina decides about e-mails but does not send any itself yet.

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
- **`payment_id`** is the one of the `PaymentCaptured` event. Two packages that name another id thank twice.
- **`invoiceFollows`** says whether an invoice for this payment is still to come. Leave it out when you do not know: with invoice
  e-mails on, aFina then expects one if a service issues for the order.
  An invoice of the order recorded within the last 3 days for which nobody called `documentIssued()` yet counts as one to come, whatever you say here.

`$mail->status` is `waiting` when the e-mail is to be sent. `$mail->isFor('example')` tells that your service is to send it,
`$mail->dueAt` from when: come back yourself then, aFina does not wake your package. Otherwise do not send; `$mail->reason` tells why:

| `reason` | Meaning |
| --- | --- |
| `off`, `no_sender` | The purpose is off, or nobody is chosen to send. |
| `made_by_person` | A person made the document. |
| `history` | Imported, or its cause is more than 7 days old. |
| `too_late` | Not sent within 3 days: of the issue of a document, or of the first call about a payment. |
| `issuer_bars` | The order's issuer wants no e-mails to buyers. |
| `invoice_covers` | The invoice of the order is or will be e-mailed, so there is no separate thanks. |
| `service_cannot` | Your `problem()`, in `errorCode`. Call again when it is solved. |
| `no_address`, `erased`, `document_gone` | The order has no valid address, the buyer was erased, the document was cancelled or restricted. |
| `not_issued`, `not_mailed_kind`, `not_ready` | Nothing was recorded (`$mail->id` is empty): a draft, a kind that is never e-mailed such as a tax document for a received payment, or aFina's migrations have not run. |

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
| `unknown($id, $token, 'CODE')` | The answer was lost. It becomes `unconfirmed` and is never handed out again. |

A claim not reported within 15 minutes becomes `unconfirmed` too. If you find proof later, `sent()` with the same token still counts.
Codes hold no personal data; free text is stored as `UNREADABLE_CODE`.

aFina keeps the address masked and as a keyed hash, only for e-mails that are to be sent or were claimed, and
[an erasure](../privacy.md) removes both. An erased buyer gets no e-mail about a later document or payment either. When erasures exist and aFina
cannot read its erasure pepper, these calls throw `ErasurePepperException` and decide nothing: do not send, and try again later.

## Checklist

- Everything off: no e-mail, and none later for the same document when the purpose is turned on.
- Two workers with the same document: one request to the service.
- A timeout: `unknown()`, and no second e-mail on the next attempt.
- A process that ends after the claim: no second e-mail.
- An import of old orders: no e-mail.
- Sender `afina`: no request that mails.

## Video

Coming soon: an invoice and a payment, one e-mail.
