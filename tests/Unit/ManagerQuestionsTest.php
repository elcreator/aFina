<?php

require_once __DIR__ . '/../setup.php';
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\QuestionnaireAdmin;
use Elcreator\aFina\Advice\AdviceBoard;
use Elcreator\aFina\Advice\Questionnaires;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupServices;
use Elcreator\aFina\Support\WordingCheck;
use Illuminate\Support\Facades\DB;

/** The questions to an accountant on the Setup tab: every step from the page, what each state shows and who sees what. */

const AFINA_MQ_MODE = 'connection:fakeerp.mode';
const AFINA_MQ_GIFT = 'question:fakeerp.gift_card_tax';

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->singleton(CapabilityRegistry::class);
    SetupServices::register($this->app);
    afinaSetupBeat();
    $this->app->singleton(SettingHelps::class);
    $this->app->make(SettingHelps::class)->add(AFINA_MQ_MODE, ['question' => 'Do you send orders or invoices?', 'why' => 'It decides which document is booked.',
        'choices' => ['orders' => 'Orders are booked', 'invoices' => 'Invoices are booked']]);
    Carbon::setTestNow('2026-12-21 10:00:00');
    $this->questions = [new OpenQuestion(AFINA_MQ_MODE, 'Orders or invoices?', SetupRole::ACCOUNTANT), new OpenQuestion(AFINA_MQ_GIFT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER)];
    afinaSetupDescribe(fn (Connection $c) => new PackageSetup(mappings: [], syncs: [], questions: $this->questions));
    $this->live = afinaFakeConnection('acme', 'live');
    $this->other = afinaFakeConnection('globex', 'live');
    afinaSetupHealth()->run('console');
    afinaManagerViews($this->app);

    $this->owner = function (): void {
        afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE], 1);
    };
    $this->viewer = function (): void {
        afinaMcpAs(9, [Permissions::VIEW]);
    };
    ($this->owner)();
    $this->html = fn (array $query = []): string => (string) afinaManagerGet(['tab' => 'setup', 'connection' => $this->live->id()] + $query)->getContent();
    // The section alone: the checks above it name the same decisions.
    $this->section = fn (array $query = []): string => (string) strstr(($this->html)($query), 'id="af-questions"');
    $this->post = fn (string $action, array $fields, ?string $request = null) => afinaManagerPost($action, $fields + ['return' => http_build_query(array_filter(['connection' => $this->live->id(), 'request' => $request]))]);
    $this->field = fn (string $html, string $name): string => preg_match('~name="' . $name . '" value="([^"]*)"~', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
    $this->draft = function (array $more = []): string {
        $response = ($this->post)('questionsDraft', $more + ['connection' => $this->live->id(), 'recipient' => 'Jana Novakova', 'recipient_user_id' => '7', 'subjects' => [AFINA_MQ_MODE, AFINA_MQ_GIFT]]);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return (string) ($query['request'] ?? '');
    };
    $this->share = fn (string $id, array $more = []) => ($this->post)('questionsShare', $more + ['id' => $id, 'hash' => ($this->field)(($this->section)(['request' => $id]), 'hash'), 'expires_on' => '2027-01-04'], $id);
    $this->shared = function (array $more = []): string {
        $id = ($this->draft)($more);
        ($this->share)($id);

        return $id;
    };
    $this->offline = fn (string $id, array $more = []) => ($this->post)('questionsOffline', $more + ['id' => $id, 'revision' => '1', 'subject' => AFINA_MQ_MODE, 'respondent' => 'Jana Novakova',
        'answered_on' => '2026-12-20', 'explanation' => 'Book the invoices, as in my letter.', 'value' => 'invoices', 'evidence' => 'Letter 41'], $id);
    $this->answer = fn (): int => (int) DB::table(Questionnaires::ANSWERS)->max('id');
    $this->mode = fn (): ?string => $this->app->make(ConnectionRepository::class)->get($this->live->id())->config()['mode'] ?? null;
    $this->notice = fn ($response): string => preg_match('~notice=(\w+)#af-questions$~', (string) $response->headers->get('Location'), $m) === 1 ? $m[1] : 'none: ' . $response->getStatusCode();
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
});

