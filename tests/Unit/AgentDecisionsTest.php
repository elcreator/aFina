<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Mcp\Tools\ReviewActTool;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Periods\AccountingDate;
use Elcreator\aFina\Periods\AccountingDates;
use Elcreator\aFina\Periods\AgentDecisions;
use Elcreator\aFina\Periods\Ledger;
use Elcreator\aFina\Periods\Period;
use Elcreator\aFina\Periods\PeriodQueries;
use Elcreator\aFina\Periods\PeriodRegistry;
use Elcreator\aFina\Periods\PeriodReviews;
use Elcreator\aFina\Periods\PostingPlan;
use Elcreator\aFina\Periods\PostingRecord;
use Elcreator\aFina\Review\ReviewDecision;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    afinaDecisionsWith($this, new PeriodQueries());
    $this->ledger = new Ledger('zoho', 'live', 'org-1', connectionId: 'c1');
    $this->plan = new PostingPlan(ledger: $this->ledger, eventKey: 'credit_note:refund:17', purpose: 'credit_note',
        dates: new AccountingDates(posting: new AccountingDate('2026-12-31', 'Europe/Bratislava', 'zoho_credit_note')), adjustable: true,
        orders: [Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '42'])]);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaDecisionsWith(object $test, PeriodQueries $queries): void
{
    $test->queries = $queries;
    $test->periods = new PeriodRegistry($queries);
    $test->reviews = new PeriodReviews($test->periods, $queries, afinaDocQueries());
    $test->decisions = new AgentDecisions($test->periods, $queries);
}

function afinaBooks(object $test, ?string $lockedThrough): void
{
    $test->periods->report($test->ledger, Period::lockedThrough($lockedThrough), 'Europe/Bratislava', 'zoho_transaction_lock');
}

/** A posting in the locked December, decided by the actor. */
function afinaDecided(object $test, string $action, string $actor = 'mcp:5'): PostingRecord
{
    afinaBooks($test, '2026-12-31');
    $posting = $test->periods->plan($test->plan);
    afinaDecideOpen($test, $action, $actor);

    return $test->queries->find($posting->id);
}

function afinaDecideOpen(object $test, string $action, string $actor = 'mcp:5'): void
{
    $test->reviews->resolveWithInputs($test->reviews->open(1)[0]->id, $action, $actor, 'the owner said so', match ($action) {
        PeriodReviews::POST_ADJUSTMENT => ['date' => '2027-01-20', 'evidence' => 'mail of 2027-01-19'],
        PeriodReviews::POST_ORIGINAL => ['evidence' => 'mail of 2027-01-19'],
        default => ['reference' => 'JE-7'],
    });
}

/** @return list<string> */
function afinaOpenCodes(object $test): array
{
    return array_map(static fn ($item) => $item->code, $test->reviews->open(1));
}

/** @return list<string> */
function afinaOffered(object $test): array
{
    return array_map(static fn ($action) => $action->key, $test->decisions->open(1)[0]->actions);
}

/** @return list<string> */
function afinaDecisionEvents(object $test, PostingRecord $posting): array
{
    return array_column($test->queries->history($posting->id), 'event');
}

it('holds an adjustment an agent decided, and sends it once the hold is over', function () {
    $held = afinaDecided($this, PeriodReviews::POST_ADJUSTMENT);
    $item = $this->decisions->open(1)[0];

    expect($held->waiting())->toBeTrue()->and($held->reviewCode)->toBe(PeriodRegistry::HELD)->and($held->heldUntil)->toBe('2027-01-21T10:00:00.000Z')
        ->and(afinaOpenCodes($this))->toBe([])->and($this->decisions->openCount())->toBe(1)
        ->and([$item->code, $item->subject, $item->details['agent'], $item->details['reason'], $item->details['evidence'], $item->details['adjustment_date']])
        ->toBe([AgentDecisions::ADJUSTMENT, 'order:42', 'mcp:5', 'the owner said so', 'mail of 2027-01-19', '2027-01-20'])
        ->and($item->createdAt->format('Y-m-d H:i'))->toBe('2027-01-20 10:00')->and($item->details)->toHaveKey('held_until');
    $decision = DB::table(PeriodQueries::DECISIONS)->first();
    $log = DB::table(PeriodQueries::LOG)->orderByDesc('id')->first();
    expect([(int) $decision->decided_ts, $decision->day_zone_from, $item->details['zone']])->toBe([Carbon::now()->getTimestamp(), 'recorded', $decision->day_zone])
        ->and([(int) $log->created_ts, $log->day_zone_from])->toBe([Carbon::now()->getTimestamp(), 'recorded']);

    // A connector written before the hold parks with the code it gets.
    expect(fn () => DeliveryOutcome::park($held->reviewCode, 'waits', []))->not->toThrow(Throwable::class);

    Carbon::setTestNow('2027-01-21 09:59:59');
    afinaBooks($this, '2026-12-31');
    expect($this->periods->begin($this->periods->plan($this->plan)->id)->waiting())->toBeTrue();

    Carbon::setTestNow('2027-01-21 10:00:00');
    $sent = $this->periods->begin($held->id);
    expect($sent->sending())->toBeTrue()->and($sent->postingDate->date)->toBe('2027-01-20')->and($sent->heldUntil)->toBeNull();
});

