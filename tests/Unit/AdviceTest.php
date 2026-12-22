<?php

require_once __DIR__ . '/../setup.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Advice\AdviceNotes;
use Elcreator\aFina\Mcp\Tools\AdviceRecordTool;
use Elcreator\aFina\Mcp\Tools\SetupTool;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupCheck;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\WordingCheck;
use Illuminate\Support\Facades\DB;

/** Technical checks and professional review side by side: neither decides, hides or overwrites the other. */

const AFINA_ADVICE_SUBJECT = 'question:fakeerp.gift_card_tax';

beforeEach(function () {
    $this->app = afinaSetupBoot();
    Carbon::setTestNow('2026-12-21 10:00:00');
    afinaSetupDescribe(new PackageSetup(mappings: [], syncs: [], questions: [new OpenQuestion(AFINA_ADVICE_SUBJECT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER, false, 'The export of gift card sales.')]));
    $this->report = fn (array $args = []): array => afinaMcpCall(SetupTool::class, $args)['data'];
    $this->advice = fn (array $args = []): array => array_column(($this->report)($args)['advice']['rows'], null, 'subject');
    $this->check = fn (string $check, array $args = []): ?array => array_values(array_filter(($this->report)($args)['checks'], static fn (array $c) => $c['check'] === $check))[0] ?? null;
    // Swaps what the fake package says about its decisions; describe() takes one answer per package.
    $this->questions = function (array $questions): void {
        $checks = $this->app->make(SetupChecks::class);
        (new ReflectionProperty($checks, 'described'))->setValue($checks, [FakeConnector::ID => static fn () => new PackageSetup(mappings: [], syncs: [], questions: $questions)]);
    };
    $this->record = fn (array $args): array => afinaMcpCall(AdviceRecordTool::class, $args + ['subject' => AFINA_ADVICE_SUBJECT, 'confirm' => true, 'connection' => (string) DB::table('afina_connections')->orderBy('id')->value('id')]);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
});

it('shows a passed live check beside unanswered advice, in the manager and the agent tool', function () {
    $id = afinaFakeConnection()->id();
    afinaConnections()->test($id);
    afinaSetupHealth()->run('console');
    $report = ($this->report)();
    $connection = ($this->check)('connection');

    expect($connection['status'])->toBe('passed')->and($connection['basis'])->toBe('service')->and($connection['evidence_at'])->not->toBeNull()
        ->and($report['advice']['rows'][0]['state'])->toBe('suggested')->and($report['advice']['rows'][0]['who'])->toBe('tax_adviser')
        ->and($report['advice']['counts']['suggested'])->toBe(1)->and($report['advice']['counts']['confirmed'])->toBe(0)
        // Two separate sets of counts and no score that joins them.
        ->and(array_keys($report))->toContain('counts', 'advice')->not->toContain('score')->not->toContain('compliance')
        ->and(json_encode($report['advice']))->not->toContain('score');

    $html = (string) afinaManagerGet(['tab' => 'setup'])->getContent();
    expect($html)->toContain('Technical checks')->toContain('Professional review')->toContain('Review suggested')->toContain('When is tax recorded for gift cards?')
        ->toContain('Nothing is recorded yet, so it is not verified that anyone reviewed it.')->toContain('Rests on: an answer of the live service')
        ->toContain('data-advice-count="suggested">Review suggested: 1<')->toContain('your tax adviser')
        ->and(WordingCheck::text($html, WordingCheck::HTML))->toBe([]);
});