it('drafts ticked decisions, previews them, shares them for 30 days by default and prints only what the accountant sees', function () {
    $empty = ($this->section)();
    expect($empty)->toContain('No question was put to an accountant yet.')->toContain('value="' . AFINA_MQ_MODE . '"')->toContain('value="' . AFINA_MQ_GIFT . '"')->toContain('setup/questions/draft')
        ->and((string) strstr((string) afinaManagerGet(['tab' => 'setup'])->getContent(), 'id="af-questions"'))->toContain('choose a connection')->not->toContain('setup/questions/draft');

    $id = ($this->draft)();
    $draft = ($this->section)(['request' => $id]);
    expect($id)->toMatch('/^[a-f0-9]{24}$/')
        ->and($draft)->toContain('data-state="draft"')->toContain('Do you send orders or invoices?')->toContain('Invoices are booked')->toContain('setup/questions/share')
        ->toContain('min="2026-12-21" max="2027-03-21" value="2027-01-20"')->not->toContain('setup/questions/print')->not->toContain('setup/questions/offline')
        ->and(($this->post)('questionsPrint', ['id' => $id], $id)->getStatusCode())->toBe(422);

    expect(($this->notice)(($this->share)($id)))->toBe('questions_shared');
    $shared = ($this->section)(['request' => $id]);
    $print = ($this->post)('questionsPrint', ['id' => $id], $id);
    $page = (string) $print->getContent();

    expect($shared)->toContain('data-state="shared"')->toContain('2027-01-04 23:59:59 UTC')->toContain('setup/questions/print')->toContain('setup/questions/offline')->not->toContain('setup/questions/share"')
        ->and($shared)->not->toContain('ui_questions')->not->toContain('aFina::')
        ->and($print->getStatusCode())->toBe(200)
        ->and($page)->toContain('Do you send orders or invoices?')->toContain('When is tax recorded for gift cards?')->toContain($id)
        ->not->toContain('<nav')->not->toContain('<form')->not->toContain('Jana')->not->toContain($this->live->id())->not->toContain('acme')->not->toContain('erp.example.test')
        ->not->toContain(AFINA_MCP_MARKER)->not->toContain('ui_')->not->toContain('aFina::')
        ->and(WordingCheck::text($page . $shared, WordingCheck::HTML))->toBe([])
        ->and(DB::table(Questionnaires::EVENTS)->where('event', 'exported')->count())->toBe(1);
});

it('lists only the requests of the chosen connection', function () {
    $id = ($this->shared)();
    $other = (string) strstr((string) afinaManagerGet(['tab' => 'setup', 'connection' => $this->other->id()])->getContent(), 'id="af-questions"');

    expect(($this->section)())->toContain('data-request="' . $id . '"')->toContain('Jana Novakova')->toContain('0 received, 0 to review')->and($other)->not->toContain($id)
        ->and(($this->section)(['request' => str_repeat('0', 24)]))->toContain('No such request.')->toContain('data-request="' . $id . '"');
});

it('keeps what was entered when a draft or an offline answer is refused', function () {
    $draft = ($this->post)('questionsDraft', ['connection' => $this->live->id(), 'recipient' => 'my accountant', 'recipient_user_id' => '7', 'subjects' => [AFINA_MQ_GIFT]]);
    $id = ($this->shared)();
    $offline = ($this->offline)($id, ['answered_on' => '2027-02-01']);

    expect($draft->getStatusCode())->toBe(422)
        ->and((string) $draft->getContent())->toContain('Name the accountant, not only their role.')->toContain('value="my accountant"')->toMatch('~value="' . preg_quote(AFINA_MQ_GIFT) . '"\s+checked~')
        ->and($offline->getStatusCode())->toBe(422)->and((string) $offline->getContent())->toContain('not in the future')->toContain('Book the invoices, as in my letter.</textarea>')
        ->and(DB::table(Questionnaires::ANSWERS)->count())->toBe(0);
});

it('refuses to share questions that changed since the preview and shows them again', function () {
    $id = ($this->draft)();
    $hash = ($this->field)(($this->section)(['request' => $id]), 'hash');
    expect(($this->notice)(($this->post)('questionsEdit', ['id' => $id, 'subjects' => [AFINA_MQ_MODE]], $id)))->toBe('questions_edited');
    $stale = ($this->share)($id, ['hash' => $hash]);

    expect($stale->getStatusCode())->toBe(409)->and((string) $stale->getContent())->toContain('preview them again')->toContain('data-state="draft"')
        ->and(($this->field)((string) $stale->getContent(), 'hash'))->not->toBe($hash)->not->toBe('')
        ->and(($this->share)($id)->getStatusCode())->toBe(303);
});

