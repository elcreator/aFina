<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../buyermail.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\BuyerMail\DeclaresBuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailException;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSender;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A connector whose service can e-mail buyers. */
final class AfinaFakeMailSender implements BuyerMailSender
{
    public ?string $problem = null;
    /** Runs while a decision is made, between its first read and its write. */
    public ?Closure $meanwhile = null;

    public function __construct(private string $provider)
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        $meanwhile !== null && $meanwhile();

        return $this->problem;
    }
}

/** An issuer that says itself whether buyers get e-mails. */
final class AfinaMailingIssuer implements DocumentIssuer, DeclaresBuyerMail
{
    public function __construct(private string $provider, private bool $mails)
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function label(): string
    {
        return $this->provider;
    }

    public function issuesIn(string $environment): bool
    {
        return true;
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        return IssuerAnswer::yes();
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        return null;
    }

    public function mailsBuyer(): bool
    {
        return $this->mails;
    }
}

beforeEach(function () {
    $this->start = function (?string $file = null): void {
        $this->app = afinaDocumentsWire(afinaBoot($file));
        [$this->issuers, $this->fakes] = afinaIssuers('fakturoid', 'zoho');
        $this->app->singleton(BuyerMailSetting::class, static fn ($app) => new BuyerMailSetting($app->make(SettingRecorder::class)));
        $this->app->instance(BuyerMailSenders::class, $senders = new BuyerMailSenders());
        $senders->register($this->fakturoid = new AfinaFakeMailSender('fakturoid'));
        $senders->register($this->zoho = new AfinaFakeMailSender('zoho'));
        $this->mails = afinaMailsOn();
    };
    ($this->start)();
    $this->document = function (array $with = [], string $lifecycle = DocumentStatus::ISSUED): string {
        static $n = 0;
        $n++;

        return afinaDocRegistry()->record(afinaDocInvoice(...$with + ['provider' => 'fakturoid', 'connectionId' => 'c1', 'externalId' => "f-{$n}", 'number' => "F-{$n}", 'format' => LegalDocument::PDF,
            'lifecycle' => $lifecycle]))->document->id;
    };
    $this->thanks = fn (string $provider = 'fakturoid', string $payment = 'pay_1', mixed ...$more) => $this->mails->paymentCaptured($payment, afinaMailOrder(), $provider, 'c1', Carbon::now(), ...$more);
    $this->row = fn (string $id) => DB::table(BuyerMails::TABLE)->where('uuid', $id)->first();
});

afterEach(function () {
    Carbon::setTestNow();
    afinaSiteZone(null);
});

it('sends nothing until a person turns a purpose on, and keeps that decision', function () {
    $id = ($this->document)();
    $first = $this->mails->documentIssued($id, afinaMailOrder());
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);

    expect($first)->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::OFF, 'sender' => null, 'purpose' => 'invoice', 'settingVersion' => 0, 'addressMasked' => null])
        ->and($this->mails->documentIssued($id, afinaMailOrder())->reason)->toBe(BuyerMail::OFF)
        ->and($this->mails->claim($first->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and(($this->row)($first->id)->address_hash)->toBeNull();
});

it('hands an e-mail to the service once and records that it was sent', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    afinaSiteZone('Europe/Bratislava');
    $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $claim = $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder());

    expect($mail->isFor('fakturoid'))->toBeTrue()->and($mail->isFor('zoho'))->toBeFalse()
        ->and($mail)->toMatchObject(['status' => BuyerMail::WAITING, 'sender' => BuyerMail::SERVICE, 'settingVersion' => 1, 'zone' => 'Europe/Bratislava', 'addressMasked' => 'J***@Example.test'])
        ->and($claim->recipient)->toBe('Jana@Example.test')
        ->and($claim->mail->status)->toBe(BuyerMail::SENDING)
        ->and($this->mails->claim($mail->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->sent($mail->id, 'another-token')->status)->toBe(BuyerMail::SENDING);

    $sent = $this->mails->sent($mail->id, $claim->token);
    $row = ($this->row)($mail->id);

    expect($sent->status)->toBe(BuyerMail::SENT)->and($sent->settledAt->getTimestamp())->toBe(Carbon::now()->getTimestamp())
        ->and($this->mails->sent($mail->id, $claim->token)->status)->toBe(BuyerMail::SENT)
        ->and($this->mails->refused($mail->id, $claim->token, 'X')->status)->toBe(BuyerMail::SENT)
        ->and($this->mails->documentIssued($mail->occasion, afinaMailOrder())->status)->toBe(BuyerMail::SENT)
        ->and(json_encode($row))->not->toContain('Jana@')->and($row->address_hash)->toHaveLength(64)
        ->and((int) $row->attempts)->toBe(1)->and($row->day_zone_from)->toBe('recorded')
        ->and(DB::table(BuyerMails::TABLE)->count())->toBe(1);
});

it('lets one of two connectors thank for a payment when both decide at once', function () {
    afinaMailSettings(['payment_thanks' => ['on' => true, 'sender' => 'service']]);
    $other = null;
    $this->fakturoid->meanwhile = function () use (&$other) {
        $other = afinaMailsOn()->paymentCaptured('pay_1', afinaMailOrder(), 'zoho', 'z1', Carbon::now());
    };
    $mine = ($this->thanks)();

    expect($other->isFor('zoho'))->toBeTrue()->and($mine->id)->toBe($other->id)->and($mine->isFor('fakturoid'))->toBeFalse()
        ->and($this->mails->claim($mine->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->claim($mine->id, 'zoho', afinaMailOrder()))->not->toBeNull()
        ->and(DB::table(BuyerMails::TABLE)->count())->toBe(1);
});

it('lets one of two database sessions claim an e-mail', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-mails');
    ($this->start)($file);

    try {
        afinaMailSettings(AFINA_MAILS_BY_SERVICE);
        $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
        $peer = afinaMailsOn('peer');
        $second = null;
        $armed = true;
        // The other worker claims after this one read the row as waiting, right before its own update.
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed, &$second, $peer, $mail) {
            if ($armed && str_starts_with(strtolower($sql), 'update') && str_contains($sql, 'attempts')) {
                $armed = false;
                $second = $peer->claim($mail->id, 'fakturoid', afinaMailOrder());
            }
        });
        $first = $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder());

        expect($armed)->toBeFalse()->and($second)->not->toBeNull()->and($first)->toBeNull()
            ->and((int) ($this->row)($mail->id)->attempts)->toBe(1);
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

