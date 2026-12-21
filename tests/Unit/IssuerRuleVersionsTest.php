<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../settings.php';

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerRuleSetting;
use Elcreator\aFina\Documents\Issuers\IssuerRules;
use Elcreator\aFina\Documents\Issuers\IssuerRuleVersion;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\SettingChange;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingImpact;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Settings\SettingState;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * The rules for who issues invoices as a versioned setting: rules stored before keep their meaning, every decision
 * keeps the version it was made by, and changes are previewed, dated and taken back like other settings.
 */

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    [$this->issuers, $this->fakes] = afinaIssuers('efaktura', 'fakturoid', 'zoho');
    $this->store = afinaIssuerStore();
    $this->setting = afinaIssuerSetting();
    $this->changes = Container::getInstance()->make(SettingChanges::class);
    $this->history = Container::getInstance()->make(SettingHistory::class);
    $this->key = IssuerRuleSetting::key('test');
    $this->save = fn (?array $rules, string $action = 'add') => $this->store->save('test', $rules, $this->store->state('test')['revision'], $action, 'manager:5', 'why');
    $this->decide = function (?array $rules, ?EffectiveDate $date = null): SettingChange {
        $proposals = [new SettingProposal($this->key, $rules)];

        return $this->changes->apply($proposals, $this->changes->preview($proposals, $date)->token, 'manager:5', 'new accountant', $date);
    };
});

/** An order placed at $at (UTC). */
function afinaOrderAt(string $id, string $at): OrderSnapshot
{
    $from = afinaIssuerOrder($id);
    $time = (new DateTimeImmutable($at))->format('Y-m-d\TH:i:s.v\Z');

    return new OrderSnapshot(...array_map(static fn ($p) => $p->getName() === 'createdAt' ? $time : $from->{$p->getName()},
        (new ReflectionClass(OrderSnapshot::class))->getConstructor()->getParameters()));
}

it('reads the rules stored before the versions with the meaning they had', function (?string $stored, mixed $config, ?string $owner, string $code, string $managedBy) {
    if ($stored === '{broken' && afinaOnServer()) {
        $this->markTestSkipped('needs SQLite: a JSON column of MySQL and PostgreSQL refuses text that is not JSON');
    }
    AfinaIssuerRules::$rules = $config;
    $stored === 'none' || DB::table('afina_document_issuer_rules')->insert(['environment' => 'test', 'rules' => $stored, 'revision' => 3, 'updated_by' => 'manager:1', 'created_at' => now(), 'updated_at' => now()]);
    $providers = ['efaktura', 'fakturoid', 'zoho'];
    $before = IssuerRules::fromConfig($this->store->setting('test'), 'test', $providers);

    // The migration adds columns only; running it again changes nothing.
    (require afinaPath('database/migrations/2027_01_02_000001_add_afina_document_issuer_rules_revision.php'))->up();
    $decision = $this->issuers->claim(afinaIssuerOrder(), 'efaktura');
    $version = $this->setting->inForce('test');
    $baseline = $this->history->latest($this->key);

    expect(IssuerRules::fromConfig($version->setting, 'test', $providers))->toEqual($before)
        ->and($decision)->toMatchObject(['owner' => $owner ?? '', 'code' => $code, 'rulesRevision' => 1])
        ->and($baseline->revision)->toBe(1)
        ->and($baseline->managedBy)->toBe($managedBy)
        ->and($baseline->diff)->toBeNull()
        ->and($this->store->state('test')['revision'])->toBe($stored === 'none' ? 0 : 3);
})->with([
    'an own list over the config file' => ['[{"match":{"country":["SK"]},"provider":"zoho"}]', ['test' => [['provider' => 'fakturoid']]], 'zoho', '', SettingState::MANAGER],
    'an own empty list over the config file' => ['[]', ['test' => [['provider' => 'fakturoid']]], null, IssuerDecision::NOT_CHOSEN, SettingState::MANAGER],
    'the config file after a return to it' => [null, ['test' => [['provider' => 'fakturoid']]], 'fakturoid', '', SettingState::FILE],
    'the config file only' => ['none', ['test' => [['provider' => 'fakturoid']]], 'fakturoid', '', SettingState::FILE],
    'a mistake under the other environment' => ['none', ['test' => [['provider' => 'fakturoid']], 'stage' => []], null, IssuerDecision::RULES_INVALID, SettingState::FILE],
    'a list that cannot be read' => ['{broken', [], null, IssuerDecision::RULES_INVALID, SettingState::MANAGER],
]);

