<?php

require_once __DIR__ . '/../setup.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Setup\MappingNeed;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupCheck;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupException;
use Elcreator\aFina\Setup\SetupFinding;
use Elcreator\aFina\Setup\SetupHealth;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRow;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupState;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Running the setup checks and keeping their answers: failures, age, changed settings. */

/** A check that fails in run(), or already when asked for its scopes. */
final class AfinaBrokenCheck implements SetupCheck
{
    public function __construct(private string $key, private bool $inScopes = false)
    {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Broken';
    }

    public function scopes(): array
    {
        return $this->inScopes ? throw new LogicException(AFINA_MCP_MARKER) : [SetupScope::site()];
    }

    public function run(SetupScope $scope): SetupResult
    {
        throw new LogicException(AFINA_MCP_MARKER);
    }
}

beforeEach(function () {
    $this->app = afinaSetupBoot();
});

afterEach(fn () => Carbon::setTestNow());

it('keeps a check that fails as unknown, with the kind of error and not its text', function () {
    $checks = $this->app->make(SetupChecks::class);
    $checks->add(new AfinaBrokenCheck('broken_run'));
    $checks->add(new AfinaBrokenCheck('broken_scopes', true));
    afinaSetupDescribe(static fn () => throw new LogicException(AFINA_MCP_MARKER));
    afinaFakeConnection();

    expect(afinaSetupCodes('broken_run'))->toBe(['unknown:check_failed'])
        ->and(afinaSetupCodes('broken_scopes'))->toBe(['unknown:check_failed'])
        ->and(afinaSetupCodes('mappings'))->toBe(['unknown:package_failed'])
        ->and(json_encode(DB::table('afina_setup_results')->get()))->toContain('LogicException')->not->toContain(AFINA_MCP_MARKER)
        ->and(fn () => $checks->add(new AfinaBrokenCheck('broken_run')))->toThrow(SetupException::class);
});

it('shows an answer as out of date after a change or with age: a passed one becomes unknown, a gap stays', function () {
    afinaSetupDescribe(new PackageSetup(mappings: [new MappingNeed('tax_code', ['SK:23'])], syncs: [], questions: []));
    $id = afinaFakeConnection()->id();
    afinaSetupHealth()->run('console');

    Carbon::setTestNow(Carbon::now()->addMinutes(61));
    $old = afinaSetupStored('connection');
    expect([$old->stale, $old->status(), $old->result->status])->toBe([SetupRow::OLD, SetupStatus::UNKNOWN, SetupStatus::PASSED])
        ->and(afinaSetupStored('mappings')->status())->toBe(SetupStatus::BLOCKED)
        ->and(afinaSetupCodes('connection'))->toBe(['passed']);

    $this->app->make(MappingRepository::class)->put(new MappingChange('tax_code', 'SK:23', 'V23', $id, 'live'));
    $changed = afinaSetupStored('connection');
    expect([$changed->stale, $changed->status()])->toBe([SetupRow::CHANGED, SetupStatus::UNKNOWN])
        ->and(afinaSetupHealth()->runIfDue(15, 'schedule'))->toBeTrue()
        ->and(afinaSetupStored('mappings')->status())->toBe(SetupStatus::PASSED)
        ->and(afinaSetupHealth()->runIfDue(15, 'schedule'))->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addMinutes(16));
    expect(afinaSetupHealth()->runIfDue(15, 'schedule'))->toBeTrue();
});

it('keeps the answers of a run during which a setting changed as out of date', function () {
    $id = afinaFakeConnection()->id();
    $change = true;
    afinaSetupDescribe(function () use ($id, &$change) {
        if ($change) {
            $change = false;
            $this->app->make(MappingRepository::class)->put(new MappingChange('tax_code', 'SK:23', 'V23', $id, 'live'));
        }

        return new PackageSetup(mappings: [], syncs: [], questions: []);
    });
    afinaSetupHealth()->run('manager:5');
    expect(afinaSetupStored('connection')->stale)->toBe(SetupRow::CHANGED)->and(afinaSetupStored('connection')->status())->toBe(SetupStatus::UNKNOWN)
        ->and(afinaSetupHealth()->runIfDue(15, 'schedule'))->toBeTrue()
        ->and(afinaSetupStored('connection')->status())->toBe(SetupStatus::PASSED);
});