it('never hands out an e-mail again whose end is not known', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $lost = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $claim = $this->mails->claim($lost->id, 'fakturoid', afinaMailOrder());
    afinaAdvance(BuyerMails::LEASE_SECONDS + 1);

    expect($this->mails->claim($lost->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($lost->id))->toMatchObject(['status' => BuyerMail::UNCONFIRMED, 'reason' => BuyerMail::NO_ANSWER])
        ->and($this->mails->refused($lost->id, $claim->token, 'BUSY', Carbon::now()->addMinute()))->toMatchObject(['status' => BuyerMail::FAILED, 'errorCode' => 'BUSY']);

    $second = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $claim = $this->mails->claim($second->id, 'fakturoid', afinaMailOrder());
    $this->mails->unknown($second->id, $claim->token, 'TIMEOUT');
    afinaAdvance(86400 * 5);

    expect($this->mails->claim($second->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->documentIssued($second->occasion, afinaMailOrder())->status)->toBe(BuyerMail::UNCONFIRMED)
        ->and($this->mails->sent($second->id, $claim->token)->status)->toBe(BuyerMail::SENT); // proof found later
});

it('tries a passing refusal again and gives up three days after the issue', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $claim = fn () => $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder());
    $first = $claim();

    expect($this->mails->refused($mail->id, $first->token, 'QUOTA for jana@example.test', Carbon::now()->addHour()))
        ->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => BuyerMail::RETRY, 'errorCode' => 'UNREADABLE_CODE'])
        ->and($claim())->toBeNull();
    afinaAdvance(3600);
    $second = $claim();

    expect($second->token)->not->toBe($first->token)->and($this->mails->sent($mail->id, $first->token)->status)->toBe(BuyerMail::SENDING)
        ->and($this->mails->refused($mail->id, $second->token, 'QUOTA', Carbon::now()->addMinute())->attempts)->toBe(2);
    afinaAdvance(BuyerMails::GIVE_UP_SECONDS);

    expect($this->mails->tidy())->toBe(1)->and($claim())->toBeNull()
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::TOO_LATE, 'addressMasked' => null]);
});

it('says why a document is not e-mailed', function (Closure $case, string $reason) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $mail = $case->call($this);

    expect($mail)->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => $reason]);
})->with([
    'made by a person' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(), madeByPerson: true), BuyerMail::MADE_BY_PERSON],
    'imported' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(), backfill: true), BuyerMail::HISTORY],
    'of an old payment' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(), causedAt: Carbon::now()->subDays(7)->subSecond()), BuyerMail::HISTORY],
    'issued four days ago' => [fn () => $this->mails->documentIssued(($this->document)(['issuedAt' => Carbon::now()->subDays(4)]), afinaMailOrder()), BuyerMail::TOO_LATE],
    'no address' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(email: null)), BuyerMail::NO_ADDRESS],
    'two addresses' => [fn () => $this->mails->documentIssued(($this->document)(), afinaMailOrder(email: "a@example.test\nb@example.test")), BuyerMail::NO_ADDRESS],
    'a tax document' => [fn () => $this->mails->documentIssued(($this->document)(['kind' => LegalDocument::TAX_INVOICE]), afinaMailOrder()), BuyerMail::NOT_MAILED_KIND],
    'a draft' => [fn () => $this->mails->documentIssued(($this->document)(lifecycle: DocumentStatus::DRAFT), afinaMailOrder()), BuyerMail::NOT_ISSUED],
    'an issuer that delivers itself' => [fn () => $this->mails->documentIssued(($this->document)(['provider' => 'efaktura']), afinaMailOrder()), BuyerMail::ISSUER_BARS],
    'a purpose without a sender' => [function () {
        afinaMailSettings(['invoice' => ['on' => true]]);

        return $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    }, BuyerMail::NO_SENDER],
]);

it('e-mails what happened exactly seven days ago, each document for its purpose', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $purpose = fn (string $kind) => $this->mails->documentIssued(($this->document)(['kind' => $kind]), afinaMailOrder(), causedAt: Carbon::now()->subDays(7));

    expect($purpose(LegalDocument::INVOICE))->toMatchObject(['purpose' => 'invoice', 'status' => BuyerMail::WAITING])
        ->and($purpose(LegalDocument::ADVANCE_INVOICE))->toMatchObject(['purpose' => 'proforma', 'status' => BuyerMail::WAITING])
        ->and($purpose(LegalDocument::CREDIT_NOTE))->toMatchObject(['purpose' => 'correction', 'status' => BuyerMail::WAITING]);
});

it('asks the issuer itself whether buyers get e-mails', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $registry = $this->app->make(IssuerRegistry::class);
    $registry->register(new AfinaMailingIssuer('efaktura', true));
    $registry->register(new AfinaMailingIssuer('peppolbox', false));
    $this->app->make(BuyerMailSenders::class)->register(new AfinaFakeMailSender('efaktura'));

    expect($this->mails->documentIssued(($this->document)(['provider' => 'efaktura']), afinaMailOrder())->status)->toBe(BuyerMail::WAITING)
        ->and($this->mails->documentIssued(($this->document)(['provider' => 'peppolbox']), afinaMailOrder())->reason)->toBe(BuyerMail::ISSUER_BARS);
});

it('does not thank for a payment of an order whose issuer keeps buyers from e-mails', function () {
    afinaMailSettings(['payment_thanks' => ['on' => true, 'sender' => 'service']]);
    $this->app->make(IssuerRegistry::class)->register(new AfinaFakeIssuer('efaktura'));
    AfinaIssuerRules::test(['provider' => 'efaktura']);
    $this->issuers->claim(afinaMailOrder(), 'efaktura');

    expect(($this->thanks)()->reason)->toBe(BuyerMail::ISSUER_BARS);
});

it('does not thank when such an issuer took the order after the decision', function () {
    afinaMailSettings(['payment_thanks' => ['on' => true, 'sender' => 'service']]);
    $mail = ($this->thanks)();
    $this->app->make(IssuerRegistry::class)->register(new AfinaFakeIssuer('efaktura'));
    AfinaIssuerRules::test(['provider' => 'efaktura']);
    $this->issuers->claim(afinaMailOrder(), 'efaktura');

    expect($mail->status)->toBe(BuyerMail::WAITING)->and($this->mails->claim($mail->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($mail->id)->reason)->toBe(BuyerMail::ISSUER_BARS);
});

it('waits an hour for an invoice to be paid, or until it is', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $claim = fn (BuyerMail $mail) => $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder());
    $ask = fn (string $id, bool $awaits) => $this->mails->documentIssued($id, afinaMailOrder(), awaitsPayment: $awaits);
    [$paid, $unpaid] = [($this->document)(), ($this->document)()];

    expect($ask($paid, true))->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => BuyerMail::AWAITS_PAYMENT])
        ->and($claim($ask($unpaid, true)))->toBeNull()
        ->and($claim($ask($paid, true)))->toBeNull()
        ->and($claim($ask($paid, false)))->not->toBeNull();
    afinaAdvance(3600);

    expect($claim($ask($unpaid, true)))->not->toBeNull();
});