it('leaves the version of decisions from before unknown and their owner as it was', function () {
    DB::table('afina_document_issuers')->insert(afinaIssuerIdentity()->toArray() + ['id' => 'old-1', 'state' => 'assigned', 'provider' => 'zoho', 'rule' => 'rule:1',
        'assigned_by' => 'zoho', 'created_at' => now(), 'updated_at' => now()]);
    ($this->save)([['provider' => 'fakturoid']]);

    expect($this->issuers->claim(afinaIssuerOrder(), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rule' => 'rule:1', 'rulesRevision' => null])
        ->and($this->issuers->assignment(afinaIssuerIdentity())->rulesRevision)->toBeNull();
});

it('keeps the version an order was given by, whatever the rules become', function () {
    ($this->save)([['provider' => 'zoho']]);
    $first = $this->issuers->claim(afinaIssuerOrder(), 'zoho');
    ($this->save)([['provider' => 'fakturoid']], 'change');
    ($this->decide)([['provider' => 'efaktura']]);

    expect($first)->toMatchObject(['owner' => 'zoho', 'rule' => 'rule:1', 'rulesRevision' => 1])
        ->and($this->issuers->claim(afinaIssuerOrder(), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rulesRevision' => 1])
        ->and($this->issuers->assignment(afinaIssuerIdentity())->rulesRevision)->toBe(1)
        ->and($this->setting->rulesOf('test', 1)->rules[0]['provider'])->toBe('zoho')
        ->and($this->issuers->claim(afinaIssuerOrder('43'), 'zoho'))->toMatchObject(['owner' => 'efaktura', 'rulesRevision' => 3]);
});

it('decides an order that waited unasked by the rules in force at its time, one that waited for a decision by those of now', function () {
    Carbon::setTestNow('2027-01-15 08:00:00');
    ($this->save)([['match' => ['country' => ['CZ']], 'provider' => 'zoho']]);
    Carbon::setTestNow('2027-01-15 09:30:00');
    $undecided = $this->issuers->claim(afinaOrderAt('41', '2027-01-15 08:30:00'), 'zoho');
    ($this->save)([['provider' => 'fakturoid']], 'change');
    Carbon::setTestNow('2027-01-15 09:45:00');

    expect($undecided)->toMatchObject(['code' => IssuerDecision::NO_RULE, 'rulesRevision' => 1])
        // Placed before the change and asked for the first time after it.
        ->and($this->issuers->claim(afinaOrderAt('42', '2027-01-15 09:00:00'), 'zoho'))->toMatchObject(['owner' => '', 'code' => IssuerDecision::NO_RULE, 'rulesRevision' => 1])
        ->and($this->issuers->claim(afinaOrderAt('43', '2027-01-15 09:40:00'), 'zoho'))->toMatchObject(['owner' => 'fakturoid', 'rulesRevision' => 2])
        // Asked before and undecided: the change is an answer to it.
        ->and($this->issuers->claim(afinaOrderAt('41', '2027-01-15 08:30:00'), 'zoho'))->toMatchObject(['owner' => 'fakturoid', 'rulesRevision' => 2])
        // Asked once more, the order of 09:00 waits for a decision now and takes the rules of now as well.
        ->and($this->issuers->claim(afinaOrderAt('42', '2027-01-15 09:00:00'), 'zoho'))->toMatchObject(['owner' => 'fakturoid', 'rulesRevision' => 2]);
});

it('takes an order from before the first rules as one without rules, and one from before the history as of the first version', function () {
    Carbon::setTestNow('2027-01-15 09:30:00');
    ($this->save)([['provider' => 'zoho']]);
    Carbon::setTestNow('2027-01-15 09:45:00');

    expect($this->setting->inForce('test', new DateTimeImmutable('2027-01-15 09:00:00')))->toMatchObject(['revision' => 0, 'setting' => null, 'basis' => IssuerRuleVersion::IN_FORCE]);

    DB::table('afina_setting_revisions')->delete();
    DB::table('afina_setting_changes')->delete();

    expect($this->setting->inForce('test', new DateTimeImmutable('2027-01-15 09:00:00'), true))->toMatchObject(['revision' => 1, 'basis' => IssuerRuleVersion::ASSUMED])
        ->and($this->history->latest($this->key)->diff)->toBeNull();
});

it('switches the rules at midnight of the business day, for orders by the time they were placed', function () {
    Carbon::setTestNow('2027-01-15 09:30:00');
    ($this->save)([['provider' => 'zoho']]);
    // Midnight in Bratislava is 23:00 UTC in winter.
    $plan = ($this->decide)([['provider' => 'fakturoid']], EffectiveDate::on('2027-01-16', 'Europe/Bratislava'));
    Carbon::setTestNow('2027-01-15 22:59:00');
    $late = $this->issuers->claim(afinaOrderAt('41', '2027-01-15 22:58:00'), 'zoho');
    Carbon::setTestNow('2027-01-15 23:05:00');

    expect($plan->status)->toBe(SettingChange::SCHEDULED)
        ->and($late)->toMatchObject(['owner' => 'zoho', 'rulesRevision' => 1])
        ->and($this->issuers->claim(afinaOrderAt('42', '2027-01-15 22:59:59'), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rulesRevision' => 1])
        ->and($this->issuers->claim(afinaOrderAt('43', '2027-01-15 23:00:01'), 'zoho'))->toMatchObject(['owner' => 'fakturoid', 'rulesRevision' => 2])
        ->and($this->history->change($plan->id)->status)->toBe(SettingChange::APPLIED)
        ->and($this->issuers->claim(afinaOrderAt('41', '2027-01-15 22:58:00'), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rulesRevision' => 1]);
});

it('holds the orders after a plan that could not be applied, and decides those before it', function () {
    Carbon::setTestNow('2027-01-15 09:30:00');
    ($this->save)([['provider' => 'zoho']]);
    $plan = ($this->decide)([['provider' => 'fakturoid']], EffectiveDate::on('2027-01-16', 'Europe/Bratislava'));
    // Changed at once meanwhile: the plan no longer fits on its date.
    ($this->save)([['provider' => 'efaktura']], 'change');
    Carbon::setTestNow('2027-01-15 23:05:00');

    expect($this->issuers->claim(afinaOrderAt('42', '2027-01-15 23:01:00'), 'zoho'))->toMatchObject(['owner' => '', 'code' => IssuerDecision::RULES_PLAN_OPEN, 'rulesRevision' => null])
        ->and($this->history->change($plan->id)->status)->toBe(SettingChange::NEEDS_REVIEW)
        ->and($this->issuers->claim(afinaOrderAt('41', '2027-01-15 10:00:00'), 'zoho'))->toMatchObject(['owner' => 'efaktura', 'rulesRevision' => 2])
        ->and(IssuerDecision::RULES_PLAN_OPEN)->not->toBe('');

    $this->issuers->refresh('test');
    $this->changes->cancel($plan->id, 'manager:5', 'kept the direct change');

    // The scheduler's minute wakes the held orders once the plan is closed elsewhere.
    expect($this->issuers->refresh('test'))->toBeTrue()
        ->and($this->issuers->claim(afinaOrderAt('42', '2027-01-15 23:01:00'), 'zoho'))->toMatchObject(['owner' => 'efaktura', 'rulesRevision' => 2]);
});

it('refuses the second of two edits made from the same preview state, and a failed change leaves nothing', function () {
    ($this->save)([['provider' => 'zoho']]);
    $a = [new SettingProposal($this->key, [['provider' => 'fakturoid']])];
    $b = [new SettingProposal($this->key, [['provider' => 'efaktura']])];
    [$first, $second] = [$this->changes->preview($a)->token, $this->changes->preview($b)->token];
    $this->changes->apply($a, $first, 'manager:5', 'one');
    $rows = afinaRows('afina_document_issuer_rules', 'afina_setting_revisions');

    expect(afinaSettingRefusal(fn () => $this->changes->apply($b, $second, 'manager:6', 'two')))->toBe(SettingException::STALE)
        ->and(afinaSettingRefusal(fn () => ($this->decide)([['provider' => 'nobody-known']])))->toBe(SettingException::INVALID)
        ->and(afinaRows('afina_document_issuer_rules', 'afina_setting_revisions'))->toBe($rows)
        ->and($this->store->rules('test')->rules[0]['provider'])->toBe('fakturoid');
});

it('takes a change back as a new version and wakes the orders waiting for rules', function () {
    ($this->save)([['provider' => 'zoho']]);
    $change = ($this->decide)([['match' => ['country' => ['CZ']], 'provider' => 'fakturoid']]);
    $waiting = $this->issuers->claim(afinaIssuerOrder(), 'zoho');
    $back = $this->changes->revert($change->id);
    $this->changes->apply($back, $this->changes->preview($back)->token, 'manager:5', 'back');

    expect($waiting->code)->toBe(IssuerDecision::NO_RULE)
        ->and($this->history->latest($this->key))->toMatchObject(['revision' => 3, 'value' => [['match' => [], 'provider' => 'zoho']]])
        ->and($this->history->latest($this->key)->changeId)->not->toBe($change->id)
        ->and($this->issuers->claim(afinaIssuerOrder(), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rulesRevision' => 3]);
});

it('versions a copy of the config file and refuses a previewed change while the file is used', function () {
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $preview = $this->changes->preview([new SettingProposal($this->key, [['provider' => 'zoho']])]);
    ($this->save)([['match' => [], 'provider' => 'fakturoid']], 'copy');

    expect($preview->toArray()['items'][0]['problem']['reason'] ?? $preview->toArray()['items'][0]['problem'] ?? null)->not->toBeNull()
        ->and(afinaSettingRefusal(fn () => $this->changes->apply([new SettingProposal($this->key, [['provider' => 'zoho']])], $preview->token, 'manager:5', 'x')))->not->toBeNull()
        ->and(array_map(static fn ($r) => [$r->revision, $r->managedBy], $this->history->revisions($this->key)))->toBe([[2, SettingState::MANAGER], [1, SettingState::FILE]])
        ->and($this->history->latest($this->key)->value)->toBe([['match' => [], 'provider' => 'fakturoid']]);
});

it('says what a change affects: waiting orders take it, decided ones keep theirs', function () {
    ($this->save)([['match' => ['country' => ['CZ']], 'provider' => 'zoho']]);
    $this->issuers->claim(afinaIssuerOrder('41'), 'zoho');
    ($this->save)([['provider' => 'zoho']], 'change');
    $this->issuers->claim(afinaIssuerOrder('42'), 'zoho');
    $this->issuers->claim(afinaIssuerOrder('43'), 'zoho');
    DB::table('afina_document_issuers')->where('local_id', '41')->update(['state' => 'unresolved', 'provider' => '']);
    $impact = collect($this->changes->preview([new SettingProposal($this->key, [['provider' => 'fakturoid']])])->toArray()['items'][0]['impact'])
        ->where('workflow', IssuerRuleSetting::WORKFLOW)->map(static fn (array $i) => [$i['area'], $i['effect'], $i['count']])->values()->all();

    expect($impact)->toBe([
        [SettingImpact::NEW_WORK, SettingImpact::NEW_VERSION, null],
        [SettingImpact::QUEUED, SettingImpact::NEW_VERSION, 1],
        [SettingImpact::QUEUED, SettingImpact::KEEPS_VERSION, null],
        [SettingImpact::ISSUED, SettingImpact::KEEPS_VERSION, 2],
    ]);
});

it('records nothing for a preview of an order', function () {
    ($this->save)([['provider' => 'zoho']]);
    DB::table('afina_setting_revisions')->delete();
    $rows = afinaRows('afina_setting_revisions', 'afina_document_issuers', 'afina_setting_uses');

    expect($this->issuers->preview(afinaIssuerOrder(), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rulesRevision' => null])
        ->and(afinaRows('afina_setting_revisions', 'afina_document_issuers', 'afina_setting_uses'))->toBe($rows);
});

it('keeps the version an operator replaced with the decision and forgets it on the order', function () {
    ($this->save)([['provider' => 'zoho']]);
    $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');
    $this->issuers->assign(afinaIssuerIdentity(), 'fakturoid', 'manager:5', 'contract');

    expect($this->issuers->assignment(afinaIssuerIdentity())->rulesRevision)->toBeNull()
        ->and(DB::table('afina_document_issuer_actions')->value('from_rules_revision'))->toBe(1);
});

it('records a direct write with its actor and reason, and a hidden-looking reason stays hidden', function () {
    $this->store->save('test', [['provider' => 'zoho']], 0, 'add', 'manager:7', 'contract, password=abcdef12');
    $change = $this->history->change($this->history->latest($this->key)->changeId);

    expect($change)->toMatchObject(['origin' => SettingDecision::DIRECT, 'actor' => 'manager:7'])
        ->and($change->reason)->not->toContain('abcdef12');
});

it('hides nothing of realistic rules, so they can be planned and taken back', function () {
    $rules = [
        ['match' => ['domain' => ['shop.example.com', 'www.my-very-long-shop-name-for-testing.example'], 'currency' => ['EUR', 'CZK'], 'buyer' => 'business'], 'provider' => 'efaktura'],
        ['match' => ['billing_country' => ['SK', 'CZ', 'AT'], 'delivery_country' => '*'], 'provider' => 'fakturoid'],
        ['provider' => 'zoho'],
    ];
    ($this->save)($rules);
    $plan = ($this->decide)([['provider' => 'zoho']], EffectiveDate::on('2027-01-16', 'Europe/Bratislava'));
    $first = $this->history->latest($this->key);
    $this->changes->cancel($plan->id, 'manager:5', 'not yet');
    ($this->save)([['provider' => 'zoho']], 'change');
    $back = $this->changes->proposal($this->key, $first->revision);
    $this->changes->apply([$back], $this->changes->preview([$back])->token, 'manager:5', 'back');

    expect($first->hidden)->toBe([])
        ->and($plan->status)->toBe(SettingChange::SCHEDULED)
        ->and($this->history->latest($this->key)->value)->toBe($first->value)
        ->and($this->store->rules('test')->rules)->toHaveCount(3);
});

it('gives the config file a row to lock before its rules are first recorded, so concurrent first claims queue', function () {
    AfinaIssuerRules::$rules = ['test' => [['provider' => 'fakturoid']]];
    $statements = [];
    // With the transaction level of the default connection: the row is made before the claim's transaction opens.
    DB::listen(static function ($query) use (&$statements) {
        $statements[] = DB::connection()->transactionLevel() . ' ' . $query->sql;
    });
    $first = static function (string $pattern) use (&$statements): ?int {
        return array_key_first(array_filter($statements, static fn (string $sql) => preg_match($pattern, $sql) === 1));
    };

    expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['owner' => 'fakturoid', 'rulesRevision' => 1])
        // insert or ignore (SQLite), insert ignore (MySQL), insert ... on conflict do nothing (PostgreSQL)
        ->and($first('/^0 insert (or ignore |ignore )?into [`"]afina_document_issuer_rules[`"]/'))->toBeInt()->toBeLessThan($first('/insert into [`"]afina_setting_revisions[`"]/'))
        ->and($this->issuers->claim(afinaIssuerOrder('43'), 'fakturoid'))->toMatchObject(['owner' => 'fakturoid', 'rulesRevision' => 1])
        ->and(DB::table('afina_document_issuer_rules')->get(['environment', 'rules', 'revision', 'updated_by'])->map(static fn ($row) => (array) $row)->all())
        ->toBe([['environment' => 'test', 'rules' => null, 'revision' => 0, 'updated_by' => null]])
        ->and($this->store->state('test'))->toMatchArray(['own' => false, 'revision' => 0, 'updated_by' => null, 'updated_at' => null])
        ->and($this->store->setting('test'))->toBe(AfinaIssuerRules::$rules)
        ->and($this->history->revisions($this->key))->toHaveCount(1)
        ->and($this->history->latest($this->key))->toMatchObject(['revision' => 1, 'managedBy' => SettingState::FILE, 'diff' => null]);

    // The row changes nothing for the first own list, which still starts from revision 0.
    ($this->save)([['provider' => 'zoho']]);

    expect($this->store->state('test'))->toMatchArray(['own' => true, 'revision' => 1])
        ->and($this->issuers->claim(afinaIssuerOrder('44'), 'zoho'))->toMatchObject(['owner' => 'zoho', 'rulesRevision' => 2]);
});

it('gives the settings paths a row to lock as well, and a page or an unlocked read writes none', function () {
    AfinaIssuerRules::$rules = ['test' => [['provider' => 'fakturoid']]];

    expect($this->setting->inForce('test'))->toMatchObject(['revision' => null])
        ->and($this->setting->read($this->key)->managedBy)->toBe(SettingState::FILE)
        ->and(DB::table('afina_document_issuer_rules')->count())->toBe(0);

    $locked = DB::transaction(fn () => $this->setting->read($this->key, true));

    expect($locked)->toMatchObject(['managedBy' => SettingState::FILE, 'version' => 0, 'value' => AfinaIssuerRules::$rules])
        ->and(DB::table('afina_document_issuer_rules')->pluck('environment')->all())->toBe(['test']);

    DB::table('afina_document_issuer_rules')->delete();
    $this->changes->observe();

    expect(DB::table('afina_document_issuer_rules')->pluck('environment')->all())->toBe(['test'])
        ->and($this->history->latest($this->key))->toMatchObject(['revision' => 1, 'managedBy' => SettingState::FILE])
        ->and($this->history->latest(IssuerRuleSetting::key('live')))->toBeNull();
});

it('still takes an environment without any rules as one that never had them', function () {
    AfinaIssuerRules::$rules = null;

    expect($this->setting->inForce('test', null, true))->toMatchObject(['revision' => 0, 'setting' => null])
        ->and($this->history->latest($this->key))->toBeNull()
        ->and($this->store->state('test'))->toMatchArray(['own' => false, 'revision' => 0]);
});
