<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../buyermail.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailReviews;
use Elcreator\aFina\BuyerMail\BuyerMailRun;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\BuyerMailTransport;
use Elcreator\aFina\BuyerMail\MailClaim;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\BuyerMail\MailTemplate;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\BuyerMail\SendsBuyerMail;
use Elcreator\aFina\BuyerMail\SiteMailTransport;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Settings\SettingRecorder;
use Illuminate\Support\Facades\DB;

/** A connector aFina calls when its service is to send. */
final class AfinaCallableSender implements SendsBuyerMail
{
    /** @var list<MailClaim> */
    public array $claims = [];
    public MailOutcome|Throwable|null $outcome = null;

    public function provider(): string
    {
        return 'zoho';
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        return null;
    }

    public function send(MailClaim $claim, OrderSnapshot $order): MailOutcome
    {
        $this->claims[] = $claim;

        return $this->outcome instanceof Throwable ? throw $this->outcome : $this->outcome ?? MailOutcome::sent();
    }
}

/** A connector that is asked for the PDF of its documents. */
final class AfinaPdfSender implements Elcreator\aFina\BuyerMail\ProvidesDocumentFile
{
    /** @var list<array{string, int}> the document and the depth of transactions */
    public array $asked = [];
    public ?Throwable $throw = null;

    public function provider(): string
    {
        return 'fakturoid';
    }

    public function problem(string $environment, string $connectionId, string $purpose): ?string
    {
        return null;
    }

    public function provideFile(BuyerMail $mail): void
    {
        $this->asked[] = [$mail->occasion, DB::transactionLevel()];
        $this->throw !== null && throw $this->throw;
    }
}

const AFINA_MAILS_BY_AFINA = ['invoice' => ['on' => true, 'sender' => 'afina'], 'proforma' => ['on' => true, 'sender' => 'afina'],
    'correction' => ['on' => true, 'sender' => 'afina'], 'payment_thanks' => ['on' => true, 'sender' => 'afina']];

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaBoot());
    afinaIssuers('fakturoid', 'zoho');
    $this->app->singleton(BuyerMailSetting::class, static fn ($app) => new BuyerMailSetting($app->make(SettingRecorder::class)));
    $this->app->instance(BuyerMailSenders::class, $this->senders = new BuyerMailSenders());
    $this->mails = afinaMailsOn();
    $this->transport = new AfinaFakeMailTransport();
    $this->orders = new AfinaMailOrders();
    $this->orders->orders['42'] = afinaMailOrder();
    AfinaTestCore::$config['site_name'] = 'Shop';
    $this->runner = fn (?BuyerMailTransport $transport = null) => new BuyerMailRun($this->mails, $this->senders, $transport ?? $this->transport, afinaDocQueries(), afinaDocFiles(), fn () => $this->orders);
    $this->run = fn () => ($this->runner)()->run();
    $this->pdf = static fn (string $content = '%PDF-1.7 one', string $role = DocumentFile::ORIGINAL) => afinaDocFiles()->put($content, $role, 'application/pdf', 'x.pdf');
    $this->document = function (mixed ...$with): string {
        static $n = 0;
        $n++;

        return afinaDocRegistry()->record(afinaDocInvoice(...$with + ['provider' => 'fakturoid', 'connectionId' => 'c1', 'externalId' => "f-{$n}", 'number' => "F/{$n}", 'format' => LegalDocument::PDF,
            'lifecycle' => DocumentStatus::ISSUED, 'files' => [($this->pdf)()]]))->document->id;
    };
    $this->issued = fn (string $id, mixed ...$more) => $this->mails->documentIssued($id, afinaMailOrder(), ...$more);
    $this->reviews = new BuyerMailReviews($this->mails);
    afinaMailSettings(AFINA_MAILS_BY_AFINA);
});

afterEach(function () {
    Carbon::setTestNow();
    unset(AfinaTestCore::$config['site_name'], AfinaTestCore::$config['s_lang_default']);
});