it('shows a service that cannot send and never lets aFina send instead', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $this->fakturoid->problem = 'PLAN_TOO_LOW';
    $id = ($this->document)();
    $mail = $this->mails->documentIssued($id, afinaMailOrder());

    expect($mail)->toMatchObject(['status' => BuyerMail::FAILED, 'reason' => BuyerMail::SERVICE_CANNOT, 'errorCode' => 'PLAN_TOO_LOW', 'sender' => BuyerMail::SERVICE])
        ->and($this->mails->claim($mail->id, BuyerMail::AFINA, afinaMailOrder()))->toBeNull()
        ->and($this->mails->documentIssued(($this->document)(['provider' => 'dolibarr']), afinaMailOrder())->errorCode)->toBe('NOT_REGISTERED');

    $this->fakturoid->problem = null; // a higher plan

    expect($this->mails->documentIssued($id, afinaMailOrder())->isFor('fakturoid'))->toBeTrue()
        ->and($this->mails->claim($mail->id, 'fakturoid', afinaMailOrder())->mail->addressMasked)->toBe('J***@Example.test');
});

it('still waits for the payment when the service can send again, and is due once it is paid', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $this->fakturoid->problem = 'PLAN_TOO_LOW';
    $id = ($this->document)();
    $this->mails->documentIssued($id, afinaMailOrder(), awaitsPayment: true);
    $this->fakturoid->problem = null;

    expect($this->mails->documentIssued($id, afinaMailOrder(), awaitsPayment: true)->reason)->toBe(BuyerMail::AWAITS_PAYMENT);
    $paid = $this->mails->documentIssued($id, afinaMailOrder());
    expect($paid->reason)->toBeNull()->and(($this->row)($paid->id)->due_ts)->toEqual(Carbon::now()->getTimestamp());
});

it('leaves an e-mail of aFina to aFina', function () {
    afinaMailSettings(['invoice' => ['on' => true, 'sender' => 'afina']]);
    $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());

    expect($mail->isFor('fakturoid'))->toBeFalse()->and($this->mails->claim($mail->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->claim($mail->id, BuyerMail::AFINA, afinaMailOrder()))->not->toBeNull();
});

it('does not thank for a payment whose invoice is or will be e-mailed', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $expected = ($this->thanks)(payment: 'pay_1');
    $none = ($this->thanks)(payment: 'pay_2', invoiceFollows: false);
    $invoice = $this->mails->documentIssued(($this->document)(), afinaMailOrder());

    expect($expected->reason)->toBe(BuyerMail::INVOICE_COVERS)
        ->and($none->status)->toBe(BuyerMail::WAITING)
        ->and(($this->thanks)(payment: 'pay_3', invoiceFollows: false)->reason)->toBe(BuyerMail::INVOICE_COVERS)
        ->and($invoice->status)->toBe(BuyerMail::WAITING)
        // Decided before the invoice was there, asked for after.
        ->and($this->mails->claim($none->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($none->id)->reason)->toBe(BuyerMail::INVOICE_COVERS);
});

it('takes the thanks back when the invoice is decided while they are claimed', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $thanks = ($this->thanks)(invoiceFollows: false);
    $id = null;
    // The other worker issues and decides after this one looked for an invoice, right before it claims.
    DB::connection()->beforeExecuting(function (string $sql) use (&$id) {
        if ($id === null && str_contains($sql, 'attempts + 1')) {
            $id = '';
            $id = ($this->document)();
            expect(afinaMailsOn()->documentIssued($id, afinaMailOrder())->status)->toBe(BuyerMail::WAITING);
        }
    });

    expect($this->mails->claim($thanks->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($thanks->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::INVOICE_COVERS, 'addressMasked' => null])
        ->and($this->mails->claim($this->mails->documentIssued((string) $id, afinaMailOrder())->id, 'fakturoid', afinaMailOrder()))->not->toBeNull();
});

it('does not thank while an invoice of the order is recorded and not decided yet', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $before = ($this->thanks)(payment: 'pay_1', invoiceFollows: false);
    $id = ($this->document)();

    expect(($this->thanks)(payment: 'pay_2', invoiceFollows: false)->reason)->toBe(BuyerMail::INVOICE_COVERS)
        ->and($this->mails->claim($before->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($before->id)->reason)->toBe(BuyerMail::INVOICE_COVERS)
        ->and($this->mails->documentIssued($id, afinaMailOrder())->status)->toBe(BuyerMail::WAITING);
});

it('thanks when the recorded invoice will not be e-mailed', function (array $document, array $settings = [], string $lifecycle = DocumentStatus::ISSUED) {
    afinaMailSettings($settings + AFINA_MAILS_BY_SERVICE);
    ($this->document)($document, $lifecycle);

    expect(($this->thanks)(invoiceFollows: false)->status)->toBe(BuyerMail::WAITING);
})->with([
    'invoices are off' => [[], ['invoice' => ['on' => false, 'sender' => null]]],
    'a proforma' => [['kind' => LegalDocument::ADVANCE_INVOICE]],
    'a draft' => [[], [], DocumentStatus::DRAFT],
    'too old' => [['issuedAt' => Carbon::now()->subDays(4)]],
    'of another order first' => [['links' => [DocumentLink::order('scommerce', '43'), DocumentLink::order('scommerce', '42')]]],
]);

