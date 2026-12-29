<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../buyermail.php';
require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\BuyerMail\BuyerMailSenders;
use Elcreator\aFina\BuyerMail\PackageMail;
use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\BuyerMail\SiteHtmlMail;
use Elcreator\aFina\Console\BuyerMailsCommand;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Mcp\Tools\PackageMailsTool;
use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;

/** E-mails of other packages: sent as they are, recorded without what is personal, and never held back by the record. */

const AFINA_PACKAGE_HTML = '<p>Your card: <b>GIFT</b>-<b>7Q2M</b>-<b>88XZ</b> <a href="https://shop.example.test/open/tok-55aa66bb">open</a></p>';

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaSettingsBoot());
    foreach (glob(afinaPath('database/migrations/*_mails*')) as $file) {
        (require $file)->up();
    }
    $this->app->singleton(BuyerMailSenders::class);
    DB::connection()->setTransactionManager(new Illuminate\Database\DatabaseTransactionsManager());
    $this->cms = new AfinaMailCms();
    $this->log = new class extends AbstractLogger {
        /** @var list<string> */
        public array $lines = [];
        public bool $broken = false;

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->lines[] = "{$level} {$message} " . json_encode($context);
            $this->broken && throw new RuntimeException('disk full');
        }
    };
    $this->mails = new PackageMails(new SiteHtmlMail(fn () => $this->cms), $this->log);
    $this->mail = static fn (mixed ...$with): PackageMail => new PackageMail(...$with + ['package' => 'aVoucher', 'kind' => 'card_delivered', 'audience' => PackageMail::RECIPIENT, 'environment' => 'test',
        'recipient' => 'Jana@Example.test', 'subject' => 'A gift for you', 'html' => AFINA_PACKAGE_HTML]);
    $this->order = static fn (string $id = '42') => new OrderIdentity('test', 'scommerce', $id);
    $this->rows = static fn (): array => DB::table(PackageMails::TABLE)->orderBy('id')->get()->all();
    $this->addresses = static fn (): array => DB::table(PackageMails::TABLE)->orderBy('id')->pluck('address_masked')->all();
});

