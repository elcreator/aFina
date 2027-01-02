<?php

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Connections\{AutomaticChecks,ConnectionCheck,ConnectionChecks,ConnectionRepository};
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Setup\Checks\ConnectionStatusCheck;
use Elcreator\aFina\Setup\SetupScope;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__) . '/connections.php';
require_once dirname(__DIR__) . '/finance.php';
require_once dirname(__DIR__) . '/setup.php';

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    Carbon::setTestNow('2027-02-10 10:00:00');
    $this->id = afinaFakeConnection()->id();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->checks = $this->app->make(ConnectionChecks::class);
    $this->row = fn () => DB::table('afina_connection_checks')->where('connection_id', $this->id)->first();
    $this->due = fn () => DB::table('afina_connection_checks')->where('connection_id', $this->id)->update(['next_ts' => Carbon::now()->getTimestamp()]);
});

afterEach(fn () => Carbon::setTestNow());

it('takes no outage for a success: degraded because unreachable is no success', function () {
    FakeConnector::$health = ['status' => 'degraded', 'message' => 'unreachable', 'checks' => ['reachable' => false]];
    $ok = ($this->row)()->ok_ts;
    Carbon::setTestNow('2027-02-20 10:00:00');
    ($this->due)();
    $this->app->make(AutomaticChecks::class)->run(10, 60);

    expect(($this->row)()->result)->toBe('no_answer')->and(($this->row)()->failures)->toEqual(1)->and(($this->row)()->ok_ts)->toEqual($ok);
});

it('takes no outage for a success: a payment provider that keeps ok but was not reachable is no success', function () {
    $health = new ProviderHealth(true, 'live', checks: ['secret_key' => true, 'reachable' => false], message: 'The provider did not answer the check.');
    $check = new ConnectionCheck($health->ok ? 'active' : 'error', $health->message, $health->checks); // as FinanceConnectionSource::check()

    expect((new ReflectionMethod(ConnectionChecks::class, 'result'))->invoke(null, $check, false))->toBe('no_answer');
});

it('does not let a late run discard the run that replaced it', function () {
    ($this->due)();
    $a = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
    $asked = $this->repo->get($this->id);
    Carbon::setTestNow(Carbon::now()->addSeconds(ConnectionChecks::LEASE + 1));
    $b = null;
    // Run B takes the expired claim between A's read of the row and A's write.
    DB::listen(function ($q) use (&$b) {
        if ($b === null && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'afina_connection_checks') && str_contains($q->sql, 'claim_token')) {
            $b = '';
            $b = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
        }
    });
    $this->checks->finish($a, $asked, new ConnectionCheck('active', 'old'), false);

    expect($b)->toBeString()->not->toBe('')
        ->and($this->checks->finish($b, $this->repo->get($this->id), new ConnectionCheck('error', 'new'), false))->toBe('no_answer');
});

it('reports a refused login when the key comes from the environment', function () {
    $c = $this->repo->get($this->id);
    DB::table('afina_connections')->where('id', $this->id)->update(['credentials' => null, 'config' => json_encode($c->config() + ['api_key_env' => 'X'])]);
    FakeConnector::$health = ['status' => 'needs_reauth', 'message' => '401'];
    ($this->due)();
    $this->app->make(AutomaticChecks::class)->run(10, 60);

    expect(($this->row)()->result)->toBe('refused');
});

it('keeps an earlier success after a test by hand that could not be made', function () {
    $setup = fn () => array_map(fn ($f) => $f->code, (new ConnectionStatusCheck($this->app))->run(SetupScope::connection($this->repo->get($this->id)))->findings);
    Carbon::setTestNow('2027-02-11 10:00:00');
    ($this->due)();
    $this->app->make(AutomaticChecks::class)->run(10, 60);
    expect($setup())->not->toContain('connection_unchecked');

    Carbon::setTestNow('2027-02-11 11:00:00');
    $c = $this->repo->get($this->id);
    $check = new ConnectionCheck('degraded', 'not called', [], false);
    $this->repo->recordCheck($this->id, $check->toArray() + ['config_revision' => $c->configRevision(), 'credentials_revision' => $c->credentialsRevision()], null);
    $this->checks->byHand($c, $check);

    expect($setup())->not->toContain('connection_unchecked');
});

it('goes by what a newer test by hand showed, not by the status it left', function (string $outcome, string $result, bool $confirmed) {
    $codes = fn () => array_map(fn ($f) => $f->code, (new ConnectionStatusCheck($this->app))->run(SetupScope::connection($this->repo->get($this->id)))->findings);
    Carbon::setTestNow('2027-02-11 10:00:00');
    ($this->due)();
    $this->app->make(AutomaticChecks::class)->run(10, 60);

    Carbon::setTestNow('2027-02-11 11:00:00');
    FakeConnector::$health = ['status' => 'active', 'outcome' => $outcome];
    afinaConnections()->test($this->id);

    expect($this->repo->get($this->id)->status())->toBe('active')
        ->and($this->checks->view($this->repo->get($this->id))['last']['result'])->toBe($result)
        ->and(in_array('connection_unchecked', $codes(), true))->toBe(!$confirmed)
        // A test that was not made leaves the earlier success as the evidence.
        ->and($this->checks->evidence($this->repo->get($this->id))['checked_at'])->toBe($confirmed ? '2027-02-11T10:00:00.000Z' : '2027-02-11T11:00:00.000Z');
})->with(['unreachable' => ['unreachable', 'no_answer', false], 'not asked' => ['not_asked', 'untestable', true]]);

it('reads a degraded check without an outcome from before the update as before', function (array $checks) {
    DB::table('afina_connection_checks')->delete();
    $c = $this->repo->get($this->id);
    $this->repo->recordCheck($this->id, ['status' => 'degraded', 'checked' => true, 'checks' => $checks,
        'config_revision' => $c->configRevision(), 'credentials_revision' => $c->credentialsRevision()], 'degraded');

    $codes = array_map(fn ($f) => $f->code, (new ConnectionStatusCheck($this->app))->run(SetupScope::connection($this->repo->get($this->id)))->findings);

    expect($codes)->toBe(['connection_degraded']);
})->with(['without checks' => [[]], 'with reachable false' => [['reachable' => false]]]);