it('keeps a recorded confirmation through an outage and a recheck, and the confirmation lifts no block', function () {
    $connection = afinaFakeConnection();
    afinaConnections()->test($connection->id());
    afinaSetupHealth()->run('console');
    expect(($this->record)(['answer' => 'advised', 'on' => '2026-12-10', 'adviser' => 'Jana Novak, Novak Accounting', 'evidence' => 'mail of 10 December', 'note' => 'Record the tax at the sale.'])['data']['recorded'])->toBe('confirmed');
    $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class)->transitionStatus($connection->id(), 'needs_reauth');

    foreach ([0, 1] as $after) {
        $after === 1 && afinaSetupHealth()->run('manager:1');
        afinaSetupHealth()->run('console');
        $codes = afinaSetupCodes('connection');
        $row = ($this->advice)()[AFINA_ADVICE_SUBJECT];

        // The service is out of reach: blocked. The confirmation stays, with its day.
        expect($codes)->toBe(['blocked:connection_reauth'])->and($row['state'])->toBe('confirmed')->and($row['on'])->toBe('2026-12-10')
            ->and($row['adviser_named'])->toBeTrue()->and($row['has_evidence'])->toBeTrue()->and($row['open'])->toBeTrue()
            ->and(($this->check)('decisions')['findings'][0]['code'])->toBe('decision_open');
    }

    // The agent never reads the name or the free text; the manager does.
    $agent = json_encode(($this->report)());
    $html = (string) afinaManagerGet(['tab' => 'setup'])->getContent();
    expect($agent)->not->toContain('Jana Novak')->not->toContain('Record the tax')->not->toContain('mail of 10 December')
        ->and($html)->toContain('Confirmation recorded')->toContain('Adviser: Jana Novak, Novak Accounting')->toContain('Reference: mail of 10 December')
        ->toContain('aFina has not checked the adviser')->toContain('Blocked')
        ->and(WordingCheck::text($html, WordingCheck::HTML))->toBe([]);
});

it('keeps a confirmation listed after the question leaves the checks', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'advised', 'on' => '2026-12-10', 'adviser' => 'Jana Novak', 'evidence' => 'mail of 10 December']);
    DB::table('afina_setup_results')->where('check_key', 'decisions')->delete();

    $row = ($this->advice)()[AFINA_ADVICE_SUBJECT];
    expect($row['state'])->toBe('confirmed')->and($row['open'])->toBeFalse()
        ->and((string) afinaManagerGet(['tab' => 'setup'])->getContent())->toContain('The checks no longer list it as open.');
});

it('shows a stale simulation as unknown with its basis, and advice does not move', function () {
    $test = afinaFakeConnection('trial', 'test');
    afinaConnections()->test($test->id());
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'asked']);
    $fresh = ($this->check)('connection');

    expect($fresh['status'])->toBe('passed')->and($fresh['basis'])->toBe('simulation')->and($fresh['stale'])->toBeNull();

    Carbon::setTestNow(Carbon::now()->addHours(3));
    $old = ($this->check)('connection');
    $html = (string) afinaManagerGet(['tab' => 'setup'])->getContent();

    // Neither a success nor a failure: out of date, and still a simulation.
    expect($old['status'])->toBe('unknown')->and($old['stale'])->toBe('old')->and($old['basis'])->toBe('simulation')
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['state'])->toBe('awaiting_response')
        ->and($html)->toContain('Rests on: an answer of a test service, a simulation of the live one')->toContain('Out of date: last checked')->toContain('Awaiting response');
});