it('thanks for a payment when no invoice is e-mailed', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $this->mails->documentIssued(($this->document)(), afinaMailOrder(), madeByPerson: true);

    expect(($this->thanks)()->status)->toBe(BuyerMail::WAITING)
        ->and($this->mails->paymentCaptured('pay_9', afinaMailOrder(), 'zoho', '', Carbon::now()->subDays(8))->reason)->toBe(BuyerMail::HISTORY)
        ->and($this->mails->paymentCaptured('pay_8', afinaMailOrder(), 'zoho', '', Carbon::now()->subDays(5))->status)->toBe(BuyerMail::WAITING)
        ->and($this->mails->paymentCaptured('pay_A', afinaMailOrder('43'), 'zoho', '', Carbon::now(), invoiceFollows: true)->reason)->toBe(BuyerMail::INVOICE_COVERS);
    foreach ($this->fakes as $fake) {
        $fake->issues = false;
    }

    expect($this->mails->paymentCaptured('pay_a', afinaMailOrder('43'), 'zoho', '', Carbon::now())->status)->toBe(BuyerMail::WAITING);
});

it('does not send about a document that is gone or to an address that is gone when it is claimed', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    [$first, $second] = [$this->mails->documentIssued(($this->document)(), afinaMailOrder()), $this->mails->documentIssued(($this->document)(), afinaMailOrder())];
    DB::table('afina_documents')->where('uuid', $first->occasion)->update(['restricted_at' => Carbon::now()]);

    expect($this->mails->claim($first->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($first->id)->reason)->toBe(BuyerMail::DOCUMENT_GONE)
        ->and($this->mails->claim($second->id, 'fakturoid', afinaMailOrder(email: '')))->toBeNull()
        ->and($this->mails->find($second->id)->reason)->toBe(BuyerMail::NO_ADDRESS);
});

it('refuses another order, an unknown document and an open transaction', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)(['links' => [DocumentLink::order('scommerce', '42'), DocumentLink::order('scommerce', '43')]]);
    $mail = $this->mails->documentIssued($id, afinaMailOrder());

    expect(fn () => $this->mails->documentIssued($id, afinaMailOrder('43')))->toThrow(BuyerMailException::class)
        ->and(fn () => $this->mails->documentIssued('none', afinaMailOrder()))->toThrow(BuyerMailException::class)
        ->and(fn () => $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder('43')))->toThrow(BuyerMailException::class)
        ->and(fn () => ($this->thanks)(payment: str_repeat('p', 192)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DB::transaction(fn () => $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder())))->toThrow(BuyerMailException::class)
        ->and($this->mails->claim('none', 'fakturoid', afinaMailOrder()))->toBeNull();
});

it('holds the longest values in its columns', function () {
    afinaMailSettings(['payment_thanks' => ['on' => true, 'sender' => 'service']]);
    $address = str_repeat('a', 64) . '@' . implode('.', [str_repeat('b', 60), str_repeat('c', 60), str_repeat('d', 60), 'test']);
    $provider = 'p' . str_repeat('x', 63);
    $this->app->make(BuyerMailSenders::class)->register(new AfinaFakeMailSender($provider));
    $payment = str_repeat('é', 191);
    $mail = $this->mails->paymentCaptured($payment, afinaMailOrder(str_repeat('9', 191), $address), $provider, str_repeat('c', 64), Carbon::now(), invoiceFollows: false, zone: 'America/Argentina/ComodRivadavia');
    $claim = $this->mails->claim($mail->id, $provider, afinaMailOrder(str_repeat('9', 191), $address));
    $end = $this->mails->unknown($mail->id, $claim->token, str_repeat('E', 64));

    expect($end)->toMatchObject(['occasion' => $payment, 'provider' => $provider, 'connectionId' => str_repeat('c', 64), 'status' => BuyerMail::UNCONFIRMED, 'errorCode' => str_repeat('E', 64), 'zone' => 'America/Argentina/ComodRivadavia'])
        ->and($end->addressMasked)->toBe('a***' . substr($address, 64))
        ->and(BuyerMails::masked('ž@' . str_repeat('b', 300)))->toStartWith('ž***@b')->toHaveLength(254);
});

it('keeps no address without an erasure pepper', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $file = ErasurePepper::defaultFile();
    rename($file, $file . '.off');

    try {
        $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
        $claim = $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder());
    } finally {
        rename($file . '.off', $file);
    }

    expect($claim->recipient)->toBe('Jana@Example.test')->and($mail->addressMasked)->toBeNull()->and(($this->row)($mail->id)->address_hash)->toBeNull();
});

it('removes the address with the subject and keeps the e-mail from being sent', function (Closure $subject) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $sent = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $claim = $this->mails->claim($sent->id, 'fakturoid', afinaMailOrder());
    $waiting = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $other = $this->mails->documentIssued(($this->document)(['links' => [DocumentLink::order('scommerce', '43')]]), afinaMailOrder('43', 'petr@example.test'));
    $data = new SubjectData();
    $found = $data->export($subject())['locations']['buyer_mails'];
    $result = $data->erase($subject(), 'dpo', 'request');

    expect(array_column($found, 'uuid'))->toBe([$sent->id, $waiting->id])->and($found[0])->not->toHaveKeys(['token', 'address_hash'])
        ->and($result['summary']['buyer_mails'])->toBe(2)
        ->and($this->mails->find($waiting->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED, 'addressMasked' => null])
        ->and($this->mails->sent($sent->id, $claim->token))->toMatchObject(['status' => BuyerMail::SENT, 'addressMasked' => null])
        ->and(DB::table(BuyerMails::TABLE)->whereNotNull('address_hash')->pluck('uuid')->all())->toBe([$other->id]);
})->with([
    'named by the address' => [fn () => new SubjectSelector([], ['JANA@example.test'])],
    'named by the order' => [fn () => new SubjectSelector([['type' => 'order', 'id' => '42']])],
]);

it('does not mail a buyer who was erased before', function (Closure $subject, string $email) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    (new SubjectData())->erase($subject(), 'dpo', 'request');
    $order = afinaMailOrder(email: $email);
    $invoice = $this->mails->documentIssued(($this->document)(), $order);
    $thanks = $this->mails->paymentCaptured('pay_1', $order, 'fakturoid', 'c1', Carbon::now(), invoiceFollows: false);
    $other = $this->mails->documentIssued(($this->document)(['links' => [DocumentLink::order('scommerce', '43')]]), afinaMailOrder('43', 'petr@example.test'));

    expect($invoice)->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED, 'addressMasked' => null])
        ->and($thanks)->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED, 'addressMasked' => null])
        ->and($this->mails->claim($invoice->id, 'fakturoid', $order))->toBeNull()
        ->and($other->status)->toBe(BuyerMail::WAITING)
        ->and(DB::table(BuyerMails::TABLE)->whereNotNull('address_hash')->pluck('uuid')->all())->toBe([$other->id]);
})->with([
    'by the address, claimed then' => [fn () => new SubjectSelector([], ['JANA@example.test']), 'Jana@Example.test'],
    'by the order, with another address now' => [fn () => new SubjectSelector([['type' => 'order', 'id' => '42']]), 'new@example.test'],
    'by the order of its shop' => [fn () => new SubjectSelector([['type' => 'order', 'id' => '42', 'source' => 'scommerce']]), 'new@example.test'],
]);

