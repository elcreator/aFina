<?php

require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../buyermail.php';

use Elcreator\aFina\Admin\BuyerMailAdmin;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\BuyerMailTransport;
use Elcreator\aFina\BuyerMail\MailOutcome;
use Elcreator\aFina\BuyerMail\MailTemplate;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\SettingKinds;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The E-mail tab: settings and texts saved through the settings' preview, warnings, preview and the test e-mail. */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->singleton(BuyerMailSenders::class);
    (require afinaPath('database/migrations') . '/' . basename(glob(afinaPath('database/migrations/*buyer_mail*'))[0]))->up();
    foreach ([BuyerMailSetting::class, MailTemplateSetting::class] as $class) {
        $this->app->make(SettingKinds::class)->add($this->app->make($class));
    }
    $this->html = static fn (array $query = []) => (string) afinaManagerGet(['tab' => 'email'] + $query)->getContent();
    $this->token = static function (string $html): string {
        preg_match('/name="token" value="([^"]+)"/', $html, $m);

        return $m[1] ?? '';
    };
    // Preview, then confirm what the preview carries on.
    $this->save = function (array $fields) {
        $html = (string) afinaManagerPost('settingPreview', $fields)->getContent();

        return afinaManagerPost('settingConfirm', $fields + ['token' => ($this->token)($html), 'reason' => 'tested']);
    };
    $this->template = fn (string $purpose = 'invoice') => $this->app->make(MailTemplateSetting::class)->value(MailTemplateSetting::key($purpose, 'en'));
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated'], AfinaTestCore::$config['s_lang_default']);
});

function afinaMailManager(string $email = 'boss@shop.test'): void
{
    Schema::hasTable('user_attributes') || Schema::create('user_attributes', function (Blueprint $t) {
        $t->increments('id');
        $t->integer('internalKey');
        $t->string('email', 191)->default('');
    });
    DB::table('user_attributes')->insert(['internalKey' => AFINA_MCP_MANAGER, 'email' => $email]);
}

it('saves who e-mails what per environment through the preview, and warns', function () {
    $connection = afinaFakeConnection();
    $html = ($this->html)();

    expect($html)->toContain('name="on_invoice"')->toContain('Sent by')->not->toContain('aFina::')->not->toContain('ui_mail_')
        ->toContain('Not controlled by aFina');

    $answer = ($this->save)(['form' => 'buyer_mail', 'environment' => 'live', 'on_invoice' => '1', 'sender_invoice' => 'service', 'sender_proforma' => '']);

    expect($answer->getStatusCode())->toBe(303)
        ->and($answer->headers->get('Location'))->toContain('tab=email')->toContain('notice=setting_applied')
        ->and($this->app->make(BuyerMailSetting::class)->of('live', 'invoice'))->toMatchArray(['on' => true, 'sender' => 'service'])
        ->and($this->app->make(BuyerMailSetting::class)->of('test', 'invoice')['on'])->toBeFalse()
        ->and(($this->html)())->toContain('no connected service can send it');
});

it('shows what a registered service can send and what the chosen service cannot', function () {
    $connection = afinaFakeConnection();
    $this->app->make(BuyerMailSenders::class)->register(new class($connection->provider()) implements Elcreator\aFina\BuyerMail\BuyerMailSender {
        public function __construct(private string $provider)
        {
        }

        public function provider(): string
        {
            return $this->provider;
        }

        public function problem(string $environment, string $connectionId, string $purpose): ?string
        {
            return $purpose === 'proforma' ? 'PLAN_TOO_LOW' : ($purpose === 'correction' ? throw new RuntimeException('x') : null);
        }
    });

    expect(($this->html)())->toContain('PLAN_TOO_LOW')->toContain('Could not say')->not->toContain('Not controlled by aFina');
});