it('derives the state from what is recorded, never from a label', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    $advised = fn (array $args) => ($this->record)($args + ['answer' => 'advised', 'on' => '2026-12-10']);

    // An offline note alone is the owner's report.
    expect($advised(['note' => 'My accountant said by phone: at the sale.'])['data']['recorded'])->toBe('owner_reported')
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['state'])->toBe('owner_reported');
    // A role is no name, and a name without a reference is no confirmation.
    expect($advised(['adviser' => 'my accountant', 'evidence' => 'mail 10 Dec'])['data']['recorded'])->toBe('owner_reported')
        ->and($advised(['adviser' => 'Accountant', 'evidence' => 'mail 11 Dec'])['data']['recorded'])->toBe('owner_reported')
        ->and($advised(['adviser' => 'Jana Novak'])['data']['recorded'])->toBe('owner_reported')
        ->and($advised(['adviser' => 'Jana Novak', 'evidence' => 'mail 10 Dec'])['data']['recorded'])->toBe('confirmed')
        ->and(AdviceNotes::named('the tax adviser'))->toBeFalse()->and(AdviceNotes::named('Tax Adviser'))->toBeFalse()->and(AdviceNotes::named('J. Novak'))->toBeTrue()
        ->and(AdviceNotes::named('1234'))->toBeFalse();

    // Advice needs a day and something that says what it was; the future is refused.
    expect(($this->record)(['answer' => 'advised', 'note' => 'x'])['data']['error'])->toBe('invalid')
        ->and(($this->record)(['answer' => 'advised', 'on' => '2026-12-10'])['data']['error'])->toBe('invalid')
        ->and($advised(['note' => 'later', 'on' => '2027-01-01'])['data']['error'])->toBe('invalid')
        ->and(($this->record)(['answer' => 'advised', 'on' => 'yesterday', 'note' => 'x'])['data']['error'])->toBe('invalid')
        ->and(($this->record)(['answer' => 'maybe'])['data']['error'])->toBe('invalid')
        ->and(($this->record)(['answer' => 'asked', 'confirm' => false])['data']['error'])->toBe('invalid')
        ->and(($this->record)(['answer' => 'asked', 'subject' => 'not a setting'])['data']['error'])->toBe('invalid')
        ->and(($this->record)(['answer' => 'asked', 'connection' => 'gone'])['data']['error'])->toBe('not_found');

    // A decision nobody lists, or one listed for another connection, is refused and the listed ones are named.
    $refused = ($this->record)(['answer' => 'asked', 'subject' => 'question:fakeerp.other', 'confirm' => true]);
    $elsewhere = ($this->record)(['answer' => 'asked', 'connection' => '']);
    expect($refused['data']['error'])->toBe('invalid')->and($refused['data']['message'])->toContain(AFINA_ADVICE_SUBJECT)->toContain('connection ')
        ->and($elsewhere['data']['error'])->toBe('invalid')->and(DB::table('afina_advice_notes')->where('subject', 'question:fakeerp.other')->count())->toBe(0);
});

it('repeats nothing, withdraws a record and goes back to the suggestion', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');

    expect(($this->record)(['answer' => 'asked', 'on' => '2026-12-12'])['data']['recorded'])->toBe('awaiting_response')
        ->and(($this->record)(['answer' => 'asked', 'on' => '2026-12-12'])['data']['recorded'])->toBeNull()
        ->and(DB::table('afina_advice_notes')->count())->toBe(1)
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['state'])->toBe('awaiting_response')
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['on'])->toBe('2026-12-12');

    expect(($this->record)(['answer' => 'withdraw', 'note' => 'asked the wrong person'])['data']['recorded'])->toBe('withdrawn')
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['state'])->toBe('suggested')
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['has_note'])->toBeFalse()
        // The history stays.
        ->and(DB::table('afina_advice_notes')->count())->toBe(2)
        ->and(($this->record)(['answer' => 'withdraw'])['data']['error'])->toBe('invalid');
});

it('marks a statement due when its day passed or the setting changed, and keeps what it was', function () {
    $connection = afinaFakeConnection();
    $subject = 'connection:' . FakeConnector::ID . '.base_url';
    ($this->questions)([new OpenQuestion($subject, 'Which value is right for invoices?', SetupRole::ACCOUNTANT)]);
    afinaSetupHealth()->run('console');
    $record = fn (array $args) => afinaMcpCall(AdviceRecordTool::class, $args + ['subject' => $subject, 'connection' => $connection->id(), 'confirm' => true, 'answer' => 'advised', 'on' => '2026-12-10',
        'adviser' => 'Jana Novak', 'evidence' => 'mail of 10 December']);
    $row = fn () => array_values(array_filter(($this->report)()['advice']['rows'], static fn ($r) => $r['subject'] === $subject))[0];

    $record(['review_by' => '2026-12-20']);
    expect($row())->toMatchArray(['state' => 'due', 'due' => 'date', 'recorded' => 'confirmed', 'on' => '2026-12-10']);

    $record(['review_by' => '2027-12-20']);
    expect($row())->toMatchArray(['state' => 'confirmed', 'due' => null]);

    // The value changed after the confirmation: it was given for another one.
    afinaConnections()->update($connection->id(), afinaConnections()->get($connection->id())->configRevision(), ['base_url' => 'https://paid.example.test']);
    $changed = $row();
    expect($changed)->toMatchArray(['state' => 'due', 'due' => 'changed', 'recorded' => 'confirmed'])
        ->and(DB::table('afina_advice_notes')->get()->toJson())->not->toContain('paid.example');

    // Recorded again for the value now.
    $record(['note' => 'again']);
    expect($row()['state'])->toBe('confirmed')
        ->and((string) afinaManagerGet(['tab' => 'setup'])->getContent())->toContain('data-advice-state="confirmed"');

    // The connection is gone: the setting cannot be read, so it is not shown to be unchanged.
    afinaConnections()->delete($connection->id(), afinaConnections()->get($connection->id())->configRevision());
    afinaSetupHealth()->run('console');
    expect(array_values(array_filter(($this->report)()['advice']['rows'], static fn ($r) => $r['subject'] === $subject))[0])->toMatchArray(['state' => 'due', 'due' => 'changed']);
});