it('sends an e-mail of aFina once, with the PDF', function () {
    AfinaTestCore::$config['s_lang_default'] = 'sk';
    $mail = ($this->issued)(($this->document)(), paid: true);
    $report = ($this->run)();
    ($this->run)();

    expect($report)->toBe(['sent' => 1, 'not_sent' => 0, 'unclear' => 0])->and($this->transport->messages)->toHaveCount(1)
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SENT, 'paid' => true, 'attempts' => 1])
        ->and($this->transport->messages[0])->toMatchObject(['id' => $mail->id, 'recipient' => 'Jana@Example.test', 'attachment' => '%PDF-1.7 one'])
        ->and($this->transport->messages[0]->languages)->toContain('sk', 'en')
        ->and($this->transport->messages[0]->attachmentName)->toMatch('/^F-\d+\.pdf$/')
        ->and($this->transport->messages[0]->params)->toMatchArray(['PAID' => true, 'ATTACHED' => true, 'DOCUMENT_URL' => '', 'TOTAL' => '123.00 EUR', 'ISSUE_DATE' => '2027-01-15', 'SHOP_NAME' => 'Shop']);
});

it('gives every value the templates know', function (array $with, string $purpose) {
    ($this->issued)(($this->document)(...$with));
    ($this->run)();
    $given = array_keys($this->transport->messages[0]->params);
    $known = [...MailTemplate::PARAMS[$purpose], ...MailTemplate::FLAGS[$purpose]];
    sort($given);
    sort($known);

    expect($this->transport->messages[0]->purpose)->toBe($purpose)->and($given)->toBe($known);
})->with([
    [[], 'invoice'],
    [['kind' => LegalDocument::ADVANCE_INVOICE], 'proforma'],
    [['kind' => LegalDocument::CREDIT_NOTE], 'correction'],
]);

it('names the invoice a correction corrects, and the date to pay a proforma by', function () {
    $invoice = ($this->document)();
    ($this->issued)(($this->document)(kind: LegalDocument::CREDIT_NOTE, number: 'C-1', links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($invoice, 'corrects')]));
    ($this->issued)(($this->document)(kind: LegalDocument::ADVANCE_INVOICE, number: 'P-1', dates: new DocumentDates('Europe/Bratislava', issue: '2027-01-15', payment: '2027-01-29')));
    ($this->run)();

    expect($this->transport->messages[0]->params)->toMatchArray(['CORRECTION_NUMBER' => 'C-1', 'INVOICE_NUMBER' => afinaDocQueries()->find($invoice)->number])
        ->and($this->transport->messages[1]->params)->toMatchArray(['PROFORMA_NUMBER' => 'P-1', 'DUE_DATE' => '2027-01-29']);
});

it('says paid only when the package told so', function (array $first, ?array $then, bool $paid) {
    $id = ($this->document)();
    ($this->issued)($id, ...$first);
    $then !== null && ($this->issued)($id, ...$then);
    Carbon::setTestNow(Carbon::now()->addSeconds(BuyerMails::PAID_WAIT_SECONDS));
    ($this->run)();

    expect($this->transport->messages[0]->params['PAID'])->toBe($paid);
})->with([
    'not told' => [[], null, false],
    'told' => [['paid' => true], null, true],
    'told although it was to wait' => [['awaitsPayment' => true, 'paid' => true], null, true],
    'waited in vain' => [['awaitsPayment' => true], null, false],
    'paid while it waited' => [['awaitsPayment' => true], [], true],
    'given up waiting' => [['awaitsPayment' => true], ['paid' => false], false],
    'told later' => [[], ['paid' => true], true],
]);

it('waits for the payment before it sends', function () {
    ($this->issued)(($this->document)(), awaitsPayment: true);

    expect(($this->run)())->toBe(['sent' => 0, 'not_sent' => 0, 'unclear' => 0]);
});

it('links the document when there is no PDF, and waits while there is neither', function () {
    $id = ($this->document)(files: []);
    $mail = ($this->issued)($id);

    expect(($this->run)()['not_sent'])->toBe(1)
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => BuyerMail::RETRY, 'errorCode' => 'NO_FILE_OR_LINK', 'attempts' => 0]);

    $this->app->instance(Elcreator\aFina\Security\Crypt::class, new Elcreator\aFina\Security\Crypt(Elcreator\aFina\Security\Crypt::generateKey()));
    afinaDocRegistry()->setBuyerLink($id, 'https://app.example.test/p/secret-1');
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    ($this->run)();

    expect($this->transport->messages[0])->toMatchObject(['attachmentName' => null, 'attachment' => ''])
        ->and($this->transport->messages[0]->params)->toMatchArray(['ATTACHED' => false, 'DOCUMENT_URL' => 'https://app.example.test/p/secret-1'])
        ->and(json_encode(DB::table(BuyerMails::TABLE)->get()))->not->toContain('secret-1');
});

