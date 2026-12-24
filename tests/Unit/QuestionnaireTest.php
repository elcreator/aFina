<?php

require_once __DIR__ . '/../setup.php';
require_once __DIR__ . '/../settings.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\QuestionnaireAdmin;
use Elcreator\aFina\Advice\AdviceBoard;
use Elcreator\aFina\Advice\AdviceNotes;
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
use Illuminate\Support\Facades\DB;

/** Open decisions put to a named accountant: scoped, previewed, revocable, and never a setting change by themselves. */

const AFINA_Q_MODE = 'connection:fakeerp.mode';
const AFINA_Q_GIFT = 'question:fakeerp.gift_card_tax';
const AFINA_Q_OWNER = 1;
const AFINA_Q_ACCOUNTANT = 7;
const AFINA_Q_OTHER = 8;

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->singleton(CapabilityRegistry::class);
    SetupServices::register($this->app);
    afinaSetupBeat();
    $this->app->singleton(SettingHelps::class);
    $this->app->make(SettingHelps::class)->add(AFINA_Q_MODE, ['question' => 'Do you send orders or invoices?', 'why' => 'It decides which document is booked.',
        'choices' => ['orders' => 'Orders are booked', 'invoices' => 'Invoices are booked'], 'related' => ['connection:fakeerp.base_url'],
        'examples' => ['invoicing']]);
    Carbon::setTestNow('2026-12-21 10:00:00');
    // Every connection asks the same two questions; the help describes the mode.
    $this->questions = [
        new OpenQuestion(AFINA_Q_MODE, 'Orders or invoices?', SetupRole::ACCOUNTANT),
        new OpenQuestion(AFINA_Q_GIFT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER),
    ];
    afinaSetupDescribe(fn (Connection $c) => new PackageSetup(mappings: [], syncs: [], questions: $this->questions));
    $this->live = afinaFakeConnection('acme', 'live');
    $this->test = afinaFakeConnection('acme', 'test');
    $this->other = afinaFakeConnection('globex', 'live');
    afinaSetupHealth()->run('console');

    $this->as = function (int $user, array $permissions, int $role = 2): QuestionnaireAdmin {
        afinaMcpAs($user, $permissions, $role);

        return new QuestionnaireAdmin($this->app, Access::current(Access::MANAGER));
    };
    $this->owner = fn (): QuestionnaireAdmin => ($this->as)(AFINA_Q_OWNER, [Permissions::VIEW, Permissions::MANAGE], 1);
    $this->accountant = fn (): QuestionnaireAdmin => ($this->as)(AFINA_Q_ACCOUNTANT, [Permissions::ADVICE_ANSWER]);
    // Drafts and shares a request for the live connection, as the owner previewed it.
    $this->shared = function (array $subjects = [AFINA_Q_MODE, AFINA_Q_GIFT], ?Connection $connection = null, string $expires = '2027-01-10'): string {
        $id = ($this->owner)()->draft(['connection' => ($connection ?? $this->live)->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => $subjects])['id'];
        ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => $expires]);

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
    $this->connection = fn (Connection $c): Connection => $this->app->make(ConnectionRepository::class)->get($c->id());
    // The advice states of one connection, by subject.
    $this->board = function (string $connectionId): array {
        $states = [];

        foreach ((new AdviceBoard($this->app))->rows() as $row) {
            $row->connectionId === $connectionId && $states[$row->subject] = $row->state->value;
        }

        ksort($states);

        return $states;
    };
});

afterEach(function () {
    Carbon::setTestNow();
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
});

it('shares only the previewed questions of one connection, without credentials or other settings', function () {
    $id = ($this->shared)();
    $view = ($this->accountant)()->open(['id' => $id]);
    $json = json_encode($view);

    expect(array_column($view['questions'], 'subject'))->toBe([AFINA_Q_MODE, AFINA_Q_GIFT])
        ->and($view['questions'][0]['choices'])->toBe(['orders' => 'Orders are booked', 'invoices' => 'Invoices are booked'])
        ->and($view['questions'][0]['help']['question'])->toBe('Do you send orders or invoices?')
        ->and($view['questions'][0]['help']['examples'][0]['lines'])->not->toBeEmpty()
        ->and($view['questions'][0]['help'])->not->toHaveKey('related')
        ->and($view['questions'][0])->not->toHaveKey('pin')
        ->and($json)->not->toContain(AFINA_MCP_MARKER)->not->toContain('erp.example.test')
        ->and($json)->not->toContain($this->live->id())->not->toContain($this->other->id())->not->toContain('Jana')
        // The owner recorded nothing; sharing put both questions to the named accountant.
        ->and(($this->board)($this->live->id()))->toBe([AFINA_Q_MODE => 'awaiting_response', AFINA_Q_GIFT => 'awaiting_response'])
        ->and(($this->board)($this->other->id()))->toBe([AFINA_Q_MODE => 'suggested', AFINA_Q_GIFT => 'suggested']);
});

it('drafts only open questions of the connection named, never another setting, business or environment', function () {
    $draft = fn (array $subjects, ?Connection $c = null) => ($this->owner)()->draft(['connection' => ($c ?? $this->live)->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT,
        'recipient' => 'Jana Novakova', 'subjects' => $subjects]);

    expect(($this->refused)(fn () => $draft(['connection:fakeerp.base_url']))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => $draft(['connection:fakeerp.api_key']))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => $draft([]))->error)->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_OWNER, 'recipient' => 'Artur K',
            'subjects' => [AFINA_Q_MODE]]))->extra['errors'])->toHaveKey('recipient_user_id')
        ->and(($this->refused)(fn () => ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'my accountant',
            'subjects' => [AFINA_Q_MODE]]))->error)->toBe('invalid');

    // Two businesses and two environments of one: each request holds its own connection's questions only.
    $live = ($this->shared)([AFINA_Q_MODE]);
    $test = ($this->shared)([AFINA_Q_MODE], $this->test);
    $answered = ($this->accountant)()->answer(['id' => $test, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book invoices in the test books.', 'value' => 'invoices']);

    expect(($this->owner)()->preview(['id' => $live])['environment'])->toBe('live')
        ->and(($this->owner)()->preview(['id' => $test])['environment'])->toBe('test')
        ->and(array_column(($this->owner)()->preview(['id' => $live])['answers'], 'id'))->toBe([])
        ->and(array_column(($this->owner)()->preview(['id' => $test])['answers'], 'id'))->toBe([$answered['answer']]);
});

it('lets only the named recipient read and answer, and nobody answer in their name', function () {
    $id = ($this->shared)();
    $answer = ['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'explanation' => 'Tax is due when the card is used.'];

    // Forwarded: another account with the answer permission, or an administrator who manages, gets nothing.
    $forwarded = ($this->as)(AFINA_Q_OTHER, [Permissions::ADVICE_ANSWER]);
    $administrator = ($this->as)(AFINA_Q_OWNER, [Permissions::VIEW, Permissions::MANAGE, Permissions::ADVICE_ANSWER], 1);

    expect(($this->refused)(fn () => $forwarded->open(['id' => $id]))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => $forwarded->answer($answer))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => $administrator->answer($answer))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => $forwarded->open(['id' => str_repeat('0', 24)]))->getMessage())->toBe(($this->refused)(fn () => $forwarded->open(['id' => $id]))->getMessage())
        // The recipient without the permission, and the recipient doing the owner's part.
        ->and(($this->refused)(fn () => ($this->as)(AFINA_Q_ACCOUNTANT, [Permissions::VIEW])->open(['id' => $id]))->error)->toBe('forbidden')
        ->and(($this->refused)(fn () => ($this->accountant)()->preview(['id' => $id]))->error)->toBe('forbidden')
        ->and(($this->refused)(fn () => ($this->accountant)()->export(['id' => $id]))->error)->toBe('forbidden')
        ->and(($this->refused)(fn () => ($this->accountant)()->revoke(['id' => $id, 'reason' => 'x']))->error)->toBe('forbidden')
        ->and(($this->refused)(fn () => ($this->as)(0, [Permissions::ADVICE_ANSWER])->open(['id' => $id]))->error)->toBe('forbidden')
        ->and(DB::table(Questionnaires::ANSWERS)->count())->toBe(0);

    $done = ($this->accountant)()->answer($answer);
    $stored = DB::table(Questionnaires::ANSWERS)->where('id', $done['answer'])->first();

    expect($stored->respondent_user_id)->toEqual(AFINA_Q_ACCOUNTANT)->and($stored->source)->toBe('accountant')->and($stored->respondent)->toBe('Jana Novakova')
        ->and($stored->actor)->toBe('manager:' . AFINA_Q_ACCOUNTANT);
});

