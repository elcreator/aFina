<?php

require_once __DIR__ . '/../setup.php';
require_once __DIR__ . '/../settings.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\QuestionnaireAdmin;
use Elcreator\aFina\Advice\Questionnaires;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Mcp\Compat;
use Elcreator\aFina\Mcp\Tools\AdviceAnswersTool;
use Elcreator\aFina\Mcp\Tools\AdviceAskTool;
use Elcreator\aFina\Mcp\Tools\SetupTool;
use Elcreator\aFina\Mcp\Tools\AdviceReviewTool;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupServices;
use Illuminate\Support\Facades\DB;

/** The agent's side of questions to an accountant: asks, reads and reviews for the owner, never answers. */

const AFINA_AGENT_MODE = 'connection:fakeerp.mode';
const AFINA_AGENT_GIFT = 'question:fakeerp.gift_card_tax';

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->singleton(CapabilityRegistry::class);
    SetupServices::register($this->app);
    afinaSetupBeat();
    $this->app->singleton(SettingHelps::class);
    $this->app->make(SettingHelps::class)->add(AFINA_AGENT_MODE, ['question' => 'Do you send orders or invoices?', 'why' => 'It decides which document is booked.',
        'choices' => ['orders' => 'Orders are booked', 'invoices' => 'Invoices are booked']]);
    Carbon::setTestNow('2026-12-21 10:00:00');
    afinaSetupDescribe(static fn (Connection $c) => new PackageSetup(mappings: [], syncs: [], questions: [
        new OpenQuestion(AFINA_AGENT_MODE, 'Orders or invoices?', SetupRole::ACCOUNTANT),
        new OpenQuestion(AFINA_AGENT_GIFT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER),
    ]));
    $this->live = afinaFakeConnection('acme', 'live');
    $this->other = afinaFakeConnection('globex', 'live');
    afinaSetupHealth()->run('console');
    Compat::$missing = [];

    $this->agent = function (string $tool, array $args, int $user = 1, array $permissions = [Permissions::VIEW, Permissions::MANAGE]): array {
        afinaMcpAs($user, $permissions);

        return afinaMcpCall($tool, $args);
    };
    $this->ask = fn (array $args): array => ($this->agent)(AdviceAskTool::class, $args);
    $this->review = fn (array $args): array => ($this->agent)(AdviceReviewTool::class, $args);
    $this->draft = fn (array $args = []): array => $args + ['action' => 'draft', 'connection' => $this->live->id(), 'subjects' => [AFINA_AGENT_MODE, AFINA_AGENT_GIFT],
        'recipient_user_id' => 7, 'recipient' => 'Jana Novakova', 'confirm' => true];
    $this->shared = function (array $args = []): string {
        $draft = ($this->ask)(($this->draft)($args))['data'];
        ($this->ask)(['action' => 'share', 'request' => $draft['request'], 'hash' => $draft['preview']['hash'], 'confirm' => true]);

        return $draft['request'];
    };
    $this->answered = function (string $id, string $subject = AFINA_AGENT_MODE, array $value = ['value' => 'invoices'], string $text = 'Book the invoices.'): int {
        afinaMcpAs(7, [Permissions::ADVICE_ANSWER]);

        return (new QuestionnaireAdmin($this->app, new Access(7)))->answer(['id' => $id, 'revision' => 1, 'subject' => $subject, 'explanation' => $text] + $value)['answer'];
    };
    $this->mode = fn (): ?string => $this->app->make(ConnectionRepository::class)->get($this->live->id())->config()['mode'] ?? null;
    $this->events = fn (): array => DB::table(Questionnaires::EVENTS)->orderBy('id')->pluck('event')->all();
});

afterEach(function () {
    Carbon::setTestNow();
    Compat::$missing = [];
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
});