it('saves a text that an editor mangled, with its placeholders intact, and goes back to the default', function () {
    $body = "<p>Hi {{&nbsp;params.CUSTOMER_NAME&nbsp;}}</p>\r\n<a href=\"%7B%7B%20params.DOCUMENT_URL%20%7D%7D\">doc</a>";
    $fields = ['form' => 'buyer_mail_template', 'purpose' => 'invoice', 'language' => 'en', 'subject' => 'Hi {{ params.INVOICE_NUMBER }}', 'body' => $body];

    expect(($this->save)($fields)->getStatusCode())->toBe(303);
    $stored = ($this->template)();

    expect($stored['body'])->toContain('href="{{ params.DOCUMENT_URL }}"')->not->toContain("\r")
        ->and(MailTemplate::render($stored['body'], ['CUSTOMER_NAME' => 'Ann', 'DOCUMENT_URL' => 'u'], true))->toContain('Hi Ann')
        ->and(($this->html)())->toContain('This text was saved here')->toContain('name="remove"');

    expect(($this->save)(['form' => 'buyer_mail_template', 'purpose' => 'invoice', 'language' => 'en', 'remove' => '1'])->getStatusCode())->toBe(303)
        ->and(($this->template)())->toBeNull()
        ->and(($this->html)())->toContain('This is the default text');
});

it('takes off the address an editor put in front of the buyer link', function (string $href) {
    $fields = ['form' => 'buyer_mail_template', 'purpose' => 'invoice', 'language' => 'en', 'subject' => 's', 'body' => "<a href=\"{$href}\">doc</a>"];

    expect(($this->save)($fields)->getStatusCode())->toBe(303)->and(($this->template)()['body'])->toBe('<a href="{{ params.DOCUMENT_URL }}">doc</a>');
})->with([
    'https://site.test/%7B%7B%20params.DOCUMENT_URL%20%7D%7D',
    '../../%7B%7B%20params.DOCUMENT_URL%20%7D%7D',
    '/{{ params.DOCUMENT_URL }}',
]);

it('keeps an address that passes the buyer link on', function () {
    $body = '<a href="https://go.test/?to={{ params.DOCUMENT_URL }}">doc</a> <a href="https://shop.test/o/{{ params.ORDER_NUMBER }}">order</a>';

    expect(Elcreator\aFina\Admin\BuyerMailAdmin::fromEditor($body))->toBe($body);
});

it('refuses an unknown placeholder before anything is stored', function () {
    $fields = ['form' => 'buyer_mail_template', 'purpose' => 'invoice', 'language' => 'en', 'subject' => 's', 'body' => '{{ params.NOPE }}'];
    $html = (string) afinaManagerPost('settingPreview', $fields)->getContent();

    expect($html)->toContain('params.NOPE is not known')->not->toContain('Confirm and save')->and(($this->template)())->toBeNull();
});

it('previews what was typed with sample values in a sandbox and saves nothing', function () {
    $html = (string) afinaManagerPost('emailPreview', ['purpose' => 'invoice', 'language' => 'en', 'subject' => 'No {{ params.INVOICE_NUMBER }}',
        'body' => '<p>{{ params.CUSTOMER_NAME }}<script>alert(1)</script></p>'])->getContent();

    expect($html)->toContain('<strong>No 2027-0001</strong>')->toContain('sandbox')->toContain('srcdoc="&lt;p&gt;Jane Buyer')
        ->not->toContain('<script>alert(1)')->and(($this->template)())->toBeNull();
});

it('previews and tests a language without a text in the text its buyers get', function () {
    AfinaTestCore::$config['s_lang_default'] = 'sk';
    ($this->save)(['form' => 'buyer_mail_template', 'purpose' => 'invoice', 'language' => 'sk', 'subject' => 'Faktúra {{ params.INVOICE_NUMBER }}', 'body' => '<p>Ďakujeme</p>']);
    afinaMailManager();
    $transport = new AfinaFakeMailTransport();
    $this->app->instance(BuyerMailTransport::class, $transport);
    afinaManagerPost('emailTest', ['purpose' => 'invoice', 'language' => 'de']);

    expect(($this->html)(['purpose' => 'invoice', 'language' => 'de']))->toContain('<strong>Faktúra 2027-0001</strong>')
        ->and($transport->messages[0]->languages)->toBe(['de', 'sk', 'en']);
});