it('records an offline answer and applies its value only with the token of the embedded preview', function () {
    $id = ($this->shared)();
    expect(($this->notice)(($this->offline)($id)))->toBe('questions_offline')->and(($this->notice)(($this->offline)($id)))->toBe('questions_offline_same');
    $answer = ($this->answer)();
    $before = ($this->mode)();
    $html = ($this->section)(['request' => $id]);
    $fields = ['answer' => (string) $answer, 'reason' => 'Letter checked', 'apply' => '1'];

    expect($html)->toContain('data-answer-status="submitted"')->toContain('Entered by a manager, given outside aFina')->toContain('Book the invoices, as in my letter.')->toContain('Letter 41')
        ->toContain('data-review="apply"')->toContain('data-review="advice"')->toContain('data-review="reject"')->toContain('1 received, 1 to review')->toContain('/mode')
        // The settings page has a confirm form of its own, which would change the setting and leave the answer open.
        ->not->toContain('settings/confirm')
        // No token never reads as advice only.
        ->and(($this->post)('questionsAccept', $fields, $id)->getStatusCode())->toBe(422)
        ->and(($this->post)('questionsAccept', $fields + ['token' => 'other'], $id)->getStatusCode())->toBe(409)
        ->and(($this->post)('questionsAccept', ['reason' => ''] + $fields + ['token' => ($this->field)($html, 'token')], $id)->getStatusCode())->toBe(422)
        ->and(($this->mode)())->toBe($before);

    // The failed attempts let the answer go, so it is not held.
    $html = ($this->section)(['request' => $id]);
    expect(($this->notice)(($this->post)('questionsAccept', $fields + ['token' => ($this->field)($html, 'token')], $id)))->toBe('questions_applied')->and(($this->mode)())->toBe('invoices');
    $after = ($this->section)(['request' => $id]);
    $advice = array_values(array_filter((new AdviceBoard($this->app))->rows(), fn ($r) => $r->connectionId === $this->live->id() && $r->subject === AFINA_MQ_MODE))[0];
    $again = ($this->post)('questionsAccept', ['answer' => (string) $answer, 'reason' => 'again'], $id);

    expect($after)->toContain('data-answer-status="applied"')->toContain('Letter checked')->toMatch('~tab=settings&amp;change=\d+~')->not->toContain('data-review="apply"')->not->toContain('data-review="advice"')->not->toContain('data-review="reject"')->toContain('1 received, 0 to review')
        ->and($advice->state->value)->toBe('confirmed')->and($again->getStatusCode())->toBe(422)->and((string) $again->getContent())->toContain('reviewed already');
});

it('accepts advice without a value, plans one for the date of the request and turns an answer down', function () {
    $id = ($this->shared)(['effective_on' => '2027-02-01', 'time_zone' => 'Europe/Bratislava']);
    $before = ($this->mode)();
    // An empty value proposes none.
    ($this->offline)($id, ['subject' => AFINA_MQ_GIFT, 'value' => '']);
    $gift = ($this->answer)();
    $html = ($this->section)(['request' => $id]);
    expect($html)->toContain('No value is proposed.')->not->toContain('data-review="apply"')
        ->and(($this->notice)(($this->post)('questionsAccept', ['answer' => (string) $gift, 'reason' => 'Clear'], $id)))->toBe('questions_accepted');

    ($this->offline)($id);
    expect(($this->post)('questionsReject', ['answer' => (string) ($this->answer)(), 'reason' => ''], $id)->getStatusCode())->toBe(422)
        ->and(($this->notice)(($this->post)('questionsReject', ['answer' => (string) ($this->answer)(), 'reason' => 'Unclear'], $id)))->toBe('questions_rejected');

    ($this->offline)($id, ['explanation' => 'Invoices from February.']);
    $html = ($this->section)(['request' => $id]);
    expect($html)->toContain('data-answer-status="accepted"')->toContain('data-answer-status="rejected"')->toContain('The change starts on 2027-02-01')->toContain('Accept and plan the value')
        ->and(($this->notice)(($this->post)('questionsAccept', ['answer' => (string) ($this->answer)(), 'reason' => 'From February', 'apply' => '1', 'token' => ($this->field)($html, 'token')], $id)))->toBe('questions_planned')
        ->and(($this->section)(['request' => $id]))->toContain('data-answer-status="planned"')->and(($this->mode)())->toBe($before);
});