it('does not attach a file that was changed on the disk', function () {
    $file = ($this->pdf)();
    $mail = ($this->issued)(($this->document)(files: [$file]));
    $this->app->make('filesystem')->disk($file->disk)->put($file->path, '%PDF-1.7 two');
    ($this->run)();

    expect($this->transport->messages)->toBe([])->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::WAITING, 'errorCode' => 'FILE_UNREADABLE']);
});

it('attaches the rendering when the original cannot be read', function () {
    $file = ($this->pdf)();
    ($this->issued)(($this->document)(files: [$file, ($this->pdf)('%PDF-1.7 rendering', DocumentFile::VISUAL)]));
    $this->app->make('filesystem')->disk($file->disk)->put($file->path, '%PDF-1.7 two');
    ($this->run)();

    expect($this->transport->messages)->toHaveCount(1)->and($this->transport->messages[0]->attachment)->toBe('%PDF-1.7 rendering');
});

it('looks at the document and the order again right before it sends', function (Closure $meanwhile, string $reason) {
    $id = ($this->document)();
    $mail = ($this->issued)($id);
    $meanwhile->call($this, $id);
    ($this->run)();

    expect($this->transport->messages)->toBe([])->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => $reason, 'addressMasked' => null]);
})->with([
    'cancelled' => [fn (string $id) => DB::table('afina_documents')->where('uuid', $id)->update(['lifecycle' => DocumentStatus::CANCELLED]), BuyerMail::DOCUMENT_GONE],
    'void in the service' => [fn (string $id) => afinaDocRegistry()->observe($id, DocumentObservation::voided(new ObservedBy('tests.poll', seenAt: '2027-01-15T09:00:00.000Z'))), BuyerMail::DOCUMENT_GONE],
    'erased' => [fn () => (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'dpo', 'request'), BuyerMail::ERASED],
    'an order without an address' => [fn () => $this->orders->orders['42'] = afinaMailOrder('42', null), BuyerMail::NO_ADDRESS],
]);

it('tries a passing refusal again, later each time, and a lasting one never', function () {
    $mail = ($this->issued)(($this->document)());
    $this->transport->outcomes = [MailOutcome::refused('SENDMAIL_FAILED', true), MailOutcome::refused('SENDMAIL_FAILED', true), MailOutcome::refused('ADDRESS_NOT_SUPPORTED')];
    ($this->run)();
    $start = Carbon::now()->getTimestamp();
    $first = $this->mails->find($mail->id);
    ($this->run)();

    expect($first)->toMatchObject(['status' => BuyerMail::WAITING, 'errorCode' => 'SENDMAIL_FAILED'])->and($first->dueAt->getTimestamp() - $start)->toBe(300)
        ->and($this->transport->messages)->toHaveCount(1);

    Carbon::setTestNow(Carbon::now()->addSeconds(300));
    ($this->run)();
    expect($this->mails->find($mail->id)->dueAt->getTimestamp() - $start)->toBe(900);

    Carbon::setTestNow(Carbon::now()->addSeconds(600));
    ($this->run)();
    expect($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::FAILED, 'reason' => BuyerMail::REFUSED, 'errorCode' => 'ADDRESS_NOT_SUPPORTED', 'attempts' => 3]);
});

it('never sends again after a lost answer, and asks a person', function (MailOutcome|Throwable $outcome, string $code) {
    $mail = ($this->issued)(($this->document)());
    $this->transport->outcomes = [$outcome];

    expect(($this->run)()['unclear'])->toBe(1);
    Carbon::setTestNow(Carbon::now()->addDay());
    ($this->run)();
    $item = $this->reviews->open(1)[0];

    expect($this->transport->messages)->toHaveCount(1)->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::UNCONFIRMED, 'errorCode' => $code])
        ->and($this->reviews->openCount())->toBe(1)->and($item->id)->toBe($mail->id)->and($item->details)->toMatchArray(['email' => 'invoice', 'sender' => 'afina', 'code' => $code])
        ->and(json_encode($item->toArray()))->not->toContain('Example.test');
})->with([
    'the mail server did not answer' => [MailOutcome::unknown('SMTP_NO_ANSWER'), 'SMTP_NO_ANSWER'],
    'the mailer broke off' => [new RuntimeException('to Jana@Example.test'), 'EXCEPTION'],
]);