afterEach(function () {
    Carbon::setTestNow();
    putenv(ErasurePepper::ENV . '=' . AFINA_PACKAGE_PEPPER);
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

define('AFINA_PACKAGE_PEPPER', (string) getenv(ErasurePepper::ENV));

it('sends the HTML with its plain text and records the attempt without anything personal', function () {
    Carbon::setTestNow('2027-02-03 10:00:00');
    $outcome = $this->mails->send(($this->mail)(order: ($this->order)(), reference: 'delivery-17'));
    [$row] = ($this->rows)();

    expect($outcome->status)->toBe(BuyerMail::SENT)
        ->and($this->cms->smtp->text())->toContain('Jana@Example.test')->toContain('multipart/alternative')->toContain('text/html')->toContain('text/plain')
        ->and($this->cms->events)->toBe([])->and($this->log->lines)->toBe([])
        ->and($row)->toMatchObject(['package' => 'aVoucher', 'kind' => 'card_delivered', 'audience' => 'recipient', 'environment' => 'test', 'source' => 'scommerce', 'local_type' => 'order', 'local_id' => '42',
            'reference' => 'delivery-17', 'outcome' => 'sent', 'error_code' => null, 'address_masked' => 'J***@Example.test', 'day_zone_from' => 'recorded'])
        ->and((int) $row->recorded_ts)->toBe(Carbon::now()->getTimestamp())->and($row->day_zone)->not->toBeNull()
        ->and(json_encode($row))->not->toContain('7Q2M')->not->toContain('tok-')->not->toContain('gift for')->not->toContain('Jana@');
});

it('tells a refusal from a lost answer and records both', function (array $answers, string $status, string $code) {
    $this->cms->smtp = new AfinaFakeSmtp($answers);
    $outcome = $this->mails->send(($this->mail)());

    expect($outcome)->toMatchObject(['status' => $status, 'code' => $code])
        ->and(($this->rows)()[0])->toMatchObject(['outcome' => $status, 'error_code' => $code, 'source' => null, 'local_id' => null, 'reference' => null]);
})->with([
    'refused' => [['.' => "554 spam\r\n"], BuyerMail::FAILED, 'SENDMAIL_FAILED'],
    'lost' => [['.' => ''], BuyerMail::UNCONFIRMED, 'SMTP_NO_ANSWER'],
]);

it('answers instead of throwing when the site mail throws, and logs only the class', function () {
    $this->cms->throw = new RuntimeException('no route for Jana@Example.test');

    expect($this->mails->send(($this->mail)()))->toMatchObject(['status' => BuyerMail::UNCONFIRMED, 'code' => 'SENDMAIL_EXCEPTION'])
        ->and(($this->rows)()[0]->outcome)->toBe('unconfirmed')
        ->and(implode('', $this->log->lines))->toContain('RuntimeException')->not->toContain('Jana');
});

it('refuses an address or a text that cannot be sent as an outcome, not an exception', function (array $with, string $code) {
    expect($this->mails->send(($this->mail)(...$with)))->toMatchObject(['status' => BuyerMail::FAILED, 'code' => $code, 'retry' => false])
        ->and($this->cms->smtp->received)->toBe([])->and(($this->rows)()[0]->error_code)->toBe($code);
})->with([
    'no address' => [['recipient' => ''], 'ADDRESS_NOT_SUPPORTED'],
    'words' => [['recipient' => 'call Jana'], 'ADDRESS_NOT_SUPPORTED'],
    'two addresses' => [['recipient' => 'a@example.test,b@example.test'], 'ADDRESS_NOT_SUPPORTED'],
    'no text' => [['html' => " \n"], 'NO_TEXT'],
]);

it('throws only for what no code should name', function (array $with) {
    expect(fn () => ($this->mail)(...$with))->toThrow(InvalidArgumentException::class);
})->with([
    [['package' => '']], [['package' => 'a/b/c']], [['package' => "aVoucher\n"]], [['kind' => 'Card delivered to Jana']], [['kind' => str_repeat('k', 65)]], [['audience' => 'everyone']], [['environment' => 'demo']],
    [fn () => ['environment' => 'live', 'order' => new OrderIdentity('test', 'scommerce', '42')]],
]);

it('sends every time: neither an earlier e-mail nor an erasure holds one back', function () {
    $this->mails->send(($this->mail)());
    (new SubjectData())->erase(new SubjectSelector([], ['jana@example.test']), 'dpo', 'request');
    $this->mails->send(($this->mail)());
    $this->mails->send(($this->mail)());

    expect(substr_count($this->cms->smtp->text(), 'RCPT TO'))->toBe(3)->and(($this->addresses)())->toBe([null, null, null])
        ->and(array_column(($this->rows)(), 'outcome'))->toBe(['sent', 'sent', 'sent']);
});

it('keeps a reference only when it is a plain code that is not in the e-mail', function (string $reference, bool $kept) {
    expect(($this->mail)(reference: $reference)->keptReference())->toBe($kept ? $reference : null);
    $this->mails->send(($this->mail)(reference: $reference));
    expect(($this->rows)()[0]->reference)->toBe($kept ? $reference : null)->and($this->cms->smtp->received)->not->toBe([]);
})->with([
    'a row' => ['17', true],
    'a uuid' => ['0a6f3f43-2f44-4c33-9c70-5d3e3c3f4a11', true],
    'the longest' => [str_repeat('r', 191), true],
    'too long' => [str_repeat('r', 192), false],
    'words' => ['for Jana', false],
    'an address' => ['jana@example.test', false],
    'a link' => ['https://shop.example.test/x', false],
    'the code, split by tags' => ['GIFT-7Q2M-88XZ', false],
    'the code without its hyphens' => ['gift7q2m88xz', false],
    'the token of the link' => ['tok-55aa66bb', false],
]);

it('keeps values as wide as they may be', function () {
    $mail = ($this->mail)(package: str_repeat('p', 64) . '/' . str_repeat('q', 63), kind: str_repeat('k', 64), recipient: 'j@' . str_repeat('d', 300) . '.test', reference: str_repeat('r', 191),
        order: new OrderIdentity('test', str_repeat('s', 64), str_repeat('9', 191), str_repeat('o', 64)));
    $this->mails->send($mail);

    expect($this->log->lines)->toBe([])->and(($this->rows)()[0])->toMatchObject(['package' => $mail->package, 'kind' => $mail->kind, 'local_id' => str_repeat('9', 191), 'reference' => str_repeat('r', 191)])
        ->and(mb_strlen(($this->rows)()[0]->address_masked))->toBe(254);
});

it('answers the same and leaves the transaction of the caller whole when the record cannot be written', function (string $broken, bool $logger) {
    Schema::create('afina_test_work', static fn (Blueprint $t) => $t->integer('n'));
    // A statement the database itself refuses: only that ends a transaction on PostgreSQL.
    $broken === 'table' ? Schema::drop(PackageMails::TABLE) : Schema::table(PackageMails::TABLE, static fn (Blueprint $t) => $t->dropColumn('error_code'));
    $this->log->broken = $logger;
    $outcomes = DB::transaction(function () {
        DB::table('afina_test_work')->insert(['n' => 1]);
        $outcomes = [$this->mails->send(($this->mail)())->status];
        DB::table('afina_test_work')->insert(['n' => 2]);
        $outcomes[] = $this->mails->send(($this->mail)())->status;
        DB::table('afina_test_work')->insert(['n' => 3]);

        return $outcomes;
    });

    expect($outcomes)->toBe(['sent', 'sent'])->and(DB::transactionLevel())->toBe(0)
        ->and(DB::table('afina_test_work')->orderBy('n')->pluck('n')->map('intval')->all())->toBe([1, 2, 3])
        ->and($this->log->lines)->toHaveCount(2)->and($this->log->lines[0])->toContain('QueryException')->not->toContain('ana@')->not->toContain('J***');

    // Outside of a transaction too.
    expect($this->mails->send(($this->mail)())->status)->toBe('sent');
    Schema::drop('afina_test_work');
})->with(['insert fails' => ['column', false], 'no table' => ['table', false], 'the log fails too' => ['column', true]]);

it('commits and rolls back the record with the transaction of the caller', function () {
    DB::transaction(fn () => DB::transaction(fn () => $this->mails->send(($this->mail)())));
    DB::beginTransaction();
    $this->mails->send(($this->mail)());
    DB::rollBack();

    expect(($this->addresses)())->toBe(['J***@Example.test'])->and(substr_count($this->cms->smtp->text(), 'RCPT TO'))->toBe(2);
});

it('keeps no address when the person is erased at the same moment', function (bool $inside, bool $order) {
    $armed = true;
    // The marks are committed after they were looked for, right before the record is written.
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $order) {
        if ($armed && str_starts_with(afinaPlainSql(strtolower($sql)), 'insert into afina_package_mails')) {
            $armed = false;
            (new Erasures())->remember('00000000-0000-4000-8000-000000000001', [$order ? Erasures::local('order', '42', 'scommerce') : 'jana@example.test']);
        }
    });
    $send = fn () => $this->mails->send(($this->mail)(order: ($this->order)()));
    $inside ? DB::transaction($send) : $send();

    expect($armed)->toBeFalse()->and(($this->addresses)())->toBe([null])->and(($this->rows)()[0]->address_hash)->toBeNull();
})->with(['alone' => [false], 'in a transaction' => [true]])->with(['by the address' => [false], 'by the order' => [true]]);