it('releases a held adjustment when a person confirms it, and wakes its delivery', function () {
    $held = afinaDecided($this, PeriodReviews::POST_ADJUSTMENT);
    $signals = DB::table('afina_wake_signals')->max('seq');
    $id = $this->decisions->open(1)[0]->id;
    $this->decisions->resolveWith($id, AgentDecisions::CONFIRM, 'manager:7', 'right');
    $history = afinaDecisionEvents($this, $held);

    expect($this->queries->find($held->id)->ready())->toBeTrue()->and($this->decisions->open(1))->toBe([])
        ->and(DB::table('afina_wake_signals')->max('seq'))->toBeGreaterThan($signals)
        ->and($history)->toBe(['planned', 'decided', 'confirmed']);

    $this->decisions->resolveWith($id, AgentDecisions::CONFIRM, 'manager:7', 'again');
    expect(fn () => $this->decisions->resolveWith($id, AgentDecisions::UNDO, 'manager:7', 'too late'))->toThrow(ReviewException::class, 'already confirmed')
        ->and(afinaDecisionEvents($this, $held))->toBe($history)->and($this->periods->begin($held->id)->sending())->toBeTrue();
});

it('undoes a decision that made no entry: the posting waits and its review opens again', function (string $action) {
    $posting = afinaDecided($this, $action);
    $id = $this->decisions->open(1)[0]->id;
    expect(afinaOffered($this))->toBe([AgentDecisions::CONFIRM, AgentDecisions::UNDO]);

    $notice = $this->decisions->resolveWithNotice(new ReviewDecision($id, AgentDecisions::UNDO, 'manager:7', 'wrong'));
    $this->decisions->resolveWith($id, AgentDecisions::UNDO, 'manager:7', 'again');
    $now = $this->queries->find($posting->id);
    $history = $this->queries->history($posting->id);

    expect($notice)->not->toBeNull()->and($now->waiting())->toBeTrue()->and($now->reviewCode)->toBe(PeriodRegistry::LOCKED)
        ->and([$now->route, $now->reference, $now->actor, $now->evidence, $now->heldUntil, $now->agentDecision])->toBe([null, null, null, null, null, null])
        ->and($now->postingDate->date)->toBe('2026-12-31')->and(afinaOpenCodes($this))->toBe([PeriodRegistry::LOCKED])->and($this->decisions->openCount())->toBe(0)
        ->and(array_column($history, 'event'))->toBe(['planned', 'decided', 'undone'])->and(array_column($history, 'actor'))->toBe([null, 'mcp:5', 'manager:7'])
        ->and($this->periods->begin($posting->id)->sending())->toBeFalse();
})->with([PeriodReviews::POST_ADJUSTMENT, PeriodReviews::LINK_EXTERNAL]);

it('never sends an undone posting before somebody decides, also when the period has opened', function () {
    $posting = afinaDecided($this, PeriodReviews::LINK_EXTERNAL);
    afinaBooks($this, null);
    $this->decisions->resolveWith($this->decisions->open(1)[0]->id, AgentDecisions::UNDO, 'manager:7', 'another entry');
    afinaBooks($this, null);

    expect($this->periods->begin($posting->id)->waiting())->toBeTrue()->and(afinaOpenCodes($this))->toBe([PeriodRegistry::UNDONE]);

    afinaDecideOpen($this, PeriodReviews::POST_ORIGINAL, 'manager:7');
    expect($this->periods->begin($posting->id)->sending())->toBeTrue();
});

it('brings a refusal back when the decision that followed it is undone', function () {
    afinaBooks($this, null);
    $sent = $this->periods->begin($this->periods->plan($this->plan)->id);
    $this->periods->rejected($sent->id, $sent->key, 'transaction_locked');
    afinaDecideOpen($this, PeriodReviews::POST_ADJUSTMENT);
    $this->decisions->resolveWith($this->decisions->open(1)[0]->id, AgentDecisions::UNDO, 'manager:7', 'wrong');

    expect(afinaOpenCodes($this))->toBe([PeriodRegistry::REFUSED])->and($this->periods->begin($sent->id)->waiting())->toBeTrue();
});