it('drafts, previews and shares a request, each write confirmed and without an invented reason', function () {
    $unconfirmed = ($this->ask)(['confirm' => false] + ($this->draft)());
    expect($unconfirmed['ok'])->toBeFalse()->and($unconfirmed['data']['errors'])->toHaveKey('confirm')->and(DB::table(Questionnaires::TABLE)->count())->toBe(0);

    $draft = ($this->ask)(($this->draft)());
    $id = $draft['data']['request'];
    $share = ['action' => 'share', 'request' => $id, 'hash' => $draft['data']['preview']['hash']];
    expect($draft['data']['shared'])->toBeFalse()
        ->and(array_column($draft['data']['preview']['questions'], 'subject'))->toBe([AFINA_AGENT_MODE, AFINA_AGENT_GIFT])
        ->and($draft['data']['preview']['recipient'])->toBe('Jana Novakova')
        ->and($draft['json'])->not->toContain(AFINA_MCP_MARKER)
        ->and(($this->ask)(['action' => 'preview', 'request' => $id])['data']['preview'])->toBe($draft['data']['preview'])
        ->and(($this->ask)($share)['data']['errors'])->toHaveKey('confirm')
        ->and(($this->ask)(['hash' => 'other', 'confirm' => true] + $share)['data']['questionnaire_error'])->toBe('stale')
        ->and(($this->events)())->toBe(['drafted']);

    $shared = ($this->ask)($share + ['expires_on' => '2027-02-01', 'reason' => 'Before the first invoice', 'confirm' => true]);
    expect($shared['data']['shared'])->toBeTrue()->and($shared['data']['expires_at'])->toStartWith('2027-02-01')
        ->and(DB::table(Questionnaires::EVENTS)->orderBy('id')->pluck('reason', 'event')->all())->toBe(['drafted' => null, 'shared' => 'Before the first invoice'])
        ->and(DB::table(Questionnaires::EVENTS)->pluck('actor')->unique()->all())->toBe(['mcp:1']);
});

it('refuses a draft to the own account, without an account number or with an unknown step', function (array $args, string $field) {
    $refused = ($this->ask)($args + ($this->draft)());

    expect($refused['data']['errors'])->toHaveKey($field)->and(DB::table(Questionnaires::TABLE)->count())->toBe(0);
})->with([
    'own account' => [['recipient_user_id' => 1], 'recipient_user_id'],
    'no account' => [['recipient_user_id' => null], 'recipient_user_id'],
    'text for a number' => [['recipient_user_id' => '7 or 8'], 'recipient_user_id'],
    'unknown step' => [['action' => 'answer'], 'action'],
]);

it('lists requests and answers without names or texts, and gives them for one request', function () {
    $id = ($this->shared)();
    $quiet = ($this->shared)(['connection' => $this->other->id()]);
    $answer = ($this->answered)($id, text: 'Jana says: book the invoices.');
    ($this->answered)($id, 'question:fakeerp.gift_card_tax', [], 'Tax when the card is used.');
    $before = ($this->events)();
    $list = ($this->agent)(AdviceAnswersTool::class, []);
    $one = ($this->agent)(AdviceAnswersTool::class, ['request' => $id])['data']['request'];
    $first = array_column($list['data']['requests'][1]['answers'], null, 'id')[$answer];

    expect(array_column($list['data']['requests'], 'id'))->toBe([$quiet, $id])->and($list['data']['total'])->toBe(2)
        ->and($list['json'])->not->toContain('Jana')->not->toContain('Book')->not->toContain('Tax when')->not->toContain('recipient')->not->toContain('respondent')
        ->and($first['status'])->toBe('submitted')->and($first['proposed'])->toBe('invoices')->and($first['can_review'])->toBeTrue()
        ->and($list['data']['requests'][1]['counts'])->toBe(['received' => 2, 'waiting' => 2])
        ->and($one['recipient'])->toBe('Jana Novakova')->and($one['questions'])->toHaveCount(2)
        ->and(array_column($one['answers'], 'explanation', 'id')[$answer])->toBe('Jana says: book the invoices.')
        ->and(array_column(($this->agent)(AdviceAnswersTool::class, ['waiting' => true])['data']['requests'], 'id'))->toBe([$id])
        ->and(array_column(($this->agent)(AdviceAnswersTool::class, ['connection' => $this->other->id()])['data']['requests'], 'id'))->toBe([$quiet])
        ->and(array_column(($this->agent)(AdviceAnswersTool::class, ['limit' => 1, 'page' => 2])['data']['requests'], 'id'))->toBe([$id])
        ->and(($this->events)())->toBe($before);
});