it('shows a draft to nobody but the owner and shares only what was previewed', function () {
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE]])['id'];
    $hash = ($this->owner)()->preview(['id' => $id])['hash'];

    expect(($this->refused)(fn () => ($this->accountant)()->open(['id' => $id]))->error)->toBe('not_found')
        ->and(($this->refused)(fn () => ($this->owner)()->export(['id' => $id]))->error)->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->owner)()->share(['id' => $id, 'hash' => str_repeat('a', 64), 'expires_on' => '2027-01-10']))->error)->toBe('afina.conflict')
        ->and(($this->refused)(fn () => ($this->owner)()->share(['id' => $id, 'hash' => $hash, 'expires_on' => '2027-06-10']))->error)->toBe('invalid');

    // The value shown in the preview moved before sharing: preview again.
    afinaDecide([new SettingProposal(ConnectionSettingKind::key($this->live), ['mode' => 'orders'] + ($this->connection)($this->live)->config())]);

    expect(($this->refused)(fn () => ($this->owner)()->share(['id' => $id, 'hash' => $hash, 'expires_on' => '2027-01-10']))->error)->toBe('afina.conflict');

    ($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_MODE]]);
    $preview = ($this->owner)()->preview(['id' => $id]);
    ($this->owner)()->share(['id' => $id, 'hash' => $preview['hash'], 'expires_on' => '2027-01-10']);
    $export = ($this->owner)()->export(['id' => $id]);

    expect($preview['questions'][0]['current'])->toBe('orders')
        ->and($export['questions'])->toBe(($this->accountant)()->open(['id' => $id])['questions'])
        ->and(array_column(($this->owner)()->preview(['id' => $id])['events'], 'event'))->toBe(['drafted', 'edited', 'shared', 'exported', 'opened']);
});

it('closes a revoked or expired request to its recipient and keeps the answers received for review', function () {
    $id = ($this->shared)();
    $first = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'explanation' => 'Tax is due when the card is used.']);

    expect(($this->refused)(fn () => ($this->owner)()->revoke(['id' => $id, 'reason' => '']))->error)->toBe('invalid');

    ($this->owner)()->revoke(['id' => $id, 'reason' => 'Asked another adviser']);
    $closed = ($this->refused)(fn () => ($this->accountant)()->open(['id' => $id]));

    expect($closed->error)->toBe('refused')->and($closed->status)->toBe(410)
        ->and(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Orders.']))->status)->toBe(410)
        ->and(($this->owner)()->accept(['answer' => $first['answer'], 'reason' => 'Matches our tax adviser'])['status'])->toBe('accepted');

    $expiring = ($this->shared)([AFINA_Q_MODE], null, '2026-12-22');
    ($this->accountant)()->open(['id' => $expiring]);
    Carbon::setTestNow('2026-12-23 00:00:00');

    expect(($this->refused)(fn () => ($this->accountant)()->open(['id' => $expiring]))->status)->toBe(410)
        ->and(($this->owner)()->preview(['id' => $expiring])['state'])->toBe('expired');
});

it('refuses a question that is not in the request, also one of another request', function () {
    $live = ($this->shared)([AFINA_Q_GIFT]);
    $other = ($this->shared)([AFINA_Q_MODE], $this->other);

    expect(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $live, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Orders.', 'value' => 'orders']))->error)
        ->toBe('not_found')
        ->and(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $live, 'revision' => 1, 'subject' => 'connection:fakeerp.base_url', 'explanation' => 'x', 'value' => 'https://evil.test']))->error)
        ->toBe('not_found')
        ->and(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $other, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Orders.', 'value' => 'maybe']))->error)
        ->toBe('invalid')
        ->and(DB::table(Questionnaires::ANSWERS)->count())->toBe(0);
});

it('stores a submission sent twice once', function () {
    $id = ($this->shared)();
    $answer = ['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices'];
    $first = ($this->accountant)()->answer($answer);
    $again = ($this->accountant)()->answer($answer);
    $changed = ($this->accountant)()->answer(['explanation' => 'Book the invoices, they carry the tax.'] + $answer);
    $answers = array_column(($this->owner)()->preview(['id' => $id])['answers'], 'status', 'id');

    expect($first['duplicate'])->toBeFalse()->and($again)->toBe(['answer' => $first['answer'], 'duplicate' => true])
        ->and(DB::table(Questionnaires::EVENTS)->where('event', 'answered')->count())->toBe(2)
        ->and($answers)->toBe([$changed['answer'] => 'submitted', $first['answer'] => 'superseded'])
        ->and(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $first['answer'], 'reason' => 'ok']))->error)->toBe('invalid');
});

it('stores an earlier answer sent again after another one as the newest answer', function () {
    $id = ($this->shared)();
    $a = ['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the orders.', 'value' => 'orders'];
    $first = ($this->accountant)()->answer($a);
    $b = ($this->accountant)()->answer(['explanation' => 'Book the invoices.', 'value' => 'invoices'] + $a);
    $again = ($this->accountant)()->answer($a);
    $retry = ($this->accountant)()->answer($a);

    expect($again['duplicate'])->toBeFalse()->and($again['answer'])->not->toBe($first['answer'])
        ->and($retry)->toBe(['answer' => $again['answer'], 'duplicate' => true])
        ->and(array_column(($this->owner)()->preview(['id' => $id])['answers'], 'status', 'id'))
        ->toBe([$again['answer'] => 'submitted', $b['answer'] => 'superseded', $first['answer'] => 'superseded'])
        ->and(($this->accountant)()->open(['id' => $id])['answers'][AFINA_Q_MODE]['proposed'])->toBe('orders');
});

it('shows the recipient their newest answer to a question when they read the request again', function () {
    $id = ($this->shared)();
    $answer = ['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the orders.', 'value' => 'orders'];
    ($this->accountant)()->answer($answer);
    $newest = ($this->accountant)()->answer(['explanation' => 'Book the invoices.', 'value' => 'invoices'] + $answer);
    $mine = ($this->accountant)()->open(['id' => $id])['answers'][AFINA_Q_MODE];

    expect($mine['answer'])->toBe($newest['answer'])->and($mine['explanation'])->toBe('Book the invoices.')->and($mine['proposed'])->toBe('invoices')
        ->and($mine['status'])->toBe('submitted');
});

it('never reopens a request revoked while the owner was editing it', function () {
    $id = ($this->shared)();
    [$read, $revoked] = [false, false];
    // The revocation lands after the edit read the request and before it writes.
    DB::connection()->beforeExecuting(function (string $sql) use ($id, &$read, &$revoked) {
        if ($revoked || !str_starts_with(strtolower(ltrim($sql)), 'select')) {
            return;
        }

        if (str_contains($sql, Questionnaires::TABLE)) {
            $read = true;
        } elseif ($read) {
            $revoked = true;
            ($this->owner)()->revoke(['id' => $id, 'reason' => 'Asked another adviser']);
        }
    });
    $stale = ($this->refused)(fn () => ($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_GIFT], 'reason' => 'Only the tax question']));

    expect($revoked)->toBeTrue()->and($stale->extra['questionnaire_error'])->toBe('stale')
        ->and(($this->owner)()->preview(['id' => $id])['state'])->toBe('revoked')
        ->and(($this->refused)(fn () => ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2027-01-10']))->error)
        ->toBe('invalid');
});

