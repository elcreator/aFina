<?php

require_once __DIR__ . '/../setup.php';
require_once __DIR__ . '/../settings.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\EvidenceAdmin;
use Elcreator\aFina\Admin\QuestionnaireAdmin;
use Elcreator\aFina\Advice\AdviceBoard;
use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupServices;
use Elcreator\aFina\Support\AdviceNotice;
use Elcreator\aFina\Support\WordingCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Each act about a decision is its own record: who did it, as whom, on what, and what it relies on. */

const AFINA_E_MODE = 'connection:fakeerp.mode';
const AFINA_E_GIFT = 'question:fakeerp.gift_card_tax';
const AFINA_E_OWNER = 1;
const AFINA_E_ACCOUNTANT = 7;

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->singleton(CapabilityRegistry::class);
    SetupServices::register($this->app);
    afinaSetupBeat();
    $this->app->singleton(SettingHelps::class);
    $this->app->make(SettingHelps::class)->add(AFINA_E_MODE, ['question' => 'Do you send orders or invoices?', 'why' => 'It decides which document is booked.',
        'choices' => ['orders' => 'Orders are booked', 'invoices' => 'Invoices are booked']]);
    Carbon::setTestNow('2026-12-21 10:00:00');
    afinaSetupDescribe(static fn (Connection $c) => new PackageSetup(mappings: [], syncs: [], questions: [
        new OpenQuestion(AFINA_E_MODE, 'Orders or invoices?', SetupRole::ACCOUNTANT),
        new OpenQuestion(AFINA_E_GIFT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER),
    ]));
    $this->live = afinaFakeConnection('acme', 'live');
    $this->other = afinaFakeConnection('globex', 'live');
    afinaSetupHealth()->run('console');

    $this->evidence = fn (int $user = AFINA_E_OWNER, array $permissions = [Permissions::VIEW, Permissions::MANAGE], string $channel = Access::MANAGER): EvidenceAdmin
        => (function () use ($user, $permissions, $channel) {
            afinaMcpAs($user, $permissions, $user === AFINA_E_OWNER ? 1 : 2);

            return new EvidenceAdmin($this->app, Access::current($channel));
        })();
    $this->questions = function (int $user = AFINA_E_OWNER, array $permissions = [Permissions::VIEW, Permissions::MANAGE]): QuestionnaireAdmin {
        afinaMcpAs($user, $permissions, $user === AFINA_E_OWNER ? 1 : 2);

        return new QuestionnaireAdmin($this->app, Access::current(Access::MANAGER));
    };
    $this->accountant = fn (): QuestionnaireAdmin => ($this->questions)(AFINA_E_ACCOUNTANT, [Permissions::ADVICE_ANSWER]);
    $this->shared = function (array $subjects = [AFINA_E_MODE, AFINA_E_GIFT]): string {
        $id = ($this->questions)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_E_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => $subjects])['id'];
        ($this->questions)()->share(['id' => $id, 'hash' => ($this->questions)()->preview(['id' => $id])['hash'], 'expires_on' => '2027-01-10']);

        return $id;
    };
    $this->refused = function (callable $call): AdminFailure {
        try {
            $call();
        } catch (AdminFailure $e) {
            return $e;
        }

        throw new RuntimeException('The call was not refused.');
    };
    // Previews, then records a decision as previewed.
    $this->decide = function (array $a): int {
        $a += ['connection' => $this->live->id(), 'subject' => AFINA_E_MODE];

        return ($this->evidence)()->decide($a + ['hash' => ($this->evidence)()->previewDecision($a)['hash']])['id'];
    };
    $this->states = function (string $connectionId): array {
        $states = [];

        foreach ((new AdviceBoard($this->app))->rows() as $row) {
            $row->connectionId === $connectionId && $states[$row->subject] = $row->state->value;
        }

        ksort($states);

        return $states;
    };
    $this->config = fn (Connection $c): array => $this->app->make(ConnectionRepository::class)->get($c->id())->config();
});

afterEach(function () {
    Carbon::setTestNow();
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
});

