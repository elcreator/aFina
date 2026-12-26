<?php

require_once __DIR__ . '/../settings.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Periods\AccountingDate;
use Elcreator\aFina\Periods\AccountingDates;
use Elcreator\aFina\Periods\AgentDecisions;
use Elcreator\aFina\Periods\AgentHoldNotices;
use Elcreator\aFina\Periods\AgentNoticeSetting;
use Elcreator\aFina\Periods\Ledger;
use Elcreator\aFina\Periods\PeriodQueries;
use Elcreator\aFina\Periods\PeriodRegistry;
use Elcreator\aFina\Periods\PeriodReviews;
use Elcreator\aFina\Periods\PostingPlan;
use Elcreator\aFina\Review\DigestMailer;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\SettingChange;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingProposal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The site's mail; while it runs, it may do what a test asks for. */
final class HoldMailer implements DigestMailer
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    public array $sent = [];
    public bool $fail = false;
    public ?\Closure $during = null;
    public int $level = -1;

    public function send(string $to, string $subject, string $body): void
    {
        $this->level = DB::connection()->transactionLevel();
        $this->during !== null && ($this->during)();
        $this->fail && throw new ReviewException('The mail to owner@example.test was not sent.');
        $this->sent[] = [$to, $subject, $body];
    }
}

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    (new aFinaServiceProvider($this->app))->register();
    Carbon::setTestNow('2027-01-20 10:00:00');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $this->mailer = new HoldMailer();
    $this->app->instance(DigestMailer::class, $this->mailer);
    $this->periods = $this->app->make(PeriodRegistry::class);
    $this->queries = $this->app->make(PeriodQueries::class);
    $this->level = DB::connection()->transactionLevel();
    $this->run = fn () => $this->app->make(AgentHoldNotices::class)->run();
    $this->address = fn (?string $address) => $this->app['config']->set('cms.settings.aFina.' . AgentNoticeSetting::FILE, $address);
    $this->decision = fn () => DB::table('afina_posting_decisions')->orderByDesc('id')->first();
    $this->overview = fn () => html_entity_decode((string) afinaManagerGet()->getContent(), ENT_QUOTES);
    /** An unknown period, decided by the actor; returns the id of the posting. */
    $this->decided = function (string $event = 'credit_note:refund:17', string $actor = 'mcp:5', string $action = PeriodReviews::POST_ADJUSTMENT): string {
        $posting = $this->periods->plan(new PostingPlan(ledger: new Ledger('zoho', 'live', 'org-1', connectionId: 'c1'), eventKey: $event, purpose: 'credit_note',
            dates: new AccountingDates(posting: new AccountingDate('2026-12-31', 'Europe/Bratislava', 'zoho_credit_note')), adjustable: true,
            orders: [Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '4242'])]));
        $review = DB::table('afina_posting_reviews')->whereNull('closed_at')->orderByDesc('id')->value('id');
        $this->periods->decide((int) $review, $action, $actor, 'refund of 123.45 EUR for Jana', $action === PeriodReviews::LINK_EXTERNAL
            ? ['reference' => 'JE-7'] : ['date' => '2027-01-20', 'evidence' => 'mail of the accountant']);

        return $posting->id;
    };
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('sends nothing without an address, and shows the held adjustment on Overview all the same', function () {
    expect(($this->overview)())->not->toContain('Held adjustments');
    ($this->decided)();

    expect(($this->run)())->toBe(['sent' => 0, 'failed' => 0])->and($this->mailer->sent)->toBe([])->and(($this->decision)()->notice_state)->toBeNull()
        ->and(($this->overview)())->toContain('Held adjustments: 1.')->toContain('2027-01-21')->toContain('source=agent_decisions')->not->toContain('E-mail about held adjustments');
});

it('sends one mail per held decision, outside a transaction and without anything about the decision', function () {
    ($this->address)('owner@example.test');
    ($this->decided)();
    ($this->run)();
    ($this->run)();
    Carbon::setTestNow('2027-01-20 20:00:00');
    ($this->run)();

    expect($this->mailer->sent)->toHaveCount(1)->and($this->mailer->level)->toBe($this->level)->and(($this->decision)()->notice_state)->toBe(AgentHoldNotices::SENT)
        ->and((new AgentDecisions($this->periods, $this->queries))->open(1)[0]->details['notice_mail'])->toBe('sent');
    [$to, $subject, $body] = $this->mailer->sent[0];
    expect($to)->toBe('owner@example.test')->and($subject)->toBe('aFina: an adjustment by an agent is held')
        ->and($body)->toContain('is held until ' . AgentDecisions::shown('2027-01-21T10:00:00.000Z'))->toContain('No person has confirmed it');

    foreach (['4242', 'refund', '17', '123', 'Jana', 'accountant', 'mcp', 'zoho', 'org-1', 'credit_note', '2026-12-31'] as $private) {
        expect($subject . $body)->not->toContain($private);
    }

    ($this->decided)('credit_note:refund:18');
    ($this->run)();
    expect($this->mailer->sent)->toHaveCount(2);
});