it('stores no answer when the owner closes the request while it is sent', function (string $how) {
    $id = ($this->shared)();
    $closed = false;
    // The owner acts after the answer read the request and before it is stored.
    DB::connection()->beforeExecuting(function (string $sql) use ($id, $how, &$closed) {
        if (!$closed && str_contains($sql, 'submission_key') && str_starts_with(strtolower(ltrim($sql)), 'select')) {
            $closed = true;
            $how === 'revoke' ? ($this->owner)()->revoke(['id' => $id, 'reason' => 'Asked another adviser'])
                : ($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_MODE], 'reason' => 'Only the mode']);
        }
    });
    $refused = ($this->refused)(fn () => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']));

    expect($closed)->toBeTrue()->and($refused->status)->toBe(410)
        ->and(DB::table(Questionnaires::ANSWERS)->count())->toBe(0)
        ->and(array_column($this->app->make(Questionnaires::class)->events($id), 'event'))->not->toContain('answered');
})->with(['revoke', 'edit']);

it('takes a shared request away while the owner edits it and outdates only answers to changed questions', function () {
    $id = ($this->shared)([AFINA_Q_GIFT]);
    $kept = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'explanation' => 'Tax is due when the card is used.']);

    expect(($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_GIFT, AFINA_Q_MODE], 'reason' => 'One more question'])['revision'])->toBe(2)
        ->and(($this->refused)(fn () => ($this->accountant)()->open(['id' => $id]))->status)->toBe(410);

    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2027-01-10']);

    // An answer to the revision read before the edit is refused; the unchanged question keeps its answer.
    expect(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Orders.', 'value' => 'orders']))->error)
        ->toBe('afina.conflict')
        ->and(array_column(($this->owner)()->preview(['id' => $id])['answers'], 'status', 'id'))->toBe([$kept['answer'] => 'submitted']);

    // A changed question outdates its answer.
    $mode = ($this->accountant)()->answer(['id' => $id, 'revision' => 2, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $checks = $this->app->make(\Elcreator\aFina\Setup\SetupChecks::class);
    (new ReflectionProperty($checks, 'described'))->setValue($checks, [FakeConnector::ID => static fn () => new PackageSetup(mappings: [], syncs: [], questions: [
        new OpenQuestion(AFINA_Q_MODE, 'Orders or invoices?', SetupRole::ACCOUNTANT),
        new OpenQuestion(AFINA_Q_GIFT, 'When is tax recorded for gift cards and vouchers?', SetupRole::TAX_ADVISER),
    ])]);
    afinaSetupHealth()->run('console');
    ($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_GIFT, AFINA_Q_MODE], 'reason' => 'The question was reworded']);

    expect(array_column(($this->owner)()->preview(['id' => $id])['answers'], 'status', 'id'))->toBe([$mode['answer'] => 'submitted', $kept['answer'] => 'outdated'])
        ->and(DB::table(Questionnaires::EVENTS)->where('answer_id', $kept['answer'])->where('event', 'outdated')->count())->toBe(1);
});

it('changes no setting on an answer and progresses only the answered question after review', function () {
    $id = ($this->shared)();
    $before = ($this->connection)($this->live);
    $history = DB::table('afina_setting_changes')->count();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $after = ($this->connection)($this->live);

    expect($after->config())->toBe($before->config())->and($after->configRevision())->toBe($before->configRevision())
        ->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and(($this->board)($this->live->id()))->toBe([AFINA_Q_MODE => 'awaiting_response', AFINA_Q_GIFT => 'awaiting_response']);

    // Review: the ACC-27 preview, then applying it with its token and a reason.
    $preview = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview'];
    $missing = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => '', 'token' => $preview['token']]));
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $preview['token']]);

    expect($missing->error)->toBe('invalid')->and($preview['applicable'])->toBeTrue()
        ->and($accepted['status'])->toBe('applied')->and($accepted['change'])->toBeInt()
        ->and(($this->connection)($this->live)->config()['mode'])->toBe('invoices')
        ->and(($this->connection)($this->test)->config())->not->toHaveKey('mode')
        ->and(($this->connection)($this->other)->config())->not->toHaveKey('mode')
        ->and(DB::table('afina_setting_changes')->where('id', $accepted['change'])->value('reason'))->toContain('Our accountant books invoices')->toContain($id)
        ->and(($this->board)($this->live->id()))->toBe([AFINA_Q_MODE => 'confirmed', AFINA_Q_GIFT => 'awaiting_response'])
        ->and(DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->orderByDesc('id')->value('evidence'))->toBe("aFina questionnaire {$id}, answer {$done['answer']}")
        ->and(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'again']))->error)->toBe('invalid');
});

it('records one review when two managers decide on an answer at once', function (bool $applies) {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = $applies ? ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'] : null;
    $history = DB::table('afina_setting_changes')->count();
    $fired = false;
    // The rejection lands after the acceptance checked the answer and before it writes anything.
    DB::connection()->beforeStartingTransaction(function () use ($done, &$fired) {
        if (!$fired) {
            $fired = true;
            ($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'Ask the tax adviser first']);
        }
    });
    $refused = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]));
    $reviews = array_values(array_intersect(array_column($this->app->make(Questionnaires::class)->events($id), 'event'), ['accepted', 'applied', 'planned', 'rejected']));

    expect($fired)->toBeTrue()->and($refused->error)->toBe('invalid')->and($reviews)->toBe(['rejected'])
        ->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and(($this->connection)($this->live)->config())->not->toHaveKey('mode')
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('awaiting_response');
})->with(['advice only' => false, 'with the setting' => true]);

it('keeps other reviews out while an acceptance changes the setting', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    [$starts, $rejected] = [0, null];
    // The first transaction claims the answer; the rejection comes while the setting changes.
    DB::connection()->beforeStartingTransaction(function () use ($done, &$starts, &$rejected) {
        if (++$starts === 2) {
            $rejected = ($this->refused)(fn () => ($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'Ask the tax adviser first']));
        }
    });
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]);

    expect($rejected?->error)->toBe('invalid')->and($rejected->getMessage())->toContain('accepting this answer now')
        ->and($accepted['status'])->toBe('applied')->and(($this->connection)($this->live)->config()['mode'])->toBe('invoices')
        ->and(array_values(array_intersect(array_column($this->app->make(Questionnaires::class)->events($id), 'event'), ['accepted', 'applied', 'rejected'])))->toBe(['applied']);
});

it('refuses to accept an answer replaced or outdated after it was checked and before the review is written', function (string $how) {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    $history = DB::table('afina_setting_changes')->count();
    $fired = false;
    // The newer answer or the edit lands after the acceptance checked the answer and before it claims it.
    DB::connection()->beforeStartingTransaction(function () use ($id, $how, &$fired) {
        if (!$fired) {
            $fired = true;
            $how === 'replaced'
                ? ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the orders after all.', 'value' => 'orders'])
                : ($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_GIFT], 'reason' => 'The mode is settled']);
            ($this->owner)();
        }
    });
    $refused = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]));
    $events = array_column($this->app->make(Questionnaires::class)->events($id), 'event');

    expect($fired)->toBeTrue()->and($how === 'replaced' ? $refused->error : $refused->extra['questionnaire_error'])->toBe($how === 'replaced' ? 'invalid' : 'outdated')
        ->and(array_intersect($events, ['accepting', 'accepted', 'applied', 'planned', 'rejected']))->toBe([])
        ->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and(($this->connection)($this->live)->config())->not->toHaveKey('mode');
})->with(['replaced', 'edited']);

it('lets a failed setting change go, so the answer can be reviewed again', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);

    expect(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => 'not-a-token']))->status)->toBe(409)
        ->and(array_column($this->app->make(Questionnaires::class)->events($id), 'event'))->toContain('accepting')->toContain('accept_failed')
        ->and(($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'Ask the tax adviser first']))->toBeArray()
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('rejected');
});