it('records an acknowledgment, offline advice, an adviser answer and an authorized activation as separate acts, traced from the activation back', function () {
    // 1. The owner reads the notice and says so.
    $ackPreview = ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()]);
    $ack = ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => $ackPreview['hash']])['id'];

    // 2. Advice received by mail, entered by the owner against the exported request.
    $id = ($this->shared)();
    ($this->questions)()->export(['id' => $id]);
    $offline = ($this->questions)()->recordOffline(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_GIFT, 'respondent' => 'Jana Novakova', 'answered_on' => '2026-12-20',
        'explanation' => 'Tax when the card is used, letter of 20 December.', 'evidence' => 'Letter 2026/41']);

    // 3. The accountant answers with their own account.
    $answer = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);

    // 4. The owner accepts it and applies the previewed value.
    $preview = ($this->questions)()->previewAnswer(['answer' => $answer['answer']])['preview'];
    $accepted = ($this->questions)()->accept(['answer' => $answer['answer'], 'reason' => 'Our accountant books invoices', 'token' => $preview['token']]);

    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');
    $byKind = [];

    foreach ($records as $record) {
        $byKind[$record['kind']][] = $record;
    }

    $activation = $byKind['activation'][0];
    $trace = ($this->evidence)()->trace(['id' => $activation['id'], 'connection' => $this->live->id()])['trace'];

    expect($ackPreview['notice_version'])->toBe(AdviceNotice::VERSION)->and($ackPreview['notice'])->toContain('not legal, tax or accounting advice')
        ->and($records[$ack])->toMatchArray(['kind' => 'acknowledgment', 'role' => 'owner', 'actor' => 'manager:' . AFINA_E_OWNER, 'notice_version' => AdviceNotice::VERSION])
        ->and($byKind['offline_advice'][0])->toMatchArray(['role' => 'owner', 'actor' => 'manager:' . AFINA_E_OWNER, 'subject' => AFINA_E_GIFT,
            'source' => ['type' => 'questionnaire_answer', 'id' => (string) $offline['answer']]])
        ->and($byKind['adviser_response'][0])->toMatchArray(['role' => 'adviser', 'actor' => 'manager:' . AFINA_E_ACCOUNTANT, 'subject' => AFINA_E_MODE, 'choice' => 'invoices'])
        ->and($byKind['adviser_response'][0]['setting']['hash'])->toBe(ConnectionSettingKind::key($this->live)->hash)
        ->and($byKind['confirmation'][0])->toMatchArray(['outcome' => 'accepted', 'role' => 'owner', 'reason' => 'Our accountant books invoices',
            'basis_id' => $byKind['adviser_response'][0]['id']])
        ->and($activation)->toMatchArray(['outcome' => 'applied', 'change_id' => $accepted['change'], 'basis_id' => $byKind['confirmation'][0]['id'], 'needs_review' => false])
        ->and($activation['setting']['revision'])->toBe(afinaSettingHistory()->latest(ConnectionSettingKind::key($this->live))->revision)
        // The displayed activation leads to the exact acceptance and the accountant's own answer.
        ->and(array_column($trace, 'kind'))->toBe(['activation', 'confirmation', 'adviser_response'])
        ->and($trace[2]['source'])->toBe(['type' => 'questionnaire_answer', 'id' => (string) $answer['answer']])
        // The acknowledgment is the basis of nothing.
        ->and(array_filter($records, fn (array $r) => $r['basis_id'] === $ack))->toBe([]);

    // No names, explanations or letters are copied into the evidence.
    $json = DB::table(DecisionEvidence::TABLE)->get()->toJson();

    expect($json)->not->toContain('Jana')->not->toContain('Book the invoices')->not->toContain('Letter 2026/41')->not->toContain('20 December');
});

it('records nothing for reading the notice, the help or a request, and changes nothing for an acknowledgment', function () {
    $id = ($this->shared)();
    $settings = DB::table('afina_setting_changes')->count();
    $states = ($this->states)($this->live->id());
    $config = ($this->config)($this->live);
    AdviceNotice::for()->plain();
    $this->app->make(SettingHelps::class)->view(AFINA_E_MODE);
    ($this->accountant)()->open(['id' => $id]);
    ($this->questions)()->preview(['id' => $id]);
    $preview = ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()]);
    ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'decided', 'choice' => 'orders']);

    expect(DB::table(DecisionEvidence::TABLE)->count())->toBe(0)
        ->and($preview['does_not'])->toContain(DecisionEvidence::DOES_NOT['no_waiver'])->toContain(DecisionEvidence::DOES_NOT['no_money'])
        ->toContain(DecisionEvidence::DOES_NOT['no_approval'])
        ->and(WordingCheck::text(implode("\n\n", DecisionEvidence::DOES_NOT)))->toBe([]);

    $lang = require afinaPath('lang/en/global.php');

    foreach (DecisionEvidence::DOES_NOT as $key => $english) {
        expect($lang['evidence_does_not_' . $key])->toBe($english);
    }

    ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => $preview['hash']]);

    expect(DB::table(DecisionEvidence::TABLE)->count())->toBe(1)
        ->and(DB::table('afina_setting_changes')->count())->toBe($settings)
        ->and(($this->config)($this->live))->toBe($config)
        ->and(($this->states)($this->live->id()))->toBe($states);
});