it('says nothing about a connection that cannot call back after the commit, which the scheduled command makes up for', function () {
    DB::connection()->unsetTransactionManager();
    DB::transaction(fn () => $this->mails->send(($this->mail)()));

    expect($this->log->lines)->toBe([])->and(($this->addresses)())->toBe(['J***@Example.test']);
});

it('clears a record the erasure could not see when its process ended, with the scheduled command', function (bool $order) {
    $this->mails->send(($this->mail)(order: ($this->order)()));
    $this->mails->send(($this->mail)(order: ($this->order)('77'), recipient: 'petr@example.test'));
    $kept = DB::table(PackageMails::TABLE)->orderBy('id')->first();
    (new SubjectData())->erase($order ? new SubjectSelector([['type' => 'order', 'id' => '42']]) : new SubjectSelector([], ['jana@example.test']), 'dpo', 'request');
    DB::table(PackageMails::TABLE)->where('id', $kept->id)->update((array) $kept);
    Carbon::setTestNow(Carbon::now()->addDays(2));
    (new aFinaServiceProvider($this->app))->register();
    $command = $this->app->make(BuyerMailsCommand::class);
    $command->setOutput(new Illuminate\Console\OutputStyle(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\NullOutput()));

    expect($this->app->make(PackageMails::class))->toBe($this->app->make(PackageMails::class))
        ->and($this->app->call([$command, 'handle']))->toBe(0)
        ->and(($this->addresses)())->toBe([null, 'p***@example.test']);
})->with(['by the address' => [false], 'by the order' => [true]]);