it('asks a person about an e-mail whose run ended in the middle', function () {
    $mail = ($this->issued)(($this->document)());
    $this->mails->claim($mail->id, BuyerMail::AFINA, afinaMailOrder());
    Carbon::setTestNow(Carbon::now()->addSeconds(BuyerMails::LEASE_SECONDS + 1));
    ($this->run)();

    expect($this->transport->messages)->toBe([])->and($this->reviews->find($mail->id))->not->toBeNull();
});

it('closes the review with what a person found out, and sends nothing', function (string $action, string $status, ?string $reason) {
    $mail = ($this->issued)(($this->document)());
    $this->transport->outcomes = [MailOutcome::unknown('SMTP_NO_ANSWER')];
    ($this->run)();

    expect(fn () => $this->reviews->resolve($mail->id, 'manager:7', ''))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolveWith($mail->id, 'again', 'manager:7', ''))->toThrow(ReviewException::class)
        ->and(array_map(static fn ($a) => $a->peopleOnly, $this->reviews->find($mail->id)->actions))->toBe([true, true, true]);

    $this->reviews->resolveWith($mail->id, $action, 'manager:7', 'asked Jana');
    Carbon::setTestNow(Carbon::now()->addHour());
    ($this->run)();
    $row = DB::table(BuyerMails::TABLE)->where('uuid', $mail->id)->first();

    expect($this->mails->find($mail->id))->toMatchObject(['status' => $status, 'reason' => $reason])->and($this->transport->messages)->toHaveCount(1)
        ->and([$row->reviewed_by, $row->review_reason])->toBe(['manager:7', 'asked Jana'])->and($this->reviews->openCount())->toBe(0)
        ->and(fn () => $this->reviews->resolveWith($mail->id, $action, 'manager:7', ''))->toThrow(ReviewException::class);

    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'dpo', 'request');
    expect(DB::table(BuyerMails::TABLE)->where('uuid', $mail->id)->value('review_reason'))->toBeNull();
})->with([['was_sent', BuyerMail::SENT, null], ['not_sent', BuyerMail::FAILED, BuyerMail::NOT_SENT]]);

it('never takes the order of another shop or type for the one of the e-mail', function () {
    $foreign = ($this->issued)(($this->document)());
    $this->orders->orders['42'] = afinaMailOrder('43');
    $renewal = $this->mails->documentIssued(($this->document)(links: [DocumentLink::order('scommerce', '42', 'x_renewal')]), afinaMailOrder(), orderType: 'x_renewal');
    ($this->run)();

    expect($this->transport->messages)->toBe([])
        ->and($this->mails->find($foreign->id))->toMatchObject(['status' => BuyerMail::WAITING, 'errorCode' => 'OTHER_ORDER'])
        ->and($this->mails->find($renewal->id))->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => null, 'attempts' => 0]);
});

it('leaves an e-mail to the shop that has its order when this one has none with the id', function () {
    $mail = ($this->issued)(($this->document)());
    $here = $this->orders->orders;
    $this->orders->orders = [];
    ($this->run)();

    expect($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => null, 'errorCode' => BuyerMail::ORDER_UNKNOWN, 'attempts' => 0]);

    // It stayed due, so the order in which the shops look does not matter.
    $this->orders->orders = $here;
    ($this->run)();
    expect($this->mails->find($mail->id)->status)->toBe(BuyerMail::SENT);
});

it('sends its own e-mails behind more than a batch of another shop', function () {
    foreach (range(1, 60) as $n) {
        ($this->issued)(($this->document)());
    }
    DB::table(BuyerMails::TABLE)->update(['local_id' => '99']);
    Carbon::setTestNow(Carbon::now()->addSecond());
    $own = ($this->issued)(($this->document)());

    expect(($this->run)())->toBe(['sent' => 1, 'not_sent' => 60, 'unclear' => 0])->and($this->mails->find($own->id)->status)->toBe(BuyerMail::SENT);
});

it('knows that the payment came although the e-mail could not be prepared in between', function () {
    $file = ($this->pdf)();
    $id = ($this->document)(files: [$file]);
    $mail = ($this->issued)($id, awaitsPayment: true);
    $disk = $this->app->make('filesystem')->disk($file->disk);
    $disk->put($file->path, '%PDF-1.7 two');
    Carbon::setTestNow(Carbon::now()->addSeconds(BuyerMails::PAID_WAIT_SECONDS));
    ($this->run)();
    expect($this->mails->find($mail->id)->errorCode)->toBe('FILE_UNREADABLE');

    $disk->put($file->path, '%PDF-1.7 one');
    ($this->issued)($id);
    ($this->run)();
    expect($this->transport->messages)->toHaveCount(1)->and($this->transport->messages[0]->params['PAID'])->toBeTrue();
});