it('does not undo what is on its way or posted, and lets it be confirmed', function () {
    afinaDecisionsWith($this, PeriodQueries::fromSettings(['agent_adjustment_hold_hours' => 0]));
    $posting = afinaDecided($this, PeriodReviews::POST_ADJUSTMENT);
    expect($posting->ready())->toBeTrue()->and($posting->heldUntil)->toBeNull();

    $sent = $this->periods->begin($posting->id);
    $id = $this->decisions->open(1)[0]->id;
    $undo = fn () => $this->decisions->resolveWith($id, AgentDecisions::UNDO, 'manager:7', 'wrong');
    expect(afinaOffered($this))->toBe([AgentDecisions::CONFIRM])->and($undo)->toThrow(ReviewException::class, 'counter-entry')
        ->and($this->queries->find($posting->id)->sending())->toBeTrue();

    $this->periods->posted($sent->id, $sent->key, 'CN-9');
    expect(afinaOffered($this))->toBe([AgentDecisions::CONFIRM])->and($undo)->toThrow(ReviewException::class, 'CN-9')
        ->and($this->decisions->open(1)[0]->details['posted_entry'])->toBe('CN-9');

    $this->decisions->resolveWith($id, AgentDecisions::CONFIRM, 'manager:7', 'fine');
    expect($this->decisions->openCount())->toBe(0)->and($this->queries->find($posting->id)->status)->toBe(PostingRecord::POSTED);
});

it('undoes an attempt that is proven to have made no entry, and lists it again when the entry turns up', function () {
    afinaDecisionsWith($this, new PeriodQueries(holdHours: 0));
    $sent = $this->periods->begin(afinaDecided($this, PeriodReviews::POST_ADJUSTMENT)->id);
    $this->periods->notPosted($sent->id, $sent->key, 'timeout, not found');
    $this->decisions->resolveWith($this->decisions->open(1)[0]->id, AgentDecisions::UNDO, 'manager:7', 'wrong');
    expect($this->decisions->openCount())->toBe(0);

    $this->periods->posted($sent->id, $sent->key, 'CN-9');
    expect(afinaOffered($this))->toBe([AgentDecisions::CONFIRM])->and($this->decisions->open(1)[0]->details['posted_entry'])->toBe('CN-9')
        ->and(afinaOpenCodes($this))->toBe([])->and(afinaDecisionEvents($this, $sent))->toBe(['planned', 'decided', 'sending', 'not_posted', 'undone', 'posted']);
});

it('keeps a decision that is not in effect any more until a person has seen it', function () {
    afinaDecisionsWith($this, new PeriodQueries(holdHours: 0));
    $sent = $this->periods->begin(afinaDecided($this, PeriodReviews::POST_ADJUSTMENT)->id);
    $this->periods->rejected($sent->id, $sent->key, 'transaction_locked');
    $id = $this->decisions->open(1)[0]->id;

    expect(afinaOffered($this))->toBe([AgentDecisions::CONFIRM])
        ->and(fn () => $this->decisions->resolveWith($id, AgentDecisions::UNDO, 'manager:7', 'x'))->toThrow(ReviewException::class, 'not in effect');

    afinaDecideOpen($this, PeriodReviews::LINK_EXTERNAL, 'manager:7');
    $this->decisions->resolveWith($id, AgentDecisions::CONFIRM, 'manager:7', 'seen');
    expect($this->queries->find($sent->id)->status)->toBe(PostingRecord::EXTERNAL)->and($this->decisions->openCount())->toBe(0);
});

it('asks again when the chosen day is locked during the hold', function () {
    $posting = afinaDecided($this, PeriodReviews::POST_ADJUSTMENT);
    afinaBooks($this, '2027-01-31');
    expect(afinaOpenCodes($this))->toBe([PeriodRegistry::LOCKED])->and(afinaOffered($this))->toBe([AgentDecisions::CONFIRM, AgentDecisions::UNDO]);

    $this->decisions->resolveWith($this->decisions->open(1)[0]->id, AgentDecisions::UNDO, 'manager:7', 'wrong');
    expect($this->reviews->open(1)[0]->details['posting_date'])->toBe('2026-12-31')->and($this->queries->find($posting->id)->waiting())->toBeTrue();
});

it('neither lists nor holds what a person decided', function () {
    expect(afinaDecided($this, PeriodReviews::POST_ADJUSTMENT, 'manager:7')->ready())->toBeTrue()->and($this->decisions->openCount())->toBe(0);
});