it('knows an erased customer by the account of the order, and an order from a customer of the same number', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    (new SubjectData())->erase(new SubjectSelector([['type' => 'evo_user', 'id' => '43']]), 'dpo', 'request');

    expect($this->mails->documentIssued(($this->document)(), afinaMailOrder(customer: '43'))->reason)->toBe(BuyerMail::ERASED)
        ->and($this->mails->documentIssued(($this->document)(['links' => [DocumentLink::order('scommerce', '43')]]), afinaMailOrder('43', customer: '7'))->status)->toBe(BuyerMail::WAITING);
});

it('mails a buyer who orders again after an erasure, until the next one', function (Closure $subject, ?string $customer) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $old = afinaMailOrder('42', customer: $customer);
    $second = fn () => ($this->document)(['links' => [DocumentLink::order('scommerce', '43')]]);
    Carbon::setTestNow(Carbon::now()->addMinute());
    (new SubjectData())->erase($subject(), 'dpo', 'request');
    Carbon::setTestNow(Carbon::now()->addMinute());
    $new = afinaMailOrder('43', customer: $customer);
    $mail = $this->mails->documentIssued($second(), $new);

    expect($this->mails->documentIssued(($this->document)(), $old)->reason)->toBe(BuyerMail::ERASED)
        ->and($mail->status)->toBe(BuyerMail::WAITING)
        ->and($this->mails->claim($mail->id, 'fakturoid', $new))->not->toBeNull();
    // Near the erasure: what tidy() clears is about older orders only.
    $this->mails->tidy();
    expect(($this->row)($mail->id)->address_hash)->not->toBeNull();

    Carbon::setTestNow(Carbon::now()->addMinute());
    (new SubjectData())->erase($subject(), 'dpo', 'again');
    expect($this->mails->documentIssued($second(), $new)->reason)->toBe(BuyerMail::ERASED);
})->with([
    'by the address' => [fn () => new SubjectSelector([], ['JANA@example.test']), null],
    'by the account' => [fn () => new SubjectSelector([['type' => 'evo_user', 'id' => '7']]), '7'],
]);

it('never mails about an erased order, nor when the time of an order or of an old mark does not prove a new one', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']], ['jana@example.test']), 'dpo', 'request');
    Carbon::setTestNow(Carbon::now()->addHour());
    $ask = fn (string $id, ?string $placed = null) => $this->mails->documentIssued(($this->document)(['links' => [DocumentLink::order('scommerce', $id)]]),
        $placed === null ? afinaMailOrder($id) : afinaMailOrder($id)->withCreatedAt($placed));

    expect($ask('42')->reason)->toBe(BuyerMail::ERASED)
        ->and($ask('43', '2027-01-15 10:00:00')->reason)->toBe(BuyerMail::ERASED)
        ->and($ask('44')->status)->toBe(BuyerMail::WAITING);

    // The shop kept no creation time: the mapper gives the time it read the order.
    $row = ['id' => 48, 'created_at' => null, 'currency' => 'EUR', 'cost' => 1, 'status' => 1, 'meta' => ['integration' => ['environment' => 'test']],
        'user_info' => ['email' => 'jana@example.test']];
    $unknown = (new Elcreator\aFina\SCommerce\OrderMapper())->snapshot($row, 1)->withRevision(2);
    expect($unknown->createdAtKnown)->toBeFalse()
        ->and((new Elcreator\aFina\SCommerce\OrderMapper())->snapshot(['created_at' => '2027-01-15 10:00:00'] + $row, 1)->createdAtKnown)->toBeTrue()
        ->and($this->mails->documentIssued(($this->document)(['links' => [DocumentLink::order('scommerce', '48')]]), $unknown)->reason)->toBe(BuyerMail::ERASED);

    // A mark of an older aFina has only the local time of a website whose zone may have changed; one without a time stays forever.
    DB::table('afina_erasure_marks')->update(['erased_ts' => null]);
    expect($ask('45')->reason)->toBe(BuyerMail::ERASED);
    Carbon::setTestNow(Carbon::now()->addHours(26));
    expect($ask('47')->status)->toBe(BuyerMail::WAITING);
    DB::table('afina_erasure_marks')->update(['created_at' => null]);
    expect($ask('46')->reason)->toBe(BuyerMail::ERASED);
});

it('does not revive or claim an e-mail to a buyer who was erased meanwhile', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $this->fakturoid->problem = 'PLAN_TOO_LOW';
    $cannot = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $elsewhere = $this->mails->documentIssued(($this->document)(['links' => [DocumentLink::order('scommerce', '43')]]), afinaMailOrder('43'));
    $this->fakturoid->problem = null;
    $refused = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    $claim = $this->mails->claim($refused->id, 'fakturoid', afinaMailOrder());
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']], ['jana@example.test']), 'dpo', 'request');

    expect($this->mails->find($cannot->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED, 'errorCode' => null])
        // The erasure could not know this row: it holds no address.
        ->and($this->mails->find($elsewhere->id)->reason)->toBe(BuyerMail::SERVICE_CANNOT)
        ->and($this->mails->documentIssued($elsewhere->occasion, afinaMailOrder('43')))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED])
        ->and($this->mails->refused($refused->id, $claim->token, 'BUSY', Carbon::now())->status)->toBe(BuyerMail::WAITING);
    DB::table('afina_documents')->update(['restricted_at' => null]); // only the marks are left to tell

    expect($this->mails->claim($refused->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($refused->id))->toMatchObject(['reason' => BuyerMail::ERASED, 'addressMasked' => null])
        ->and(DB::table(BuyerMails::TABLE)->whereNotNull('address_hash')->count())->toBe(0);
});