it('reads a result stored before the basis was kept, and a package that sets evidence without a basis', function () {
    $stored = ['status' => 'passed', 'note' => 'aFina::setup.ok_connection', 'params' => [], 'evidence_at' => '2026-12-01T10:00:00.000Z', 'findings' => []];
    $old = SetupResult::fromArray($stored);
    $local = SetupResult::fromArray(['evidence_at' => null] + $stored);

    // Evidence of a service whose kind is not said is not told as live.
    expect($old->basis)->toBeNull()->and($old->toArray()['basis'])->toBeNull()->and($local->basis?->value)->toBe('local')
        ->and(SetupResult::fromArray($old->toArray())->basis)->toBeNull()
        ->and(SetupResult::of([], '', null, [], \Elcreator\aFina\Setup\SetupBasis::SERVICE)->basis->value)->toBe('service');
});

it('lets a viewer read the state without names and notes, and only a manager record', function () {
    $id = afinaFakeConnection()->id();
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'advised', 'on' => '2026-12-10', 'adviser' => 'Jana Novak', 'evidence' => 'mail of 10 December', 'note' => 'At the sale.']);

    afinaMcpAs(7, [Permissions::VIEW]);
    $html = (string) afinaManagerGet(['tab' => 'setup'])->getContent();

    expect($html)->toContain('Confirmation recorded')->toContain('A named adviser was recorded.')->toContain('A reference was recorded.')
        ->not->toContain('Jana Novak')->not->toContain('mail of 10 December')->not->toContain('At the sale.')->not->toContain('setup/advice')
        ->and(afinaManagerPost('adviceRecord', ['subject' => AFINA_ADVICE_SUBJECT, 'connection' => $id, 'answer' => 'asked', 'confirm' => '1'])->getStatusCode())->toBe(403)
        ->and(DB::table('afina_advice_notes')->count())->toBe(1);

    afinaMcpAs(7, [Permissions::MANAGE, Permissions::VIEW]);
    $post = afinaManagerPost('adviceRecord', ['subject' => AFINA_ADVICE_SUBJECT, 'connection' => $id, 'answer' => 'withdraw', 'confirm' => '1']);
    expect($post->getStatusCode())->toBe(303)->and($post->headers->get('Location'))->toContain('notice=advice_recorded')
        ->and((string) afinaManagerGet(['tab' => 'setup', 'notice' => 'advice_recorded'])->getContent())->toContain('Recorded. No setting and no check changed.')
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['state'])->toBe('suggested');
});

it('counts the two dimensions apart on the overview and filters the advice by connection', function () {
    $a = afinaFakeConnection('acme');
    $b = afinaFakeConnection('beta');
    afinaSetupHealth()->run('console');
    $overview = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    // One open question for each connection: two rows with the same subject, told apart by connection.
    expect($overview)->toContain('Professional review, counted apart from the checks')->toContain('data-advice-count="suggested">Review suggested: 2<')
        ->and(count(($this->report)(['connection' => $a->id()])['advice']['rows']))->toBe(1)
        ->and(($this->report)(['connection' => $a->id()])['advice']['rows'][0]['connection_id'])->toBe($a->id());

    ($this->record)(['answer' => 'asked', 'connection' => $b->id()]);
    $states = array_column(($this->report)()['advice']['rows'], 'state', 'connection_id');
    expect($states[$a->id()])->toBe('suggested')->and($states[$b->id()])->toBe('awaiting_response');
});