it('keeps hold of an answer whose setting changed although its own apply failed', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    $questionnaires = $this->app->make(Questionnaires::class);
    // An acceptance that stopped before its change landed; the change lands while another manager takes the answer over.
    DB::table(Questionnaires::EVENTS)->insert(['questionnaire_id' => DB::table(Questionnaires::TABLE)->value('id'), 'answer_id' => $done['answer'], 'event' => 'accepting',
        'revision' => 1, 'actor' => 'manager:9', 'created_at' => '2026-12-21 09:45:00']);
    $landed = false;
    DB::connection()->beforeStartingTransaction(function () use ($id, $done, $token, &$landed) {
        if (!$landed) {
            $landed = true;
            $this->app->make(SettingChanges::class)->apply([new SettingProposal(ConnectionSettingKind::key(($this->connection)($this->live)),
                ['mode' => 'invoices'] + ($this->connection)($this->live)->config())], $token, 'manager:9', "Advice {$id}#{$done['answer']}: Slow");
        }
    });
    $stale = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]));

    expect($landed)->toBeTrue()->and($stale->status)->toBe(409)
        ->and(array_column($questionnaires->events($id), 'event'))->not->toContain('accept_failed')
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('submitted');

    Carbon::setTestNow('2026-12-21 10:11:00');
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices']);

    expect($accepted['status'])->toBe('applied')->and($accepted['change'])->toBe((int) DB::table('afina_setting_changes')->max('id'))
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('confirmed');
});

it('records an acceptance whole or not at all when the advice note cannot be written', function (bool $applies) {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = $applies ? ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'] : null;
    $history = DB::table('afina_setting_changes')->count();
    $failed = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failed) {
        if (!$failed && str_contains($sql, 'afina_advice_notes') && str_starts_with(strtolower(ltrim($sql)), 'insert')) {
            $failed = true;

            throw new RuntimeException('The database went away.');
        }
    });

    try {
        ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]);
    } catch (RuntimeException $e) {
    }

    $events = fn () => array_column($this->app->make(Questionnaires::class)->events($id), 'event');
    expect($failed)->toBeTrue()->and($events())->not->toContain('accepted')->not->toContain('applied')
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('submitted');

    if ($applies) {
        // The setting changed already: the claim holds the answer for a while, then accepting it again records the decision.
        $message = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Again']))->getMessage();
        $hold = ($this->owner)()->preview(['id' => $id])['answers'][0]['hold'];
        expect($message)->toContain('accepting this answer now')->toContain('10:10 UTC')->toContain('change already made')
            ->and($hold)->toMatchArray(['active' => true, 'changed' => true])->and(Carbon::parse($hold['until'])->utc()->format('H:i'))->toBe('10:10');
        Carbon::setTestNow('2026-12-21 10:11:00');
        expect(($this->owner)()->preview(['id' => $id])['answers'][0]['hold'])->toMatchArray(['active' => false, 'changed' => true])
            ->and(($this->refused)(fn () => ($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'Changed my mind']))->getMessage())
            ->toContain('changed the setting already')->toContain('Undoing the setting is a separate setting change');
    }

    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices']);

    expect($accepted['status'])->toBe($applies ? 'applied' : 'accepted')
        ->and(DB::table('afina_setting_changes')->count())->toBe($history + ($applies ? 1 : 0))
        ->and($accepted['change'])->toBe($applies ? (int) DB::table('afina_setting_changes')->max('id') : null)
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('confirmed');
})->with(['advice only' => false, 'with the setting' => true]);

it('outdates an answer whose setting moved before review, with a record of it', function () {
    $id = ($this->shared)([AFINA_Q_MODE]);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    afinaDecide([new SettingProposal(ConnectionSettingKind::key($this->live), ['mode' => 'orders'] + ($this->connection)($this->live)->config())]);

    expect(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'ok']))->extra['questionnaire_error'])->toBe('outdated')
        ->and(DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->pluck('event')->all())->toBe(['answered', 'outdated'])
        ->and(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Still invoices.', 'value' => 'invoices']))
            ->extra['questionnaire_error'])->toBe('outdated');
});

it('outdates an answer to a setting question that was reworded or is no longer asked, while the value stayed', function (array $questions) {
    $id = ($this->shared)([AFINA_Q_MODE]);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $checks = $this->app->make(\Elcreator\aFina\Setup\SetupChecks::class);
    (new ReflectionProperty($checks, 'described'))->setValue($checks, [FakeConnector::ID => static fn () => new PackageSetup(mappings: [], syncs: [], questions: $questions)]);
    afinaSetupHealth()->run('console');

    expect(array_column(($this->owner)()->preview(['id' => $id])['answers'], 'status', 'id'))->toBe([$done['answer'] => 'outdated'])
        ->and(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'ok']))->extra['questionnaire_error'])->toBe('outdated')
        ->and(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Still invoices.', 'value' => 'invoices']))
            ->extra['questionnaire_error'])->toBe('outdated');
})->with([
    'reworded' => [[new OpenQuestion(AFINA_Q_MODE, 'Orders, invoices or both?', SetupRole::ACCOUNTANT)]],
    'no longer asked' => [[new OpenQuestion(AFINA_Q_GIFT, 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER)]],
]);

it('tells advice the owner entered from offline review apart from the accountant’s answer', function () {
    $id = ($this->shared)();
    ($this->owner)()->export(['id' => $id]);
    $offline = ($this->owner)()->recordOffline(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'respondent' => 'Jana Novakova', 'answered_on' => '2026-12-20',
        'explanation' => 'Tax when the card is used, letter of 20 December.', 'evidence' => 'Letter 2026/41']);

    expect(($this->refused)(fn () => ($this->owner)()->recordOffline(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'respondent' => 'Jana', 'answered_on' => '2027-01-01',
        'explanation' => 'x']))->error)->toBe('invalid');

    ($this->owner)()->accept(['answer' => $offline['answer'], 'reason' => 'Letter received']);
    $answer = ($this->owner)()->preview(['id' => $id])['answers'][0];
    $note = DB::table('afina_advice_notes')->where('subject', AFINA_Q_GIFT)->where('connection_id', $this->live->id())->orderByDesc('id')->first();

    expect($answer['source'])->toBe('owner')->and($answer['actor'])->toBe('manager:' . AFINA_Q_OWNER)->and($answer['status'])->toBe('accepted')
        ->and($note->state)->toBe('confirmed')->and($note->evidence)->toBe('Letter 2026/41')
        ->and(($this->accountant)()->open(['id' => $id])['answers'])->toBe([]);
});

it('records offline advice only on a revision that was shared', function () {
    $id = ($this->shared)([AFINA_Q_GIFT]);
    ($this->owner)()->edit(['id' => $id, 'subjects' => [AFINA_Q_GIFT, AFINA_Q_MODE], 'reason' => 'One more question']);
    $offline = fn () => ($this->owner)()->recordOffline(['id' => $id, 'revision' => 2, 'subject' => AFINA_Q_MODE, 'respondent' => 'Jana Novakova',
        'answered_on' => '2026-12-20', 'explanation' => 'Book the invoices.', 'value' => 'invoices']);

    expect(($this->refused)($offline)->error)->toBe('invalid')->and(DB::table(Questionnaires::ANSWERS)->count())->toBe(0);

    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2027-01-10']);

    expect($offline()['duplicate'])->toBeFalse()->and(DB::table(Questionnaires::ANSWERS)->count())->toBe(1);
});

it('plans a value for the date the owner chose and changes nothing before it', function () {
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE],
        'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'])['id'];
    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Invoices from the new year.', 'value' => 'invoices']);
    $before = ($this->connection)($this->live)->config();
    $preview = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview'];
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'From the new year', 'token' => $preview['token']]);

    expect($preview['effective']['date'])->toBe('2027-01-01')
        ->and($accepted['status'])->toBe('planned')->and(DB::table('afina_setting_changes')->where('id', $accepted['change'])->value('status'))->toBe('scheduled')
        ->and(($this->connection)($this->live)->config())->toBe($before)
        ->and(DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->orderByDesc('id')->value('fingerprint'))->toBeNull()
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('confirmed');
});