it('says that a review an agent recorded has no reason', function () {
    $id = ($this->shared)();
    ($this->offline)($id);
    (new QuestionnaireAdmin($this->app, new Access(1, Access::MCP)))->reject(['answer' => ($this->answer)()]);

    expect(($this->section)(['request' => $id]))->toContain('by mcp:1. No reason was given.')->not->toContain('Reason: </p>');
});

it('shows an outdated answer without review forms and refuses to accept it', function () {
    $id = ($this->shared)();
    ($this->offline)($id);
    $token = ($this->field)(($this->section)(['request' => $id]), 'token');
    $row = $this->app->make(ConnectionRepository::class)->get($this->live->id());
    DB::table('afina_connections')->where('id', $row->id())->update(['config' => json_encode(['mode' => 'other'] + $row->config())]);
    $refused = ($this->post)('questionsAccept', ['answer' => (string) ($this->answer)(), 'reason' => 'ok', 'apply' => '1', 'token' => $token], $id);

    expect(($this->section)(['request' => $id]))->toContain('data-answer-status="outdated"')->not->toContain('data-review=')
        ->and($refused->getStatusCode())->toBe(409)->and((string) $refused->getContent())->toContain('no longer fits')->and(($this->mode)())->toBe('other');
});

it('says when a held acceptance can be repeated and then offers only what is left to do', function () {
    $id = ($this->shared)();
    ($this->offline)($id);
    $answer = ($this->answer)();
    $token = ($this->field)(($this->section)(['request' => $id]), 'token');
    $row = DB::table(Questionnaires::TABLE)->where('public_id', $id)->first();
    DB::table(Questionnaires::EVENTS)->insert(['questionnaire_id' => $row->id, 'answer_id' => $answer, 'event' => 'accepting', 'revision' => 1, 'actor' => 'manager:2', 'created_at' => Carbon::now()->utc()]);

    // Once the hold runs out with nothing changed, accepting starts anew with all choices.
    Carbon::setTestNow('2026-12-21 10:10:01');
    expect(($this->section)(['request' => $id]))->toContain('Accepting starts anew.')->toContain('data-review="apply"')->toContain('data-review="advice"')->toContain('data-review="reject"');
    Carbon::setTestNow('2026-12-21 10:00:00');

    expect(($this->section)(['request' => $id]))->toContain('Accept it again after 10:10 UTC')->toContain('has not changed yet')->not->toContain('data-review=');

    // The worker changed the setting and stopped before it recorded the review.
    $proposal = $this->app->make(SettingChanges::class);
    $value = new SettingProposal(ConnectionSettingKind::key($this->live), ['mode' => 'invoices'] + $this->live->config());
    $proposal->apply([$value], $proposal->preview([$value])->token, 'manager:2', "Advice {$id}#{$answer}: ok");
    expect(($this->section)(['request' => $id]))->toContain('the setting has changed already')->not->toContain('data-review=');

    Carbon::setTestNow('2026-12-21 10:10:01');
    $changes = DB::table('afina_setting_changes')->count();
    expect(($this->section)(['request' => $id]))->toContain('Finishing only records that acceptance')->toContain('data-review="finish"')->not->toContain('data-review="reject"')->not->toContain('data-review="apply"')
        ->and(($this->notice)(($this->post)('questionsAccept', ['answer' => (string) $answer, 'reason' => 'Finish'], $id)))->toBe('questions_applied')
        ->and(DB::table('afina_setting_changes')->count())->toBe($changes)->and($token)->not->toBe('');
});