it('sends and keeps no address when the erasure pepper cannot be read', function () {
    $this->mails->send(($this->mail)());
    putenv(ErasurePepper::ENV . '=short');
    $mails = new PackageMails(new SiteHtmlMail(fn () => $this->cms), $this->log);

    expect($mails->send(($this->mail)())->status)->toBe('sent')->and(($this->addresses)())->toBe(['J***@Example.test', null])
        // An erasure that cannot find the address must not look done.
        ->and(fn () => $mails->forget('jana@example.test'))->toThrow(ErasurePepperException::class);
});

it('finds, exports and erases the records of a person, without the ones of others', function () {
    $this->mails->send(($this->mail)(audience: PackageMail::BUYER, order: ($this->order)(), recipient: 'petr@example.test'));
    $this->mails->send(($this->mail)(order: ($this->order)(), reference: '17'));
    $this->mails->send(($this->mail)(audience: PackageMail::OPERATOR, order: ($this->order)(), recipient: 'boss@example.test'));
    $this->mails->send(($this->mail)(audience: PackageMail::MEMBER, recipient: 'eva@example.test'));
    $data = new SubjectData();
    $petr = new SubjectSelector([['type' => 'order', 'id' => '42', 'source' => 'scommerce']], ['petr@example.test']);
    $jana = new SubjectSelector([], ['jana@example.test']);

    // The buyer is not told where the gift and the note to the shop went, nor the recipient which order it was.
    $buyers = $data->export($petr)['locations']['package_mails'];
    expect(array_column($buyers, 'address_masked'))->toBe(['p***@example.test', null, null])->and(json_encode($buyers))->not->toContain('address_hash');
    $recipients = $data->export($jana)['locations']['package_mails'];
    expect($recipients)->toHaveCount(1)->and($recipients[0])->toMatchArray(['address_masked' => 'J***@Example.test', 'local_id' => null, 'source' => null, 'reference' => null]);

    expect($data->erase($jana, 'dpo', 'request')['summary']['package_mails'])->toBe(1)
        ->and(($this->addresses)())->toBe(['p***@example.test', null, 'b***@example.test', 'e***@example.test'])
        // The order is the buyer's, who was not erased.
        ->and((new Erasures())->isLocalErased('order', '42', 'scommerce'))->toBeFalse();
    expect($data->erase($petr, 'dpo', 'request')['summary']['package_mails'])->toBe(3)
        ->and(($this->addresses)())->toBe([null, null, null, 'e***@example.test'])->and(($this->rows)()[1]->reference)->toBe('17');
});

it('does not take an order of another shop or type for the one that is erased', function () {
    foreach ([new OrderIdentity('test', 'othershop', '42'), new OrderIdentity('test', 'scommerce', '42', 'booking'), ($this->order)()] as $order) {
        $this->mails->send(($this->mail)(order: $order));
    }
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42', 'source' => 'scommerce']]), 'dpo', 'request');

    expect(($this->addresses)())->toBe(['J***@Example.test', 'J***@Example.test', null]);
});

it('keeps no reference that the reader sees in the e-mail, however the HTML spells it', function (string $html) {
    expect(($this->mail)(reference: 'ABCD1234', html: $html)->keptReference())->toBeNull();
})->with(['<p>ABCD&#49;234</p>', '<p>AB<b>CD&#x31;</b>234</p>', '<a href="https://shop.test/g/ABCD%31234">open</a>']);