it('refuses a double acknowledgment, a stale one and one by an agent, and links a withdrawal to it', function () {
    $preview = ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()]);
    $first = ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => $preview['hash']])['id'];
    $again = ($this->refused)(fn () => ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => $preview['hash']]));
    $agent = ($this->refused)(fn () => ($this->evidence)(AFINA_E_OWNER, [Permissions::VIEW, Permissions::MANAGE], Access::MCP)->acknowledge(['connection' => $this->live->id(),
        'hash' => $preview['hash']]));
    $withdrawal = ($this->evidence)()->withdraw(['id' => $first, 'connection' => $this->live->id(), 'reason' => 'Read the wrong page']);
    $withdrawn = ($this->evidence)()->withdraw(['id' => $first, 'connection' => $this->live->id(), 'reason' => 'Read the wrong page', 'hash' => $withdrawal['hash']])['id'];
    $stale = ($this->refused)(fn () => ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => $preview['hash']]));
    $second = ($this->evidence)()->acknowledge(['connection' => $this->live->id(),
        'hash' => ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['hash']])['id'];
    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');

    expect($again->extra)->toBe(['evidence_error' => 'duplicate', 'existing' => $first])
        ->and($agent->status)->toBe(403)
        ->and($stale->extra['evidence_error'])->toBe('stale')
        ->and($records[$withdrawn])->toMatchArray(['outcome' => 'withdrawn', 'prior' => ['id' => $first, 'relation' => 'withdraws'], 'reason' => 'Read the wrong page'])
        ->and($records[$first]['followed_by'])->toBe(['id' => $withdrawn, 'relation' => 'withdraws'])
        ->and($records[$first]['flags'])->toBe(['superseded'])
        ->and($records[$second]['flags'])->toBe([])
        ->and(DB::table(DecisionEvidence::TABLE)->count())->toBe(3);
});

it('flags an acknowledgment of an older notice and asks for a new one', function () {
    $ack = ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['hash']])['id'];
    DB::table(DecisionEvidence::TABLE)->where('id', $ack)->update(['notice_version' => '0']);

    expect(($this->evidence)()->history(['connection' => $this->live->id()])['records'][0]['flags'])->toBe(['notice_changed'])
        ->and(($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['standing'])->toBeNull();
});

it('shows the exact choice and scope before a decision, refuses an edited draft and a double submission, and changes no setting', function () {
    $draft = ['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'decided', 'choice' => 'orders', 'reason' => 'We book orders for now'];
    $preview = ($this->evidence)()->previewDecision($draft);
    $edited = ($this->refused)(fn () => ($this->evidence)()->decide(['choice' => 'invoices'] + $draft + ['hash' => $preview['hash']]));
    $config = ($this->config)($this->live);
    $settings = DB::table('afina_setting_changes')->count();
    $id = ($this->evidence)()->decide($draft + ['hash' => $preview['hash']])['id'];
    $double = ($this->refused)(fn () => ($this->evidence)()->decide($draft + ['hash' => $preview['hash']]));
    $record = ($this->evidence)()->history(['connection' => $this->live->id()])['records'][0];

    expect($preview)->toMatchArray(['kind' => 'owner_decision', 'subject' => AFINA_E_MODE, 'question' => 'Orders or invoices?', 'outcome' => 'decided',
        'choice' => ['value' => 'orders', 'text' => 'Orders are booked'], 'reason' => 'We book orders for now', 'notice_version' => AdviceNotice::VERSION])
        ->and($preview['scope'])->toMatchArray(['connection' => $this->live->id(), 'provider' => 'fakeerp', 'environment' => 'live'])
        ->and($preview)->not->toHaveKey('fingerprint')
        ->and($edited->extra['evidence_error'])->toBe('stale')
        ->and($double->extra)->toBe(['evidence_error' => 'duplicate', 'existing' => $id])
        ->and($record)->toMatchArray(['id' => $id, 'kind' => 'owner_decision', 'choice' => 'orders', 'role' => 'owner', 'needs_review' => false])
        ->and(DB::table(DecisionEvidence::TABLE)->count())->toBe(1)
        ->and(($this->config)($this->live))->toBe($config)
        ->and(DB::table('afina_setting_changes')->count())->toBe($settings);
});

it('keeps a question pending or refers it to an adviser, and offers only the choices of the question', function () {
    $pending = ($this->decide)(['subject' => AFINA_E_GIFT, 'outcome' => 'pending', 'reason' => 'Waiting for the accountant']);

    expect(($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'decided',
        'choice' => 'both']))->error)->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'referred']))->error)
        ->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => 'connection:fakeerp.base_url', 'outcome' => 'pending']))->error)
        ->toBe('not_found')
        // A decision stands: a new one says what it does to it.
        ->and(($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_GIFT, 'outcome' => 'pending']))->error)
        ->toBe('invalid');

    $referred = ($this->decide)(['subject' => AFINA_E_GIFT, 'outcome' => 'referred', 'referral' => 'tax_lawyer', 'prior' => $pending, 'relation' => 'replaces']);
    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id(), 'subject' => AFINA_E_GIFT])['records'], null, 'id');

    expect($records[$referred])->toMatchArray(['outcome' => 'referred', 'referral' => 'tax_lawyer', 'prior' => ['id' => $pending, 'relation' => 'replaces']])
        ->and($records[$pending]['flags'])->toBe(['superseded'])
        // Only the newest decision can be amended.
        ->and(($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_GIFT, 'outcome' => 'pending',
            'prior' => $pending, 'relation' => 'amends']))->extra['evidence_error'])->toBe('stale');
});