it('keeps no address and sends nothing when the buyer is erased at the same moment', function (string $step) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)();
    $mail = $step === 'claim' ? $this->mails->documentIssued($id, afinaMailOrder()) : null;
    $armed = true;
    // The marks are committed after this worker looked for them, right before it writes.
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $step) {
        $sql = afinaPlainSql(strtolower($sql));
        if ($armed && str_contains($sql, 'afina_buyer_mails') && ($step === 'claim' ? str_contains($sql, 'attempts + 1') : str_starts_with($sql, 'insert'))) {
            $armed = false;
            (new Elcreator\aFina\Privacy\Erasures())->remember('00000000-0000-4000-8000-000000000001', ['jana@example.test']);
        }
    });
    $claim = $mail === null ? null : $this->mails->claim($mail->id, 'fakturoid', afinaMailOrder());
    $mail = $mail === null ? $this->mails->documentIssued($id, afinaMailOrder()) : $this->mails->find($mail->id);

    expect($armed)->toBeFalse()->and($claim)->toBeNull()
        ->and($mail)->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED, 'addressMasked' => null])
        ->and(($this->row)($mail->id)->address_hash)->toBeNull();
})->with(['decide', 'claim']);

it('clears an e-mail that was decided while its buyer was being erased, but not one about a newer order', function (bool $newer) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)(['links' => [DocumentLink::order('scommerce', '43')]]);
    $late = null;
    // The erasure has looked for e-mails already, and its marks are not committed yet.
    DB::connection()->beforeExecuting(function (string $sql) use (&$late, $id, $newer) {
        if ($late === null && str_starts_with(afinaPlainSql(strtolower($sql)), 'insert into afina_erasures')) {
            $late = false;
            $mail = ['environment' => 'test', 'source' => 'scommerce', 'local_type' => 'order', 'local_id' => '43', 'purpose' => 'invoice', 'occasion' => $id];
            $late = (string) Illuminate\Support\Str::uuid();
            DB::table(BuyerMails::TABLE)->insert($mail + ['uuid' => $late, 'provider' => 'fakturoid', 'sender' => 'service', 'status' => BuyerMail::WAITING, 'happened_ts' => 1, 'decided_ts' => 1,
                'due_ts' => 1, 'give_up_ts' => Carbon::now()->getTimestamp() + 3600, 'address_masked' => 'J***@Example.test',
                'ordered_ts' => Carbon::now()->getTimestamp() + ($newer ? 5 : -5),
                'address_hash' => (new Elcreator\aFina\Privacy\Erasures())->hash('jana@example.test')]);
        }
    });
    (new SubjectData())->erase(new SubjectSelector([], ['jana@example.test']), 'dpo', 'request');

    expect($this->mails->find((string) $late))->toMatchObject($newer ? ['status' => BuyerMail::WAITING, 'reason' => null]
        : ['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::ERASED, 'addressMasked' => null])
        ->and(($this->row)($late)->address_hash === null)->toBe(!$newer);
})->with(['older order' => [false], 'newer order' => [true]]);

it('finishes an erasure whose process ended before it cleared an e-mail decided meanwhile', function (SubjectSelector $subject, string $order, bool $known) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    ($this->document)(['links' => [DocumentLink::order('scommerce', '42')]]);
    (new SubjectData())->erase($subject, 'dpo', 'request');
    $put = function (string $order, string $email) {
        DB::table(BuyerMails::TABLE)->insert(['uuid' => $id = (string) Illuminate\Support\Str::uuid(), 'environment' => 'test', 'source' => 'scommerce', 'local_type' => 'order', 'local_id' => $order,
            'purpose' => 'invoice', 'occasion' => "doc-{$order}", 'provider' => 'fakturoid', 'sender' => 'service', 'status' => BuyerMail::SENT, 'happened_ts' => 1,
            $order === '43' ? 'claimed_ts' : 'due_ts' => Carbon::now()->getTimestamp(), 'decided_ts' => $order === '43' ? 1 : Carbon::now()->getTimestamp(), 'give_up_ts' => 1, 'address_masked' => 'x***@example.test',
            'address_hash' => (new Elcreator\aFina\Privacy\Erasures())->hash($email)]);

        return $id;
    };
    $left = $put($order, $known ? 'jana@example.test' : 'other@example.test');
    $another = $put('77', 'petr@example.test');
    Carbon::setTestNow(Carbon::now()->addDays(2));
    $this->mails->tidy();

    expect(($this->row)($left))->toMatchObject(['address_masked' => null, 'address_hash' => null, 'status' => BuyerMail::SENT])
        ->and(($this->row)($another)->address_masked)->toBe('x***@example.test');
})->with([
    'by the address, claimed then' => [fn () => new SubjectSelector([], ['jana@example.test']), '43', true],
    'by the order, decided then' => [fn () => new SubjectSelector([['type' => 'order', 'id' => '42']]), '42', false],
]);

it('thanks for a payment when the invoice e-mail ran out of time and nobody looked at it since', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $invoice = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    Carbon::setTestNow(Carbon::now()->addDays(4));

    expect(($this->row)($invoice->id)->status)->toBe(BuyerMail::WAITING)
        ->and(($this->thanks)(payment: 'pay_9', invoiceFollows: false)->status)->toBe(BuyerMail::WAITING);
});

it('decides nothing while it cannot tell whether the buyer was erased', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $mail = $this->mails->documentIssued(($this->document)(), afinaMailOrder());
    (new SubjectData())->erase(new SubjectSelector([], ['petr@example.test']), 'dpo', 'request');
    $id = ($this->document)();
    $file = ErasurePepper::defaultFile();
    rename($file, $file . '.off');

    try {
        expect(fn () => afinaMailsOn()->documentIssued($id, afinaMailOrder()))->toThrow(ErasurePepperException::class)
            ->and(fn () => afinaMailsOn()->claim($mail->id, 'fakturoid', afinaMailOrder()))->toThrow(ErasurePepperException::class);
    } finally {
        rename($file . '.off', $file);
    }

    expect($this->mails->documentIssued($id, afinaMailOrder())->status)->toBe(BuyerMail::WAITING)
        ->and($this->mails->claim($mail->id, 'fakturoid', afinaMailOrder()))->not->toBeNull();
});