it('lists a confirmation when the package fails or says nothing about its decisions', function () {
    // The describe() set in beforeEach is the old connector's: swap it for one that throws.
    $connection = afinaFakeConnection();
    afinaConnections()->test($connection->id());
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'advised', 'on' => '2026-12-10', 'adviser' => 'Jana Novak', 'evidence' => 'mail 10 Dec']);
    $checks = $this->app->make(\Elcreator\aFina\Setup\SetupChecks::class);
    (new ReflectionProperty($checks, 'described'))->setValue($checks, [FakeConnector::ID => static fn () => throw new LogicException('boom')]);
    afinaSetupHealth()->run('console');

    // The decisions check is unknown, the connection check is not touched, and the confirmation stands.
    expect(afinaSetupCodes('decisions'))->toBe(['unknown:package_failed'])->and(afinaSetupCodes('connection'))->toBe(['passed'])
        ->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['state'])->toBe('confirmed')->and(($this->advice)()[AFINA_ADVICE_SUBJECT]['open'])->toBeNull()
        ->and(($this->report)()['advice']['known'])->toBeFalse();
    // The decision is not said to be closed while the checks that would list it are unknown.
    $shown = (string) afinaManagerGet(['tab' => 'setup'])->getContent();
    expect($shown)->toContain('Not known whether the checks still list it as open.')->not->toContain('The checks no longer list it as open.');

    // Nothing recorded and the open decisions not known: that is not "none".
    DB::table('afina_advice_notes')->delete();
    $html = (string) afinaManagerGet(['tab' => 'setup'])->getContent();
    expect(($this->report)()['advice']['rows'])->toBe([])->and($html)->toContain('Not known which decisions wait for an adviser')
        ->toContain('does not mean that nothing waits')->not->toContain('No decision needs an adviser right now')
        ->and((string) afinaManagerGet(['tab' => 'overview'])->getContent())->toContain('Not known which decisions wait for an adviser');

    // Known, and none: said as such.
    ($this->questions)([]);
    afinaSetupHealth()->run('console');
    expect(($this->report)()['advice']['known'])->toBeTrue()
        ->and((string) afinaManagerGet(['tab' => 'setup'])->getContent())->toContain('No decision needs an adviser right now and none is recorded.');
});

it('reads a decisions result stored before findings had a subject as not known', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    $row = DB::table('afina_setup_results')->where('check_key', 'decisions')->first();
    $result = json_decode((string) $row->result, true);
    expect($result['findings'][0]['subject'])->toBe(AFINA_ADVICE_SUBJECT);

    foreach ($result['findings'] as &$finding) {
        unset($finding['subject']);
    }

    DB::table('afina_setup_results')->where('check_key', 'decisions')->update(['result' => json_encode($result)]);
    $advice = ($this->report)()['advice'];

    // Fresh otherwise, but the open decision cannot be read: not "none" until the checks run again.
    expect($advice)->toMatchArray(['known' => false, 'rows' => []])
        ->and((string) afinaManagerGet(['tab' => 'setup'])->getContent())->toContain('Not known which decisions wait for an adviser')->not->toContain('No decision needs an adviser right now');

    afinaSetupHealth()->run('console');
    expect(($this->report)()['advice']['known'])->toBeTrue()->and(($this->advice)())->toHaveKey(AFINA_ADVICE_SUBJECT);
});

it('says nothing is known before the first run', function () {
    $report = ($this->report)();

    expect($report['advice'])->toMatchArray(['known' => false, 'rows' => []])
        ->and((string) afinaManagerGet(['tab' => 'setup'])->getContent())->toContain('Not known which decisions wait for an adviser')->not->toContain('No decision needs an adviser right now');
});