it('lists and reads requests for a manager without the view permission, and for nobody without the manage one', function () {
    $id = ($this->shared)();
    $as = fn (array $permissions, array $args = []): array => ($this->agent)(AdviceAnswersTool::class, $args, 5, $permissions);
    $list = $as([Permissions::MANAGE]);

    expect($list['ok'])->toBeTrue()->and(array_column($list['data']['requests'], 'id'))->toBe([$id])
        ->and($list['json'])->not->toContain('Jana')->not->toContain('recipient')
        ->and($as([Permissions::MANAGE], ['request' => $id])['data']['request']['recipient'])->toBe('Jana Novakova')
        ->and($as([Permissions::VIEW])['data']['error'])->toBe('forbidden')
        ->and($as([Permissions::VIEW], ['request' => $id])['data']['error'])->toBe('forbidden');
});

it('masks a proposed value of a secret field in the list and for one request', function () {
    $id = ($this->shared)();
    $answer = ($this->answered)($id);
    DB::table(Questionnaires::ANSWERS)->where('id', $answer)->update(['subject' => 'connection:fakeerp.api_key', 'proposed' => json_encode(['value' => 'plain-credential'])]);

    expect(($this->agent)(AdviceAnswersTool::class, [])['json'])->not->toContain('plain-credential')
        ->and(($this->agent)(AdviceAnswersTool::class, ['request' => $id])['json'])->not->toContain('plain-credential');
});

it('previews a proposed value first and applies it only with the token and confirm', function () {
    $answer = ($this->answered)(($this->shared)());
    $before = ($this->events)();
    // Confirming without the token still only previews: it never becomes an acceptance of the advice alone.
    $preview = ($this->review)(['answer' => $answer, 'decision' => 'accept', 'confirm' => true])['data'];
    $call = ['answer' => $answer, 'decision' => 'accept', 'token' => $preview['preview']['token']];
    $unconfirmed = ($this->review)($call);

    expect($preview['done'])->toBeFalse()->and($preview['preview']['applicable'])->toBeTrue()
        ->and($unconfirmed['data']['errors'])->toHaveKey('confirm')
        ->and(($this->review)(['advice_only' => true, 'confirm' => true] + $call)['data']['errors'])->toHaveKey('token')
        ->and(($this->events)())->toBe($before)->and(($this->mode)())->toBeNull();

    $done = ($this->review)($call + ['reason' => 'Our accountant books invoices', 'confirm' => true])['data'];
    expect($done['done'])->toBeTrue()->and($done['status'])->toBe('applied')->and(($this->mode)())->toBe('invoices')
        ->and(DB::table('afina_setting_changes')->where('id', $done['change'])->value('reason'))->toStartWith('Advice ')->toEndWith('Our accountant books invoices');
});

it('stores no reason when the owner skips it, and the change is still found to undo it', function () {
    $answer = ($this->answered)($id = ($this->shared)());
    $token = ($this->review)(['answer' => $answer, 'decision' => 'accept'])['data']['preview']['token'];
    $done = ($this->review)(['answer' => $answer, 'decision' => 'accept', 'token' => $token, 'confirm' => true])['data'];
    $manager = new QuestionnaireAdmin($this->app, new Access(1));
    $plan = $manager->undoPreview(['answer' => $answer]);

    expect($done['status'])->toBe('applied')
        ->and(DB::table(Questionnaires::EVENTS)->where('event', 'applied')->value('reason'))->toBeNull()
        ->and(DB::table('afina_decision_evidence')->where('actor', 'mcp:1')->whereNotNull('reason')->count())->toBe(0)
        ->and(DB::table('afina_setting_changes')->where('id', $done['change'])->value('reason'))->toBe("Advice {$id}#{$answer}:")
        ->and($plan['change'])->toBe($done['change'])->and($plan['blocked'])->toBeFalse();
});

it('finishes an acceptance without a reason that stopped after the setting changed, without a second change', function () {
    $answer = ($this->answered)(($this->shared)());
    $token = ($this->review)(['answer' => $answer, 'decision' => 'accept'])['data']['preview']['token'];
    $failed = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failed) {
        if (!$failed && str_contains($sql, 'afina_advice_notes') && str_starts_with(strtolower(ltrim($sql)), 'insert')) {
            $failed = true;

            throw new RuntimeException('The database went away.');
        }
    });

    try {
        ($this->review)(['answer' => $answer, 'decision' => 'accept', 'token' => $token, 'confirm' => true]);
    } catch (RuntimeException) {
    }

    $changes = DB::table('afina_setting_changes')->count();
    $held = ($this->review)(['answer' => $answer, 'decision' => 'accept'])['data'];
    expect($failed)->toBeTrue()->and($held['message'])->toContain('has changed already')->and($held['retry_at'])->toBe('2026-12-21T10:10:00+00:00');

    Carbon::setTestNow('2026-12-21 10:10:01');
    // Nothing is left to preview: the confirmed call only records the acceptance.
    expect(($this->review)(['answer' => $answer, 'decision' => 'accept'])['data']['errors'])->toHaveKey('confirm')
        ->and(($this->review)(['answer' => $answer, 'decision' => 'accept', 'confirm' => true])['data']['status'])->toBe('applied')
        ->and(DB::table('afina_setting_changes')->count())->toBe($changes);
});