it('thanks for a payment that was told while the e-mail was prepared', function () {
    $id = ($this->document)();
    ($this->issued)($id, paid: false);
    $told = false;
    // The connector's worker tells of the payment after the due e-mails were read, right before the claim.
    DB::connection()->beforeExecuting(function (string $sql) use (&$told, $id) {
        if (!$told && str_contains($sql, 'attempts + 1')) {
            $told = true;
            ($this->issued)($id, paid: true);
        }
    });
    ($this->run)();

    expect($told)->toBeTrue()->and($this->transport->messages)->toHaveCount(1)->and($this->transport->messages[0]->params['PAID'])->toBeTrue();
});

it('lets one broken order wait without holding the others', function () {
    $this->orders->orders['43'] = new RuntimeException('shop is down');
    $broken = $this->mails->documentIssued(($this->document)(links: [DocumentLink::order('scommerce', '43')]), afinaMailOrder('43'));
    ($this->issued)(($this->document)());

    expect(($this->run)())->toBe(['sent' => 1, 'not_sent' => 1, 'unclear' => 0])
        ->and($this->mails->find($broken->id))->toMatchObject(['status' => BuyerMail::WAITING, 'errorCode' => 'NOT_PREPARED', 'attempts' => 0]);
});

it('calls a service that can be called, and leaves the others to their packages', function () {
    afinaMailSettings(array_map(static fn () => ['on' => true, 'sender' => 'service'], AFINA_MAILS_BY_AFINA));
    $this->senders->register($zoho = new AfinaCallableSender());
    $this->senders->register(new class implements Elcreator\aFina\BuyerMail\BuyerMailSender {
        public function provider(): string
        {
            return 'fakturoid';
        }

        public function problem(string $environment, string $connectionId, string $purpose): ?string
        {
            return null;
        }
    });
    $own = ($this->issued)(($this->document)());
    $called = ($this->issued)(($this->document)(provider: 'zoho', files: []));
    $zoho->outcome = new RuntimeException('timeout');
    ($this->run)();
    ($this->run)();

    expect($this->mails->find($own->id)->status)->toBe(BuyerMail::WAITING)->and($zoho->claims)->toHaveCount(1)
        ->and($zoho->claims[0])->toMatchObject(['id' => $called->id, 'recipient' => 'Jana@Example.test'])
        ->and($this->mails->find($called->id)->status)->toBe(BuyerMail::UNCONFIRMED)->and($this->transport->messages)->toBe([]);
});

it('sends the thanks with our text, or with the one the shop wrote', function () {
    $texts = new MailTemplateSetting($this->app->make(SettingRecorder::class));
    $cms = new AfinaMailCms();
    $this->transport = new SiteMailTransport($texts, static fn () => $cms);
    $thanks = fn (string $payment) => $this->mails->paymentCaptured($payment, afinaMailOrder(), 'fakturoid', 'c1', Carbon::now(), invoiceFollows: false);
    $mail = $thanks('pay_1');
    ($this->run)();

    expect($this->mails->find($mail->id)->status)->toBe(BuyerMail::SENT)
        ->and($cms->smtp->text())->toContain('Subject: Thank you for your payment for order ' . (afinaMailOrder()->reference ?? '42'));

    $key = MailTemplateSetting::key('payment_thanks', 'en');
    DB::transaction(static fn () => $texts->write($key, ['subject' => 'Thanks', 'body' => 'Order {{ params.ORDER_NUMBER }}'], $texts->read($key), new Elcreator\aFina\Settings\SettingDecision('manager:1')));
    $mail = $thanks('pay_2');
    ($this->run)();

    expect($this->mails->find($mail->id)->status)->toBe(BuyerMail::SENT)->and($cms->smtp->text())->toContain("Subject: Thanks\r\n");
});