it('mails only about adjustments of agents that are held', function (string $actor, string $action, ?string $then) {
    ($this->address)('owner@example.test');
    ($this->decided)(actor: $actor, action: $action);
    $then === 'undone' && $this->periods->settle((int) ($this->decision)()->id, AgentDecisions::UNDO, 'manager:7', 'wrong');
    $then === 'over' && Carbon::setTestNow('2027-01-21 10:00:00');

    expect(($this->run)())->toBe(['sent' => 0, 'failed' => 0])->and($this->mailer->sent)->toBe([]);
})->with([
    'a person' => ['manager:7', PeriodReviews::POST_ADJUSTMENT, null],
    'a linked entry' => ['mcp:5', PeriodReviews::LINK_EXTERNAL, null],
    'undone before' => ['mcp:5', PeriodReviews::POST_ADJUSTMENT, 'undone'],
    'the hold is over' => ['mcp:5', PeriodReviews::POST_ADJUSTMENT, 'over'],
]);

it('tries a failed mail again a few times, tells the owner, and leaves the hold as it is', function () {
    ($this->address)('owner@example.test');
    $posting = ($this->decided)();
    $before = (array) DB::table('afina_postings')->first();
    $this->mailer->fail = true;
    $failed = 0;

    // Every minute for six hours.
    for ($minute = 0; $minute < 360; $minute++) {
        Carbon::setTestNow(Carbon::parse('2027-01-20 10:00:00')->addMinutes($minute));
        $failed += ($this->run)()['failed'];
    }

    expect($failed)->toBe(AgentHoldNotices::MAX_TRIES)->and(($this->decision)()->notice_state)->toBe(AgentHoldNotices::FAILED)
        ->and((array) DB::table('afina_postings')->first())->toBe($before)->and($this->periods->begin($posting)->waiting())->toBeTrue()
        ->and(($this->overview)())->toContain('Not sent for 1 of the open decisions')->not->toContain('owner@example.test');

    $this->mailer->fail = false;
    ($this->run)();
    expect($this->mailer->sent)->toBe([]);

    Carbon::setTestNow('2027-01-21 10:00:00');
    expect($this->periods->begin($posting)->sending())->toBeTrue();
});

it('sends on a later try', function () {
    ($this->address)('owner@example.test');
    ($this->decided)();
    $this->mailer->fail = true;
    ($this->run)();
    $this->mailer->fail = false;
    ($this->run)();
    expect($this->mailer->sent)->toBe([]);

    Carbon::setTestNow('2027-01-20 10:05:00');
    ($this->run)();
    expect($this->mailer->sent)->toHaveCount(1)->and((int) ($this->decision)()->notice_tries)->toBe(2)->and(($this->overview)())->not->toContain('Not sent for');
});

it('does not send twice when two runs meet, or when a run ended while it sent', function () {
    ($this->address)('owner@example.test');
    ($this->decided)();
    $this->mailer->during = function () {
        $this->mailer->during = null;
        ($this->run)();
    };
    ($this->run)();
    expect($this->mailer->sent)->toHaveCount(1);

    DB::table('afina_posting_decisions')->update(['notice_state' => AgentHoldNotices::SENDING]);
    Carbon::setTestNow('2027-01-20 10:30:00');
    ($this->run)();
    expect($this->mailer->sent)->toHaveCount(1)->and(($this->decision)()->notice_state)->toBe(AgentHoldNotices::UNKNOWN)
        ->and(($this->overview)())->toContain('it is not known whether it was sent');
});

it('sends nothing to what is not one address, and says so on Overview', function (string $address) {
    ($this->address)($address);
    ($this->decided)();

    expect(($this->run)())->toBe(['sent' => 0, 'failed' => 0])->and($this->mailer->sent)->toBe([])->and((int) ($this->decision)()->notice_tries)->toBe(0)
        ->and(($this->overview)())->toContain('is not one e-mail address');
})->with(['owner', 'a@example.test, b@example.test', "a@example.test\nBcc: b@example.test"]);