it('finishes when another run stored its answers meanwhile', function () {
    afinaFakeConnection();
    $again = true;
    afinaSetupDescribe(function () use (&$again) {
        if ($again) {
            $again = false;
            afinaSetupHealth()->run('schedule');
        }

        return new PackageSetup(mappings: [], syncs: [], questions: []);
    });
    $kept = afinaSetupHealth()->run('console');

    expect(DB::table('afina_setup_results')->count())->toBe($kept)->and(DB::table('afina_setup_results')->distinct()->pluck('ran_by')->all())->toBe(['console']);
});

it('takes answers for out of date when the present settings cannot be read', function () {
    afinaFakeConnection();
    afinaSetupHealth()->run('console');
    $blind = new class ($this->app) extends SetupState {
        public function current(): ?string
        {
            return null;
        }
    };
    $health = new SetupHealth($this->app->make(SetupChecks::class), $blind, afinaMcpLog());

    expect(array_filter($health->rows(), static fn (SetupRow $row) => $row->status() === SetupStatus::PASSED))->toBe([]);
});

it('notices a change of a status, of the rules and of the last check', function () {
    $state = new SetupState($this->app);
    $seen = [$state->current()];
    $id = afinaFakeConnection()->id();
    $seen[] = $state->current();
    $this->app->make(ConnectionRepository::class)->transitionStatus($id, 'paused');
    $seen[] = $state->current();
    $this->app->make(ConnectionRepository::class)->transitionStatus($id, 'active');
    Carbon::setTestNow(Carbon::now()->addMinute());
    afinaConnections()->test($id);
    $seen[] = $state->current();
    AfinaIssuerRules::$rules = ['live' => [['match' => [], 'provider' => 'x']]];
    $seen[] = $state->current();

    $mappings = $this->app->make(MappingRepository::class);
    $mappings->put(new MappingChange('tax_code', 'SK:23', 'V23', $id, 'live'));
    $seen[] = $state->current();
    Carbon::setTestNow(Carbon::now()->addMinute());
    DB::table('afina_mappings')->delete();
    $mappings->put(new MappingChange('tax_code', 'SK:5', 'V5', $id, 'live'));
    $seen[] = $state->current();

    expect(array_unique(array_filter($seen)))->toHaveCount(7)->and($state->current())->toBe(end($seen));
});

it('takes the answers for out of date once a consumer is paused or resumed, also by the delivery worker', function () {
    $state = new SetupState($this->app);
    $before = $state->current();
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'demo.orders', 'waits' => 3, 'updated_at' => Carbon::now()]);
    $waiting = $state->current();
    DB::table('afina_consumer_pauses')->update(['paused_at' => Carbon::now(), 'reason' => 'RATE_LIMITED']);
    $paused = $state->current();
    DB::table('afina_consumer_pauses')->update(['waits' => 9]);

    expect($before)->not->toBeNull()->and($waiting)->toBe($before)
        ->and($paused)->not->toBeNull()->not->toBe($before)->and($state->current())->toBe($paused);

    DB::table('afina_consumer_pauses')->update(['paused_at' => null, 'reason' => null]);
    expect($state->current())->toBe($before);
});

it('remembers since when an answer is the same and drops the answers of a connection that is gone', function () {
    $connection = afinaFakeConnection();
    afinaSetupHealth()->run('console');
    Carbon::setTestNow('2026-12-06 11:00:00');
    expect(afinaSetupRow('connection')->since->format('H:i'))->toBe('10:00');

    $this->app->make(ConnectionRepository::class)->transitionStatus($connection->id(), 'needs_reauth');
    expect(afinaSetupRow('connection')->since->format('H:i'))->toBe('11:00');

    $this->app->make(ConnectionRepository::class)->delete($connection->id(), $connection->configRevision());
    afinaSetupHealth()->run('console');
    expect(DB::table('afina_setup_results')->where('connection_id', $connection->id())->count())->toBe(0);
});