it('is wired: the command every minute, the review, and a transport a package can replace', function () {
    afinaSchedule($this->app);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    Illuminate\Console\Application::forgetBootstrappers();
    $events = afinaScheduled($this->app, 'afina:buyer-mails:send');

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('* * * * *')
        ->and($this->app->make(BuyerMailTransport::class))->toBeInstanceOf(SiteMailTransport::class)
        ->and($this->app->make(ReviewSources::class)->get(BuyerMailReviews::KEY))->toBeInstanceOf(BuyerMailReviews::class)
        ->and($this->app->make(BuyerMailRun::class)->run())->toBe(['sent' => 0, 'not_sent' => 0, 'unclear' => 0]);

    $this->app->bind(BuyerMailTransport::class, AfinaFakeMailTransport::class);
    (new aFinaServiceProvider($this->app))->register();
    expect($this->app->make(BuyerMailTransport::class))->toBeInstanceOf(AfinaFakeMailTransport::class);
});

it('holds an e-mail to pay for a cancelled order until the order comes back', function (array $cancelled, string $kind, string $sender) {
    $this->senders->register($service = new AfinaCallableSender());
    afinaMailSettings(array_fill_keys(BuyerMail::PURPOSES, ['on' => true, 'sender' => $sender]));
    $mail = ($this->issued)(($this->document)(provider: 'zoho', kind: $kind));
    $this->orders->orders['42'] = afinaMailOrder(more: $cancelled);
    ($this->run)();

    expect($this->transport->messages)->toBe([])->and($service->claims)->toBe([])
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => BuyerMail::ORDER_CANCELLED, 'errorCode' => null, 'attempts' => 0]);

    $this->orders->orders['42'] = afinaMailOrder();
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    ($this->run)();
    expect($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SENT, 'reason' => null])
        ->and(count($this->transport->messages) + count($service->claims))->toBe(1);
})->with([
    'cancelled' => [['status' => 9], LegalDocument::INVOICE, 'afina'],
    'failed' => [['status' => 13], LegalDocument::ADVANCE_INVOICE, 'afina'],
    'deleted' => [['deleted' => true], LegalDocument::ADVANCE_INVOICE, 'service'],
    'deleted by status' => [['status' => 0], LegalDocument::INVOICE, 'service'],
]);

it('gives up an e-mail about an order that stays cancelled', function () {
    $mail = ($this->issued)(($this->document)());
    $this->orders->orders['42'] = afinaMailOrder(more: ['status' => 9]);
    ($this->run)();
    Carbon::setTestNow(Carbon::now()->addDays(4));
    ($this->run)();

    expect($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => BuyerMail::TOO_LATE])->and($this->transport->messages)->toBe([]);
});

it('sends corrections and thanks for a cancelled order, and does not guess the statuses of another shop', function () {
    $this->orders->orders['42'] = afinaMailOrder(more: ['status' => 9]);
    ($this->issued)(($this->document)(kind: LegalDocument::CREDIT_NOTE));
    $this->mails->paymentCaptured('pay-1', afinaMailOrder(), 'fakturoid', 'c1', Carbon::now(), invoiceFollows: false);
    ($this->run)();
    expect(array_column($this->transport->messages, 'purpose'))->toEqualCanonicalizing([BuyerMail::CORRECTION, BuyerMail::PAYMENT_THANKS]);

    $mail = ($this->issued)(($this->document)());
    $claims = fn (array $more) => (new ReflectionMethod(BuyerMails::class, 'cancelled'))->invoke(null, afinaMailOrder(more: $more));
    expect($claims(['source' => 'other', 'status' => 9]))->toBeFalse()->and($claims(['source' => 'other', 'deleted' => true]))->toBeTrue()
        ->and($this->mails->claim($mail->id, BuyerMail::AFINA, afinaMailOrder(more: ['status' => 9])))->toBeNull();
});

it('does not send when the order is cancelled while its e-mail is prepared', function () {
    $mail = ($this->issued)(($this->document)());
    $orders = new class implements Elcreator\aFina\Commerce\OrderProviderInterface {
        public int $reads = 0;

        public function get(string $localId): OrderSnapshot
        {
            return afinaMailOrder(more: $this->reads++ === 0 ? [] : ['status' => 9]);
        }
    };
    (new BuyerMailRun($this->mails, $this->senders, $this->transport, afinaDocQueries(), afinaDocFiles(), fn () => $orders))->run();

    expect($orders->reads)->toBe(2)->and($this->transport->messages)->toBe([])
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::WAITING, 'reason' => BuyerMail::ORDER_CANCELLED, 'attempts' => 0]);
});