it('takes the hold from the setting and keeps the default for a value it cannot read', function (mixed $value, ?string $until) {
    expect(PeriodQueries::fromSettings($value === 'none' ? [] : ['agent_adjustment_hold_hours' => $value])->holdUntil())->toBe($until);
})->with([
    'left out' => ['none', '2027-01-21T10:00:00.000Z'],
    'two hours' => ['2', '2027-01-20T12:00:00.000Z'],
    'off' => [0, null],
    'negative' => [-1, '2027-01-21T10:00:00.000Z'],
    'text' => ['a day', '2027-01-21T10:00:00.000Z'],
    'too long' => [100000, '2027-02-19T10:00:00.000Z'],
]);

it('reads everything it settles with locks', function () {
    afinaDecided($this, PeriodReviews::POST_ADJUSTMENT);
    $id = (int) $this->decisions->open(1)[0]->id;
    $grammar = afinaUnlockedReads();
    $this->periods->settle($id, AgentDecisions::UNDO, 'manager:7', 'wrong');

    // Only what never changes: which posting and ledger it belongs to, and what the agent had chosen.
    expect(array_values(array_unique($grammar->unlocked)))->toHaveCount(2)
        ->and(implode(' ', $grammar->unlocked))->not->toContain('closed_at')->not->toContain('status');
});

it('stores the longest values it takes', function () {
    afinaBooks($this, '2026-12-31');
    $this->periods->plan($this->plan);
    $this->reviews->resolveWithInputs($this->reviews->open(1)[0]->id, PeriodReviews::LINK_EXTERNAL, 'mcp:' . str_repeat('9', 300), str_repeat('r', 600), ['reference' => str_repeat('J', 191)]);
    $item = $this->decisions->open(1)[0];
    $this->decisions->resolveWith($item->id, AgentDecisions::CONFIRM, 'manager:' . str_repeat('7', 300), str_repeat('c', 600));
    $row = DB::table('afina_posting_decisions')->first();

    expect($item->details['linked_entry'])->toBe(str_repeat('J', 191))->and(mb_strlen($row->closed_by))->toBe(191)->and(mb_strlen($row->closed_reason))->toBeLessThanOrEqual(500);
});

it('works as before until the migration has run, and the migration can run twice', function () {
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_15_000002_create_afina_posting_decisions.php';
    Schema::drop('afina_posting_decisions');
    Schema::table('afina_postings', fn ($table) => $table->dropColumn(['decision_id', 'undecided', 'held_until']));

    $sent = $this->periods->begin(afinaDecided($this, PeriodReviews::POST_ADJUSTMENT)->id);
    expect($sent->sending())->toBeTrue()->and($this->periods->posted($sent->id, $sent->key, 'CN-9')->done())->toBeTrue()
        ->and($this->decisions->openCount())->toBe(0)->and($this->decisions->open(1))->toBe([]);

    $migration->up();
    $migration->up();
    expect($this->decisions->openCount())->toBe(0)->and($this->queries->find($sent->id)->agentDecision)->toBeNull();
});

it('shows the decision to people, tells the agent, and refuses an agent to settle it', function () {
    $this->app = afinaManagerBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    (new aFinaServiceProvider($this->app))->register();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $periods = $this->app->make(PeriodRegistry::class);
    $periods->report($this->ledger, Period::lockedThrough('2026-12-31'), 'Europe/Bratislava', 'zoho_transaction_lock');
    $posting = $periods->plan($this->plan);
    $operations = new Operations($this->app, Access::current(Access::MANAGER));
    $review = $operations->reviews(['source' => 'periods'])['sources'][0]['items'][0]['id'];
    expect((string) afinaManagerGet()->getContent())->not->toContain('source=agent_decisions');

    $told = afinaMcpCall(ReviewActTool::class, ['source' => 'periods', 'id' => $review, 'action' => PeriodReviews::POST_ADJUSTMENT, 'confirm' => true,
        'inputs' => ['date' => '2027-01-20', 'evidence' => 'mail of 2027-01-19']]);
    expect($told['ok'])->toBeTrue()->and($told['data']['notice']['text'])->toContain('held until')->toContain('2027-01-21');

    $item = $operations->reviews(['source' => AgentDecisions::KEY])['sources'][0]['items'][0];
    $form = ['source' => AgentDecisions::KEY, 'id' => $item['id'], 'action' => AgentDecisions::UNDO, 'reason' => 'wrong day', 'confirm' => '1'];
    expect((string) afinaManagerGet()->getContent())->toContain('1 to confirm or undo')->toContain('source=agent_decisions')
        ->and((string) afinaManagerGet(['tab' => 'reviews', 'source' => AgentDecisions::KEY])->getContent())
        ->toContain('An agent decided to post credit_note:refund:17 as an adjustment on 2027-01-20')->toContain('Confirm and release now')
        ->and(afinaMcpCall(ReviewActTool::class, ['confirm' => true] + $form)['ok'])->toBeFalse()
        ->and(fn () => $periods->settle((int) $item['id'], AgentDecisions::CONFIRM, 'mcp:5', ''))->toThrow(ReviewException::class, 'Only a person');

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $viewer = new Operations($this->app, Access::current(Access::MANAGER));
    expect(fn () => $viewer->reviewAct($form))->toThrow(AdminFailure::class)->and($operations->reviewCounts()[AgentDecisions::KEY])->toBe(1);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    afinaManagerPost('reviewAct', $form);
    expect($operations->reviewCounts()[AgentDecisions::KEY])->toBe(0)->and($operations->reviewCounts()['periods'])->toBe(1)
        ->and($periods->begin($posting->id)->waiting())->toBeTrue();
});