it('lists a question with its own link, and a decision that another check names', function () {
    ($this->questions)([new OpenQuestion(AFINA_ADVICE_SUBJECT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER, false, '', SetupTarget::url('https://erp.example.test/help'))]);
    $connection = afinaFakeConnection();
    $checks = $this->app->make(SetupChecks::class);
    $checks->add(new class ($connection) implements SetupCheck {
        public function __construct(private $connection)
        {
        }

        public function key(): string
        {
            return 'fakeerp_vat';
        }

        public function label(): string
        {
            return 'VAT of Fake ERP';
        }

        public function scopes(): array
        {
            return [SetupScope::connection($this->connection)];
        }

        public function run(SetupScope $scope): SetupResult
        {
            return SetupResult::of([new SetupFinding(SetupStatus::ATTENTION, 'vat_open', 'Which rate does the service use for digital goods?', '', true, SetupRole::ACCOUNTANT,
                subject: 'question:fakeerp.digital_rate')]);
        }
    });
    afinaSetupHealth()->run('console');
    $rows = array_column(($this->report)()['advice']['rows'], null, 'subject');

    expect(array_keys($rows))->toEqualCanonicalizing([AFINA_ADVICE_SUBJECT, 'question:fakeerp.digital_rate'])
        ->and($rows[AFINA_ADVICE_SUBJECT]['state'])->toBe('suggested')->and($rows['question:fakeerp.digital_rate']['topic'])->toBe('Which rate does the service use for digital goods?')
        ->and(($this->record)(['answer' => 'asked', 'subject' => 'question:fakeerp.digital_rate'])['data']['recorded'])->toBe('awaiting_response')
        // A finding stored before subjects were kept has none, and is no decision.
        ->and(SetupFinding::fromArray(['status' => 'attention', 'code' => 'x_y', 'message' => 'm', 'who' => 'accountant'])->subject)->toBe('');
});

it('fingerprints the named field of a structured setting, not its parent', function () {
    $connection = afinaFakeConnection();
    $board = new \Elcreator\aFina\Advice\AdviceBoard($this->app);
    $set = fn (array $routes) => DB::table('afina_connections')->where('id', $connection->id())->update(['config' => json_encode(['base_url' => 'https://erp.example.test', 'routes' => $routes])]);
    $print = fn (string $key) => $board->fingerprint('connection:' . FakeConnector::ID . '.' . $key, $connection->id());

    $set(['tax_code' => 'A', 'other' => 'x']);
    $tax = $print('routes.tax_code');
    $parent = $print('routes');
    $set(['tax_code' => 'A', 'other' => 'y']);

    // A sibling changed: the named field did not, the parent did.
    expect($print('routes.tax_code'))->toBe($tax)->and($print('routes'))->not->toBe($parent);
    $set(['tax_code' => 'B', 'other' => 'y']);
    expect($print('routes.tax_code'))->not->toBe($tax);

    // Inside a list: that field of every item.
    $set([['code' => 'A', 'label' => 'x'], ['code' => 'B', 'label' => 'x']]);
    $codes = $print('routes.code');
    $set([['code' => 'A', 'label' => 'y'], ['code' => 'B', 'label' => 'y']]);
    expect($print('routes.code'))->toBe($codes);
});

it('accepts an adviser written in another script', function () {
    expect(AdviceNotes::named('Иван Петров'))->toBeTrue()->and(AdviceNotes::named('张伟'))->toBeTrue()->and(AdviceNotes::named('Ing. Černá'))->toBeTrue()
        ->and(AdviceNotes::named('???'))->toBeFalse()->and(AdviceNotes::named("\xC3\x28"))->toBeFalse();

    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    expect(($this->record)(['answer' => 'advised', 'on' => '2026-12-10', 'adviser' => '张伟', 'evidence' => 'mail 10 Dec'])['data']['recorded'])->toBe('confirmed');
});