it('links amendments and withdrawals of a decision, and flags what relied on a withdrawn answer', function () {
    $first = ($this->decide)(['outcome' => 'decided', 'choice' => 'orders']);
    $amended = ($this->decide)(['outcome' => 'decided', 'choice' => 'orders', 'reason' => 'Confirmed by phone', 'prior' => $first, 'relation' => 'amends']);
    $withdrawal = ($this->evidence)()->withdraw(['id' => $amended, 'connection' => $this->live->id(), 'reason' => 'We ask the accountant first']);
    $withdrawn = ($this->evidence)()->withdraw(['id' => $amended, 'connection' => $this->live->id(), 'reason' => 'We ask the accountant first', 'hash' => $withdrawal['hash']])['id'];
    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');
    // A withdrawn decision opens the question again: a fresh one needs no prior.
    $fresh = ($this->decide)(['outcome' => 'pending']);

    expect($withdrawal['prior'])->toBe(['id' => $amended, 'relation' => 'withdraws', 'outcome' => 'decided'])
        ->and($records[$amended])->toMatchArray(['prior' => ['id' => $first, 'relation' => 'amends'], 'followed_by' => ['id' => $withdrawn, 'relation' => 'withdraws']])
        ->and($records[$withdrawn])->toMatchArray(['outcome' => 'withdrawn', 'needs_review' => false])
        ->and($records[$first]['flags'])->toBe(['superseded'])
        ->and($records[$first]['needs_review'])->toBeFalse()->and($records[$amended]['needs_review'])->toBeFalse()
        ->and($fresh)->toBeGreaterThan($withdrawn)
        ->and(($this->refused)(fn () => ($this->evidence)()->withdraw(['id' => $withdrawn, 'connection' => $this->live->id()]))->error)->toBe('invalid');
});

it('refuses records of another business, an adviser reading the history and an agent deciding, and shows agents no actors or reasons', function () {
    $mine = ($this->decide)(['outcome' => 'decided', 'choice' => 'orders', 'reason' => 'Phone call with the bookkeeper']);
    $theirs = ($this->decide)(['connection' => $this->other->id(), 'outcome' => 'pending']);

    expect(($this->refused)(fn () => ($this->evidence)()->trace(['id' => $theirs, 'connection' => $this->live->id()]))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'pending',
            'prior' => $theirs, 'relation' => 'replaces']))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => ($this->evidence)()->withdraw(['id' => $theirs, 'connection' => $this->live->id()]))->error)->toBe('not_found')
        ->and(array_column(($this->evidence)()->history(['connection' => $this->other->id()])['records'], 'id'))->toBe([$theirs])
        ->and(($this->refused)(fn () => ($this->evidence)(AFINA_E_ACCOUNTANT, [Permissions::ADVICE_ANSWER])->history(['connection' => $this->live->id()]))->status)->toBe(403)
        ->and(($this->refused)(fn () => ($this->evidence)(AFINA_E_OWNER, [Permissions::VIEW, Permissions::MANAGE], Access::MCP)->decide(['connection' => $this->live->id(),
            'subject' => AFINA_E_GIFT, 'outcome' => 'pending', 'hash' => 'x']))->status)->toBe(403);

    $agentView = ($this->evidence)(AFINA_E_OWNER, [Permissions::VIEW, Permissions::MANAGE], Access::MCP)->history(['connection' => $this->live->id()])['records'][0];

    expect($agentView['id'])->toBe($mine)->and($agentView)->not->toHaveKey('actor')->not->toHaveKey('reason')->and($agentView['reason_given'])->toBeTrue();

    // A connection that moved to another account belongs to another business: its records stay readable and flagged,
    // and nothing new is built on them.
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'initech']);

    expect(($this->evidence)()->trace(['id' => $mine, 'connection' => $this->live->id()])['trace'][0]['flags'])->toBe(['scope_changed'])
        ->and(($this->refused)(fn () => ($this->evidence)()->withdraw(['id' => $mine, 'connection' => $this->live->id()]))->error)->toBe('not_found');
});

it('lets the business a connection moved to decide afresh, and keeps the earlier business\'s decision as history', function () {
    $old = ($this->decide)(['outcome' => 'decided', 'choice' => 'orders']);
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'initech']);

    $new = ($this->decide)(['outcome' => 'decided', 'choice' => 'invoices']);
    $amended = ($this->decide)(['outcome' => 'pending', 'prior' => $new, 'relation' => 'amends']);
    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');

    expect(array_keys($records))->toEqualCanonicalizing([$old, $new, $amended])
        ->and($records[$old]['flags'])->toBe(['scope_changed'])
        ->and($records[$new]['prior'])->toBeNull()
        ->and($records[$amended]['prior'])->toBe(['id' => $new, 'relation' => 'amends'])
        ->and(($this->refused)(fn () => ($this->evidence)()->withdraw(['id' => $old, 'connection' => $this->live->id()]))->error)->toBe('not_found');

    // Back with the first business, its own decision stands again and a second one is refused.
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'acme']);

    expect(($this->refused)(fn () => ($this->decide)(['outcome' => 'pending']))->error)->toBe('invalid');
});