it('refuses a stale token and an outdated answer', function () {
    $answer = ($this->answered)(($this->shared)());
    $token = ($this->review)(['answer' => $answer, 'decision' => 'accept'])['data']['preview']['token'];
    $stale = ($this->review)(['answer' => $answer, 'decision' => 'accept', 'token' => str_repeat('0', strlen($token)), 'confirm' => true])['data'];
    expect($stale['error'])->toBe('afina.conflict')->and($stale['setting_error'])->toBe('stale')->and(($this->mode)())->toBeNull();

    $connection = $this->app->make(ConnectionRepository::class)->get($this->live->id());
    DB::table('afina_connections')->where('id', $connection->id())->update(['config' => json_encode(['mode' => 'orders'] + $connection->config())]);
    $before = ($this->events)();
    $preview = ($this->review)(['answer' => $answer, 'decision' => 'accept'])['data'];
    expect($preview['questionnaire_error'])->toBe('outdated')->and(($this->events)())->toBe($before)
        ->and(($this->review)(['answer' => $answer, 'decision' => 'accept', 'token' => $token, 'confirm' => true])['data']['questionnaire_error'])->toBe('outdated')
        ->and(($this->mode)())->toBe('orders');
});

it('records the advice alone only when asked to, and turns an answer down with confirm', function () {
    $id = ($this->shared)();
    $answer = ($this->answered)($id);
    $gift = ($this->answered)($id, AFINA_AGENT_GIFT, [], 'Tax when the card is used.');

    expect(($this->review)(['answer' => $answer, 'decision' => 'accept', 'advice_only' => true])['data']['errors'])->toHaveKey('confirm')
        ->and(($this->review)(['answer' => $answer, 'decision' => 'accept', 'advice_only' => true, 'confirm' => true])['data']['status'])->toBe('accepted')
        ->and(($this->mode)())->toBeNull()
        ->and(($this->review)(['answer' => $gift, 'decision' => 'reject'])['data']['errors'])->toHaveKey('confirm')
        ->and(($this->review)(['answer' => $gift, 'decision' => 'reject', 'confirm' => true])['data']['status'])->toBe('rejected')
        ->and(DB::table(Questionnaires::EVENTS)->whereIn('event', ['accepted', 'rejected'])->whereNotNull('reason')->count())->toBe(0);
});

it('still asks a manager on the page for a reason', function () {
    $answer = ($this->answered)(($this->shared)());
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
    $manager = new QuestionnaireAdmin($this->app, new Access(1));

    expect(fn () => $manager->accept(['answer' => $answer]))->toThrow(AdminFailure::class, 'Say why the answer is accepted.')
        ->and(fn () => $manager->reject(['answer' => $answer]))->toThrow(AdminFailure::class, 'Say why the answer is turned down.');
});

it('needs afina_manage for every tool, and never reviews an answer of its own account', function () {
    $id = ($this->shared)();
    $answer = ($this->answered)($id);
    $before = ($this->events)();

    foreach ([[Permissions::VIEW], [Permissions::ADVICE_ANSWER]] as $permissions) {
        foreach ([[AdviceAskTool::class, ($this->draft)()], [AdviceAnswersTool::class, ['request' => $id]], [AdviceReviewTool::class, ['answer' => $answer, 'decision' => 'accept', 'confirm' => true]]] as [$tool, $args]) {
            expect(($this->agent)($tool, $args, 5, $permissions)['data']['error'])->toBe('forbidden', $tool);
        }
    }

    $both = [Permissions::VIEW, Permissions::MANAGE, Permissions::ADVICE_ANSWER];
    $own = ($this->agent)(AdviceAnswersTool::class, [], 7, $both)['data']['requests'][0]['answers'][0];
    expect($own['own'])->toBeTrue()->and($own['can_review'])->toBeFalse()
        ->and(($this->agent)(AdviceReviewTool::class, ['answer' => $answer, 'decision' => 'accept'], 7, $both)['data']['questionnaire_error'])->toBe('own_answer')
        ->and(($this->agent)(AdviceReviewTool::class, ['answer' => $answer, 'decision' => 'reject', 'confirm' => true], 7, $both)['data']['questionnaire_error'])->toBe('own_answer')
        ->and(($this->events)())->toBe($before);
});