it('closes a request whose connection moved to another environment or business, and changes nothing', function (string $column, string $value) {
    $id = ($this->shared)([AFINA_Q_MODE]);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $before = DB::table('afina_connections')->where('id', $this->live->id())->value('config');
    DB::table('afina_connections')->where('id', $this->live->id())->update([$column => $value]);

    expect(($this->refused)(fn () => ($this->accountant)()->open(['id' => $id]))->status)->toBe(410)
        ->and(($this->refused)(fn () => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Orders.', 'value' => 'orders']))->status)
        ->toBe(410)
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('outdated')
        ->and(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'ok']))->extra['questionnaire_error'])->toBe('outdated')
        ->and(($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview'])->toBeNull()
        ->and(DB::table('afina_connections')->where('id', $this->live->id())->value('config'))->toBe($before);
})->with([['environment', 'staging'], ['account_key', 'initech']]);

/* ACC-24u: undoing, cancelling or flagging an accepted answer, the hold and closed requests. */

it('undoes an applied answer with a previewed revert, records it once and withdraws the advice', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);

    expect($plan)->toMatchArray(['mode' => 'revert', 'change' => $accepted['change'], 'status' => 'applied', 'blocked' => false, 'later' => null])
        ->and($plan['preview']['applicable'])->toBeTrue()->and($plan['notice'])->toContain('new version')
        ->and(($this->refused)(fn () => ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => '']))->error)->toBe('invalid');

    $undone = ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'The accountant meant orders']);
    $revert = DB::table('afina_setting_changes')->where('id', $undone['revert'])->first();
    $counts = fn () => [DB::table('afina_setting_changes')->count(), DB::table('afina_advice_notes')->count(), DB::table('afina_decision_evidence')->count(),
        DB::table(Questionnaires::EVENTS)->count()];
    $before = $counts();
    $again = ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'The accountant meant orders']);
    $withdrawal = DB::table('afina_decision_evidence')->where('source_id', (string) $done['answer'])->orderByDesc('id')->first();
    $activation = DB::table('afina_decision_evidence')->where('source_id', (string) $done['answer'])->where('kind', 'activation')->where('outcome', 'applied')->value('id');
    $answer = ($this->owner)()->preview(['id' => $id])['answers'][0];

    expect($undone)->toMatchArray(['status' => 'undone', 'mode' => 'revert', 'change' => $accepted['change'], 'duplicate' => false])
        ->and((int) $revert->reverts_id)->toBe($accepted['change'])->and($revert->status)->toBe('applied')->and($revert->reason)->toContain("Advice undo {$id}#")
        ->and(($this->connection)($this->live)->config())->not->toHaveKey('mode')
        ->and($again['duplicate'])->toBeTrue()->and($counts())->toBe($before)
        ->and($answer['status'])->toBe('undone')->and($answer['undone'])->toMatchArray(['mode' => 'revert', 'revert' => $undone['revert']])
        ->and($answer['review']['status'])->toBe('applied')
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('suggested')
        ->and([$withdrawal->kind, $withdrawal->outcome, (int) $withdrawal->prior_id, $withdrawal->relation, (int) $withdrawal->change_id])
        ->toBe(['activation', 'withdrawn', (int) $activation, 'withdraws', $undone['revert']])
        // Undone is final: no second preview, no new review.
        ->and(($this->refused)(fn () => ($this->owner)()->undoPreview(['answer' => $done['answer']]))->error)->toBe('invalid')
        ->and(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'again']))->error)->toBe('invalid');
});

it('undoes a planned answer by cancelling the plan, so nothing is applied on its date', function () {
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE],
        'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'])['id'];
    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Invoices from the new year.', 'value' => 'invoices']);
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'From the new year',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $history = DB::table('afina_setting_changes')->count();
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);

    expect($accepted['status'])->toBe('planned')->and($plan)->toMatchArray(['mode' => 'cancel', 'status' => 'scheduled', 'preview' => null])
        ->and($plan['notice'])->toContain('nothing is applied')
        ->and(($this->refused)(fn () => ($this->owner)()->undo(['answer' => $done['answer'], 'token' => 'other', 'reason' => 'Not yet']))->extra['questionnaire_error'])->toBe('stale');

    $undone = ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'We stay with orders']);
    Carbon::setTestNow('2027-01-02 10:00:00');
    $this->app->make(SettingChanges::class)->activateDue();

    expect($undone)->toMatchArray(['mode' => 'cancel', 'revert' => null])
        ->and(DB::table('afina_setting_changes')->where('id', $accepted['change'])->value('status'))->toBe('cancelled')
        ->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and(($this->connection)($this->live)->config())->not->toHaveKey('mode')
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('undone')
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('suggested');
});

it('only records the undo of a planned change that was cancelled in the settings history', function () {
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE],
        'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'])['id'];
    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Invoices from the new year.', 'value' => 'invoices']);
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'From the new year',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $this->app->make(SettingChanges::class)->cancel($accepted['change'], 'manager:5', 'Not this year');
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);

    expect($plan)->toMatchArray(['mode' => 'record', 'status' => 'cancelled'])
        ->and(($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'Cancelled already']))->toMatchArray(['mode' => 'cancel', 'duplicate' => false])
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('undone');
});

it('never overwrites a later edit of the setting: the undo is shown blocked and the edit is kept', function (array $edit) {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $later = afinaDecide([new SettingProposal(ConnectionSettingKind::key($this->live), $edit + ($this->connection)($this->live)->config())]);
    $config = ($this->connection)($this->live)->config();
    $history = DB::table('afina_setting_changes')->count();
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    $refused = ($this->refused)(fn () => ($this->owner)()->undo(['answer' => $done['answer'], 'token' => 'any', 'reason' => 'Take it back']));

    expect($plan)->toMatchArray(['mode' => 'revert', 'blocked' => true, 'token' => null, 'preview' => null])
        ->and($plan['later'])->toMatchArray(['change' => $later->id, 'actor' => 'manager:5'])->and($plan['notice'])->toContain("by change {$later->id}")->toContain('later value is kept')
        ->and($refused->status)->toBe(409)->and($refused->extra['questionnaire_error'])->toBe('edited_later')
        ->and(($this->connection)($this->live)->config())->toBe($config)
        ->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('applied');
})->with(['the same field' => [['mode' => 'orders']], 'another field of the connection' => [['base_url' => 'https://erp2.example.test']]]);

it('never overwrites an edit made past aFina after the acceptance', function (array $edit) {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $stored = json_decode((string) DB::table('afina_connections')->where('id', $this->live->id())->value('config'), true, 64, JSON_THROW_ON_ERROR);
    DB::table('afina_connections')->where('id', $this->live->id())->update(['config' => json_encode($edit + $stored)]);
    $history = DB::table('afina_setting_changes')->count();
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    $refused = ($this->refused)(fn () => ($this->owner)()->undo(['answer' => $done['answer'], 'token' => 'any', 'reason' => 'Take it back']));

    expect($plan)->toMatchArray(['blocked' => true, 'token' => null])->and($plan['later']['change'])->toBeNull()->and($plan['notice'])->toContain('outside aFina')
        ->and($refused->extra['questionnaire_error'])->toBe('edited_later')
        ->and(($this->connection)($this->live)->config())->toMatchArray($edit)
        ->and(DB::table('afina_setting_changes')->count())->toBe($history);
})->with(['the same field' => [['mode' => 'orders']], 'another field of the connection' => [['base_url' => 'https://erp2.example.test']]]);

it('reverts a planned answer once its plan was applied on its date', function () {
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE],
        'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'])['id'];
    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Invoices from the new year.', 'value' => 'invoices']);
    ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'From the new year',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    Carbon::setTestNow('2027-01-02 10:00:00');
    $this->app->make(SettingChanges::class)->activateDue();
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);

    expect(($this->connection)($this->live)->config()['mode'])->toBe('invoices')->and($plan)->toMatchArray(['mode' => 'revert', 'status' => 'applied', 'blocked' => false])
        ->and(($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'Back to orders'])['mode'])->toBe('revert')
        ->and(($this->connection)($this->live)->config())->not->toHaveKey('mode');
});