it('shows a replaced and an undone answer, and a change that landed after its review', function () {
    $id = ($this->shared)();
    ($this->offline)($id, ['explanation' => 'Orders, I think.', 'value' => 'orders']);
    $older = ($this->answer)();
    ($this->offline)($id);
    $answer = ($this->answer)();
    $html = ($this->section)(['request' => $id]);
    expect($html)->toMatch('~data-answer="' . $older . '" data-answer-status="superseded"~')->toContain('Replaced by a newer answer')->toContain('2 received, 1 to review')
        ->and(substr_count($html, 'data-review="reject"'))->toBe(1);

    ($this->post)('questionsAccept', ['answer' => (string) $answer, 'reason' => 'ok', 'apply' => '1', 'token' => ($this->field)($html, 'token')], $id);
    $admin = new QuestionnaireAdmin($this->app, Access::current(Access::MANAGER));
    $admin->undo(['answer' => $answer, 'token' => $admin->undoPreview(['answer' => $answer])['token'], 'reason' => 'Wrong letter']);
    $undone = ($this->section)(['request' => $id]);
    expect($undone)->toMatch('~data-answer="' . $answer . '" data-answer-status="undone"~')->toContain('data-event="undone"')->toContain('Wrong letter');

    // A worker that outlived its hold changes the setting after the answer was turned down.
    ($this->offline)($id, ['explanation' => 'Invoices, second letter.']);
    $late = ($this->answer)();
    ($this->post)('questionsReject', ['answer' => (string) $late, 'reason' => 'Unclear'], $id);
    $connection = $this->app->make(ConnectionRepository::class)->get($this->live->id());
    $value = new SettingProposal(ConnectionSettingKind::key($connection), ['mode' => 'invoices'] + $connection->config());
    $changes = $this->app->make(SettingChanges::class);
    $changes->apply([$value], $changes->preview([$value])->token, 'manager:2', "Advice {$id}#{$late}: ok");
    expect(($this->section)(['request' => $id]))->toContain('landed after its review');
});

it('stores a typed value from the offline form as the setting needs it, and shows a translated question', function (string $field, string $entered, mixed $stored) {
    $this->questions = [new OpenQuestion('connection:fakeerp.' . $field, 'aFina::setup.check_refunds', SetupRole::ACCOUNTANT)];
    $this->app->make(SettingHelps::class)->add('connection:fakeerp.verify_tls', ['question' => 'Check the certificate?', 'choices' => ['1' => 'It is checked', '0' => 'It is not checked']]);
    afinaSetupHealth()->run('console');
    $subject = 'connection:fakeerp.' . $field;
    $id = ($this->shared)(['subjects' => [$subject]]);
    $html = ($this->section)(['request' => $id]);
    expect($html)->toContain('<h4>Refunds</h4>')->not->toContain('1: ')->and((string) ($this->post)('questionsPrint', ['id' => $id], $id)->getContent())->toContain('<h4>Refunds</h4>')
        ->and(($this->notice)(($this->offline)($id, ['subject' => $subject, 'value' => $entered])))->toBe('questions_offline')
        ->and(($this->notice)(($this->post)('questionsAccept', ['answer' => (string) ($this->answer)(), 'reason' => 'ok', 'apply' => '1', 'token' => ($this->field)(($this->section)(['request' => $id]), 'token')], $id)))
        ->toBe('questions_applied')
        ->and($this->app->make(ConnectionRepository::class)->get($this->live->id())->config()[$field])->toBe($stored);
})->with([['verify_tls', '1', true], ['verify_tls', '0', false], ['timeout', '30', 30]]);

it('tells the accountant who also manages aFina that another person reviews their answer', function () {
    $id = ($this->shared)();
    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE, Permissions::ADVICE_ANSWER]);
    (new QuestionnaireAdmin($this->app, Access::current(Access::MANAGER)))->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_MQ_MODE, 'explanation' => 'Orders.', 'value' => 'orders']);
    $refused = ($this->post)('questionsAccept', ['answer' => (string) ($this->answer)(), 'reason' => 'ok'], $id);

    expect(($this->section)(['request' => $id]))->toContain('you cannot review it')->toContain('Answered by the accountant')->not->toContain('data-review=')
        ->and($refused->getStatusCode())->toBe(409);
    ($this->owner)();
    expect(($this->section)(['request' => $id]))->toContain('data-review="advice"');
});