/** The one posting of a manager site, waiting under PERIOD_UNKNOWN; the agent's tools run as this user. */
function afinaDecisionsSite(object $test): PeriodRegistry
{
    $test->app = afinaManagerBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    (new aFinaServiceProvider($test->app))->register();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $periods = $test->app->make(PeriodRegistry::class);
    $periods->plan($test->plan);

    return $periods;
}

/** @return array<string, mixed> the first open review as the agent's tool lists it */
function afinaListed(string $source): array
{
    return afinaMcpCall(ReviewsTool::class, ['source' => $source])['data']['sources'][0]['items'][0];
}

/** @return array<string, bool> the actions of a listed review: whether each is for people only */
function afinaPeopleOnly(array $item): array
{
    return array_map(static fn ($action) => $action['people_only'] ?? false, array_column($item['actions'], null, 'key'));
}

/** @return array<string, array<string, mixed>> valid arguments of afina.review.act, by action */
function afinaActArguments(string $id): array
{
    $base = ['source' => PeriodReviews::KEY, 'id' => $id, 'confirm' => true];

    return [
        PeriodReviews::POST_ORIGINAL => $base + ['action' => PeriodReviews::POST_ORIGINAL, 'inputs' => ['evidence' => 'mail']],
        PeriodReviews::POST_ADJUSTMENT => $base + ['action' => PeriodReviews::POST_ADJUSTMENT, 'inputs' => ['date' => '2027-02-03', 'evidence' => 'mail']],
        PeriodReviews::LINK_EXTERNAL => $base + ['action' => PeriodReviews::LINK_EXTERNAL, 'inputs' => ['reference' => 'JE-8']],
    ];
}

it('refuses an agent to post on the original day, in the tool and in the registry', function () {
    $periods = afinaDecisionsSite($this);
    $item = afinaListed(PeriodReviews::KEY);
    $answer = afinaMcpCall(ReviewActTool::class, afinaActArguments($item['id'])[PeriodReviews::POST_ORIGINAL]);

    expect($item['code'])->toBe(PeriodRegistry::UNKNOWN)
        ->and(afinaPeopleOnly($item))->toBe([PeriodReviews::POST_ORIGINAL => true, PeriodReviews::POST_ADJUSTMENT => false, PeriodReviews::LINK_EXTERNAL => false])
        ->and($answer['ok'])->toBeFalse()->and($answer['data']['message'])->toContain('Only a person')
        ->and(fn () => $periods->decide((int) $item['id'], PeriodReviews::POST_ORIGINAL, 'mcp:5', '', ['evidence' => 'mail']))->toThrow(ReviewException::class, 'Only a person')
        ->and(DB::table('afina_posting_log')->where('event', 'decided')->count())->toBe(0);

    expect($periods->decide((int) $item['id'], PeriodReviews::POST_ORIGINAL, 'manager:7', 'open', ['evidence' => 'mail'])->ready())->toBeTrue();
});