it('keeps the undo reason within the 500 characters the settings history stores', function (bool $planned) {
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE]]
        + ($planned ? ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'] : []))['id'];
    ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash'], 'expires_on' => '2026-12-30']);
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Fine',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    $undone = ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => str_repeat('Ž', 250)]);
    $stored = $planned ? DB::table('afina_setting_changes')->where('id', $accepted['change'])->value('closed_reason')
        : DB::table('afina_setting_changes')->where('id', $undone['revert'])->value('reason');

    expect($undone['mode'])->toBe($planned ? 'cancel' : 'revert')->and(mb_strlen((string) $stored))->toBeLessThanOrEqual(500)->and($stored)->toStartWith("Advice undo {$id}#");
})->with(['in force' => false, 'planned' => true]);

it('records one acceptance when two managers accept with the token at the same moment', function (int $at) {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    $history = DB::table('afina_setting_changes')->count();
    [$starts, $other] = [0, null];
    // 1: the other acceptance runs whole before this one claims the answer; 2: it comes while this one applies.
    DB::connection()->beforeStartingTransaction(function () use ($done, $token, $at, &$starts, &$other) {
        if (++$starts === $at) {
            try {
                $other = ($this->as)(2, [Permissions::VIEW, Permissions::MANAGE], 1)->accept(['answer' => $done['answer'], 'reason' => 'Same advice', 'token' => $token]);
            } catch (AdminFailure $e) {
                $other = $e;
            }
        }
    });

    try {
        $mine = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]);
    } catch (AdminFailure $e) {
        $mine = $e;
    }

    $reviews = DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->whereIn('event', ['accepted', 'applied', 'planned', 'rejected'])->count();

    expect([$mine instanceof AdminFailure, $other instanceof AdminFailure])->toBe($at === 1 ? [true, false] : [false, true])
        ->and(DB::table('afina_setting_changes')->count())->toBe($history + 1)->and($reviews)->toBe(1)
        ->and(DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->where('state', 'confirmed')->count())->toBe(1);
})->with(['before the claim' => 1, 'while applying' => 2]);

it('finishes an undo that stopped after the setting was reverted, without a second change', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    $failed = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failed) {
        if (!$failed && str_contains($sql, 'afina_advice_notes') && str_starts_with(strtolower(ltrim($sql)), 'insert')) {
            $failed = true;

            throw new RuntimeException('The database went away.');
        }
    });

    try {
        ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'The accountant meant orders']);
    } catch (RuntimeException) {
    }

    $history = DB::table('afina_setting_changes')->count();

    expect($failed)->toBeTrue()->and(($this->connection)($this->live)->config())->not->toHaveKey('mode')
        ->and(($this->owner)()->preview(['id' => $id])['answers'][0]['status'])->toBe('applied')
        ->and(($this->owner)()->undoPreview(['answer' => $done['answer']])['mode'])->toBe('record')
        ->and(($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'The accountant meant orders']))->toMatchArray(['mode' => 'revert', 'duplicate' => false])
        ->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and(DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->where('event', 'undone')->count())->toBe(1)
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('suggested');
});

it('refuses to undo an answer whose acceptance changed no setting or is not finished', function () {
    $id = ($this->shared)();
    $advice = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'explanation' => 'Tax when the card is used.']);
    $open = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    ($this->owner)()->accept(['answer' => $advice['answer'], 'reason' => 'Fine']);

    expect(($this->refused)(fn () => ($this->owner)()->undoPreview(['answer' => $advice['answer']]))->getMessage())->toContain('changed no setting')
        ->and(($this->refused)(fn () => ($this->owner)()->undo(['answer' => $advice['answer'], 'token' => 'x', 'reason' => 'No']))->getMessage())->toContain('changed no setting')
        ->and(($this->refused)(fn () => ($this->owner)()->undoPreview(['answer' => $open['answer']]))->error)->toBe('invalid');
});

it('records a disagreement that changes no setting and is no reversal', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $open = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'explanation' => 'Tax when the card is used.']);
    ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    $history = DB::table('afina_setting_changes')->count();
    $flag = ($this->owner)()->disagree(['answer' => $done['answer'], 'reason' => 'I think orders fit us better']);
    $row = DB::table('afina_decision_evidence')->where('source_id', (string) $done['answer'])->where('outcome', 'disagreed')->first();
    $answer = array_column(($this->owner)()->preview(['id' => $id])['answers'], null, 'id')[$done['answer']];

    expect($flag)->toMatchArray(['status' => 'disagreed', 'duplicate' => false])->and($flag['notice'])->toContain('not a reversal')->toContain('no setting changed')
        ->and(($this->owner)()->disagree(['answer' => $done['answer'], 'reason' => 'Again'])['duplicate'])->toBeTrue()
        ->and(($this->connection)($this->live)->config()['mode'])->toBe('invoices')->and(DB::table('afina_setting_changes')->count())->toBe($history)
        ->and($answer['status'])->toBe('applied')->and($answer['disagreed'])->toBeTrue()
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('confirmed')
        ->and($row->kind)->toBe('owner_decision')->and($row->prior_id)->toBeNull()->and($row->relation)->toBeNull()
        ->and(($this->refused)(fn () => ($this->owner)()->disagree(['answer' => $open['answer'], 'reason' => 'No']))->error)->toBe('invalid')
        // A flag does not stand in the way of an undo.
        ->and(($this->owner)()->undoPreview(['answer' => $done['answer']])['mode'])->toBe('revert');
});

it('holds an answer for exactly ten minutes after an acceptance that stopped before applying, then accepts it once', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    $history = DB::table('afina_setting_changes')->count();
    // A crash right after the claim: no change was made.
    DB::table(Questionnaires::EVENTS)->insert(['questionnaire_id' => DB::table(Questionnaires::TABLE)->value('id'), 'answer_id' => $done['answer'], 'event' => 'accepting',
        'revision' => 1, 'actor' => 'manager:9', 'created_at' => '2026-12-21 09:50:01']);
    $held = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]));
    $rejected = ($this->refused)(fn () => ($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'No']));

    expect($held->getMessage())->toContain('10:00 UTC')->toContain('has not changed yet')->toContain('starts anew')
        ->and($held->extra['retry_at'])->toBe('2026-12-21T10:00:01+00:00')->and($rejected->extra['retry_at'])->toBe('2026-12-21T10:00:01+00:00');

    Carbon::setTestNow('2026-12-21 10:00:01');
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]);

    expect($accepted['status'])->toBe('applied')->and(DB::table('afina_setting_changes')->count())->toBe($history + 1)
        ->and(($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Again', 'token' => $token]))->getMessage())->toContain('reviewed already')
        ->and(DB::table('afina_setting_changes')->count())->toBe($history + 1);
});

it('recovers an acceptance that stopped after applying once, without a second change or advice record', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    $failed = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failed) {
        if (!$failed && str_contains($sql, 'afina_advice_notes') && str_starts_with(strtolower(ltrim($sql)), 'insert')) {
            $failed = true;

            throw new RuntimeException('The database went away.');
        }
    });

    try {
        ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices', 'token' => $token]);
    } catch (RuntimeException) {
    }

    $reject = ($this->refused)(fn () => ($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'No']));
    Carbon::setTestNow('2026-12-21 10:10:01');
    $counts = fn () => [DB::table('afina_setting_changes')->count(), DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->count()];
    $first = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Finish it']);
    $after = $counts();
    $second = ($this->refused)(fn () => ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Finish it', 'token' => $token]));

    expect($reject->getMessage())->toContain('has changed already')->toContain('applies nothing new')
        ->and($first['status'])->toBe('applied')->and($second->getMessage())->toContain('reviewed already')->and($counts())->toBe($after)
        ->and(DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->whereIn('event', ['applied', 'accepted'])->count())->toBe(1);
});