it('revokes with a reason, shows an expired request as closed and logs every step without an answer text', function () {
    $id = ($this->shared)();
    ($this->offline)($id);
    ($this->post)('questionsReject', ['answer' => (string) ($this->answer)(), 'reason' => 'Unclear'], $id);
    Carbon::setTestNow('2027-01-05 00:00:01');
    $expired = ($this->section)(['request' => $id]);
    $missing = ($this->post)('questionsRevoke', ['id' => $id, 'reason' => ' '], $id);
    $done = ($this->post)('questionsRevoke', ['id' => $id, 'reason' => 'Another accountant'], $id);
    $revoked = ($this->section)(['request' => $id]);
    $log = (string) strstr($revoked, 'data-questions-log');

    expect($expired)->toContain('data-state="expired"')->toContain('draft a new request')->toContain('setup/questions/offline')->not->toContain('setup/questions/print')
        ->and($missing->getStatusCode())->toBe(422)->and(($this->notice)($done))->toBe('questions_revoked')
        ->and($revoked)->toContain('data-state="revoked"')->not->toContain('setup/questions/revoke')->not->toContain('setup/questions/edit')->not->toContain('setup/questions/offline')
        ->and($log)->toContain('data-event="drafted"')->toContain('data-event="shared"')->toContain('data-event="answered"')->toContain('data-event="rejected"')->toContain('data-event="revoked"')
        ->toContain('manager:1')->toContain('Another accountant')->not->toContain('Book the invoices')->not->toContain('ui_questions');
});

it('has a text for every state and event', function () {
    $global = require afinaPath('lang/en/global.php');
    $events = ['drafted', 'edited', 'shared', 'opened', 'exported', 'answered', 'outdated', 'accepting', 'accept_failed', 'accepted', 'applied', 'planned', 'rejected', 'undone', 'disagreed', 'revoked', 'expired'];
    $keys = [...array_map(fn ($e) => 'ui_questions_event_' . $e, $events),
        ...array_map(fn ($s) => 'ui_questions_answer_' . $s, ['submitted', 'superseded', 'outdated', 'accepted', 'applied', 'planned', 'rejected', 'undone']),
        ...array_merge(...array_map(fn ($s) => ['ui_questions_state_' . $s, 'ui_questions_state_note_' . $s], ['draft', 'shared', 'expired', 'revoked']))];

    expect(array_diff($keys, array_keys($global)))->toBe([]);
});

it('shows a viewer the states without names, texts or forms', function () {
    $id = ($this->shared)();
    ($this->offline)($id);
    ($this->viewer)();
    $html = ($this->section)(['request' => $id]);

    expect($html)->toContain('data-request-state="shared"')->toContain('data-answer-status="submitted"')->toContain('1 received, 1 to review')->toContain('data-event="answered"')
        ->toContain('A value is proposed.')->toContain('Orders or invoices?')
        ->not->toContain('<form')->not->toContain('Jana')->not->toContain('Book the invoices')->not->toContain('Letter 41')->not->toContain('manager:1')->not->toContain('Value now')
        ->and(($this->section)())->not->toContain('<form');
});

it('writes nothing when the section is opened', function () {
    $id = ($this->shared)();
    ($this->offline)($id);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    ($this->section)(['request' => $id]);

    expect(preg_grep('/^\s*(insert|update|delete|replace)/i', $queries))->toBe([]);
});

it('needs afina_manage and the token of the session for every step', function (string $action, string $path) {
    $id = ($this->shared)();
    ($this->offline)($id);
    $draft = ($this->draft)();
    $hash = ($this->field)(($this->section)(['request' => $draft]), 'hash');
    $answer = (string) ($this->answer)();
    $fields = [
        'questionsDraft' => ['connection' => $this->live->id(), 'recipient' => 'Jana Novakova', 'recipient_user_id' => '7', 'subjects' => [AFINA_MQ_MODE]],
        'questionsEdit' => ['id' => $id, 'subjects' => [AFINA_MQ_MODE]],
        'questionsShare' => ['id' => $draft, 'hash' => $hash],
        'questionsRevoke' => ['id' => $id, 'reason' => 'Done'],
        'questionsPrint' => ['id' => $id],
        'questionsOffline' => ['id' => $id, 'revision' => '1', 'subject' => AFINA_MQ_GIFT, 'respondent' => 'Jana Novakova', 'answered_on' => '2026-12-20', 'explanation' => 'Later.'],
        'questionsAccept' => ['answer' => $answer, 'reason' => 'ok'],
        'questionsReject' => ['answer' => $answer, 'reason' => 'no'],
    ][$action];
    $state = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson(), [Questionnaires::TABLE, Questionnaires::ANSWERS, Questionnaires::EVENTS]);
    $before = $state();
    $wrong = afinaManagerRoute('POST', '/setup/questions/' . $path, $fields + ['_token' => 'wrong'])->getStatusCode();
    ($this->viewer)();
    $denied = ($this->post)($action, $fields)->getStatusCode();

    expect($wrong)->not->toBe(200)->not->toBe(303)->and($denied)->toBe(403)->and($state())->toBe($before);
    ($this->owner)();
    expect(afinaManagerRoute('POST', '/setup/questions/' . $path, $fields + ['_token' => AFINA_MANAGER_TOKEN])->getStatusCode())->toBe($action === 'questionsPrint' ? 200 : 303)
        ->and($state())->not->toBe($before);
})->with([['questionsDraft', 'draft'], ['questionsEdit', 'edit'], ['questionsShare', 'share'], ['questionsRevoke', 'revoke'], ['questionsPrint', 'print'], ['questionsOffline', 'offline'],
    ['questionsAccept', 'accept'], ['questionsReject', 'reject']]);