it('works without the migration of the notices', function () {
    ($this->address)('owner@example.test');
    Schema::table('afina_posting_decisions', fn ($table) => $table->dropColumn(['notice_state', 'notice_at', 'notice_tries']));
    ($this->decided)();

    expect(($this->run)())->toBe(['sent' => 0, 'failed' => 0])->and(($this->overview)())->toContain('Held adjustments: 1.')
        ->and($this->app->make(AgentDecisions::class, ['registry' => $this->periods, 'queries' => $this->queries])->open(1))->toHaveCount(1);

    $migration = require afinaPath('database/migrations/2027_01_17_000004_add_afina_agent_hold_release_and_notices.php');
    $migration->up();
    $migration->up();
    ($this->run)();
    expect($this->mailer->sent)->toHaveCount(1);
});

it('saves the address in the Settings tab after a preview, checked', function () {
    $setting = $this->app->make(AgentNoticeSetting::class);
    $page = fn () => (string) afinaManagerGet(['tab' => 'settings'])->getContent();
    $preview = fn (string $value) => (string) afinaManagerPost('settingPreview', ['form' => 'agent_notice', 'value' => $value])->getContent();
    $confirm = function (string $value) use ($preview) {
        preg_match('/name="token" value="([^"]+)"/', $preview($value), $m);

        return afinaManagerPost('settingConfirm', ['form' => 'agent_notice', 'value' => $value, 'token' => $m[1] ?? '', 'reason' => 'mine']);
    };

    expect($page())->toContain('E-mail when an adjustment by an agent is held')->toContain('value="agent_notice"')
        ->and($preview('nobody'))->toContain('This is not one e-mail address')->not->toContain('name="token"');
    expect($confirm('owner@example.test')->headers->get('Location'))->toContain('notice=setting_applied')
        ->and($setting->value(AgentNoticeSetting::key()))->toBe('owner@example.test')->and($page())->toContain('value="owner@example.test"')
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->value('reason'))->toBe('mine');

    $confirm('');
    expect($setting->value(AgentNoticeSetting::key()))->toBeNull();

    ($this->address)('file@example.test');
    expect($setting->value(AgentNoticeSetting::key()))->toBe('file@example.test')
        ->and($page())->toContain('periods.agent_adjustment_notice_email')->toContain('file@example.test')->not->toContain('value="agent_notice"');
});

it('lets no agent change who is told about agents', function () {
    $changes = $this->app->make(SettingChanges::class);
    $proposals = [new SettingProposal(AgentNoticeSetting::key(), 'agent@example.test')];
    $token = $changes->preview($proposals)->token;

    expect(fn () => $changes->apply($proposals, $token, 'mcp:5', 'why'))->toThrow(SettingException::class, 'Only a person')
        ->and($this->app->make(AgentNoticeSetting::class)->value(AgentNoticeSetting::key()))->toBeNull();

    // Nor for a later day: the plan is refused when its day comes, and waits for a person.
    $day = EffectiveDate::on('2027-01-22', 'UTC');
    $planned = $changes->apply($proposals, $changes->preview($proposals, $day)->token, 'mcp:5', 'why', $day);
    Carbon::setTestNow('2027-01-22 00:01:00');
    $changes->activateDue();
    expect($this->app->make(AgentNoticeSetting::class)->value(AgentNoticeSetting::key()))->toBeNull()
        ->and($this->app->make(SettingHistory::class)->change($planned->id)->status)->toBe(SettingChange::NEEDS_REVIEW);

    $changes->apply($proposals, $changes->preview($proposals)->token, 'manager:7', 'why');
    expect($this->app->make(AgentNoticeSetting::class)->value(AgentNoticeSetting::key()))->toBe('agent@example.test');
});

it('runs as afina:periods:notices every minute', function () {
    afinaSchedule($this->app);
    (new aFinaServiceProvider($this->app))->boot();
    Illuminate\Console\Application::forgetBootstrappers();
    $events = afinaScheduled($this->app, 'afina:periods:notices');

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('* * * * *');
});

it('says nowhere that a person agreed because time ran out', function () {
    $lang = require afinaPath('lang/en/global.php');
    $texts = array_filter($lang, static fn ($key) => preg_match('/^(agent_hold_mail|ui_agent_(hold|notice)|review_agent_held)/', $key) === 1, ARRAY_FILTER_USE_KEY);

    expect(count($texts))->toBeGreaterThan(8)->and(implode(' ', $texts))->not->toMatch('/\b(approved|agreed|accepted|approval)\b/i');
});