it('carries the target a check gives its decision to the advice row', function () {
    ($this->questions)([new OpenQuestion(AFINA_ADVICE_SUBJECT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER, false, '', SetupTarget::url('https://erp.example.test/help'))]);
    afinaFakeConnection();
    afinaSetupHealth()->run('console');

    expect(($this->advice)()[AFINA_ADVICE_SUBJECT]['link'])->toBe(['url' => 'https://erp.example.test/help']);

    // Recorded, then the check lists it as before: still its own target.
    ($this->record)(['answer' => 'asked']);
    expect(($this->advice)()[AFINA_ADVICE_SUBJECT]['link'])->toBe(['url' => 'https://erp.example.test/help']);
});

it('does not read a decision as closed while a check of a package that may list it is unknown', function () {
    $connection = afinaFakeConnection();
    $fails = new class ($connection) implements SetupCheck {
        public bool $fail = false;

        public function __construct(private $connection)
        {
        }

        public function key(): string
        {
            return 'fakeerp_vat';
        }

        public function label(): string
        {
            return 'VAT of Fake ERP';
        }

        public function scopes(): array
        {
            return [SetupScope::connection($this->connection)];
        }

        public function run(SetupScope $scope): SetupResult
        {
            $this->fail && throw new LogicException('boom');

            return SetupResult::of([new SetupFinding(SetupStatus::ATTENTION, 'vat_open', 'Which rate does the service use for digital goods?', '', true, SetupRole::ACCOUNTANT,
                subject: 'question:fakeerp.digital_rate')]);
        }
    };
    $this->app->make(SetupChecks::class)->add($fails);
    ($this->questions)([]);
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'advised', 'on' => '2026-12-10', 'adviser' => 'Jana Novak', 'evidence' => 'mail', 'subject' => 'question:fakeerp.digital_rate']);
    $row = fn () => ($this->advice)()['question:fakeerp.digital_rate'];

    expect(($this->report)()['advice']['known'])->toBeTrue()->and($row()['open'])->toBeTrue();

    // The check can no longer answer: the decision is not said to be closed, nor "none" known.
    $fails->fail = true;
    afinaSetupHealth()->run('console');
    expect(afinaSetupCodes('fakeerp_vat'))->toContain('unknown:check_failed')->and(($this->report)()['advice']['known'])->toBeFalse();
});

it('shows the outside link of a decision in the manager', function () {
    ($this->questions)([new OpenQuestion(AFINA_ADVICE_SUBJECT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER, false, '', SetupTarget::url('https://erp.example.test/help'))]);
    afinaFakeConnection();
    afinaSetupHealth()->run('console');

    expect((string) afinaManagerGet(['tab' => 'setup'])->getContent())->toContain('href="https://erp.example.test/help"');
});

it('keeps the question text and adviser role when a record is updated after the checks stopped listing it', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'asked', 'on' => '2026-12-12']);
    DB::table('afina_setup_results')->where('check_key', 'decisions')->delete();

    expect(($this->record)(['answer' => 'advised', 'on' => '2026-12-13', 'adviser' => 'Jana Novak', 'evidence' => 'mail'])['data']['recorded'])->toBe('confirmed');

    $last = DB::table('afina_advice_notes')->orderByDesc('id')->first();
    expect($last->role)->toBe('tax_adviser')->and($last->topic)->toBe('When is tax recorded for gift cards?');
});

it('updates and withdraws a record whose connection was deleted, but records nothing new for a missing connection', function () {
    $connection = afinaFakeConnection();
    afinaSetupHealth()->run('console');
    ($this->record)(['answer' => 'asked', 'on' => '2026-12-12']);
    DB::table('afina_connections')->delete();
    $gone = ['connection' => $connection->id()];

    expect(($this->record)($gone + ['answer' => 'advised', 'on' => '2026-12-13', 'adviser' => 'Jana Novak', 'evidence' => 'mail'])['data']['recorded'])->toBe('confirmed')
        ->and(($this->record)($gone + ['answer' => 'withdraw'])['data']['recorded'])->toBe('withdrawn')
        ->and(($this->record)(['connection' => 'no-such-connection', 'answer' => 'asked', 'on' => '2026-12-12'])['data']['error'])->toBe('not_found');
});