it('asks the business a connection moved to for its own acknowledgment, and keeps the earlier one withdrawable by its business', function () {
    $acknowledge = fn (): int => ($this->evidence)()->acknowledge(['connection' => $this->live->id(),
        'hash' => ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['hash']])['id'];
    $old = $acknowledge();
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'initech']);

    expect(($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['standing'])->toBeNull();

    $new = $acknowledge();
    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');

    expect($records[$old]['flags'])->toBe(['scope_changed'])->and($records[$new]['flags'])->toBe([])
        ->and(($this->refused)(fn () => ($this->evidence)()->withdraw(['id' => $old, 'connection' => $this->live->id()]))->error)->toBe('not_found');

    // Back with the first business, its own acknowledgment stands and its owner can withdraw it.
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'acme']);
    $withdrawal = ($this->evidence)()->withdraw(['id' => $old, 'connection' => $this->live->id()]);

    expect(($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['standing'])->toBe($old)
        ->and(($this->evidence)()->withdraw(['id' => $old, 'connection' => $this->live->id(), 'hash' => $withdrawal['hash']])['id'])->toBeGreaterThan($new);
});

it('keeps what was recorded before the account was bound with the business bound first, not with one the connection moves to', function () {
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => Connection::provisionalAccountKey($this->live->id()), 'account_key_bound_at' => null]);
    $acknowledge = fn (): int => ($this->evidence)()->acknowledge(['connection' => $this->live->id(),
        'hash' => ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['hash']])['id'];
    $acknowledged = $acknowledge();
    $decided = ($this->decide)(['outcome' => 'decided', 'choice' => 'orders']);
    // A source that keeps no provisional key, such as an answer to a questionnaire sent before the binding.
    $appended = (new DecisionEvidence($this->app))->append(DB::connection(), ['kind' => DecisionEvidence::DECISION, 'outcome' => DecisionEvidence::PENDING,
        'role' => DecisionEvidence::OWNER, 'actor' => 'manager:1', 'connection_id' => $this->live->id(), 'environment' => 'live', 'account_key' => '',
        'subject' => AFINA_E_GIFT], 'test:provisional');
    $repository = $this->app->make(ConnectionRepository::class);

    expect($repository->bindAccountKey($repository->get($this->live->id()), 'acme'))->toBeTrue()
        ->and(DB::table(DecisionEvidence::TABLE)->whereIn('id', [$acknowledged, $decided, $appended])->pluck('account_key')->unique()->all())->toBe(['acme'])
        ->and(($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['standing'])->toBe($acknowledged)
        ->and(($this->refused)(fn () => ($this->decide)(['outcome' => 'pending']))->error)->toBe('invalid');

    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'initech']);
    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');

    expect(($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['standing'])->toBeNull()
        ->and($records[$acknowledged]['flags'])->toBe(['scope_changed'])->and($records[$decided]['flags'])->toBe(['scope_changed'])
        ->and(($this->refused)(fn () => ($this->evidence)()->withdraw(['id' => $acknowledged, 'connection' => $this->live->id()]))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => ($this->decide)(['outcome' => 'pending', 'prior' => $decided, 'relation' => 'amends']))->error)->toBe('not_found')
        ->and(($this->decide)(['outcome' => 'decided', 'choice' => 'invoices']))->toBeGreaterThan($appended)
        ->and($acknowledge())->toBeGreaterThan($decided)
        ->and(json_encode(($this->evidence)()->history(['connection' => $this->live->id()])))->not->toContain(Connection::PROVISIONAL_ACCOUNT_PREFIX);

    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'acme']);

    expect(($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['standing'])->toBe($acknowledged);
});

it('refuses a decision or an acknowledgment previewed for the account the connection had before', function () {
    $draft = ['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'decided', 'choice' => 'orders'];
    $decision = ($this->evidence)()->previewDecision($draft);
    $acknowledgment = ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()]);
    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'initech']);

    expect(($this->refused)(fn () => ($this->evidence)()->decide($draft + ['hash' => $decision['hash']]))->extra['evidence_error'])->toBe('stale')
        ->and(($this->refused)(fn () => ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => $acknowledgment['hash']]))->extra['evidence_error'])
        ->toBe('stale')
        ->and(json_encode([$decision, $acknowledgment]))->not->toContain('acme')
        ->and(DB::table(DecisionEvidence::TABLE)->count())->toBe(0);
});

it('exports the history without actors, reasons, accounts or names', function () {
    ($this->decide)(['outcome' => 'decided', 'choice' => 'orders', 'reason' => 'Jana Novakova said so on the phone']);
    $id = ($this->shared)([AFINA_E_MODE]);
    ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $export = ($this->evidence)()->export(['connection' => $this->live->id()]);
    $json = json_encode($export);

    expect(array_column($export['records'], 'kind'))->toBe(['owner_decision', 'adviser_response'])
        ->and(array_column($export['records'], 'role'))->toBe(['owner', 'adviser'])
        ->and($export['records'][0]['reason_given'])->toBeTrue()
        ->and($json)->not->toContain('manager:')->not->toContain('Jana')->not->toContain('"actor"')->not->toContain('account_key')
        ->and($export['next'])->toBeNull()
        ->and(($this->refused)(fn () => ($this->evidence)()->export(['connection' => 'no-such-connection']))->error)->toBe('not_found');

    // Page by page, and still there after the connection is deleted.
    $evidence = new DecisionEvidence($this->app);
    $page = $evidence->export($this->live->id(), null, 1);
    DB::table('afina_connections')->where('id', $this->live->id())->delete();
    $rest = $evidence->export($this->live->id(), $page['next'], 1);

    expect(array_column($page['records'], 'kind'))->toBe(['owner_decision'])->and($page['next'])->toBeInt()
        ->and(array_column($rest['records'], 'kind'))->toBe(['adviser_response'])->and($rest['next'])->toBeNull()
        ->and($rest['records'][0]['flags'])->toContain('scope_changed');
});