it('shows and undoes a change that a worker made after its hold ran out and the answer was turned down', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $token = ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token'];
    // The worker claimed the answer at 09:45 and is still applying at 10:00.
    DB::table(Questionnaires::EVENTS)->insert(['questionnaire_id' => DB::table(Questionnaires::TABLE)->value('id'), 'answer_id' => $done['answer'], 'event' => 'accepting',
        'revision' => 1, 'actor' => 'manager:9', 'created_at' => '2026-12-21 09:45:00']);
    ($this->owner)()->reject(['answer' => $done['answer'], 'reason' => 'Ask the tax adviser first']);
    $late = $this->app->make(SettingChanges::class)->apply([new SettingProposal(ConnectionSettingKind::key(($this->connection)($this->live)),
        ['mode' => 'invoices'] + ($this->connection)($this->live)->config())], $token, 'manager:9', "Advice {$id}#{$done['answer']}: Slow");
    $answer = ($this->owner)()->preview(['id' => $id])['answers'][0];

    expect($answer['status'])->toBe('rejected')->and($answer['late_change'])->toBe($late->id);

    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    $undone = ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'It was turned down']);

    expect($plan)->toMatchArray(['mode' => 'revert', 'change' => $late->id])->and($undone['mode'])->toBe('revert')
        ->and(($this->connection)($this->live)->config())->not->toHaveKey('mode')
        ->and(DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->where('event', 'undone')->value('data'))->toContain('"advice":"kept"');
});

it('keeps a later advice statement of the same day when an acceptance is undone', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    Carbon::setTestNow('2026-12-21 10:05:00');
    $this->app->make(AdviceNotes::class)->record(AFINA_Q_MODE, $this->live->id(), AdviceNotes::ADVISED, 'owner', '2026-12-21', 'Petr Novak', 'Later advice, same day.');
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'Changed my mind']);
    $last = DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->orderByDesc('id')->first();

    expect($last->state)->toBe('owner_reported')->and($last->note)->toBe('Later advice, same day.')
        ->and(DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->where('event', 'undone')->value('data'))->toContain('"advice":"kept"');
});

it('stops waiting when overlapping requests to different accountants close in the order they were opened', function (bool $newestFirst) {
    $first = ($this->shared)([AFINA_Q_GIFT]);
    Carbon::setTestNow('2026-12-21 10:01:00');
    $draft = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_OTHER, 'recipient' => 'Petr Novak', 'subjects' => [AFINA_Q_GIFT]])['id'];
    ($this->owner)()->share(['id' => $draft, 'hash' => ($this->owner)()->preview(['id' => $draft])['hash'], 'expires_on' => '2027-01-10']);

    foreach ($newestFirst ? [$draft, $first] : [$first, $draft] as $request) {
        expect(($this->board)($this->live->id())[AFINA_Q_GIFT])->toBe('awaiting_response');
        ($this->owner)()->revoke(['id' => $request, 'reason' => 'Not needed']);
    }

    expect(($this->board)($this->live->id())[AFINA_Q_GIFT])->toBe('suggested');
})->with([true, false]);

it('withdraws on undo the advice of an acceptance recorded before review events named their advice record', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    // Earlier review events kept only the change.
    DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->where('event', 'applied')->update(['data' => json_encode(['change' => $accepted['change']])]);
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'Changed my mind']);

    expect(DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->orderByDesc('id')->value('state'))->toBe('withdrawn')
        ->and(($this->board)($this->live->id())[AFINA_Q_MODE])->toBe('suggested');
});

it('keeps a later statement on undo of an acceptance recorded before review events named their advice record', function () {
    $id = ($this->shared)();
    $done = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    $accepted = ($this->owner)()->accept(['answer' => $done['answer'], 'reason' => 'Our accountant books invoices',
        'token' => ($this->owner)()->previewAnswer(['answer' => $done['answer']])['preview']['token']]);
    DB::table(Questionnaires::EVENTS)->where('answer_id', $done['answer'])->where('event', 'applied')->update(['data' => json_encode(['change' => $accepted['change']])]);
    Carbon::setTestNow('2026-12-21 10:05:00');
    $this->app->make(AdviceNotes::class)->record(AFINA_Q_MODE, $this->live->id(), AdviceNotes::ADVISED, 'owner', '2026-12-21', 'Petr Novak', 'Later advice, same day.');
    $plan = ($this->owner)()->undoPreview(['answer' => $done['answer']]);
    ($this->owner)()->undo(['answer' => $done['answer'], 'token' => $plan['token'], 'reason' => 'Changed my mind']);

    expect(DB::table('afina_advice_notes')->where('subject', AFINA_Q_MODE)->orderByDesc('id')->value('note'))->toBe('Later advice, same day.');
});

it('lets unanswered questions of a revoked request stop waiting for the accountant', function () {
    $id = ($this->shared)();
    ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices']);
    ($this->owner)()->revoke(['id' => $id, 'reason' => 'Asked the wrong person']);

    expect(($this->board)($this->live->id()))->toBe([AFINA_Q_MODE => 'awaiting_response', AFINA_Q_GIFT => 'suggested'])
        ->and(DB::table('afina_advice_notes')->where('subject', AFINA_Q_GIFT)->orderByDesc('id')->value('note'))->toContain('revoked');
});

it('keeps a question waiting while another open request asks it', function () {
    $first = ($this->shared)([AFINA_Q_GIFT]);
    ($this->shared)([AFINA_Q_GIFT]);
    ($this->owner)()->revoke(['id' => $first, 'reason' => 'Sent twice']);

    expect(($this->board)($this->live->id())[AFINA_Q_GIFT])->toBe('awaiting_response');
});

it('closes the unanswered questions of an expired request once, from the periodic run', function () {
    $id = ($this->shared)([AFINA_Q_MODE, AFINA_Q_GIFT], null, '2026-12-25');
    $questionnaires = $this->app->make(Questionnaires::class);

    expect($questionnaires->closeExpired())->toBe(0);

    Carbon::setTestNow('2026-12-26 00:00:00');

    expect($questionnaires->closeExpired())->toBe(1)->and($questionnaires->closeExpired())->toBe(0)
        ->and(($this->board)($this->live->id()))->toBe([AFINA_Q_MODE => 'suggested', AFINA_Q_GIFT => 'suggested'])
        ->and(array_count_values(array_column($questionnaires->events($id), 'event'))['expired'])->toBe(1);
});

it('closes expired requests in the scheduled settings run', function () {
    $id = ($this->shared)([AFINA_Q_GIFT], null, '2026-12-25');
    Carbon::setTestNow('2026-12-26 00:00:00');
    [$code] = afinaRunCommand(new \Elcreator\aFina\Console\SettingsActivateCommand(), [], afinaSettings(), afinaSettingHistory());

    expect($code)->toBe(0)->and(array_column($this->app->make(Questionnaires::class)->events($id), 'event'))->toContain('expired')
        ->and(($this->board)($this->live->id())[AFINA_Q_GIFT])->toBe('suggested');
});

it('keeps waiting a question the manager recorded separately after the request, when the request closes', function () {
    $id = ($this->shared)([AFINA_Q_GIFT]);
    Carbon::setTestNow('2026-12-21 10:05:00');
    $this->app->make(AdviceNotes::class)->record(AFINA_Q_GIFT, $this->live->id(), AdviceNotes::ASKED, 'owner', adviser: 'Jana Novakova', note: 'Asked again by phone.');
    ($this->owner)()->revoke(['id' => $id, 'reason' => 'Not needed']);

    expect(($this->board)($this->live->id())[AFINA_Q_GIFT])->toBe('awaiting_response')
        ->and(DB::table('afina_advice_notes')->where('subject', AFINA_Q_GIFT)->orderByDesc('id')->value('note'))->toBe('Asked again by phone.');
});