/** An accepted offline answer whose value was applied, or planned for the date of the request. */
function afinaMqAccepted(object $t, array $more = []): array
{
    $id = ($t->shared)($more);
    ($t->offline)($id);
    $answer = ($t->answer)();
    ($t->post)('questionsAccept', ['answer' => (string) $answer, 'reason' => 'ok', 'apply' => '1', 'token' => ($t->field)(($t->section)(['request' => $id]), 'token')], $id);

    return [$id, $answer];
}

/** The POST of the undo form as the page shows it now. */
function afinaMqUndo(object $t, string $id, int $answer, array $more = [])
{
    return ($t->post)('questionsUndo', $more + ['answer' => (string) $answer, 'token' => ($t->field)(($t->section)(['request' => $id]), 'token'), 'reason' => 'Wrong letter'], $id);
}

it('undoes an applied answer from the page once, with the preview, its token and a reason', function () {
    $before = ($this->mode)();
    [$id, $answer] = afinaMqAccepted($this);
    $html = ($this->section)(['request' => $id]);
    expect($html)->toContain('data-undo="revert"')->toContain('data-review="undo"')->toContain('/mode')->toContain('as a new version in the settings history')
        ->and(WordingCheck::text($html, WordingCheck::HTML))->toBe([])->and($html)->not->toContain('ui_questions');
    $token = ($this->field)($html, 'token');

    expect(afinaMqUndo($this, $id, $answer, ['reason' => ''])->getStatusCode())->toBe(422)->and(($this->mode)())->toBe('invoices')
        ->and(($this->notice)(afinaMqUndo($this, $id, $answer)))->toBe('questions_undone')->and(($this->mode)())->toBe($before);
    $changes = DB::table('afina_setting_changes')->count();
    // The same form sent again.
    expect(($this->notice)(afinaMqUndo($this, $id, $answer, ['token' => $token])))->toBe('questions_undone_already')
        ->and(DB::table('afina_setting_changes')->count())->toBe($changes)
        ->and(DB::table(Questionnaires::EVENTS)->where('event', 'undone')->count())->toBe(1)
        ->and(($this->section)(['request' => $id]))->toContain('data-answer-status="undone"')->not->toContain('data-undo')->not->toContain('data-review="disagree"');
});

it('cancels a planned change by undoing it', function () {
    $before = ($this->mode)();
    [$id, $answer] = afinaMqAccepted($this, ['effective_on' => '2027-02-01', 'time_zone' => 'Europe/Bratislava']);

    expect(($this->section)(['request' => $id]))->toContain('data-undo="cancel"')->toContain('cancels the planned change')
        ->and(($this->notice)(afinaMqUndo($this, $id, $answer)))->toBe('questions_undone')
        ->and(DB::table('afina_setting_changes')->where('status', 'cancelled')->count())->toBe(1)->and(($this->mode)())->toBe($before);
});

it('finishes an undo that stopped after the setting had been reverted', function () {
    [$id, $answer] = afinaMqAccepted($this);
    $changes = $this->app->make(SettingChanges::class);
    $accepted = (int) DB::table('afina_setting_changes')->max('id');
    $proposals = $changes->revert($accepted);
    $changes->apply($proposals, $changes->preview($proposals)->token, 'manager:1', 'Undo stopped', null, $accepted);
    $count = DB::table('afina_setting_changes')->count();

    expect(($this->section)(['request' => $id]))->toContain('data-undo="record"')->toContain('only records that the answer is undone')
        ->and(($this->notice)(afinaMqUndo($this, $id, $answer)))->toBe('questions_undone')->and(DB::table('afina_setting_changes')->count())->toBe($count);
});