it('lists the acknowledgments of the whole site apart from those of a connection', function () {
    $site = ($this->evidence)()->acknowledge(['hash' => ($this->evidence)()->previewAcknowledgment([])['hash']])['id'];
    ($this->evidence)()->acknowledge(['connection' => $this->live->id(), 'hash' => ($this->evidence)()->previewAcknowledgment(['connection' => $this->live->id()])['hash']]);

    expect(array_column(($this->evidence)()->history([])['records'], 'id'))->toBe([$site])
        ->and(array_column(($this->evidence)()->export([])['records'], 'kind'))->toBe(['acknowledgment'])
        ->and(DecisionEvidence::roleOf('console'))->toBe('unknown')->and(DecisionEvidence::roleOf('mcp:3'))->toBe('agent');
});

it('links a new answer to the one it replaces, and flags a planned activation whose plan was cancelled', function () {
    $id = ($this->questions)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_E_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_E_MODE],
        'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'])['id'];
    ($this->questions)()->share(['id' => $id, 'hash' => ($this->questions)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'Orders.', 'value' => 'orders']);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'Invoices from the new year.', 'value' => 'invoices']);
    $accepted = ($this->questions)()->accept(['answer' => $done['answer'], 'reason' => 'From the new year',
        'token' => ($this->questions)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    [$activation, $confirmation, $second, $first] = ($this->evidence)()->history(['connection' => $this->live->id()])['records'];

    expect($second)->toMatchArray(['kind' => 'adviser_response', 'choice' => 'invoices', 'prior' => ['id' => $first['id'], 'relation' => 'replaces']])
        ->and($first['followed_by'])->toBe(['id' => $second['id'], 'relation' => 'replaces'])
        ->and($activation)->toMatchArray(['outcome' => 'planned', 'change_id' => $accepted['change'], 'flags' => [], 'needs_review' => false]);

    afinaSettings()->cancel($accepted['change'], 'manager:1', 'Not this year');
    $activation = ($this->evidence)()->history(['connection' => $this->live->id()])['records'][0];

    expect($activation['flags'])->toBe(['plan_not_applied'])->and($activation['needs_review'])->toBeTrue()
        ->and($confirmation['basis_id'])->toBe($second['id']);
});

it('flags an accepted answer for review after its setting changed, and leaves the other decisions and settings alone', function () {
    $id = ($this->shared)();
    ($this->questions)()->export(['id' => $id]);
    $gift = ($this->questions)()->recordOffline(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_GIFT, 'respondent' => 'Jana Novakova', 'answered_on' => '2026-12-20',
        'explanation' => 'When used.']);
    ($this->questions)()->accept(['answer' => $gift['answer'], 'reason' => 'Letter received']);
    $answer = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->questions)()->previewAnswer(['answer' => $answer['answer']])['preview']['token'];
    ($this->questions)()->accept(['answer' => $answer['answer'], 'reason' => 'ok', 'token' => $token]);
    $review = fn () => array_column(array_map(fn (array $r) => ['k' => $r['kind'] . ':' . $r['subject'], 'r' => $r['needs_review']],
        ($this->evidence)()->history(['connection' => $this->live->id()])['records']), 'r', 'k');

    // Another connection, and a field of this one that no decision is about, change.
    afinaDecide([new SettingProposal(ConnectionSettingKind::key($this->other), ['mode' => 'orders'] + ($this->config)($this->other))]);
    afinaDecide([new SettingProposal(ConnectionSettingKind::key($this->live), ['notes' => 'new office'] + ($this->config)($this->live))]);
    $before = $review();

    afinaDecide([new SettingProposal(ConnectionSettingKind::key($this->live), ['mode' => 'orders'] + ($this->config)($this->live))]);
    $after = $review();
    $activation = ($this->evidence)()->history(['connection' => $this->live->id(), 'subject' => AFINA_E_MODE])['records'][0];

    expect($before)->toBe(['activation:' . AFINA_E_MODE => false, 'confirmation:' . AFINA_E_MODE => false, 'adviser_response:' . AFINA_E_MODE => false,
        'confirmation:' . AFINA_E_GIFT => false, 'offline_advice:' . AFINA_E_GIFT => false])
        ->and($after['activation:' . AFINA_E_MODE])->toBeTrue()->and($after['confirmation:' . AFINA_E_MODE])->toBeTrue()
        ->and($after['confirmation:' . AFINA_E_GIFT])->toBeFalse()
        ->and($activation['flags'])->toBe(['setting_changed'])
        // History stays: nothing was rewritten or applied again.
        ->and(($this->config)($this->live)['mode'])->toBe('orders')
        ->and(DB::table(DecisionEvidence::TABLE)->count())->toBe(5);
});

