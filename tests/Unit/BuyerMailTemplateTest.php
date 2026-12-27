<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../buyermail.php';

use Carbon\Carbon;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailMessage;
use Elcreator\aFina\BuyerMail\MailTemplate;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\BuyerMail\SiteMailTransport;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Settings\SettingRecorder;
use Illuminate\Support\Facades\DB;

const AFINA_MAIL_LINK = 'https://app.example.test/p/jZ81kQvPq2/F-1?a=1&b=2';

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaBoot());
    afinaIssuerSettingsWiring($this->app);
    $this->texts = new MailTemplateSetting($this->app->make(SettingRecorder::class));
    $this->check = fn (mixed $value, string $id = 'invoice.en') => $this->texts->validate($key = new SettingKey(MailTemplateSetting::KIND, $id), $value, $this->texts->read($key), false);
    $this->save = function (string $id, string $subject, string $body, string $actor = 'manager:1'): void {
        $key = new SettingKey(MailTemplateSetting::KIND, $id);
        $now = $this->texts->read($key);
        DB::transaction(fn () => $this->texts->write($key, ($this->check)(['subject' => $subject, 'body' => $body], $id), $now, new SettingDecision($actor)));
    };
    $this->cms = new AfinaMailCms();
    $this->transport = new SiteMailTransport($this->texts, fn () => $this->cms);
    $this->message = static fn (array $params = [], string $purpose = 'invoice', array $languages = ['en'], string $to = 'jana@example.test', ?string $name = null, string $pdf = '') => new BuyerMailMessage('m1', $purpose,
        $languages, $to, $params + ['INVOICE_NUMBER' => 'F-1', 'ORDER_NUMBER' => 'DEMO-7', 'SHOP_NAME' => 'Shop <&> Co', 'DOCUMENT_URL' => '', 'PAID' => false, 'ATTACHED' => false], $name, $pdf);
});

afterEach(fn () => Carbon::setTestNow());

it('fills in escaped values once and shows a part only with its value', function () {
    $text = '<b title="{{params.CUSTOMER_NAME}}">{{ params.CUSTOMER_NAME }}</b>{% if params.PAID %} paid {{ params.TOTAL }}{% endif %}{%if params.TOTAL%} total{%endif%}{{&nbsp;params.SHOP_NAME }}';
    $name = '"><script>{{ params.TOTAL }}</script>';

    expect(MailTemplate::problem('invoice', $text))->toBeNull()
        ->and(MailTemplate::render($text, ['CUSTOMER_NAME' => $name, 'TOTAL' => '5 EUR', 'PAID' => true], true))
        ->toBe('<b title="&quot;&gt;&lt;script&gt;{{ params.TOTAL }}&lt;/script&gt;">&quot;&gt;&lt;script&gt;{{ params.TOTAL }}&lt;/script&gt;</b> paid 5 EUR total')
        ->and(MailTemplate::render('A {{ params.CUSTOMER_NAME }}{% if params.PAID %} paid{% endif %}', ['CUSTOMER_NAME' => "R&D\r\nBcc: x@example.test", 'PAID' => false], false))->toBe('A R&D Bcc: x@example.test');
});

it('refuses a text it cannot fill in', function (string $body, string $why, string $id = 'invoice.en') {
    expect(fn () => ($this->check)(['subject' => 'x', 'body' => $body], $id))->toThrow(SettingException::class, $why);
})->with([
    'an unknown name' => ['{{ params.IBAN }}', 'params.IBAN is not known'],
    'a name of another purpose' => ['{{ params.INVOICE_NUMBER }}', 'not known', 'proforma.en'],
    'a flag as a value' => ['{{ params.PAID }}', 'not known'],
    'a part that is not closed' => ['{% if params.PAID %}x', 'no {% endif %}'],
    'an end without a start' => ['x{% endif %}', 'no {% if %}'],
    'a part inside another' => ['{% if params.PAID %}{% if params.TOTAL %}x{% endif %}{% endif %}', 'inside another'],
    'an else' => ['{% if params.PAID %}x{% else %}y{% endif %}', '{%'],
    'Blade' => ['{{ $user }}', '{{'],
    'raw Blade' => ['{!! params.TOTAL !!}', '{!!'],
    'PHP' => ['<?php echo 1;', '<?'],
    'more space than PCRE takes' => ['{{' . str_repeat(' ', MailTemplateSetting::MAX_BODY - 30) . 'params.IBAN }}', 'cannot be used'],
    'an empty text' => [' ', 'bytes of HTML'],
    'a pasted picture' => ['<img src="data:image/png;base64,' . str_repeat('A', MailTemplateSetting::MAX_BODY) . '">', 'bytes of HTML'],
]);