it('lets only a person decide after an undo, whatever code the review has', function (string $code) {
    $periods = afinaDecisionsSite($this);

    $report = fn (?string $through) => $periods->report($this->ledger, Period::lockedThrough($through), 'Europe/Bratislava', 'zoho_transaction_lock');

    if (in_array($code, [PeriodRegistry::LOCKED, PeriodRegistry::UNDONE], true)) {
        $report('2026-12-31');
    } elseif ($code === PeriodRegistry::REFUSED) {
        $report(null);
        $sent = $periods->begin($periods->plan($this->plan)->id);
        $periods->rejected($sent->id, $sent->key, 'transaction_locked');
    }

    expect(afinaMcpCall(ReviewActTool::class, afinaActArguments(afinaListed(PeriodReviews::KEY)['id'])[PeriodReviews::LINK_EXTERNAL])['ok'])->toBeTrue();

    if ($code === PeriodRegistry::UNDONE) {
        $report(null); // the period opens, so only the undo stands against the posting
    }

    $periods->settle((int) afinaListed(AgentDecisions::KEY)['id'], AgentDecisions::UNDO, 'manager:7', 'wrong');

    $item = afinaListed(PeriodReviews::KEY);
    $offered = afinaPeopleOnly($item);
    expect($item['code'])->toBe($code)->and($offered)->not->toBe([])->not->toContain(false);

    foreach (array_intersect_key(afinaActArguments($item['id']), $offered) as $action => $arguments) {
        $answer = afinaMcpCall(ReviewActTool::class, $arguments);
        expect($answer['ok'])->toBeFalse()->and($answer['data']['message'])->toContain('Only a person')
            ->and(fn () => $periods->decide((int) $item['id'], $action, 'mcp:5', '', $arguments['inputs']))->toThrow(ReviewException::class, 'nly a person');
    }

    $posting = $periods->decide((int) $item['id'], PeriodReviews::LINK_EXTERNAL, 'manager:7', 'checked', ['reference' => 'JE-8']);
    expect($posting->status)->toBe(PostingRecord::EXTERNAL)->and($posting->undone)->toBeTrue();
})->with([PeriodRegistry::LOCKED, PeriodRegistry::REFUSED, PeriodRegistry::UNKNOWN, PeriodRegistry::UNDONE]);

it('leaves a posting to people for good once a person undid an agent there', function (string $code) {
    $periods = afinaDecisionsSite($this);
    $report = fn (string $through) => $periods->report($this->ledger, Period::lockedThrough($through), 'Europe/Bratislava', 'zoho_transaction_lock');
    $act = fn (string $action) => afinaMcpCall(ReviewActTool::class, afinaActArguments(afinaListed(PeriodReviews::KEY)['id'])[$action]);
    $report('2026-12-31');
    $act(PeriodReviews::LINK_EXTERNAL);
    $periods->settle((int) afinaListed(AgentDecisions::KEY)['id'], AgentDecisions::UNDO, 'manager:7', 'wrong');
    $other = $periods->plan(new PostingPlan(ledger: $this->ledger, eventKey: 'credit_note:refund:18', purpose: 'credit_note', dates: $this->plan->dates, adjustable: true));
    $id = $periods->plan($this->plan)->id;
    $review = fn (): int => (int) DB::table('afina_posting_reviews as r')->join('afina_postings as p', 'p.id', '=', 'r.posting_id')->where('p.uuid', $id)->whereNull('r.closed_at')->value('r.id');
    $adjust = fn (string $day, string $actor) => $periods->decide($review(), PeriodReviews::POST_ADJUSTMENT, $actor, 'checked', ['date' => $day, 'evidence' => 'mail']);
    $decided = $adjust('2027-01-20', 'manager:7');

    // The person's decision is followed as any other, and does not hand the posting back to agents.
    expect($decided->ready())->toBeTrue()->and($decided->heldUntil)->toBeNull()->and($decided->agentDecision)->toBeNull()->and($decided->undone)->toBeTrue();

    if ($code === PeriodRegistry::REFUSED) {
        $sent = $periods->begin($id);
        expect($sent->sending())->toBeTrue();
        $periods->rejected($id, $sent->key, 'transaction_locked');
    } else {
        $report('2027-01-31');
        expect($periods->begin($id)->waiting())->toBeTrue();
    }

    $items = array_column(afinaMcpCall(ReviewsTool::class, ['source' => PeriodReviews::KEY])['data']['sources'][0]['items'], null, 'id');
    $item = $items[$review()];
    $offered = afinaPeopleOnly($item);
    expect($item['code'])->toBe($code)->and($offered)->toHaveKeys([PeriodReviews::POST_ADJUSTMENT, PeriodReviews::LINK_EXTERNAL])->not->toContain(false);

    foreach (array_intersect_key(afinaActArguments((string) $item['id']), $offered) as $action => $arguments) {
        $answer = afinaMcpCall(ReviewActTool::class, $arguments);
        expect($answer['ok'])->toBeFalse()->and($answer['data']['message'])->toContain('Only a person')
            ->and(fn () => $periods->decide((int) $item['id'], $action, 'mcp:5', '', $arguments['inputs']))->toThrow(ReviewException::class, 'nly a person');
    }

    // The other posting of the ledger stays open to agents.
    unset($items[$item['id']]);
    expect(afinaPeopleOnly(array_values($items)[0])[PeriodReviews::LINK_EXTERNAL])->toBeFalse()
        ->and($this->app->make(PeriodQueries::class)->find($other->id)->undone)->toBeFalse()
        ->and($adjust('2027-02-03', 'manager:7')->undone)->toBeTrue()->and($this->app->make(PeriodQueries::class)->find($id)->undone)->toBeTrue();
})->with([PeriodRegistry::REFUSED, PeriodRegistry::LOCKED]);