it('records a turned-down answer as the owner declining it, apart from the decision on the question', function () {
    $id = ($this->shared)([AFINA_E_MODE]);
    $answer = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'Orders.', 'value' => 'orders']);
    ($this->questions)()->reject(['answer' => $answer['answer'], 'reason' => 'We invoice every order']);
    $declined = ($this->evidence)()->history(['connection' => $this->live->id()])['records'][0];

    expect($declined)->toMatchArray(['kind' => 'owner_decision', 'outcome' => 'declined', 'source' => ['type' => 'questionnaire_answer', 'id' => (string) $answer['answer']]])
        ->and(($this->decide)(['outcome' => 'decided', 'choice' => 'invoices']))->toBeInt();
});

it('fits every value it writes into its columns', function () {
    $widths = ['kind' => 24, 'outcome' => 24, 'role' => 16, 'relation' => 16, 'referral' => 24, 'source_type' => 24];
    $values = [
        'kind' => [DecisionEvidence::ACKNOWLEDGMENT, DecisionEvidence::DECISION, DecisionEvidence::OFFLINE, DecisionEvidence::RESPONSE, DecisionEvidence::CONFIRMATION,
            DecisionEvidence::ACTIVATION],
        'outcome' => [...DecisionEvidence::DECISION_OUTCOMES, DecisionEvidence::DECLINED, DecisionEvidence::WITHDRAWN, 'acknowledged', 'answered', 'proposed', 'accepted',
            'approved', 'recorded', 'applied', 'planned', 'bound'],
        'role' => [DecisionEvidence::OWNER, DecisionEvidence::ADVISER, DecisionEvidence::AGENT, DecisionEvidence::UNKNOWN],
        'relation' => [DecisionEvidence::AMENDS, DecisionEvidence::WITHDRAWS, DecisionEvidence::REPLACES],
        'referral' => DecisionEvidence::REFERRALS,
        'source_type' => [DecisionEvidence::SOURCE_ANSWER, DecisionEvidence::SOURCE_PROFILE],
    ];
    $migration = file_get_contents(afinaPath('database/migrations/2027_01_07_000035_create_afina_decision_evidence.php'));

    foreach ($widths as $column => $width) {
        expect($migration)->toContain("string('{$column}', {$width})");

        foreach ($values[$column] as $value) {
            expect(strlen($value))->toBeLessThanOrEqual($width);
        }
    }
});

it('refuses a withdrawal that names no decision, and a preview before the migration ran', function () {
    $draft = ['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'withdrawn'];
    $first = ($this->decide)(['outcome' => 'decided', 'choice' => 'orders']);

    // A standing decision: a bare withdrawal is refused, as is one without the relation.
    expect(($this->refused)(fn () => ($this->evidence)()->previewDecision($draft))->error)->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->evidence)()->previewDecision($draft + ['prior' => $first]))->error)->toBe('invalid');

    ($this->evidence)()->withdraw(['id' => $first, 'connection' => $this->live->id()]);
    $withdrawal = ($this->evidence)()->withdraw(['id' => $first, 'connection' => $this->live->id()]);
    ($this->evidence)()->withdraw(['id' => $first, 'connection' => $this->live->id(), 'hash' => $withdrawal['hash']]);

    // Nothing stands now: a withdrawal without a prior record would withdraw nothing.
    expect(($this->refused)(fn () => ($this->evidence)()->previewDecision($draft))->error)->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->evidence)()->decide($draft + ['hash' => str_repeat('a', 64)]))->error)->toBe('invalid');

    Schema::dropIfExists(DecisionEvidence::TABLE);

    $failure = ($this->refused)(fn () => ($this->evidence)()->previewDecision(['connection' => $this->live->id(), 'subject' => AFINA_E_MODE, 'outcome' => 'pending']));

    expect($failure->error)->toBe('invalid')->and($failure->getMessage())->toContain('migrations');
});