it('shows a fresh preview when the previewed undo is stale', function () {
    [$id, $answer] = afinaMqAccepted($this);
    $token = ($this->field)(($this->section)(['request' => $id]), 'token');
    $stale = afinaMqUndo($this, $id, $answer, ['token' => 'other']);
    $page = (string) strstr((string) $stale->getContent(), 'id="af-questions"');

    expect($stale->getStatusCode())->toBe(409)->and(($this->field)($page, 'token'))->toBe($token)->and($page)->toContain('value="Wrong letter"')->and(($this->mode)())->toBe('invoices')
        ->and(($this->notice)(afinaMqUndo($this, $id, $answer)))->toBe('questions_undone');
});

it('offers no undo over a later edit of the setting and overwrites nothing', function () {
    [$id, $answer] = afinaMqAccepted($this);
    $token = ($this->field)(($this->section)(['request' => $id]), 'token');
    $changes = $this->app->make(SettingChanges::class);
    $connection = $this->app->make(ConnectionRepository::class)->get($this->live->id());
    $value = new SettingProposal(ConnectionSettingKind::key($connection), ['mode' => 'orders'] + $connection->config());
    $changes->apply([$value], $changes->preview([$value])->token, 'manager:2', 'By hand');
    $refused = afinaMqUndo($this, $id, $answer, ['token' => $token]);

    expect(($this->section)(['request' => $id]))->toContain('data-undo="blocked"')->toContain('was changed again')->not->toContain('data-review="undo"')->toContain('data-review="disagree"')
        ->and($refused->getStatusCode())->toBe(409)->and(($this->mode)())->toBe('orders')
        ->and(DB::table(Questionnaires::EVENTS)->where('event', 'undone')->count())->toBe(0);
});

it('records a disagreement once and changes no setting, also for advice that changed none', function () {
    $id = ($this->shared)();
    ($this->offline)($id, ['subject' => AFINA_MQ_GIFT, 'value' => '']);
    $answer = ($this->answer)();
    expect(($this->section)(['request' => $id]))->not->toContain('data-review="disagree"');
    ($this->post)('questionsAccept', ['answer' => (string) $answer, 'reason' => 'Clear'], $id);
    $before = ($this->mode)();
    $changes = DB::table('afina_setting_changes')->count();
    $html = ($this->section)(['request' => $id]);
    $send = fn (string $reason = 'Ask again') => ($this->post)('questionsDisagree', ['answer' => (string) $answer, 'reason' => $reason], $id);

    expect($html)->toContain('data-review="disagree"')->toContain('It changes no setting')->not->toContain('data-undo')
        ->and($send('')->getStatusCode())->toBe(422)->and(($this->notice)($send()))->toBe('questions_disagreed')
        ->and(($this->notice)($send()))->toBe('questions_disagreed_already')
        ->and(DB::table(Questionnaires::EVENTS)->where('event', 'disagreed')->count())->toBe(1)
        ->and(DB::table('afina_setting_changes')->count())->toBe($changes)->and(($this->mode)())->toBe($before)
        ->and(($this->section)(['request' => $id]))->toContain('data-answer-status="accepted"')->toContain('data-disagreed')->not->toContain('data-review="disagree"');
});

it('gives those who only view aFina neither button nor effect', function () {
    [$id, $answer] = afinaMqAccepted($this);
    ($this->viewer)();

    expect(($this->section)(['request' => $id]))->not->toContain('data-undo')->not->toContain('data-review=')
        ->and(($this->post)('questionsUndo', ['answer' => (string) $answer, 'token' => 'x', 'reason' => 'x'], $id)->getStatusCode())->toBe(403)
        ->and(($this->post)('questionsDisagree', ['answer' => (string) $answer, 'reason' => 'x'], $id)->getStatusCode())->toBe(403)
        ->and(DB::table(Questionnaires::EVENTS)->whereIn('event', ['undone', 'disagreed'])->count())->toBe(0);
});