it('marks advice entered for a request as the recipient\'s own answer', function () {
    $id = ($this->shared)();
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
    $answer = (new QuestionnaireAdmin($this->app, new Access(1)))->recordOffline(['id' => $id, 'revision' => 1, 'subject' => AFINA_AGENT_GIFT, 'respondent' => 'Jana Novakova',
        'answered_on' => '2026-12-20', 'explanation' => 'Tax when the card is used.'])['answer'];
    expect(DB::table(Questionnaires::ANSWERS)->where('id', $answer)->value('respondent_user_id'))->toBeNull();
    $listed = fn (int $user, array $args = []): array => ($this->agent)(AdviceAnswersTool::class, $args, $user)['data'];
    $flags = fn (array $row): array => [$row['own'], $row['can_review']];

    expect($flags($listed(7)['requests'][0]['answers'][0]))->toBe([true, false])
        ->and($flags($listed(7, ['request' => $id])['request']['answers'][0]))->toBe([true, false])
        ->and($flags($listed(1)['requests'][0]['answers'][0]))->toBe([false, true]);

    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE]);
    $page = (new QuestionnaireAdmin($this->app, new Access(7)))->show(['id' => $id])['answers'][0];
    expect([$page['own'], $page['can_accept'], $page['can_reject']])->toBe([true, false, false]);
});

it('writes nothing on an eMCP that cannot gate writes', function () {
    $answer = ($this->answered)(($this->shared)());
    $before = ($this->events)();
    Compat::$missing = ['WritesSite'];

    expect(($this->ask)(($this->draft)())['data']['error'])->toBe('refused')
        ->and(($this->review)(['answer' => $answer, 'decision' => 'reject', 'confirm' => true])['data']['error'])->toBe('refused')
        ->and(($this->events)())->toBe($before);
});

it('lists the ids and labels a question may be about to an account that only manages aFina', function () {
    $manager = fn (string $tool, array $args): array => ($this->agent)($tool, $args, 3, [Permissions::MANAGE]);
    // The setup list is for those who view aFina and stays so.
    expect($manager(SetupTool::class, [])['ok'])->toBeFalse();

    $listed = $manager(AdviceAskTool::class, ['action' => 'subjects']);
    $byId = array_column($listed['data']['connections'], null, 'connection');
    expect($listed['ok'])->toBeTrue()->and($listed['data']['known'])->toBeTrue()->and(array_keys($byId))->toEqualCanonicalizing([$this->live->id(), $this->other->id()])
        ->and(array_keys($byId[$this->live->id()]))->toBe(['connection', 'title', 'subjects'])
        ->and($byId[$this->live->id()]['title'])->toContain('acme')
        ->and($byId[$this->live->id()]['subjects'])->toEqualCanonicalizing([['subject' => AFINA_AGENT_MODE, 'label' => 'Orders or invoices?'],
            ['subject' => AFINA_AGENT_GIFT, 'label' => 'When is tax recorded for gift cards?']])
        ->and($listed['json'])->not->toContain(AFINA_MCP_MARKER);

    $one = $manager(AdviceAskTool::class, ['action' => 'subjects', 'connection' => $this->other->id()]);
    expect(array_column($one['data']['connections'], 'connection'))->toBe([$this->other->id()])
        ->and($manager(AdviceAskTool::class, ($this->draft)(['subjects' => array_column($byId[$this->live->id()]['subjects'], 'subject')]))['ok'])->toBeTrue()
        ->and(($this->agent)(AdviceAskTool::class, ['action' => 'subjects'], 9, [Permissions::VIEW])['ok'])->toBeFalse();

    // Without the checks an empty list is no "nothing to ask".
    DB::table('afina_setup_results')->where('check_key', 'decisions')->delete();
    $unchecked = $manager(AdviceAskTool::class, ['action' => 'subjects'])['data'];
    expect($unchecked['known'])->toBeFalse()->and($unchecked['connections'])->toBe([]);
});