/** @return int an accepted answer about the mode, applied at once or planned for the new year */
function afinaAcceptedMode(object $test, bool $planned, string $value = 'invoices'): int
{
    $id = ($test->questions)()->draft(['connection' => $test->live->id(), 'recipient_user_id' => AFINA_E_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_E_MODE]]
        + ($planned ? ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'] : []))['id'];
    ($test->questions)()->share(['id' => $id, 'hash' => ($test->questions)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    $answer = ($test->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_E_MODE, 'explanation' => 'As agreed.', 'value' => $value])['answer'];
    ($test->questions)()->accept(['answer' => $answer, 'reason' => 'As agreed', 'token' => ($test->questions)()->previewAnswer(['answer' => $answer])['preview']['token']]);

    return $answer;
}

/** @return list<object> the confirmations and activations of an answer, oldest first */
function afinaAnswerEvidence(int $answer): array
{
    return DB::table('afina_decision_evidence')->where('source_type', 'questionnaire_answer')->where('source_id', (string) $answer)
        ->whereIn('kind', ['confirmation', 'activation'])->orderBy('id')->get()->all();
}

it('withdraws the confirmation of an undone answer once, and leaves the row itself as it was', function (bool $planned) {
    $answer = afinaAcceptedMode($this, $planned);
    $token = ($this->questions)()->undoPreview(['answer' => $answer])['token'];
    $before = afinaAnswerEvidence($answer);
    $undo = fn () => ($this->questions)()->undo(['answer' => $answer, 'token' => $token, 'reason' => 'Wrong mode']);
    $first = $undo();
    $second = $undo();
    $rows = afinaAnswerEvidence($answer);

    expect($first)->toMatchArray(['mode' => $planned ? 'cancel' : 'revert', 'duplicate' => false])->and($second['duplicate'])->toBeTrue()
        ->and(array_slice($rows, 0, 2))->toEqual($before)->and($rows)->toHaveCount(4)
        ->and([$rows[2]->kind, $rows[2]->outcome, (int) $rows[2]->prior_id, $rows[2]->relation, $rows[2]->reason, $rows[2]->actor])
        ->toBe(['confirmation', 'withdrawn', (int) $before[0]->id, 'withdraws', 'Wrong mode', 'manager:' . AFINA_E_OWNER])
        ->and([$rows[3]->kind, $rows[3]->outcome, (int) $rows[3]->prior_id])->toBe(['activation', 'withdrawn', (int) $before[1]->id]);

    $records = array_column(($this->evidence)()->history(['connection' => $this->live->id()])['records'], null, 'id');
    expect($records[$before[0]->id]['followed_by'])->toBe(['id' => (int) $rows[2]->id, 'relation' => 'withdraws'])
        ->and($records[$before[0]->id]['flags'])->toContain('superseded')->and($records[$before[1]->id]['flags'])->toContain('superseded', 'basis_changed')
        ->and(array_filter(array_column($records, 'needs_review')))->toBe([]);
})->with(['applied, so it is reverted' => [false], 'planned, so it is cancelled' => [true]]);

it('withdraws the confirmation when an undo that stopped after the setting changed is called again', function (bool $planned) {
    $answer = afinaAcceptedMode($this, $planned);
    $undo = fn () => ($this->questions)()->undo(['answer' => $answer, 'token' => ($this->questions)()->undoPreview(['answer' => $answer])['token'], 'reason' => 'Wrong mode']);
    $allow = afinaRefuseInserts('afina_decision_evidence', 'kind', 'activation');

    expect($undo)->toThrow(Illuminate\Database\QueryException::class)->and(afinaAnswerEvidence($answer))->toHaveCount(2)
        ->and(($this->questions)()->undoPreview(['answer' => $answer])['mode'])->toBe('record');
    $allow();
    $undo();

    expect(array_map(fn ($row) => "{$row->kind}:{$row->outcome}", array_slice(afinaAnswerEvidence($answer), 2)))->toBe(['confirmation:withdrawn', 'activation:withdrawn']);
})->with(['revert' => [false], 'cancel' => [true]]);

it('withdraws no confirmation where none was recorded', function () {
    $answer = afinaAcceptedMode($this, false);
    DB::table('afina_decision_evidence')->where('source_id', (string) $answer)->where('kind', 'confirmation')->delete();
    ($this->questions)()->undo(['answer' => $answer, 'token' => ($this->questions)()->undoPreview(['answer' => $answer])['token'], 'reason' => 'Wrong mode']);

    expect(array_column(afinaAnswerEvidence($answer), 'outcome', 'kind'))->toBe(['activation' => 'withdrawn']);
});

it('keeps the confirmation of another answer about the same setting', function () {
    $other = afinaAcceptedMode($this, false);
    $answer = afinaAcceptedMode($this, false, 'orders');
    ($this->questions)()->undo(['answer' => $answer, 'token' => ($this->questions)()->undoPreview(['answer' => $answer])['token'], 'reason' => 'Wrong mode']);
    $kept = afinaAnswerEvidence($other);

    expect(array_column($kept, 'outcome', 'kind'))->toBe(['confirmation' => 'accepted', 'activation' => 'applied'])
        ->and(DB::table('afina_decision_evidence')->whereIn('prior_id', array_column($kept, 'id'))->exists())->toBeFalse();
});

it('bases a disagreement on the acceptance, before and after the undo, and asks for no review of it', function (bool $first) {
    $answer = afinaAcceptedMode($this, false);
    $disagree = fn () => ($this->questions)()->disagree(['answer' => $answer, 'reason' => 'I read it otherwise']);
    $first && $disagree();
    ($this->questions)()->undo(['answer' => $answer, 'token' => ($this->questions)()->undoPreview(['answer' => $answer])['token'], 'reason' => 'Wrong mode']);
    $first || $disagree();
    $record = array_values(array_filter(($this->evidence)()->history(['connection' => $this->live->id()])['records'], fn ($r) => $r['outcome'] === 'disagreed'))[0];

    expect($record['basis_id'])->toBe((int) afinaAnswerEvidence($answer)[0]->id)->and($record['flags'])->toBe(['basis_changed'])->and($record['needs_review'])->toBeFalse();
})->with(['before' => [true], 'after' => [false]]);