it('still knows that the payment came after the order was cancelled for a while', function () {
    $id = ($this->document)();
    $mail = ($this->issued)($id, awaitsPayment: true);
    Carbon::setTestNow(Carbon::now()->addMinutes(61));
    $this->orders->orders['42'] = afinaMailOrder(more: ['status' => 9]);
    ($this->run)();
    expect($this->mails->find($mail->id))->toMatchObject(['reason' => BuyerMail::AWAITS_PAYMENT, 'errorCode' => BuyerMail::ORDER_CANCELLED]);

    $this->orders->orders['42'] = afinaMailOrder();
    ($this->issued)($id);
    ($this->run)();
    expect($this->transport->messages[0]->params['PAID'])->toBeTrue();
});

it('asks the package for a missing PDF, also when it is sent again, outside transactions', function () {
    $this->senders->register($sender = new AfinaPdfSender());
    $id = ($this->document)(files: []);
    $mail = ($this->issued)($id);
    $sender->throw = new RuntimeException('jana@example.test');
    $level = DB::transactionLevel();
    ($this->run)();
    expect($sender->asked)->toBe([[$id, $level]])->and($level)->toBe(0)
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::WAITING, 'errorCode' => 'NO_FILE_OR_LINK']);

    ($this->run)();
    expect($sender->asked)->toHaveCount(1);
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    ($this->run)();
    expect($sender->asked)->toHaveCount(2);

    Carbon::setTestNow(Carbon::now()->addDays(4));
    $again = $this->mails->resend($mail->id, 'manager:7');
    ($this->run)();
    expect($sender->asked)->toHaveCount(3)->and($this->mails->find($again->id)->status)->toBe(BuyerMail::WAITING);
});

it('does not ask for a PDF it has, may not have or does not need', function (Closure $case) {
    $this->senders->register($sender = new AfinaPdfSender());
    $case->call($this);
    ($this->run)();

    expect($sender->asked)->toBe([]);
})->with([
    'has it' => [fn () => ($this->issued)(($this->document)())],
    'erased' => [function () {
        $id = ($this->document)(files: [($this->pdf)('%PDF-1.7 seen', DocumentFile::VISUAL)]);
        ($this->issued)($id);
        DB::table('afina_document_files')->update(['erased_at' => Carbon::now()]);
    }],
    'restricted' => [function () {
        $id = ($this->document)(files: []);
        ($this->issued)($id);
        DB::table('afina_documents')->where('uuid', $id)->update(['restricted_at' => Carbon::now()]);
    }],
    'the order is cancelled' => [function () {
        ($this->issued)(($this->document)(files: []));
        $this->orders->orders['42'] = afinaMailOrder(more: ['status' => 9]);
    }],
    'the service sends' => [function () {
        afinaMailSettings(AFINA_MAILS_BY_SERVICE);
        ($this->issued)(($this->document)(files: []));
    }],
]);

it('records what a sender does not want sent as not sent', function (string $kind, string $answer, string $reason, ?string $code, bool $again) {
    $mail = ($this->issued)(($this->document)(kind: $kind));
    $this->transport->outcomes = [MailOutcome::notWanted($answer)];
    $report = ($this->run)();
    $row = DB::table(BuyerMails::TABLE)->where('uuid', $mail->id)->first();

    expect($report)->toBe(['sent' => 0, 'not_sent' => 1, 'unclear' => 0])
        ->and($this->mails->find($mail->id))->toMatchObject(['status' => BuyerMail::SKIPPED, 'reason' => $reason, 'errorCode' => $code, 'addressMasked' => null])
        ->and($this->reviews->openCount())->toBe(0)->and(BuyerMails::repeatable($row))->toBe($again);
})->with([
    'a paid proforma' => [LegalDocument::ADVANCE_INVOICE, BuyerMail::PAID_ALREADY, BuyerMail::PAID_ALREADY, null, false],
    'a paid invoice is e-mailed all the same' => [LegalDocument::INVOICE, BuyerMail::PAID_ALREADY, BuyerMail::NOT_WANTED, 'paid_already', true],
    'sent by somebody' => [LegalDocument::INVOICE, BuyerMail::SENT_ELSEWHERE, BuyerMail::SENT_ELSEWHERE, null, true],
    'a code' => [LegalDocument::INVOICE, 'MERGED', BuyerMail::NOT_WANTED, 'MERGED', true],
    'free text' => [LegalDocument::INVOICE, 'call jana@example.test', BuyerMail::NOT_WANTED, 'UNREADABLE_CODE', true],
]);