it('refuses ids and shapes it does not know', function () {
    $good = ['subject' => 'x', 'body' => 'y'];

    foreach (['newsletter.en', 'invoice', 'invoice.../en', 'invoice.EN'] as $id) {
        expect(fn () => ($this->check)($good, $id))->toThrow(SettingException::class, 'The id of a text');
    }

    foreach ([['subject' => 'x'], $good + ['from' => 'z'], 'text', ['subject' => "a\nb"] + $good, ['subject' => str_repeat('é', 201)] + $good, ['subject' => '{{ params.X }}'] + $good] as $value) {
        expect(fn () => ($this->check)($value))->toThrow(SettingException::class);
    }

    expect(fn () => $this->texts->validate(new SettingKey(MailTemplateSetting::KIND, 'invoice.en', 'live'), $good, $this->texts->read(new SettingKey(MailTemplateSetting::KIND, 'invoice.en')), false))->toThrow(SettingException::class)
        ->and(($this->check)(null))->toBeNull()
        ->and(($this->check)(['subject' => ' x ', 'body' => '<a href="%7B%7B%20params.DOCUMENT_URL%20%7D%7D">y</a>']))->toBe(['subject' => 'x', 'body' => '<a href="{{ params.DOCUMENT_URL }}">y</a>'])
        ->and(($this->check)(['subject' => 'x', 'body' => '<style>@media print{p{color:red}}</style>y'])['subject'])->toBe('x');
});

it('keeps every version of a text readable, and lets only a person change it', function () {
    ($this->save)('invoice.sk', 'Faktúra {{ params.INVOICE_NUMBER }}', '<p>Dobrý deň</p><img src="https://cdn.example.test/assets/images/2027/01/logo-of-the-shop.png">' . str_repeat('<p>Ďakujeme za objednávku.</p>', 200));
    $version = $this->app->make(SettingHistory::class)->latest(MailTemplateSetting::key('invoice', 'sk'));

    expect($version->hidden)->toBe([])->and($version->value)->toBe($this->texts->value(MailTemplateSetting::key('invoice', 'sk')))
        ->and(fn () => ($this->save)('invoice.sk', 'x', 'y', 'mcp:5'))->toThrow(SettingException::class, 'Only a person')
        ->and(array_map(static fn (SettingKey $k) => $k->id, iterator_to_array($this->texts->watched(), false)))->toBe(['invoice.sk']);
});

it('carries a text as long as real e-mails are through the preview, the history and a revert', function () {
    $this->app->make(SettingKinds::class)->add($this->texts);
    $changes = $this->app->make(SettingChanges::class);
    $key = MailTemplateSetting::key('invoice', 'uk');
    $apply = function (?array $value) use ($changes, $key) {
        $proposal = [new SettingProposal($key, $value)];
        $preview = $changes->preview($proposal);
        expect($preview->items[0]->shownValue->value)->toBe($value)->and($preview->items[0]->shownValue->hidden)->toBe([]);

        return $changes->apply($proposal, $preview->token, 'manager:1', 'new text');
    };
    // What real ones have: long addresses with a token, and words a credential could follow.
    $start = '<style>p{color:#333}</style><img src="https://cdn.example.test/assets/images/newsletter/2027/january/header.png"><a href="https://example.test/u?token=abcdef0123456789">Basic plan</a>';
    $body = $start . str_repeat('ї', intdiv(MailTemplateSetting::MAX_BODY - strlen($start) - 60, 2)) . '<p>{{ params.INVOICE_NUMBER }}</p>';
    $body .= str_repeat('!', MailTemplateSetting::MAX_BODY - strlen($body));
    [$first, $second] = [['subject' => 'A', 'body' => $body], ['subject' => 'B', 'body' => '!' . substr($body, 0, -1)]];
    $apply($first);
    $change = $apply($second);
    $history = $this->app->make(SettingHistory::class);
    $latest = $history->latest($key);

    expect(strlen($body))->toBe(102400)->and($latest->hidden)->toBe([])->and($latest->value)->toBe($second)->and($this->texts->value($key))->toBe($second)
        ->and($latest->diff)->toBe([['path' => '/subject', 'change' => 'changed', 'old' => 'A', 'new' => 'B'], ['path' => '/body', 'change' => 'changed', 'old' => $first['body'], 'new' => $second['body']]])
        ->and($changes->revert($change->id)[0]->value)->toBe($first)
        ->and(MailTemplate::render($body, ['INVOICE_NUMBER' => 'F-1'], true))->toContain('<p>F-1</p>')
        ->and(MailTemplate::plain($body))->toContain('Basic plan (https://example.test/u?token=abcdef0123456789)', '{{ params.INVOICE_NUMBER }}')
        ->and(fn () => ($this->check)(['subject' => 'x', 'body' => $body . '!']))->toThrow(SettingException::class, '1 to 102400 bytes');
});