it('lets an agent decide again after a person confirmed its decision', function () {
    $posting = afinaDecided($this, PeriodReviews::POST_ADJUSTMENT);
    $this->decisions->resolveWith($this->decisions->open(1)[0]->id, AgentDecisions::CONFIRM, 'manager:7', 'fine');
    $sent = $this->periods->begin($posting->id);
    $this->periods->rejected($sent->id, $sent->key, 'transaction_locked');
    afinaDecideOpen($this, PeriodReviews::LINK_EXTERNAL);

    expect($this->queries->find($posting->id)->status)->toBe(PostingRecord::EXTERNAL)->and($this->queries->find($posting->id)->undone)->toBeFalse();
});

it('reads with a lock whether a person undid an agent when an agent decides', function () {
    afinaBooks($this, '2026-12-31');
    $this->periods->plan($this->plan);
    $review = (int) $this->reviews->open(1)[0]->id;
    $grammar = afinaUnlockedReads();
    $this->periods->decide($review, PeriodReviews::LINK_EXTERNAL, 'mcp:5', '', ['reference' => 'JE-7']);

    expect(implode(' ', $grammar->unlocked))->not->toContain('afina_posting_decisions');
});

it('shows the reason and evidence of a decision only to accounts that manage', function () {
    $periods = afinaDecisionsSite($this);
    $periods->decide((int) afinaListed(PeriodReviews::KEY)['id'], PeriodReviews::POST_ADJUSTMENT, 'mcp:5', 'the owner said so', ['date' => '2027-01-20', 'evidence' => 'mail of 2027-01-19']);
    $page = fn () => (string) afinaManagerGet(['tab' => 'reviews', 'source' => AgentDecisions::KEY])->getContent();

    expect(afinaListed(AgentDecisions::KEY)['details'])->toMatchArray(['reason' => 'the owner said so', 'evidence' => 'mail of 2027-01-19'])
        ->and($page())->toContain('the owner said so')->toContain('mail of 2027-01-19');

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $seen = afinaMcpCall(ReviewsTool::class, ['source' => AgentDecisions::KEY]);
    $details = $seen['data']['sources'][0]['items'][0]['details'];

    expect($seen['json'])->not->toContain('the owner said so')->not->toContain('mail of 2027-01-19')
        ->and($details)->toHaveKeys(['reason', 'evidence'])->and($details['adjustment_date'])->toBe('2027-01-20')
        ->and($page())->toContain('An agent decided to post')->not->toContain('the owner said so')->not->toContain('mail of 2027-01-19');
});

it('replaces only the written details that have a value', function () {
    $item = new ReviewItem('1', 'A', 'order:1', Carbon::now(), 'T', details: ['reason' => 'why', 'evidence' => null, 'day' => 'd'], pagedDetails: true, written: ['reason', 'evidence', 'other']);

    expect($item->withoutWritten('-')->details)->toBe(['reason' => '-', 'evidence' => null, 'day' => 'd'])
        ->and(json_encode($item->withoutWritten('-')->detailsPage()))->not->toContain('why')->and($item->details['reason'])->toBe('why');
});

it('has a text for every state and action', function () {
    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';

    foreach (['held', 'pending', 'sending', 'posted', 'linked', 'replaced'] as $state) {
        expect($lang)->toHaveKey('review_agent_state_' . $state);
    }

    foreach (['confirm', 'release', 'undo'] as $action) {
        expect($lang)->toHaveKeys(['review_agent_' . $action, 'review_agent_' . $action . '_confirm']);
    }
});