it('answers nothing before its table exists, and unknown for an unreadable row', function () {
    afinaSetupHealth()->run('console');

    // A JSON column of MySQL and PostgreSQL refuses text that is no JSON; SQLite stores it.
    foreach (['{"status":"passed"}', '{"status":"blocked","findings":[]}', ...(afinaOnServer() ? [] : ['x'])] as $damaged) {
        DB::table('afina_setup_results')->where('check_key', 'workers')->update(['result' => $damaged]);
        expect(afinaSetupStored('workers')->result->findings[0]->code ?? null)->toBe('result_unreadable', $damaged);
    }

    Schema::drop('afina_setup_results');
    $health = new SetupHealth($this->app->make(SetupChecks::class), new SetupState($this->app), afinaMcpLog());
    expect($health->rows())->toBe([])->and($health->runIfDue(15, 'schedule'))->toBeFalse()
        ->and(fn () => $health->run('console'))->toThrow(RuntimeException::class);
});

it('refuses findings that could mislead and masks what looks like a secret', function () {
    expect(fn () => new SetupFinding(SetupStatus::PASSED, 'fine', 'Fine.'))->toThrow(SetupException::class)
        ->and(fn () => new SetupFinding(SetupStatus::ATTENTION, 'late', 'Late.', deadline: new DateTimeImmutable()))->toThrow(SetupException::class)
        ->and(fn () => SetupTarget::url('javascript:alert(1)'))->toThrow(SetupException::class);

    $finding = new SetupFinding(SetupStatus::ATTENTION, 'leak', 'password=hunter2hunter2', action: 'aFina::setup.secret_missing_action', params: ['x' => 'Bearer abcdefghijklmnop']);
    expect(json_encode($finding->toArray()))->not->toContain('hunter2')->not->toContain('abcdefghijklmnop')->toContain('secret_missing_action')
        ->and(SetupFinding::fromArray($finding->toArray())->status)->toBe(SetupStatus::ATTENTION);

    $noted = SetupResult::of([], 'Refund by hand with password=hunter2hunter2', params: ['x' => 'Bearer abcdefghijklmnop'])->toArray();
    expect(json_encode([$noted, SetupResult::inapplicable('token=hunter2hunter2')->toArray()]))->not->toContain('hunter2')->not->toContain('abcdefghijklmnop')
        ->and($noted['note'])->toContain('Refund by hand')
        ->and(SetupResult::of([], 'aFina::setup.ok_mappings')->toArray()['note'])->toBe('aFina::setup.ok_mappings');
});

it('has an English text for everything its own checks say', function () {
    $lang = require afinaPath('lang/en/setup.php');
    $used = [];

    foreach ([...glob(afinaPath('src/Setup/Checks/*.php')), afinaPath('src/Setup/SetupHealth.php')] as $file) {
        // Every quoted word of two parts in the checks that is a finding has its text; other words are not in the list.
        preg_match_all("/'([a-z]+(?:_[a-z]+)+)'/", (string) file_get_contents($file), $words);
        preg_match_all("/aFina::setup\.([a-z_]*[a-z])'/", (string) file_get_contents($file), $keys);
        $used = [...$used, ...$words[1], ...$keys[1]];
    }

    $noText = ['pending_auth', 'needs_reauth', 'checked_at', 'config_revision', 'credentials_revision', 'evidence_days', 'late_minutes', 'consumer_id', 'next_at', 'created_at',
        'ran_at', 'ran_by', 'check_key', 'connection_id', 'afina_deliveries', 'afina_setup_results', 'decision_open', 'time_zone', 'business_zone'];
    // Their next action comes from the package.
    // decision_open has the question of the package as its text.
    $packageAction = ['permission_missing', 'refunds_off', 'refunds_refused', 'refunds_unverified', 'refunds_manual', 'feature_off'];

    foreach ([...array_diff(array_unique($used), $noText), 'issuer_rules_unset', 'issuer_rules_invalid'] as $key) {
        expect($lang)->toHaveKey($key);
        preg_match('/^(ok|none|check|affects)_(?!failed)|_action$/', $key) === 1 || in_array($key, $packageAction, true) || expect($lang)->toHaveKey($key . '_action');
    }

    foreach (array_keys($this->app->make(SetupChecks::class)->all()) as $check) {
        expect($lang)->toHaveKey('check_' . $check)->toHaveKey('affects_' . $check);
    }
});