it('takes the language of the order, then of the site, then English', function () {
    ($this->save)('invoice.sk', 'SK', 'b');
    ($this->save)('invoice.pt-br', 'PT', 'b');

    expect(MailTemplateSetting::languages('pt_BR', 'base', 'SK'))->toBe(['pt-br', 'pt', 'sk', 'en'])
        ->and(MailTemplateSetting::languages(null, '', '../../x'))->toBe(['en'])
        ->and($this->texts->find('invoice', ['de', 'sk', 'en'])['language'])->toBe('sk')
        ->and($this->texts->find('invoice', ['pt-br', 'pt', 'en'])['subject'])->toBe('PT')
        ->and($this->texts->find('invoice', ['de', 'en'])['subject'])->toStartWith('Invoice {{')
        ->and($this->texts->find('payment_thanks', ['de', 'en'])['subject'])->toBe('Thank you for your payment for order {{ params.ORDER_NUMBER }}')
        ->and($this->texts->find('payment_thanks', ['de']))->toBeNull();
});

it('ships texts that pass its own check in every language', function () {
    $files = glob(afinaPath('lang/*/buyer_mail.php'));

    expect($files)->not->toBe([]);

    foreach ($files as $file) {
        foreach (require $file as $purpose => $text) {
            expect(($this->check)($text, "{$purpose}." . strtolower(basename(dirname($file)))))->toBe($text);
        }
    }
});

it('sends HTML, its plain text and the PDF, and keeps all of it out of the Event Log', function () {
    $sent = $this->transport->send(($this->message)(['PAID' => true, 'ATTACHED' => true], name: 'F-1.pdf', pdf: '%PDF-1.7 test'));
    $mail = $this->cms->smtp->text();
    preg_match('~Content-Type: text/html.*?\r\n\r\n(.*?)\r\n\r\n~s', $mail, $html);

    expect($sent->status)->toBe(BuyerMail::SENT)->and($this->cms->events)->toBe([])
        ->and($mail)->toContain('RCPT TO:<jana@example.test>', 'Subject: Invoice F-1 for order DEMO-7', 'multipart/alternative', 'filename=F-1.pdf', base64_encode('%PDF-1.7 test'))
        ->and(base64_decode($html[1]))->toContain('Thank you for your payment', 'Shop &lt;&amp;&gt; Co')
        ->and($this->cms->getMail()::class)->toBe(EvolutionCMS\Mail::class);
});

it('writes amounts and dates in the language of the text it found, not the one asked for', function () {
    ($this->save)('invoice.sk', 'Faktúra', '<p>{{ params.ISSUE_DATE }}</p>');
    ($this->save)('invoice.en', 'Invoice', '<p>{{ params.TOTAL }} on {{ params.ISSUE_DATE }}</p>');
    $said = function (array $languages): string {
        $this->cms->smtp = new AfinaFakeSmtp();
        $this->transport->send(($this->message)(['TOTAL' => '123.00 EUR', 'ISSUE_DATE' => '2027-01-15'], languages: $languages));
        preg_match('~Content-Type: text/html.*?\r\n\r\n(.*?)\r\n\r\n~s', $this->cms->smtp->text(), $html);

        return preg_replace('/[\p{Zs}\s]+/u', ' ', base64_decode($html[1]));
    };

    expect($said(['sk', 'en']))->toContain('15. 1. 2027')->and($said(['cs', 'en']))->toContain('€123.00 on Jan 15, 2027');
})->skip(!class_exists(NumberFormatter::class), 'Needs ext-intl.');