it('releases a held adjustment only for a person with the permission for it', function () {
    $periods = afinaDecisionsSite($this);
    $periods->decide((int) afinaListed(PeriodReviews::KEY)['id'], PeriodReviews::POST_ADJUSTMENT, 'mcp:5', 'why', ['date' => '2027-01-20', 'evidence' => 'mail']);
    $id = afinaListed(AgentDecisions::KEY)['id'];
    $release = ['source' => AgentDecisions::KEY, 'id' => $id, 'action' => AgentDecisions::CONFIRM, 'reason' => 'right', 'confirm' => '1'];
    $page = fn () => (string) afinaManagerGet(['tab' => 'reviews', 'source' => AgentDecisions::KEY])->getContent();
    $button = '<summary>Confirm and release now</summary>';
    $posting = fn () => $this->app->make(PeriodQueries::class)->findByEvent($this->ledger, 'credit_note:refund:17');

    // Also an administrator: the role has manage by default, not this.
    $_SESSION['mgrRole'] = 1;
    expect(fn () => (new Operations($this->app, Access::current(Access::MANAGER)))->reviewAct($release))->toThrow(AdminFailure::class, Permissions::RELEASE)
        ->and($page())->not->toContain($button)->toContain('Confirm and release now: needs the permission afina_release.')->toContain('it is sent after 2027-01-21')
        ->toContain('<summary>Undo</summary>')->and($posting()->heldUntil)->not->toBeNull();
    unset($_SESSION['mgrRole']);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::RELEASE]);
    $agent = afinaMcpCall(ReviewActTool::class, ['confirm' => true] + $release);
    expect($agent['ok'])->toBeFalse()->and($agent['json'])->toContain('Only a person')->and($posting()->heldUntil)->not->toBeNull()
        ->and($page())->toContain($button);

    afinaManagerPost('reviewAct', $release);
    expect($posting()->ready())->toBeTrue()->and($posting()->heldUntil)->toBeNull();
});

it('needs only manage to undo a held adjustment, and to confirm one that is not held any more', function (string $action, string $at) {
    $periods = afinaDecisionsSite($this);
    $periods->decide((int) afinaListed(PeriodReviews::KEY)['id'], PeriodReviews::POST_ADJUSTMENT, 'mcp:5', 'why', ['date' => '2027-01-20', 'evidence' => 'mail']);
    Carbon::setTestNow($at);
    $operations = new Operations($this->app, Access::current(Access::MANAGER));
    $operations->reviewAct(['source' => AgentDecisions::KEY, 'id' => afinaListed(AgentDecisions::KEY)['id'], 'action' => $action, 'reason' => 'seen', 'confirm' => '1']);

    expect($operations->reviewCounts()[AgentDecisions::KEY])->toBe(0);
})->with([[AgentDecisions::UNDO, '2027-01-20 11:00:00'], [AgentDecisions::CONFIRM, '2027-01-21 10:00:00']]);

it('lets a person who may only manage undo a held adjustment and decide it, and no agent', function () {
    $periods = afinaDecisionsSite($this);
    $periods->decide((int) afinaListed(PeriodReviews::KEY)['id'], PeriodReviews::POST_ADJUSTMENT, 'mcp:5', 'why', ['date' => '2027-01-20', 'evidence' => 'mail']);
    $_SESSION['mgrRole'] = 1; // the role has manage by default, not the release
    $operations = fn () => new Operations($this->app, Access::current(Access::MANAGER));
    $operations()->reviewAct(['source' => AgentDecisions::KEY, 'id' => afinaListed(AgentDecisions::KEY)['id'], 'action' => AgentDecisions::UNDO, 'reason' => 'wrong', 'confirm' => '1']);

    // The permission to release does not give an agent the posting back.
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::RELEASE]);
    $item = afinaListed(PeriodReviews::KEY);
    $offered = afinaPeopleOnly($item);
    expect($offered)->not->toBe([])->not->toContain(false);

    foreach (array_intersect_key(afinaActArguments($item['id']), $offered) as $arguments) {
        $answer = afinaMcpCall(ReviewActTool::class, $arguments);
        expect($answer['ok'])->toBeFalse()->and($answer['data']['message'])->toContain('Only a person');
    }

    afinaMcpAs(7, [], 1); // the person again, without what the agent's session had
    expect(Access::current(Access::MANAGER)->can(Permissions::RELEASE))->toBeFalse();
    $operations()->reviewAct(['source' => PeriodReviews::KEY, 'id' => $item['id'], 'action' => PeriodReviews::POST_ADJUSTMENT, 'inputs' => ['date' => '2027-01-20', 'evidence' => 'mail'], 'reason' => 'checked', 'confirm' => '1']);
    $posting = $this->app->make(PeriodQueries::class)->findByEvent($this->ledger, 'credit_note:refund:17');
    unset($_SESSION['mgrRole']);

    expect($posting->ready())->toBeTrue()->and($posting->heldUntil)->toBeNull()->and($posting->undone)->toBeTrue();
});