it('works without its table and creates it once', function () {
    $id = ($this->document)();
    Schema::drop(BuyerMails::TABLE);

    expect($this->mails->documentIssued($id, afinaMailOrder()))->toMatchObject(['id' => '', 'reason' => BuyerMail::NOT_READY])
        ->and(($this->thanks)()->reason)->toBe(BuyerMail::NOT_READY)
        ->and($this->mails->tidy())->toBe(0)->and($this->mails->find('x'))->toBeNull()
        ->and((new SubjectData())->counts(new SubjectSelector([['type' => 'order', 'id' => '42']]))['buyer_mails'])->toBe(0);

    $migration = require afinaPath('database/migrations/2027_01_27_000001_create_afina_buyer_mails.php');
    $migration->up();

    // Packages are told to wait until the later migrations ran too.
    expect($this->mails->documentIssued($id, afinaMailOrder())->reason)->toBe(BuyerMail::NOT_READY);

    $more = require afinaPath('database/migrations/2027_01_28_000001_add_sending_to_afina_buyer_mails.php');
    Schema::table(BuyerMails::TABLE, static fn ($table) => $table->bigInteger('reviewed_ts')->nullable()); // a run that stopped halfway
    $more->up();
    expect($this->mails->documentIssued($id, afinaMailOrder())->reason)->toBe(BuyerMail::NOT_READY);
    $resend = require afinaPath('database/migrations/2027_01_30_000001_add_resend_to_afina_buyer_mails.php');
    $ordered = require afinaPath('database/migrations/2027_02_02_000001_add_order_time_to_afina_erasures_and_buyer_mails.php');
    $resend->up();
    expect($this->mails->documentIssued($id, afinaMailOrder())->reason)->toBe(BuyerMail::NOT_READY);
    $ordered->up();
    $this->mails->documentIssued($id, afinaMailOrder());

    foreach ([$migration, $more, $resend, $ordered] as $again) {
        $again->up();
        $again->down();
    }

    expect(DB::table(BuyerMails::TABLE)->count())->toBe(1);
});

it('lets only a person change the setting and refuses what it does not know', function () {
    $setting = $this->app->make(BuyerMailSetting::class);
    $key = BuyerMailSetting::key('test');
    $check = fn (mixed $value, ?Elcreator\aFina\Settings\SettingKey $of = null) => $setting->validate($of ?? $key, $value, $setting->read($key), false);

    expect(fn () => afinaMailSettings(AFINA_MAILS_BY_SERVICE, 'mcp:5'))->toThrow(SettingException::class, 'Only a person')
        ->and($setting->value($key))->toBeNull()
        ->and(fn () => $check(['newsletter' => ['on' => true]]))->toThrow(SettingException::class)
        ->and(fn () => $check(['invoice' => ['on' => 'yes']]))->toThrow(SettingException::class)
        ->and(fn () => $check(['invoice' => ['on' => true, 'sender' => 'fakturoid']]))->toThrow(SettingException::class)
        ->and(fn () => $check([], new Elcreator\aFina\Settings\SettingKey(BuyerMailSetting::KIND, BuyerMailSetting::ID)))->toThrow(SettingException::class)
        ->and($check(null))->toBeNull()
        ->and($check(['invoice' => ['on' => true]]))->toEqual(['invoice' => ['on' => true, 'sender' => null]] + array_fill_keys(BuyerMail::PURPOSES, ['on' => false, 'sender' => null]));

    afinaMailSettings(AFINA_MAILS_BY_SERVICE);

    expect($setting->of('test', 'invoice'))->toBe(['on' => true, 'sender' => 'service', 'version' => 1])
        ->and($setting->of('live', 'invoice'))->toBe(['on' => false, 'sender' => null, 'version' => 0])
        ->and($this->app->make(SettingHistory::class)->latest($key)->revision)->toBe(1);
});

it('is wired by the service provider, and refuses a second class for a provider id', function () {
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    $senders = $app->make(BuyerMailSenders::class);
    $senders->register(new AfinaFakeMailSender('fakturoid'));
    $senders->register(new AfinaFakeMailSender('fakturoid'));

    expect($app->make(BuyerMails::class))->toBe($app->make(BuyerMails::class))->and(array_keys($senders->all()))->toBe(['fakturoid'])
        ->and(fn () => $senders->register(new AfinaFakeMailSender('afina')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $senders->register(new class implements BuyerMailSender {
            public function provider(): string
            {
                return 'fakturoid';
            }

            public function problem(string $environment, string $connectionId, string $purpose): ?string
            {
                return null;
            }
        }))->toThrow(InvalidArgumentException::class);
});

it('closes a waiting e-mail about a document somebody e-mailed without aFina', function (string $sender) {
    afinaMailSettings(array_fill_keys(BuyerMail::PURPOSES, ['on' => true, 'sender' => $sender]));
    $id = ($this->document)();
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    $told = $this->mails->documentIssued($id, afinaMailOrder(), sentElsewhere: true);

    expect($mail->status)->toBe(BuyerMail::WAITING)
        ->and($told)->toMatchObject(['id' => $mail->id, 'status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::SENT_ELSEWHERE, 'addressMasked' => null])
        // Without the word again it stays closed.
        ->and($this->mails->documentIssued($id, afinaMailOrder())->reason)->toBe(BuyerMail::SENT_ELSEWHERE)
        // Told with the decision.
        ->and($this->mails->documentIssued(($this->document)(), afinaMailOrder(), sentElsewhere: true))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::SENT_ELSEWHERE])
        ->and($this->mails->documentIssued(($this->document)(), afinaMailOrder(), madeByPerson: true, sentElsewhere: true)->reason)->toBe(BuyerMail::MADE_BY_PERSON);
})->with(['afina', 'service']);

it('does not bring back an e-mail of a service that could not send, once it was sent elsewhere', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)();
    $this->fakturoid->problem = 'PLAN_TOO_LOW';
    expect($this->mails->documentIssued($id, afinaMailOrder())->status)->toBe(BuyerMail::FAILED);
    $this->fakturoid->problem = null;

    expect($this->mails->documentIssued($id, afinaMailOrder(), sentElsewhere: true)->reason)->toBe(BuyerMail::SENT_ELSEWHERE)
        ->and($this->mails->documentIssued($id, afinaMailOrder())->status)->toBe(BuyerMail::SKIPPED);
});

it('sends again what was sent elsewhere when a person asks, whatever the package repeats', function () {
    afinaMailSettings(array_fill_keys(BuyerMail::PURPOSES, ['on' => true, 'sender' => 'afina']));
    $id = ($this->document)();
    $mail = $this->mails->documentIssued($id, afinaMailOrder(), sentElsewhere: true);
    $again = $this->mails->resend($mail->id, 'manager:7');
    $this->mails->documentIssued($id, afinaMailOrder(), sentElsewhere: true);

    expect($this->mails->find($again->id)->status)->toBe(BuyerMail::WAITING)
        ->and($this->mails->claim($again->id, BuyerMail::AFINA, afinaMailOrder()))->not->toBeNull();
});