/* ACC-24b: who may review, the default last day and the list of requests. */

it('refuses a review by whoever gave the answer, also through another channel, and leaves it for another person', function () {
    $id = ($this->shared)();
    $both = fn (string $channel): QuestionnaireAdmin => (function () use ($channel) {
        afinaMcpAs(AFINA_Q_ACCOUNTANT, [Permissions::VIEW, Permissions::MANAGE, Permissions::ADVICE_ANSWER]);

        return new QuestionnaireAdmin($this->app, new Access(AFINA_Q_ACCOUNTANT, $channel));
    })();
    $answer = $both(Access::MANAGER)->answer(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_MODE, 'explanation' => 'Book the invoices.', 'value' => 'invoices'])['answer'];
    // Advice this account enters about itself is no way around it.
    $offline = $both(Access::MANAGER)->recordOffline(['id' => $id, 'revision' => 1, 'subject' => AFINA_Q_GIFT, 'respondent' => 'Jana Novakova', 'answered_on' => '2026-12-20',
        'explanation' => 'Tax when the card is used.'])['answer'];
    $token = ($this->owner)()->previewAnswer(['answer' => $answer])['preview']['token'];
    $config = ($this->connection)($this->live)->config();
    $events = DB::table(Questionnaires::EVENTS)->count();

    foreach ([Access::MANAGER, Access::MCP] as $channel) {
        foreach ([fn () => $both($channel)->accept(['answer' => $answer, 'reason' => 'ok', 'token' => $token]), fn () => $both($channel)->accept(['answer' => $answer, 'reason' => 'ok']),
            fn () => $both($channel)->reject(['answer' => $answer, 'reason' => 'no']), fn () => $both($channel)->accept(['answer' => $offline, 'reason' => 'ok'])] as $review) {
            $refused = ($this->refused)($review);
            expect($refused->status)->toBe(409)->and($refused->extra['questionnaire_error'])->toBe('own_answer');
        }
    }

    expect(DB::table(Questionnaires::EVENTS)->count())->toBe($events)->and(($this->connection)($this->live)->config())->toBe($config)
        ->and(($this->owner)()->accept(['answer' => $answer, 'reason' => 'Checked', 'token' => $token])['status'])->toBe('applied')
        ->and(($this->owner)()->accept(['answer' => $offline, 'reason' => 'Checked'])['status'])->toBe('accepted');
});

it('shares for 30 days when no last day is given and for 90 days at most', function () {
    $draft = fn (): string => ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [AFINA_Q_MODE]])['id'];
    $share = fn (string $id, array $day) => ($this->owner)()->share(['id' => $id, 'hash' => ($this->owner)()->preview(['id' => $id])['hash']] + $day);
    $last = fn (string $id): string => substr(($this->owner)()->preview(['id' => $id])['expires_at'], 0, 10);
    [$none, $max, $over] = [$draft(), $draft(), $draft()];
    $share($none, []);
    $share($max, ['expires_on' => '2027-03-21']);

    expect($last($none))->toBe('2027-01-20')->and($last($max))->toBe('2027-03-21')
        ->and(($this->refused)(fn () => $share($over, ['expires_on' => '2027-03-22']))->error)->toBe('invalid');
});

it('lists the requests with the answers received and those that wait, and no names for a viewer', function () {
    $id = ($this->shared)();
    $other = ($this->shared)([AFINA_Q_MODE], $this->other);
    $say = fn (string $subject, string $text) => ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => $subject, 'explanation' => $text])['answer'];
    $say(AFINA_Q_MODE, 'Orders.');
    $say(AFINA_Q_MODE, 'Invoices after all.');
    $gift = $say(AFINA_Q_GIFT, 'Not sure.');
    ($this->owner)()->reject(['answer' => $gift, 'reason' => 'No answer']);
    $all = ($this->owner)()->list([]);
    $mine = ($this->owner)()->list(['connection' => $this->live->id()])['requests'];
    $viewer = ($this->as)(AFINA_Q_OTHER, [Permissions::VIEW]);

    expect(array_column($all['requests'], 'id'))->toBe([$other, $id])->and($all['requests'][0]['answers'])->toBe(['received' => 0, 'waiting' => 0])
        ->and($mine)->toHaveCount(1)->and($mine[0]['answers'])->toBe(['received' => 3, 'waiting' => 1])->and($mine[0]['recipient'])->toBe('Jana Novakova')
        ->and([$all['today'], $all['default_day'], $all['last_day']])->toBe(['2026-12-21', '2027-01-20', '2027-03-21'])
        ->and(json_encode([$viewer->list([]), $viewer->show(['id' => $id])]))->not->toContain('Jana')->not->toContain('Invoices after all')->not->toContain('manager:')->not->toContain('"current"')
        ->and(($this->refused)(fn () => ($this->accountant)()->list([]))->error)->toBe('forbidden')
        ->and(($this->refused)(fn () => ($this->accountant)()->show(['id' => $id]))->error)->toBe('forbidden');
});

it('shares a checkbox draft that an earlier version stored with its choices keyed by their shown names', function () {
    $subject = 'connection:fakeerp.verify_tls';
    $this->app->make(SettingHelps::class)->add($subject, ['question' => 'Check the certificate?', 'choices' => ['1' => 'It is checked', '0' => 'It is not checked']]);
    $this->questions = [new OpenQuestion($subject, 'Check the certificate?', SetupRole::ACCOUNTANT)];
    afinaSetupHealth()->run('console');
    $id = ($this->owner)()->draft(['connection' => $this->live->id(), 'recipient_user_id' => AFINA_Q_ACCOUNTANT, 'recipient' => 'Jana Novakova', 'subjects' => [$subject]])['id'];
    // The row as 0.1.82 to 0.1.85 stored it, hashes included.
    $items = json_decode((string) DB::table(Questionnaires::TABLE)->where('public_id', $id)->value('items'), true);
    $items[0]['choices'] = ['Checked' => 'It is checked', 'Not checked' => 'It is not checked'];
    unset($items[0]['hash']);
    $items[0]['hash'] = hash('sha256', json_encode($items[0], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    DB::table(Questionnaires::TABLE)->where('public_id', $id)->update(['items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        'items_hash' => hash('sha256', json_encode([[$items[0]['hash']], null, null], JSON_THROW_ON_ERROR))]);

    $stored = DB::table(Questionnaires::TABLE)->where('public_id', $id)->value('items');
    $seen = ($this->owner)()->preview(['id' => $id]);

    // The preview shows what sharing stores, and stores nothing itself.
    expect($seen['questions'][0]['choices'])->toBe([1 => 'Checked: It is checked', 0 => 'Not checked: It is not checked'])
        ->and(($this->owner)()->show(['id' => $id])['questions'])->toBe($seen['questions'])
        ->and(DB::table(Questionnaires::TABLE)->where('public_id', $id)->value('items'))->toBe($stored);

    ($this->owner)()->share(['id' => $id, 'hash' => $seen['hash']]);

    expect(($this->accountant)()->open(['id' => $id])['questions'])->toBe($seen['questions']);

    // A request shared by an earlier version still reads as its accountant got it.
    $shared = DB::table(Questionnaires::TABLE)->where('public_id', $id)->value('items');
    DB::table(Questionnaires::TABLE)->where('public_id', $id)->update(['items' => $stored]);
    expect(($this->owner)()->preview(['id' => $id])['questions'][0]['choices'])->toBe(['Checked' => 'It is checked', 'Not checked' => 'It is not checked']);
    DB::table(Questionnaires::TABLE)->where('public_id', $id)->update(['items' => $shared]);

    $answer = ($this->accountant)()->answer(['id' => $id, 'revision' => 1, 'subject' => $subject, 'explanation' => 'Check it.', 'value' => '1'])['answer'];
    $token = ($this->owner)()->previewAnswer(['answer' => $answer])['preview']['token'];

    expect(($this->owner)()->accept(['answer' => $answer, 'reason' => 'Checked', 'token' => $token])['status'])->toBe('applied');
});
