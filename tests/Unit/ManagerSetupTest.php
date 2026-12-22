<?php

require_once __DIR__ . '/../setup.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\SetupCheckCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Setup\MappingNeed;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\WordingCheck;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** The Setup tab: what it shows to whom, that reading changes nothing, and that a gap stops nothing else. */

beforeEach(function () {
    $this->app = afinaSetupBoot();
    $this->html = fn (array $query = []) => (string) afinaManagerGet(['tab' => 'setup'] + $query)->getContent();
    $this->count = fn (string $html, string $status) => (int) (preg_match('~data-count="' . $status . '">[^<]*: (\d+)<~', $html, $m) === 1 ? $m[1] : -1);
    $this->command = function (array $input = []): array {
        $command = new SetupCheckCommand();
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $in = new ArrayInput($input, $command->getDefinition());
        $command->setInput($in);
        $command->setOutput(new OutputStyle($in, $output));
        // From execute() on, as artisan does; run() needs the whole application.
        $code = (new ReflectionMethod($command, 'execute'))->invoke($command, $in, $output);

        return [$code, trim($output->fetch())];
    };
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('counts what passed of what applies, and a saved mapping settles its finding at once', function () {
    afinaSetupDescribe(new PackageSetup(mappings: [new MappingNeed('tax_code', ['SK:23'], 'Tax codes')], syncs: [], questions: []));
    $id = afinaFakeConnection()->id();
    afinaSetupHealth()->run('console');
    $html = ($this->html)();

    expect($html)->toContain('Tax codes: no value for SK:23.')->toContain('your accountant')->toContain('The affected work waits.')
        ->toContain('tab=mappings&amp;connection=' . $id)->not->toContain('aFina::')->not->toContain('ui_setup')
        ->and(($this->count)($html, 'blocked'))->toBe(1)
        ->and(preg_match('~Passed: (\d+) of (\d+) that apply~', $html, $m))->toBe(1)
        ->and((int) $m[1])->toBe(($this->count)($html, 'passed'))
        // What does not apply is shown and not counted; what is unknown is counted and has not passed.
        ->and((int) $m[2])->toBe(array_sum(array_map(fn ($s) => ($this->count)($html, $s), ['passed', 'attention', 'blocked', 'unknown'])))
        ->and(($this->count)($html, 'inapplicable'))->toBeGreaterThan(0)
        ->and(($this->count)($html, 'unknown'))->toBeGreaterThan(0);

    expect(afinaManagerPost('mappingSave', ['connection' => $id, 'domain' => 'tax_code', 'key' => 'SK:23', 'value' => 'V23', 'reason' => 'tax advisor'])->getStatusCode())->toBe(303);

    $after = ($this->html)();
    expect(($this->count)($after, 'blocked'))->toBe(0)->and(($this->count)($after, 'passed'))->toBe((int) $m[1] + 1)
        ->and($after)->not->toContain('Out of date');
});

it('renders without a write, a run or a call to the service, and the recheck calls none either', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    $calls = FakeConnector::$calls;
    $before = DB::table('afina_setup_results')->orderBy('id')->get()->toJson();
    Carbon::setTestNow(Carbon::now()->addHours(3));
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    $html = ($this->html)();
    $overview = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    expect(preg_grep('/^\s*(insert|update|delete|replace)/i', $queries))->toBe([])
        ->and(DB::table('afina_setup_results')->orderBy('id')->get()->toJson())->toBe($before)
        ->and($html)->toContain('Out of date: last checked')->toContain('Before that:')
        ->and(($this->count)($html, 'passed'))->toBe(0)
        ->and($overview)->toContain('Passed: 0 of')->toContain('tab=setup');

    afinaSetupBeat();
    expect(afinaManagerPost('setupCheck', [])->headers->get('Location'))->toContain('notice=setup_checked')
        ->and(FakeConnector::$calls)->toBe($calls)
        ->and(($this->html)(['notice' => 'setup_checked']))->toContain('The setup is checked.')->not->toContain('Out of date');
});

it('lets a viewer read and only a manager run the checks or open a form', function () {
    $connection = afinaFakeConnection();
    $this->app->make(ConnectionRepository::class)->transitionStatus($connection->id(), 'needs_reauth');
    afinaSetupHealth()->run('console');
    $edit = 'edit=' . $connection->id();
    expect(($this->html)())->toContain('setup/check')->toContain($edit);

    afinaMcpAs(7, [Permissions::VIEW]);
    $ran = DB::table('afina_setup_results')->max('ran_at');
    Carbon::setTestNow(Carbon::now()->addMinute());
    expect(($this->html)())->not->toContain('setup/check')->not->toContain($edit)->toContain('tab=connections')
        ->and(afinaManagerPost('setupCheck', [])->getStatusCode())->toBe(403)
        ->and(DB::table('afina_setup_results')->max('ran_at'))->toBe($ran);

    afinaMcpAs(7, []);
    expect(afinaManagerGet(['tab' => 'setup'])->getStatusCode())->toBe(403);
});

it('keeps environments and connections apart', function () {
    $live = afinaFakeConnection();
    $test = afinaFakeConnection('trial', 'test');
    $this->app->make(ConnectionRepository::class)->transitionStatus($test->id(), 'needs_reauth');
    afinaSetupHealth()->run('console');

    $html = ($this->html)(['environment' => 'live']);
    // A count opens its answers and keeps the environment.
    expect($html)->toMatch('~href="[^"]*\?tab=setup&amp;environment=live&amp;status=blocked"~')->not->toContain('data-finding="connection_reauth"')->and(($this->count)($html, 'blocked'))->toBe(0)
        ->and(($this->html)(['environment' => 'test']))->toContain('data-finding="connection_reauth"')
        ->and(($this->html)(['connection' => $live->id()]))->not->toContain('data-finding="connection_reauth"')
        ->and(($this->html)(['status' => 'passed']))->toContain('data-status="passed"')->not->toContain('data-status="unknown"')
        ->and(($this->html)(['connection' => 'gone']))->toContain('No check matches.')->not->toContain('has not been checked yet')
        ->and(($this->html)(['status' => 'fine']))->toContain('Unknown status');
});

it('says that nothing is known before the first run and before the migration', function () {
    afinaFakeConnection();
    DB::table('afina_setup_results')->delete();
    expect(($this->html)())->toContain('has not been checked yet')->not->toContain('data-count=')
        ->and((string) afinaManagerGet(['tab' => 'overview'])->getContent())->toContain('has not been checked yet');

    $this->app->forgetInstance(Elcreator\aFina\Setup\SetupHealth::class);
    Schema::drop('afina_setup_results');
    expect(($this->html)())->toContain('Run the migrations')->not->toContain('setup/check')
        ->and(($this->command)()[0])->toBe(1)->and(($this->command)(['--due' => true]))->toBe([0, '']);
});

it('saves a change also when the checks after it fail', function () {
    afinaSetupHealth()->installed();
    Schema::drop('afina_setup_results');
    $id = afinaFakeConnection()->id();

    expect(afinaManagerPost('mappingSave', ['connection' => $id, 'domain' => 'tax_code', 'key' => 'SK:23', 'value' => 'V23', 'reason' => 'tax advisor'])->getStatusCode())->toBe(303)
        ->and(DB::table('afina_mappings')->where('connection_id', $id)->count())->toBe(1);
});

it('delivers for one connection while another is blocked and a package fails its checks', function () {
    afinaSetupDescribe(static fn () => throw new LogicException('broken package'));
    $blocked = afinaFakeConnection('blocked');
    $this->app->make(ConnectionRepository::class)->transitionStatus($blocked->id(), 'needs_reauth');
    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->register(new class () implements EventSubscriberInterface {
        public function id(): string
        {
            return 'erp:ok';
        }

        public function eventTypes(): array
        {
            return ['OrderCreated'];
        }

        public function handle(IntegrationEvent $event): DeliveryOutcome
        {
            return DeliveryOutcome::succeeded();
        }
    }, afinaFakeConnection('ok')->id(), 'live');
    expect(afinaSetupCodes('connection', $blocked->id()))->toBe(['blocked:connection_reauth']);

    $event = afinaMcpEvent('7');
    (new DeliveryWorker($registry, new EventStore(), new Backoff(3, 30, 3600), new Heartbeat(), 60, 10))->run();
    expect(DB::table('afina_deliveries')->where('event_id', $event)->value('status'))->toBe(DeliveryStatus::SUCCEEDED);
});

it('is read by the manager, the schedule and nothing that sells, pays, delivers or issues', function () {
    $readers = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen(afinaPath('src')) + 1));

        if (!str_starts_with($path, 'Setup/') && preg_match('/\bSetup\\\\|\bSetupHealth\b|afina_setup_results/', (string) file_get_contents($file->getPathname())) === 1) {
            $readers[] = $path;
        }
    }

    sort($readers);
    // The advice board only informs: it reads the stored decisions and the owner's records and writes only its own table.
    // The questions for an accountant read the same decisions and write their own tables and the owner's records.
    expect($readers)->toBe(['Admin/SetupAdmin.php', 'Advice/AdviceBoard.php', 'Advice/AdviceNotes.php', 'Advice/AdviceRow.php', 'Advice/Questionnaires.php',
        'Console/SetupCheckCommand.php', 'aFinaServiceProvider.php']);
});