it('clears an address recorded long before its erasure in a transaction that was still open', function () {
    $this->mails->send(($this->mail)());
    $this->mails->send(($this->mail)(audience: PackageMail::BUYER, order: ($this->order)(), recipient: 'petr@example.test'));
    $late = array_map(static fn (object $r) => array_diff_key((array) $r, ['id' => 1]), ($this->rows)());
    (new SubjectData())->erase(new SubjectSelector([], ['jana@example.test']), 'dpo', 'request');
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42', 'source' => 'scommerce']]), 'dpo', 'request');
    DB::table(PackageMails::TABLE)->delete();
    DB::table(PackageMails::TABLE)->insert(['recorded_ts' => $late[0]['recorded_ts'] - 30 * 86400] + $late[0]);
    DB::table(PackageMails::TABLE)->insert(['recorded_ts' => $late[1]['recorded_ts'] - 30 * 86400] + $late[1]);
    // The command did not run for weeks after the erasure.
    DB::table('afina_erasures')->update(['created_at' => '2020-01-01 00:00:00']);
    $this->mails->send(($this->mail)(recipient: 'eva@example.test'));

    $this->mails->finishErasures();

    expect(($this->addresses)())->toBe([null, null, 'e***@example.test']);
});

it('exports neither the address of a member to who placed the order, nor that order to the member', function () {
    $this->mails->send(($this->mail)(audience: PackageMail::MEMBER, order: ($this->order)(), recipient: 'eva@example.test'));
    $this->mails->send(($this->mail)(audience: PackageMail::MEMBER, recipient: 'eva@example.test', reference: '9'));
    $data = new SubjectData();

    expect($data->export(new SubjectSelector([['type' => 'order', 'id' => '42', 'source' => 'scommerce']]))['locations']['package_mails'][0])
        ->toMatchArray(['address_masked' => null, 'local_id' => '42']);
    $own = $data->export(new SubjectSelector([], ['eva@example.test']))['locations']['package_mails'];
    expect($own[0])->toMatchArray(['address_masked' => 'e***@example.test', 'local_id' => null, 'source' => null])
        ->and($own[1])->toMatchArray(['address_masked' => 'e***@example.test', 'reference' => '9']);
});

it('erases without the table, as before the migration', function () {
    Schema::drop(PackageMails::TABLE);

    expect((new SubjectData())->erase(new SubjectSelector([], ['jana@example.test']), 'dpo', 'request')['summary']['package_mails'])->toBe(0)
        ->and($this->mails->forget('jana@example.test'))->toBe(0);
    $this->mails->finishErasures();
});

it('lets a package remove one address, in whatever case, and marks nobody as erased', function () {
    $this->mails->send(($this->mail)());
    $this->mails->send(($this->mail)(package: 'elcreator/other'));
    $this->mails->send(($this->mail)(recipient: 'petr@example.test'));

    expect($this->mails->forget(' JANA@example.test '))->toBe(2)->and($this->mails->forget('jana@example.test'))->toBe(0)
        ->and(($this->addresses)())->toBe([null, null, 'p***@example.test'])->and((new Erasures())->isErased('jana@example.test'))->toBeFalse();
});

it('leaves the ledger of e-mails to buyers alone', function () {
    $this->mails->send(($this->mail)(audience: PackageMail::BUYER, order: ($this->order)()));

    expect(DB::table(BuyerMails::TABLE)->count())->toBe(0);
});