it('is the site mailer that logs, not the test', function () {
    $this->cms->sendmail(['to' => 'jana@example.test', 'subject' => 's', 'body' => AFINA_MAIL_LINK]);

    expect(implode('', $this->cms->events))->toContain('Mail accepted');
})->skip(!property_exists(EvolutionCMS\Mail::class, 'loggingMailSentEvent'), 'This EVO does not log accepted e-mails.');

it('tells a refusal from a lost answer, and logs neither', function (array $answers, string $status, string $code) {
    $this->cms->smtp = new AfinaFakeSmtp($answers);
    $outcome = $this->transport->send(($this->message)(['DOCUMENT_URL' => AFINA_MAIL_LINK]));

    expect($outcome)->toMatchObject(['status' => $status, 'code' => $code, 'retry' => $status === BuyerMail::FAILED])->and($this->cms->events)->toBe([]);
})->with([
    'the recipient is refused' => [['RCPT' => "450 later\r\n"], BuyerMail::FAILED, 'SENDMAIL_FAILED'],
    'the text is refused' => [['.' => "554 spam\r\n"], BuyerMail::FAILED, 'SENDMAIL_FAILED'],
    'no answer before the text' => [['DATA' => ''], BuyerMail::FAILED, 'SENDMAIL_FAILED'],
    'no answer after the text' => [['.' => ''], BuyerMail::UNCONFIRMED, 'SMTP_NO_ANSWER'],
]);

it('puts the site mailer back when sending throws', function () {
    $this->cms->throw = new RuntimeException('x');

    expect(fn () => $this->transport->send(($this->message)()))->toThrow(RuntimeException::class)
        ->and($this->cms->getMail()::class)->toBe(EvolutionCMS\Mail::class)->and($this->cms->getMail())->not->toBe($this->cms->getMail());
});

it('does not use a mailer the site put in place, which could log the link, and leaves it as it was', function () {
    $own = (new class extends EvolutionCMS\Mail {})->init($this->cms);
    $this->cms->instance('MODxMailer', $own);
    $this->cms->smtp = new AfinaFakeSmtp(['.' => '']);

    expect($this->transport->send(($this->message)(['DOCUMENT_URL' => AFINA_MAIL_LINK]))->status)->toBe(BuyerMail::UNCONFIRMED)
        ->and($this->cms->getMail())->toBe($own)->and($own->getToAddresses())->toBe([])->and($this->cms->events)->toBe([]);
});

it('sends nothing and logs nothing in the debug mode of EVO', function () {
    $this->cms->debug = true;
    $this->cms->method = 'mail';

    expect($this->transport->send(($this->message)(['DOCUMENT_URL' => AFINA_MAIL_LINK])))->toMatchObject(['code' => 'SENDMAIL_FAILED', 'retry' => true])->and($this->cms->events)->toBe([]);
});

it('does not hand over an address the CMS would split, or an e-mail without a text', function () {
    expect($this->transport->send(($this->message)(to: '"a,b"@example.test')))->toMatchObject(['code' => 'ADDRESS_NOT_SUPPORTED', 'retry' => false])
        ->and($this->transport->send(($this->message)(purpose: 'payment_thanks', languages: ['de'])))->toMatchObject(['code' => 'NO_TEMPLATE', 'retry' => true])
        ->and($this->cms->smtp->received)->toBe([]);
});

it('keeps the link in the plain text', function () {
    $html = '<style>p{}</style><p>Hello,<br>you</p><p><a class="x" href="https://a.example.test/?a=1&amp;b=2">Open <b>it</b></a></p>';

    expect(MailTemplate::plain($html))->toBe("Hello,\nyou\nOpen it (https://a.example.test/?a=1&b=2)");
});