it('leaves a claimed, sent or unclear e-mail as it is, but does not try a claimed one again', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $claim = function (string $kind = LegalDocument::INVOICE): array {
        $id = ($this->document)(['kind' => $kind]);

        return [$id, $this->mails->claim($this->mails->documentIssued($id, afinaMailOrder())->id, 'fakturoid', afinaMailOrder())];
    };
    $tell = fn (string $id) => $this->mails->documentIssued($id, afinaMailOrder(), paid: true, sentElsewhere: true)->status;

    [$id, $sent] = $claim();
    expect($tell($id))->toBe(BuyerMail::SENDING);
    $this->mails->sent($sent->id, $sent->token);
    expect($tell($id))->toBe(BuyerMail::SENT)->and($this->mails->find($sent->id)->reason)->toBeNull();

    [$id, $lost] = $claim();
    $this->mails->unknown($lost->id, $lost->token);
    expect($tell($id))->toBe(BuyerMail::UNCONFIRMED);

    [$id, $busy] = $claim();
    $tell($id);
    expect($this->mails->refused($busy->id, $busy->token, 'BUSY', Carbon::now()->addMinutes(5)))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::SENT_ELSEWHERE]);

    [$id, $proforma] = $claim(LegalDocument::ADVANCE_INVOICE);
    expect($this->mails->documentIssued($id, afinaMailOrder(), paid: true)->status)->toBe(BuyerMail::SENDING);
    $this->mails->refused($proforma->id, $proforma->token, 'BUSY', Carbon::now());
    expect($this->mails->claim($proforma->id, 'fakturoid', afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($proforma->id)->reason)->toBe(BuyerMail::PAID_ALREADY);
});

it('sends nothing when the word comes right before the claim', function (array $word, string $reason) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)(['kind' => LegalDocument::ADVANCE_INVOICE]);
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $id, $word) {
        if ($armed && str_contains($sql, 'attempts + 1')) {
            $armed = false;
            afinaMailsOn()->documentIssued($id, afinaMailOrder(), ...$word);
        }
    });

    expect($this->mails->claim($mail->id, 'fakturoid', afinaMailOrder()))->toBeNull()->and($armed)->toBeFalse()
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => $reason, 'attempts' => 0]);
})->with([[['sentElsewhere' => true], BuyerMail::SENT_ELSEWHERE], [['paid' => true], BuyerMail::PAID_ALREADY]]);

it('keeps the word when the e-mail is claimed while it is told', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)();
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    $claim = null;
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$armed, &$claim, $mail) {
        if ($armed && str_starts_with(strtolower($sql), 'update') && in_array(BuyerMail::SENT_ELSEWHERE, $bindings, true)) {
            $armed = false;
            $claim = afinaMailsOn()->claim($mail->id, 'fakturoid', afinaMailOrder());
        }
    });
    $told = $this->mails->documentIssued($id, afinaMailOrder(), sentElsewhere: true);

    expect($claim)->not->toBeNull()->and($told->status)->toBe(BuyerMail::SENDING)
        ->and($this->mails->refused($claim->id, $claim->token, 'BUSY', Carbon::now()->addMinute())->reason)->toBe(BuyerMail::SENT_ELSEWHERE);
});

it('takes the word of the worker that lost the decision', function (array $word, string $reason) {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)(['kind' => LegalDocument::ADVANCE_INVOICE]);
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $id) {
        if ($armed && str_starts_with(strtolower($sql), 'insert') && str_contains($sql, 'afina_buyer_mails')) {
            $armed = false;
            afinaMailsOn()->documentIssued($id, afinaMailOrder());
        }
    });

    expect($this->mails->documentIssued($id, afinaMailOrder(), ...$word))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => $reason])
        ->and($armed)->toBeFalse()->and(DB::table(BuyerMails::TABLE)->count())->toBe(1);
})->with([[['sentElsewhere' => true], BuyerMail::SENT_ELSEWHERE], [['paid' => true], BuyerMail::PAID_ALREADY]]);

it('does not ask for the money of a paid proforma, first or again', function () {
    afinaMailSettings(array_fill_keys(BuyerMail::PURPOSES, ['on' => true, 'sender' => 'afina']));
    $proforma = fn () => ($this->document)(['kind' => LegalDocument::ADVANCE_INVOICE]);
    expect($this->mails->documentIssued($proforma(), afinaMailOrder(), paid: true))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::PAID_ALREADY]);

    $id = $proforma();
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    $claim = $this->mails->claim($mail->id, BuyerMail::AFINA, afinaMailOrder());
    $this->mails->sent($claim->id, $claim->token);
    $again = $this->mails->resend($mail->id, 'manager:7');

    expect($this->mails->documentIssued($id, afinaMailOrder(), paid: true)->status)->toBe(BuyerMail::SENT)
        ->and($this->mails->find($again->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::PAID_ALREADY])
        ->and(fn () => $this->mails->resend($again->id, 'manager:7'))->toThrow(BuyerMailException::class, 'paid already')
        ->and(BuyerMails::repeatable(($this->row)($again->id)))->toBeFalse();
});

it('does not send a proforma again that was told as paid while a person asked for it', function () {
    afinaMailSettings(array_fill_keys(BuyerMail::PURPOSES, ['on' => true, 'sender' => 'afina']));
    $id = ($this->document)(['kind' => LegalDocument::ADVANCE_INVOICE]);
    $mail = $this->mails->documentIssued($id, afinaMailOrder(), backfill: true);
    $again = $this->mails->resend($mail->id, 'manager:7');
    // As when the word was written before the new row was committed.
    DB::table(BuyerMails::TABLE)->where('uuid', $mail->id)->update(['paid_ts' => Carbon::now()->getTimestamp()]);

    expect($this->mails->claim($again->id, BuyerMail::AFINA, afinaMailOrder()))->toBeNull()
        ->and($this->mails->find($again->id)->reason)->toBe(BuyerMail::PAID_ALREADY);
});

it('keeps an erased e-mail erased whatever the package tells', function () {
    afinaMailSettings(AFINA_MAILS_BY_SERVICE);
    $id = ($this->document)(['kind' => LegalDocument::ADVANCE_INVOICE]);
    $mail = $this->mails->documentIssued($id, afinaMailOrder());
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'dpo', 'request');

    $this->mails->documentIssued($id, afinaMailOrder(), paid: true, sentElsewhere: true);
    expect($this->mails->find($mail->id)->reason)->toBe(BuyerMail::ERASED);
});