it('lists the e-mails of other packages on the E-mail tab, newest first, by package and order', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $this->app->make('translator')->addNamespace('aFinaMailExample', afinaPath('tests/fixtures/mail-lang'));
    $html = static fn (array $query = []): string => (string) preg_replace('~^.*id="af-package-mails"|id="af-mail-texts".*$~s', '', (string) afinaManagerGet(['tab' => 'email'] + $query)->getContent());
    expect($html())->toContain('Found: 0');

    $this->mails->send(($this->mail)(package: 'aFinaMailExample', kind: 'card_delivered', order: ($this->order)(), reference: 'delivery-17'));
    $this->cms->smtp = new AfinaFakeSmtp(['.' => '']);
    $this->mails->send(($this->mail)(kind: 'renewal_failed', audience: PackageMail::OPERATOR, recipient: 'boss@example.test'));
    $all = $html();

    expect($all)->toContain('Found: 2')->toContain('Gift card delivered')->toContain('renewal_failed')->toContain('J***@Example.test')->toContain('af-badge">Operator of the site')
        ->toContain('Unclear')->toContain('SMTP_NO_ANSWER')->toContain('delivery-17')
        ->not->toContain('ui_mail_')->not->toContain('aFina::')->not->toContain('method="post"')->not->toContain('tab=documents')
        ->and(strpos($all, 'renewal_failed'))->toBeLessThan(strpos($all, 'Gift card delivered'));
    expect($html(['mails_package' => 'aVoucher']))->toContain('Found: 1')->toContain('renewal_failed');
    foreach (['42', 'delivery-17'] as $id) {
        expect($html(['mails_order' => $id]))->toContain('Found: 1')->toContain('Gift card delivered');
    }
    $this->mails->send(($this->mail)(package: 'elcreator/other', kind: 'welcome'));
    expect($html(['mails_package' => 'elcreator/other']))->toContain('<td>welcome</td>')->not->toContain('mail_kind_');
    DB::table(PackageMails::TABLE)->where('package', 'elcreator/other')->delete();

    for ($i = 0; $i < 50; $i++) {
        DB::table(PackageMails::TABLE)->insert(array_diff_key((array) ($this->rows)()[1], ['id' => 1]));
    }
    expect($html())->toContain('mails_page=2')->not->toContain('Gift card delivered')
        ->and($html(['mails_page' => '2', 'page' => '1']))->toContain('Gift card delivered')->not->toContain('mails_page=3');

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    expect($html())->toContain('Found: 52');
    Schema::drop(PackageMails::TABLE);
    expect($html())->toContain('af-warn')->and((string) afinaManagerGet(['tab' => 'email'])->getContent())->toContain('id="af-mail-texts"');
});

it('has a label for every audience', function () {
    foreach (PackageMail::AUDIENCES as $audience) {
        expect(require afinaPath('lang/en/global.php'))->toHaveKey('ui_mail_audience_' . $audience);
    }
});

it('runs its migration twice without harm', function () {
    $this->mails->send(($this->mail)());
    $migration = require afinaPath('database/migrations/2027_02_03_000001_create_afina_package_mails.php');
    $migration->up();
    $migration->down();

    expect(($this->rows)())->toHaveCount(1);
});

it('lists the e-mails of other packages for an agent as the tab shows them', function () {
    $this->mails->send(($this->mail)(order: ($this->order)(), reference: 'card-17'));
    $this->mails->send(($this->mail)(package: 'aOther', recipient: 'nobody'));
    $this->mails->send(($this->mail)(reference: '7Q2M88XZ'));
    $list = static fn (array $a = []) => afinaMcpCall(PackageMailsTool::class, $a);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $all = $list();

    expect($all['data'])->toMatchArray(['total' => 3, 'page' => 1, 'limit' => 20, 'has_more' => false, 'packages' => ['aOther', 'aVoucher']])
        ->and($all['data']['emails'][2])->toMatchArray(['package' => 'aVoucher', 'order' => '42', 'reference' => 'card-17', 'to' => 'J***@Example.test', 'status' => 'sent'])
        ->and($all['data']['emails'][0]['reference'])->toBeNull()
        ->and($all['json'])->not->toContain('Jana@')->not->toContain('7Q2M')->not->toContain('tok-55aa66bb')->not->toContain('hash')
        ->and($list(['order' => 'card-17'])['data']['total'])->toBe(1)->and($list(['order' => '42'])['data']['total'])->toBe(1)
        ->and($list(['package' => 'aOther'])['data']['total'])->toBe(1)->and($list(['status' => 'failed'])['data']['total'])->toBe(1)
        ->and($list(['environment' => 'live'])['data']['total'])->toBe(0)
        ->and($list(['limit' => 2, 'page' => 2])['data'])->toMatchArray(['limit' => 2, 'page' => 2, 'has_more' => false])
        ->and($list(['limit' => 500])['data']['limit'])->toBe(50);

    foreach ([['status' => 'lost'], ['environment' => 'demo'], ['order' => str_repeat('x', 192)], ['page' => 'x']] as $bad) {
        expect($list($bad)['ok'])->toBeFalse();
    }

    afinaMcpAs(AFINA_MCP_MANAGER, []);
    expect($list()['ok'])->toBeFalse();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    Schema::drop(PackageMails::TABLE);
    expect($list()['ok'])->toBeFalse();
});