it('shows a question with its deadline and an outside link, and no secret, as supported wording', function () {
    afinaSetupDescribe(new PackageSetup(mappings: [], syncs: [], questions: [new OpenQuestion('question:fakeerp.gift_card_tax', 'When is tax recorded for gift cards? <b>api_key=' . AFINA_MCP_MARKER . '</b>',
        SetupRole::TAX_ADVISER, false, 'The export of gift card sales.', SetupTarget::url('https://erp.example.test/help'), new DateTimeImmutable('2027-01-31'), 'Notice of Fake ERP')]));
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    $html = ($this->html)();

    expect($html)->toContain('When is tax recorded for gift cards?')->toContain('your tax adviser')->toContain('Until 2027-01-31 (Notice of Fake ERP)')
        ->toContain('href="https://erp.example.test/help" target="_blank" rel="noopener noreferrer"')->toContain('Work goes on meanwhile.')
        ->not->toContain(AFINA_MCP_MARKER)->not->toContain('<b>api')
        ->and(json_encode(DB::table('afina_setup_results')->get()))->not->toContain(AFINA_MCP_MARKER)
        ->and(WordingCheck::text($html, WordingCheck::HTML))->toBe([]);
});

it('checks on the command line, and on schedule only after a change or some time', function () {
    afinaFakeConnection();
    [$code, $text] = ($this->command)();
    expect($code)->toBe(0)->and($text)->toMatch('/^\[afina:setup:check\] passed \d+, attention \d+, blocked 0, unknown \d+, inapplicable \d+\.$/')
        ->and(($this->command)(['--due' => true]))->toBe([0, '']);

    afinaFakeConnection('second');
    expect(($this->command)(['--due' => true])[1])->toContain('passed')->and(($this->command)(['--due' => true])[1])->toBe('');

    Carbon::setTestNow(Carbon::now()->addMinutes(16));
    expect(($this->command)(['--due' => true])[1])->toContain('passed')
        ->and(DB::table('afina_setup_results')->value('ran_by'))->toBe('schedule');
});