it('previews dates and amounts as the language of the text writes them', function () {
    $preview = fn (string $language) => html_entity_decode((string) afinaManagerPost('emailPreview', ['purpose' => 'proforma', 'language' => $language, 'subject' => 'x',
        'body' => '<p>{{ params.TOTAL }} {{ params.DUE_DATE }}</p>'])->getContent());

    expect(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $preview('sk')))->toContain('123,00 € 29. 1. 2027');
})->skip(!class_exists(NumberFormatter::class), 'needs ext-intl');

it('saves a text as long as the limit allows, and no longer one', function () {
    $body = '<p>' . str_repeat('ž', intdiv(MailTemplateSetting::MAX_BODY - 7, 2)) . '</p>';
    $fields = ['form' => 'buyer_mail_template', 'purpose' => 'invoice', 'language' => 'en', 'subject' => 'x'];

    expect(($this->save)($fields + ['body' => $body])->headers->get('Location'))->toContain('notice=setting_applied')
        ->and(($this->template)()['body'])->toBe($body);

    ($this->save)($fields + ['body' => $body . str_repeat('x', 20)]);
    expect(($this->template)()['body'])->toBe($body);
});

it('puts a placeholder into the rich editor once the focus went into its frame', function () {
    $this->app->instance(BuyerMailAdmin::EDITOR, static fn (string $id) => "<i>editor {$id}</i>");

    // The script itself is tried on the stand; here only that it watches the frame.
    expect(($this->html)())->toContain("addEventListener('blur'")->toContain("active.tagName === 'IFRAME'");
});

it('shows the CMS editor to a manager and the plain textarea without one', function () {
    expect(($this->html)())->toContain('<textarea id="af-mail-body"')->not->toContain('editor-here');
    $this->app->instance(BuyerMailAdmin::EDITOR, static fn (string $id) => "<i>editor-here {$id}</i>");

    expect(($this->html)())->toContain('editor-here af-mail-body');
});

it('lets a viewer read and change nothing', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $html = ($this->html)();

    expect($html)->toContain('name="on_invoice"')->toContain('disabled')->toContain('readonly')->not->toContain('@readonly')->not->toMatch('~<form[^>]*method="post"~')
        ->not->toContain('settings/preview')->not->toContain('email/test')->not->toContain('data-insert=')
        ->and(afinaManagerPost('emailTest', ['purpose' => 'invoice'])->getStatusCode())->toBe(403)
        ->and(afinaManagerPost('settingPreview', ['form' => 'buyer_mail', 'environment' => 'live'])->getStatusCode())->toBe(403);
});

it('sends the test e-mail only to the signed-in manager', function () {
    afinaMailManager();
    $transport = new AfinaFakeMailTransport();
    $this->app->instance(BuyerMailTransport::class, $transport);
    $answer = afinaManagerPost('emailTest', ['purpose' => 'invoice', 'language' => 'en', 'recipient' => 'other@x.test', 'to' => 'other@x.test']);

    expect($answer->headers->get('Location'))->toContain('notice=buyer_mail_test_sent')
        ->and($transport->messages)->toHaveCount(1)
        ->and($transport->messages[0]->recipient)->toBe('boss@shop.test')
        ->and($transport->messages[0]->params['INVOICE_NUMBER'])->toBe('2027-0001');

    $transport->outcomes = [MailOutcome::refused('NO_TEMPLATE')];
    expect((string) afinaManagerPost('emailTest', ['purpose' => BuyerMail::PAYMENT_THANKS])->getContent())->toContain('NO_TEMPLATE');
});

it('says when the manager has no address for a test e-mail', function () {
    afinaMailManager('');
    $transport = new AfinaFakeMailTransport();
    $this->app->instance(BuyerMailTransport::class, $transport);

    expect((string) afinaManagerPost('emailTest', ['purpose' => 'invoice'])->getContent())->toContain('no valid e-mail address')
        ->and($transport->messages)->toBe([]);
});
