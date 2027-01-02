<?php

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Admin\ConnectionAdmin;
use Elcreator\aFina\Connections\CheckOutcome;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\AutomaticChecks;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionChecks;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Setup\Checks\ConnectionStatusCheck;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupState;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once dirname(__DIR__) . '/connections.php';
require_once dirname(__DIR__) . '/finance.php';
require_once dirname(__DIR__) . '/setup.php';

const AFINA_CHECK_START = '2027-02-10 10:00:00';

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    Carbon::setTestNow(AFINA_CHECK_START);
    $this->id = afinaFakeConnection()->id();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->checks = $this->app->make(ConnectionChecks::class);
    $this->run = fn (int $limit = 10, int $seconds = 60) => $this->app->make(AutomaticChecks::class)->run($limit, $seconds);
    $this->row = fn (?string $id = null) => DB::table('afina_connection_checks')->where('connection_id', $id ?? $this->id)->first();
    $this->due = function (?string $id = null) {
        DB::table('afina_connection_checks')->where('connection_id', $id ?? $this->id)->update(['next_ts' => Carbon::now()->getTimestamp()]);
    };
    $this->view = fn () => $this->checks->view($this->repo->get($this->id));
    $this->setup = fn () => (new ConnectionStatusCheck($this->app))->run(SetupScope::connection($this->repo->get($this->id)));
    $this->codes = fn () => array_map(static fn ($f) => $f->code, ($this->setup)()->findings);
    // Runs at the stored times of the next $tries tests.
    $this->tries = function (int $tries) {
        for ($i = 0; $i < $tries; $i++) {
            Carbon::setTestNow(Carbon::createFromTimestampUTC((int) ($this->row)()->next_ts));
            ($this->run)();
        }
    };
    $this->command = fn () => implode(' ', array_map(static fn ($part) => is_array($part) ? json_encode($part) : (string) $part,
        afinaRunCommand(new Elcreator\aFina\Console\ConnectionsCheckCommand(), [], $this->app->make(ConnectionChecks::class), $this->app->make(AutomaticChecks::class))));
    FakeConnector::$calls = 0;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('starts a payment after an automatic test of its connection failed', function (string $status) {
    $app = afinaFinanceBoot();
    $app->singleton(ConnectionSources::class);
    $app->make(ConnectionSources::class)->add(new class ($status) extends AbstractConnectionSource {
        public function __construct(private string $status)
        {
        }

        public function schemas(): array
        {
            return [new ConnectionSchema(MockPaymentProvider::ID, 'payment', ['live', 'test'], [], 'Mock')];
        }

        public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
        {
            return new ConnectionCheck($this->status, 'timeout');
        }
    });
    $id = afinaFinanceConnectionFor('test')->id();
    $app->make(ConnectionChecks::class)->plan();
    DB::table('afina_connection_checks')->update(['next_ts' => Carbon::now()->getTimestamp()]);
    $done = $app->make(AutomaticChecks::class)->run(10, 60);

    expect($done)->toMatchArray(['tested' => 2, 'failed' => 2])
        ->and($app->make(ConnectionRepository::class)->get($id)->status())->toBe('active')
        ->and(afinaFinancePayment(afinaFinancePay())->connection_id)->toBe($id);
})->with(['error', 'needs_reauth', 'pending_auth']);

it('leaves an active connection as it is after a failed automatic test', function (string $answer) {
    FakeConnector::$health = ['status' => $answer, 'message' => 'timeout'];
    $before = (array) DB::table('afina_connections')->where('id', $this->id)->first();
    ($this->tries)(8);

    expect((array) DB::table('afina_connections')->where('id', $this->id)->first())->toBe($before)
        ->and(FakeConnector::$calls)->toBe(8);
})->with(['error', 'needs_reauth', 'degraded']);

it('spreads the first tests over the interval and asks nothing before they are due', function () {
    for ($i = 0; $i < 20; $i++) {
        afinaFakeConnection("acme{$i}");
    }

    DB::table('afina_connection_checks')->delete();
    FakeConnector::$calls = 0;
    $now = Carbon::now()->getTimestamp();

    expect(($this->run)()['tested'])->toBe(0)->and(FakeConnector::$calls)->toBe(0);

    $times = DB::table('afina_connection_checks')->pluck('next_ts');
    expect($times)->toHaveCount(21)
        ->and($times->min())->toBeGreaterThan($now)
        ->and($times->max())->toBeLessThanOrEqual($now + 7 * 86400)
        ->and($times->max() - $times->min())->toBeGreaterThan(86400)
        // What was known before the table existed is kept.
        ->and(($this->row)()->ok_ts)->not->toBeNull();
});

it('repeats after 1 hour, 6 hours and then daily, and warns only after 3 tries over 3 days', function () {
    FakeConnector::$throw = new RuntimeException('Connection refused');
    ($this->due)();
    $start = Carbon::now()->getTimestamp();
    $seen = [];

    foreach (range(1, 6) as $try) {
        ($this->tries)(1);
        $seen[] = [(int) ($this->row)()->next_ts - Carbon::now()->getTimestamp(), ($this->view)()['warning']['code'] ?? null];
    }

    expect($seen)->toBe([[3600, null], [21600, null], [86400, null], [86400, null], [86400, null], [86400, 'unreachable']])
        ->and(($this->view)()['warning']['since'])->toBe('2027-02-10T10:00:00.000Z')
        ->and(Carbon::now()->getTimestamp() - $start)->toBe(3600 + 21600 + 3 * 86400)
        ->and(($this->view)()['last']['result'])->toBe('no_answer')
        ->and(($this->view)()['last_ok_at'])->toBe('2027-02-10T10:00:00.000Z')
        ->and(($this->codes)())->toBe(['connection_unreachable'])
        ->and($this->repo->get($this->id)->status())->toBe('active');

    FakeConnector::$throw = null;
    ($this->tries)(1);

    expect(($this->view)()['warning'])->toBeNull()
        ->and(($this->view)()['failed_tries'])->toBe(0)
        ->and(($this->view)()['last'])->toMatchArray(['by' => 'automatic', 'result' => 'ok'])
        ->and((int) ($this->row)()->next_ts - Carbon::now()->getTimestamp())->toBeGreaterThan(6 * 86400)->toBeLessThanOrEqual(7 * 86400)
        ->and(($this->codes)())->toBe([]);
});

it('ends a failing time before the threshold with one success', function () {
    FakeConnector::$throw = new RuntimeException('timeout');
    ($this->tries)(2);
    FakeConnector::$throw = null;
    ($this->tries)(1);

    expect(($this->row)())->failures->toEqual(0)->first_failed_ts->toBeNull()->failed_ts->toBeNull();
});

it('shows a refused login after the second refusal, also when the service then stops answering', function () {
    FakeConnector::$health = ['status' => 'needs_reauth', 'message' => '401'];
    ($this->tries)(1);
    expect(($this->view)()['warning'])->toBeNull()->and(($this->view)()['last']['result'])->toBe('refused');
    $first = ($this->view)()['last']['at'];

    ($this->tries)(1);
    expect(($this->view)()['warning'])->toBe(['code' => 'refused', 'since' => $first])
        ->and(($this->codes)())->toBe(['connection_refused'])
        ->and($this->repo->get($this->id)->status())->toBe('active');

    FakeConnector::$health = ['status' => 'error'];
    ($this->tries)(1);
    expect(($this->view)()['warning']['code'])->toBe('refused');

    FakeConnector::$health = ['status' => 'active'];
    ($this->tries)(1);
    expect(($this->view)()['warning'])->toBeNull()->and(($this->row)()->refused_ts)->toBeNull();
});

it('does not take one refusal among failures without an answer for a refused login', function () {
    FakeConnector::$health = ['status' => 'error'];
    ($this->tries)(1);
    FakeConnector::$health = ['status' => 'needs_reauth'];
    ($this->tries)(1);

    expect(($this->view)()['warning'])->toBeNull();
});

it('keeps no status a package sets during the test, and takes needs_reauth for a refused login', function () {
    FakeConnector::$health = ['status' => 'error', 'message' => 'revoked'];
    FakeConnector::$during = fn ($c) => $this->repo->transitionStatus($c->id(), 'needs_reauth', 'invalid_grant', ['active', 'degraded']);
    ($this->tries)(1);

    expect($this->repo->get($this->id)->status())->toBe('active')
        ->and(($this->view)()['last']['result'])->toBe('refused');

    // Only within the test.
    $this->repo->transitionStatus($this->id, 'needs_reauth', 'invalid_grant');
    expect($this->repo->get($this->id)->status())->toBe('needs_reauth');
});

it('never undoes a pause made during the test, whatever the package sets or stores', function (string $status, Closure $package) {
    $before = ($this->row)()->checked_ts;
    FakeConnector::$during = function ($c) use ($status, $package) {
        $this->app['db']->table('afina_connections')->where('id', $c->id())->update(['status' => $status]);
        $package->call($this, $c);
    };
    ($this->tries)(1);

    expect(FakeConnector::$calls)->toBe(1)
        ->and($this->repo->get($this->id)->status())->toBe($status)
        ->and(($this->row)()->checked_ts)->toBe($before);
})->with(['paused', 'disabled'])->with([
    'refused login' => [fn ($c) => $this->repo->transitionStatus($c->id(), 'needs_reauth', 'invalid_grant')],
    'works again' => [fn ($c) => $this->repo->transitionStatus($c->id(), 'active')],
    'stored settings' => [fn ($c) => $this->repo->upsert(new ConnectionChange($c->provider(), $c->type(), $c->environment(), $c->accountKey(), $c->status(), $c->config(), $c->configRevision()))],
]);

it('throws a success away when another worker moved the connection meanwhile', function (string $before, array $moves, string $after) {
    $put = fn (string $status) => $this->app['db']->table('afina_connections')->where('id', $this->id)
        ->update(['status' => $status, 'status_changed_at' => Carbon::now()->format('Y-m-d H:i:s.v')]);
    $put($before);
    FakeConnector::$during = function () use ($put, $moves) {
        foreach ($moves as $status) {
            Carbon::setTestNow(Carbon::now()->addSecond());
            $put($status);
        }
    };
    ($this->due)();
    $ok = ($this->row)()->ok_ts;

    expect(($this->run)()['dropped'])->toBe(1)
        ->and($this->repo->get($this->id)->status())->toBe($after)
        ->and(($this->row)())->claim_token->toBeNull()->ok_ts->toBe($ok);
})->with([
    'a newer error' => ['active', ['error'], 'error'],
    'an error that came back' => ['error', ['active', 'error'], 'error'],
]);

it('keeps a warning while the connection cannot be tested', function () {
    FakeConnector::$health = ['status' => 'needs_reauth'];
    ($this->tries)(2);
    $warned = ($this->view)()['warning'];
    expect($warned['code'])->toBe('refused');

    $asked = $this->repo->get($this->id);
    $token = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
    Carbon::setTestNow(Carbon::now()->addHours(6));
    $this->checks->finish($token, $asked, new ConnectionCheck('error', 'No package.', [], false), false);

    expect(($this->row)())->result->toBe('untestable')->refusals->toEqual(2)
        ->and((int) ($this->row)()->next_ts)->toBe(Carbon::now()->getTimestamp() + 21600)
        ->and(($this->view)()['warning'])->toBe($warned);
});

it('lets a check leave error for its own process only, whatever it stores meanwhile', function () {
    FakeConnector::$health = ['status' => 'error', 'message' => 'down'];
    afinaConnections()->test($this->id);
    $stored = fn () => (array) DB::table('afina_connections')->where('id', $this->id)->first(['status', 'status_reason', 'status_changed_at', 'health']);
    $before = $stored();
    $seen = [];
    FakeConnector::$during = function ($c) use (&$seen, $stored) {
        $seen[] = $this->repo->transitionStatus($c->id(), 'degraded', 'Testing again.', ['error'])->status();
        $seen[] = $this->repo->get($c->id())->status();
        $seen[] = $stored()['status'];

        // As a check that stores a setting with the status it was shown.
        $now = $this->repo->get($c->id());
        $seen[] = $this->repo->upsert(new ConnectionChange($now->provider(), $now->type(), $now->environment(), $now->accountKey(), $now->status(), $now->config(), $now->configRevision()))->status();
        $seen[] = $stored()['status'];
    };
    ($this->tries)(1);

    expect($seen)->toBe(['degraded', 'degraded', 'error', 'degraded', 'error'])
        ->and($stored())->toBe($before)
        ->and($this->repo->get($this->id)->status())->toBe('error');
});

it('shows a status somebody else set during the test, not the one of the test', function () {
    FakeConnector::$health = ['status' => 'error', 'message' => 'down'];
    afinaConnections()->test($this->id);
    $seen = null;
    FakeConnector::$during = function ($c) use (&$seen) {
        $this->repo->transitionStatus($c->id(), 'degraded', 'Testing again.', ['error']);
        DB::table('afina_connections')->where('id', $c->id())->update(['status' => 'paused']);
        $seen = $this->repo->get($c->id())->status();
    };
    ($this->tries)(1);

    expect($seen)->toBe('paused')->and($this->repo->get($this->id)->status())->toBe('paused');
});

it('takes a connection out of error after a success, as a test by hand does', function (string $answer, ?string $outcome) {
    FakeConnector::$health = ['status' => 'error', 'message' => 'down'];
    afinaConnections()->test($this->id);
    expect($this->repo->get($this->id)->status())->toBe('error');
    FakeConnector::$health = ['status' => $answer] + ($outcome === null ? [] : ['outcome' => $outcome]);
    ($this->tries)(1);

    expect($this->repo->get($this->id)->status())->toBe($answer)
        ->and($this->repo->lastCheck($this->id)['status'])->toBe($answer);
})->with(['active' => ['active', null], 'degraded but accepted' => ['degraded', 'accepted']]);

it('moves the next automatic test after one by hand and does not count pressing it again as another try', function () {
    FakeConnector::$health = ['status' => 'error'];
    ($this->tries)(1);
    Carbon::setTestNow(Carbon::now()->addMinutes(10));
    afinaConnections()->test($this->id);
    afinaConnections()->test($this->id);

    expect(($this->row)())->failures->toEqual(1)->checked_by->toBe('hand')
        ->and((int) ($this->row)()->next_ts)->toBe(Carbon::now()->getTimestamp() + 3600)
        // By hand the status follows as before.
        ->and($this->repo->get($this->id)->status())->toBe('error');

    FakeConnector::$health = ['status' => 'active'];
    afinaConnections()->test($this->id);
    expect(($this->row)())->failures->toEqual(0)
        ->and((int) ($this->row)()->next_ts)->toBeGreaterThan(Carbon::now()->getTimestamp() + 6 * 86400);
});

it('throws an outcome away when the connection changed during the test', function (Closure $change, ?string $status) {
    FakeConnector::$health = ['status' => 'error'];
    FakeConnector::$during = fn () => $change->call($this);
    Carbon::setTestNow(Carbon::createFromTimestampUTC((int) ($this->row)()->next_ts));

    expect(($this->run)())->toMatchArray(['tested' => 0, 'dropped' => 1, 'waiting' => 0]);

    if ($status === null) {
        expect(($this->row)())->toBeNull();

        return;
    }

    expect($this->repo->get($this->id)->status())->toBe($status)
        ->and(($this->row)())->failures->toEqual(0)->result->toBe('ok')->claim_token->toBeNull()
        ->and((int) ($this->row)()->next_ts)->toBe(Carbon::now()->getTimestamp() + 3600);
})->with([
    'paused' => [fn () => $this->repo->transitionStatus($this->id, 'paused'), 'paused'],
    'disabled' => [fn () => $this->repo->transitionStatus($this->id, 'disabled'), 'disabled'],
    'deleted' => [fn () => $this->repo->delete($this->id, $this->repo->get($this->id)->configRevision()), null],
    'keys' => [fn () => $this->repo->replaceCredentials($this->id, $this->repo->get($this->id)->credentialsRevision(), ['api_key' => 'another-key']), 'active'],
    'settings' => [fn () => DB::table('afina_connections')->where('id', $this->id)->increment('config_revision'), 'active'],
]);

it('keeps the outcome of a test by hand made during an automatic one', function () {
    FakeConnector::$health = ['status' => 'error'];
    FakeConnector::$during = function () {
        FakeConnector::$during = null;
        FakeConnector::$health = ['status' => 'active'];
        afinaConnections()->test($this->id);
    };
    Carbon::setTestNow(Carbon::createFromTimestampUTC((int) ($this->row)()->next_ts));

    expect(($this->run)()['dropped'])->toBe(1)
        ->and(($this->row)())->checked_by->toBe('hand')->result->toBe('ok');
});

it('never puts an automatic success over a test by hand that is just being stored', function () {
    ($this->due)();
    $token = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
    $asked = $this->repo->get($this->id);
    $tried = false;
    // The automatic test ends as soon as anything of the one by hand can be seen by others.
    DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, function () use (&$tried, $token, $asked) {
        if (!$tried && DB::transactionLevel() === 0 && $this->repo->lastCheck($this->id)['status'] === 'error') {
            $tried = true;
            expect($this->checks->finish($token, $asked, new ConnectionCheck('active', 'older', []), false))->toBeNull();
        }
    });
    FakeConnector::$health = ['status' => 'error'];
    afinaConnections()->test($this->id);

    expect($tried)->toBeTrue()->and($this->repo->get($this->id)->status())->toBe('error')
        ->and($this->repo->lastCheck($this->id)['status'])->toBe('error')
        ->and(($this->row)())->checked_by->toBe('hand')->result->toBe('no_answer');
});

it('lets one run take a connection and picks it up again after a run that died', function () {
    ($this->due)();
    $next = (int) ($this->row)()->next_ts;
    $token = $this->checks->claim($this->id, $next);

    expect($token)->not->toBeNull()
        ->and($this->checks->claim($this->id, $next))->toBeNull()
        ->and(($this->run)()['tested'])->toBe(0)
        ->and(($this->view)()['next']['state'])->toBe('running');

    $asked = $this->repo->get($this->id);
    Carbon::setTestNow(Carbon::now()->addSeconds(ConnectionChecks::LEASE));
    expect(($this->view)()['next']['state'])->toBe('due')
        ->and(($this->run)()['tested'])->toBe(1)
        // The late answer of the run thought dead.
        ->and($this->checks->finish($token, $asked, ConnectionCheck::failed('late'), false))->toBeNull()
        ->and(($this->row)()->result)->toBe('ok');
});

it('tests once after the scheduler stood still for a month', function () {
    Carbon::setTestNow(Carbon::now()->addDays(31));
    expect(($this->view)()['next'])->toMatchArray(['state' => 'due'])
        ->and(($this->codes)())->toBe(['connection_check_old']);
    ($this->run)();
    ($this->run)();

    expect(FakeConnector::$calls)->toBe(1)
        ->and(($this->view)()['next']['state'])->toBe('planned')
        ->and(($this->codes)())->toBe([]);
});

it('tests a limited number per run, the longest due first, and says how many wait', function () {
    $other = afinaFakeConnection('other')->id();
    $third = afinaFakeConnection('third')->id();
    FakeConnector::$calls = 0;
    ($this->due)($third);
    Carbon::setTestNow(Carbon::now()->addMinute());
    ($this->due)($other);
    ($this->due)();

    expect(($this->run)(1))->toMatchArray(['tested' => 1, 'waiting' => 2])
        ->and(($this->row)($third)->checked_by)->toBe('automatic')
        ->and(($this->run)(10, 0))->toMatchArray(['tested' => 0, 'waiting' => 2])
        ->and(($this->run)())->toMatchArray(['tested' => 2, 'waiting' => 0]);
});

it('keeps testing the others when one outcome cannot be stored', function () {
    $other = afinaFakeConnection('other')->id();
    ($this->due)();
    ($this->due)($other);
    $broken = false;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$broken) {
        if (!$broken && str_contains($sql, 'afina_connection_checks') && str_starts_with($sql, 'update') && in_array('automatic', $bindings, true)) {
            $broken = true;

            throw new RuntimeException('disk full');
        }
    });

    expect(($this->run)())->toMatchArray(['tested' => 1, 'dropped' => 1]);
});

it('plans anew after the interval changed, but not for a failing connection', function () {
    $failing = afinaFakeConnection('failing')->id();
    FakeConnector::$health = ['status' => 'error'];
    ($this->due)($failing);
    ($this->run)();
    $before = ($this->row)($failing)->next_ts;
    $this->app['config']->set('cms.settings.aFina.connection_checks.interval_days', 1);
    ($this->run)();

    expect((int) ($this->row)()->next_ts)->toBe((int) ($this->row)()->checked_ts + 86400)
        ->and(($this->row)($failing)->next_ts)->toEqual($before);

    // Shorter than the time since the last test: spread, not all at once.
    Carbon::setTestNow(Carbon::now()->addDays(3));
    DB::table('afina_connection_checks')->where('connection_id', $this->id)->update(['interval_days' => 7, 'next_ts' => Carbon::now()->addDays(4)->getTimestamp()]);
    ($this->run)();
    expect((int) ($this->row)()->next_ts)->toBeGreaterThan(Carbon::now()->getTimestamp())->toBeLessThanOrEqual(Carbon::now()->addDay()->getTimestamp());
});

it('tests nothing while switched off, shows no warning then, and goes on afterwards', function () {
    FakeConnector::$health = ['status' => 'error'];
    ($this->tries)(7);
    expect(($this->view)()['warning'])->not->toBeNull();
    $calls = FakeConnector::$calls;
    $this->app['config']->set('cms.settings.aFina.connection_checks.enabled', false);
    Carbon::setTestNow(Carbon::now()->addDays(2));
    $artisan = ($this->command)();

    expect($artisan)->toContain('switched off')
        ->and(FakeConnector::$calls)->toBe($calls)
        ->and(($this->view)())->toMatchArray(['next' => ['state' => 'off', 'at' => null], 'warning' => null])
        ->and(($this->view)()['last']['result'])->toBe('no_answer');

    $this->app['config']->set('cms.settings.aFina.connection_checks.enabled', true);
    expect(($this->command)())->toContain('tested 1, failed 1');
});

it('does not test a connection that is not in use', function (string $status) {
    DB::table('afina_connections')->where('id', $this->id)->update(['status' => $status]);
    ($this->due)();
    ($this->run)();

    expect(FakeConnector::$calls)->toBe(0)->and(($this->view)()['next'])->toBe(['state' => 'status', 'at' => null]);
})->with(['disabled', 'paused', 'pending_auth', 'needs_reauth']);

it('waits for the end of a rate limit', function () {
    ($this->due)();
    $this->repo->throttle($this->id, Carbon::now()->addHours(2));
    ($this->run)();

    expect(FakeConnector::$calls)->toBe(0)
        ->and((int) ($this->row)()->next_ts)->toBe(Carbon::now()->getTimestamp() + 7201)
        ->and(($this->row)()->failures)->toEqual(0);
});

it('asks nothing when the connection was paused or rate limited while it was taken', function (array $change, int $wait) {
    ($this->due)();
    $done = false;
    DB::listen(function ($query) use (&$done, $change) {
        if (!$done && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'claim_token')) {
            $done = true;
            DB::table('afina_connections')->where('id', $this->id)->update($change);
        }
    });
    ($this->run)();

    expect($done)->toBeTrue()->and(FakeConnector::$calls)->toBe(0)
        ->and(($this->row)()->claim_token)->toBeNull()
        ->and((int) ($this->row)()->next_ts)->toBe(Carbon::now()->getTimestamp() + $wait)
        ->and(($this->row)()->failures)->toEqual(0);
})->with([
    'paused' => [['status' => 'paused'], 3600],
    'disabled' => [['status' => 'disabled'], 3600],
    'rate limited' => [['throttled_until' => '2027-02-10 12:00:00.000'], 7201],
]);

it('says that a package without a check cannot be tested', function () {
    $this->app->make(ConnectionSources::class)->add(new class () extends AbstractConnectionSource {
        public function schemas(): array
        {
            return [new ConnectionSchema('silent', 'erp', ['live'], [], 'Silent')];
        }

        public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
        {
            return null;
        }
    });
    $id = afinaConnections()->create('silent', '', 'live', 'one')->connection->id();
    ($this->due)($id);
    ($this->run)();

    expect(($this->row)($id))->result->toBe('untestable')->checked_by->toBe('automatic')->ok_ts->toBeNull()
        ->and($this->repo->get($id)->status())->toBe('active');
});

it('relies in the setup check on the newest success, and not after the settings changed', function () {
    Carbon::setTestNow(Carbon::now()->addDays(29));
    ($this->run)();
    Carbon::setTestNow(Carbon::now()->addDays(20));
    FakeConnector::$health = ['status' => 'error'];
    ($this->run)();
    expect(($this->codes)())->toBe([]);

    DB::table('afina_connections')->where('id', $this->id)->increment('config_revision');
    expect(($this->codes)())->toBe(['connection_changed']);
});

it('makes stored setup answers out of date after an automatic test', function () {
    afinaSetupBoot();
    $this->app = Illuminate\Container\Container::getInstance();
    $id = afinaFakeConnection('fresh')->id();
    $before = (new SetupState($this->app))->current();
    Carbon::setTestNow(Carbon::createFromTimestampUTC((int) DB::table('afina_connection_checks')->where('connection_id', $id)->value('next_ts')));
    $this->app->make(AutomaticChecks::class)->run(10, 60);

    expect($before)->not->toBeNull()->and((new SetupState($this->app))->current())->not->toBe($before);
});

it('shows the tests in the list, on the edit panel and to agents', function () {
    FakeConnector::$health = ['status' => 'error', 'message' => 'Connection timed out'];
    ($this->tries)(1);
    $tests = (new ConnectionAdmin($this->app, new Elcreator\aFina\Admin\Access(7), null))->view($this->repo->get($this->id))['tests'];
    $list = afinaManagerGet(['tab' => 'connections'])->getContent();
    $edit = afinaManagerGet(['tab' => 'connections', 'edit' => $this->id])->getContent();

    expect($tests)->toMatchArray(['failed_tries' => 1, 'warning' => null])
        ->and($tests['next']['state'])->toBe('planned')
        ->and($list)->toContain('automatically: no usable answer')->toContain('Connection timed out')->toContain('Last worked:')->toContain('Next automatic test:')
        ->and(substr_count($edit, 'Next automatic test:'))->toBe(2);
});

it('works as before on a site that is not migrated', function () {
    Schema::drop('afina_connection_checks');
    $this->app->forgetInstance(ConnectionChecks::class);
    $fresh = $this->app->make(ConnectionChecks::class);

    expect(($this->command)())->toContain('migrations')
        ->and(afinaConnections()->test($this->id)->connection->status())->toBe('active')
        ->and($fresh->view($this->repo->get($this->id)))->toBeNull()
        ->and($fresh->evidence($this->repo->get($this->id))['status'])->toBe('active')
        ->and(afinaManagerGet(['tab' => 'connections'])->getStatusCode())->toBe(200);
    $this->repo->delete($this->id, $this->repo->get($this->id)->configRevision());
    expect(DB::table('afina_connections')->where('id', $this->id)->exists())->toBeFalse();
});

it('schedules the command every five minutes and lets a dead run block it for minutes only', function () {
    afinaSchedule($this->app);
    $provider = new Elcreator\aFina\aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    Illuminate\Console\Application::forgetBootstrappers();
    $events = afinaScheduled($this->app, 'afina:connections:check');

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('*/5 * * * *')->and($events[0]->expiresAt)->toBe(20);
});

it('shows the tests of a connection in the Setup tab', function () {
    $this->app = afinaSetupBoot();
    afinaFakeConnection('setup');
    afinaSetupHealth()->run('console');
    $html = afinaManagerGet(['tab' => 'setup'])->getContent();

    expect(substr_count($html, 'Next automatic test:'))->toBe(1)->and($html)->toContain('by hand: it works');
});

it('leaves a connection in error to the run that took over, also when the late one saw it work', function () {
    FakeConnector::$health = ['status' => 'error', 'message' => 'down'];
    afinaConnections()->test($this->id);
    ($this->due)();
    $a = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
    $asked = $this->repo->get($this->id);
    Carbon::setTestNow(Carbon::now()->addSeconds(ConnectionChecks::LEASE + 1));
    $b = null;
    // The other run takes the expired claim between the late run's read and its write.
    DB::listen(function ($q) use (&$b) {
        if ($b === null && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'afina_connection_checks') && str_contains($q->sql, 'claim_token')) {
            $b = '';
            $b = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
        }
    });

    expect($this->checks->finish($a, $asked, new ConnectionCheck('active', 'old'), false))->toBeNull()
        ->and($b)->toBeString()->not->toBe('')
        ->and(($this->row)()->claim_token)->toBe($b)
        ->and($this->repo->get($this->id)->status())->toBe('error');
});

it('ends a claim with a test by hand', function () {
    ($this->due)();
    $token = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
    $asked = $this->repo->get($this->id);
    afinaConnections()->test($this->id);

    expect(($this->row)()->claim_token)->toBeNull()
        ->and($this->checks->finish($token, $asked, new ConnectionCheck('active', 'late'), false))->toBeNull()
        ->and(($this->row)()->checked_by)->toBe('hand');
});

it('keeps a failed test by hand over an earlier automatic success, but not one that was never made', function (bool $made, string $status) {
    Carbon::setTestNow(Carbon::now()->addDay());
    ($this->due)();
    ($this->run)();
    Carbon::setTestNow(Carbon::now()->addHour());
    $connection = $this->repo->get($this->id);
    $check = new ConnectionCheck($made ? 'error' : 'degraded', 'by hand', [], $made);
    $this->repo->recordCheck($this->id, $check->toArray() + ['config_revision' => $connection->configRevision(), 'credentials_revision' => $connection->credentialsRevision()], null);
    $this->checks->byHand($connection, $check);

    $evidence = $this->checks->evidence($this->repo->get($this->id));
    expect([$evidence['checked'], $evidence['status']])->toBe([true, $status]);

    // A success of other settings says nothing about the present ones.
    DB::table('afina_connections')->where('id', $this->id)->increment('config_revision');
    $connection = $this->repo->get($this->id);
    $this->repo->recordCheck($this->id, $check->toArray() + ['config_revision' => $connection->configRevision(), 'credentials_revision' => $connection->credentialsRevision()], null);
    expect($this->checks->evidence($connection)['status'])->toBe($made ? 'error' : 'degraded');
})->with(['made and failed' => [true, 'error'], 'not made' => [false, 'active']]);

it('reads the outcome of a check from what the package said, else from the status and the checks', function (ConnectionCheck $check, ?CheckOutcome $outcome) {
    expect($check->outcome())->toBe($outcome)->and($check->toArray()['outcome'])->toBe($outcome?->value);
})->with([
    'explicit wins' => [new ConnectionCheck('error', checked: false, checks: ['reachable' => false], outcome: CheckOutcome::Refused), CheckOutcome::Refused],
    'not asked' => [new ConnectionCheck('active', checked: false), CheckOutcome::NotAsked],
    'not reachable' => [new ConnectionCheck('active', checks: ['reachable' => false]), CheckOutcome::Unreachable],
    'active' => [new ConnectionCheck('active'), CheckOutcome::Accepted],
    'reachable not told' => [new ConnectionCheck('active', checks: ['reachable' => null]), CheckOutcome::Accepted],
    'needs_reauth' => [new ConnectionCheck('needs_reauth'), CheckOutcome::Refused],
    'pending_auth' => [new ConnectionCheck('pending_auth'), CheckOutcome::Misconfigured],
    'error' => [new ConnectionCheck('error'), CheckOutcome::Unreachable],
    'degraded' => [new ConnectionCheck('degraded'), null],
]);

it('keeps the outcome of a payment health check through arrays and later failures', function () {
    $health = new ProviderHealth(false, outcome: CheckOutcome::Refused);

    expect(ProviderHealth::fromArray($health->toArray())->outcome)->toBe(CheckOutcome::Refused)
        ->and($health->failed('account', 'x')->outcome)->toBe(CheckOutcome::Refused)
        ->and(ProviderHealth::fromArray(['ok' => true, 'outcome' => 'nonsense'])->outcome)->toBeNull()
        ->and(ProviderHealth::fromArray(['ok' => true, 'outcome' => 5])->outcome)->toBeNull()
        // The wrong account or environment is no success.
        ->and((new ProviderHealth(true, outcome: CheckOutcome::Accepted))->failed('account', 'x')->outcome)->toBeNull();
});

it('takes a degraded answer without an outcome neither for a success nor for a failure', function () {
    FakeConnector::$health = ['status' => 'needs_reauth'];
    ($this->tries)(2);
    $warned = ($this->view)()['warning'];
    FakeConnector::$health = ['status' => 'error'];
    afinaConnections()->test($this->id);
    $ok = ($this->row)()->ok_ts;
    FakeConnector::$health = ['status' => 'degraded', 'message' => 'timeout'];
    ($this->tries)(1);

    expect(($this->view)()['last']['result'])->toBe('unclear')
        ->and(($this->row)())->ok_ts->toBe($ok)->refusals->toEqual(2)
        ->and((int) ($this->row)()->next_ts - Carbon::now()->getTimestamp())->toBeGreaterThan(0)->toBeLessThanOrEqual(86400)
        ->and($this->repo->get($this->id)->status())->toBe('error')
        ->and($warned['code'])->toBe('refused')
        ->and(($this->view)()['warning']['code'])->toBe('refused')
        ->and(afinaManagerGet(['tab' => 'connections'])->getContent())->toContain('the package did not say whether the service answered');
});

it('warns of a payment key refused twice and takes a plain failure for no answer', function (?CheckOutcome $outcome, string $result, ?string $warning) {
    $provider = new class () implements PaymentProviderInterface {
        public static ?CheckOutcome $outcome = null;

        public function manifest(): ProviderManifest
        {
            return new ProviderManifest('fakepay', 'Fake pay', '1.0', 'afina/tests', '1.0.0', [], ['EUR'], ['card'], [ProviderManifest::CAPABILITY_CREATE], sandbox: true);
        }

        public function health(Elcreator\aFina\Connections\ConnectionInterface $connection): ProviderHealth
        {
            return new ProviderHealth(false, message: 'no', outcome: self::$outcome);
        }

        public function create(PaymentRequest $request): PaymentResult
        {
            throw new LogicException('Not called.');
        }
    };
    $provider::$outcome = $outcome;
    $this->app->make(ProviderRegistry::class)->registerProvider($provider->manifest(), $provider::class);
    $id = $this->repo->upsert(new ConnectionChange('fakepay', 'payment', 'test', 'acct', 'active'))->id();
    $this->checks->plan();
    ($this->due)($id);
    ($this->run)();
    expect($this->checks->view($this->repo->get($id))['warning'])->toBeNull();
    Carbon::setTestNow(Carbon::createFromTimestampUTC((int) ($this->row)($id)->next_ts));
    ($this->run)();

    expect(($this->row)($id)->result)->toBe($result)
        ->and($this->checks->view($this->repo->get($id))['warning']['code'] ?? null)->toBe($warning)
        ->and($this->repo->get($id)->status())->toBe('active');
})->with(['refused' => [CheckOutcome::Refused, 'refused', 'refused'], 'plain' => [null, 'no_answer', null]]);

it('takes an accepted login with a failing status for no success', function () {
    $ok = ($this->row)()->ok_ts;
    Carbon::setTestNow(Carbon::now()->addDay());
    ($this->due)();
    $token = $this->checks->claim($this->id, (int) ($this->row)()->next_ts);
    $check = new ConnectionCheck('error', 'x', outcome: CheckOutcome::Accepted);

    expect($this->checks->finish($token, $this->repo->get($this->id), $check, false))->toBe('no_answer')
        ->and(($this->row)()->ok_ts)->toBe($ok);
});

it('records a degraded answer by hand as unclear and still sets its status', function () {
    FakeConnector::$health = ['status' => 'degraded'];
    afinaConnections()->test($this->id);

    expect($this->repo->get($this->id)->status())->toBe('degraded')->and(($this->row)()->result)->toBe('unclear');
});

it('warns of a refused key from the environment after the second refusal and keeps the status', function () {
    $config = $this->repo->get($this->id)->config() + ['api_key_env' => 'X'];
    DB::table('afina_connections')->where('id', $this->id)->update(['credentials' => null, 'config' => json_encode($config)]);
    FakeConnector::$health = ['status' => 'needs_reauth', 'message' => '401'];
    ($this->tries)(2);

    expect(($this->view)()['warning']['code'])->toBe('refused')
        ->and($this->repo->get($this->id)->status())->toBe('active');
});

it('defers only the next test for a rate limit reported during one', function (int $minutes, int $wait) {
    $seen = null;
    FakeConnector::$health = ['status' => 'error', 'message' => '429'];
    FakeConnector::$during = function ($c) use (&$seen, $minutes) {
        $this->repo->throttle($c->id(), Carbon::now()->addMinutes($minutes));
        $this->repo->throttle($c->id(), Carbon::now()->addMinute());
        $this->repo->throttle($c->id(), null);
        $seen = $this->repo->get($c->id())->throttledUntil()?->getTimestamp();
    };
    ($this->due)();
    $now = Carbon::now()->getTimestamp();

    expect(($this->run)())->toMatchArray(['tested' => 1, 'failed' => 1])
        ->and($seen)->toBe($now + $minutes * 60)
        ->and($this->repo->get($this->id)->throttledUntil())->toBeNull()
        ->and((int) ($this->row)()->next_ts)->toBe($now + $wait);

    // Outside a test the window is stored as before.
    expect($this->repo->throttle($this->id, Carbon::now()->addHour())->isThrottled())->toBeTrue();
})->with(['a long window' => [120, 7201], 'one shorter than the pause' => [10, 3600]]);

it('keeps the reported rate limit when the outcome of the test is thrown away', function () {
    FakeConnector::$during = function ($c) {
        $this->repo->throttle($c->id(), Carbon::now()->addHours(2));
        DB::table('afina_connections')->where('id', $c->id())->update(['config_revision' => 99]);
    };
    ($this->due)();

    expect(($this->run)()['dropped'])->toBe(1)
        ->and((int) ($this->row)()->next_ts)->toBe(Carbon::now()->getTimestamp() + 7201);
});

it('keeps a stored secret too short to mask out of the test history and its answers', function (string $how) {
    // Synthetic: three characters that occur in no id, time or markup.
    $short = 'q~j';
    $this->repo->replaceCredentials($this->id, $this->repo->get($this->id)->credentialsRevision(), ['pin' => $short]);
    FakeConnector::$health = ['status' => 'error', 'message' => "Login with {$short} timed out", 'echo' => "sent {$short}"];

    if ($how === 'automatic') {
        ($this->due)();
        ($this->run)();
    } else {
        afinaConnections()->test($this->id);
    }

    $admin = new ConnectionAdmin($this->app, new Elcreator\aFina\Admin\Access(7), null);
    $answers = json_encode([($this->row)(), $this->repo->lastCheck($this->id), ($this->view)(), $admin->view($this->repo->get($this->id)), ($this->setup)()], JSON_THROW_ON_ERROR);
    $pages = afinaManagerGet(['tab' => 'connections'])->getContent() . afinaManagerGet(['tab' => 'connections', 'edit' => $this->id])->getContent();

    expect($answers)->not->toContain($short)
        ->and($pages)->not->toContain($short)
        ->and(($this->view)()['last'])->toMatchArray(['result' => 'no_answer', 'message' => '********']);

    FakeConnector::$health = ['status' => 'error', 'message' => 'timeout'];
    afinaConnections()->test($this->id);

    expect(($this->view)()['last']['message'])->toBe('timeout');
})->with(['automatic', 'by hand']);

it('keeps the success from before the update when the first test by hand after it fails', function (bool $credentialsChange) {
    // As after the migration, before the scheduler planned anything.
    DB::table('afina_connection_checks')->delete();
    Carbon::setTestNow(Carbon::now()->addDay());
    FakeConnector::$health = ['status' => 'error', 'message' => 'timeout'];

    if ($credentialsChange) {
        FakeConnector::$during = function ($c) {
            FakeConnector::$during = null;
            $this->repo->replaceCredentials($c->id(), $this->repo->get($c->id())->credentialsRevision(), ['api_key' => 'another' . '-key']);
        };
    }

    afinaConnections()->test($this->id);

    expect(($this->view)()['last'])->toMatchArray(['at' => '2027-02-11T10:00:00.000Z', 'by' => 'hand', 'result' => 'no_answer'])
        ->and(($this->view)()['last_ok_at'])->toBe('2027-02-10T10:00:00.000Z')
        ->and($this->checks->evidence($this->repo->get($this->id)))->toMatchArray(['status' => 'error', 'checked_at' => '2027-02-11T10:00:00.000Z']);
})->with(['as asked' => false, 'with the credentials changed during the check' => true]);

it('does not take a short OAuth scope for a secret in what a check says', function () {
    $this->repo->replaceOAuthCredentials($this->id, ['oauth_scope' => 'api']);
    FakeConnector::$health = ['status' => 'error', 'message' => 'The api timed out'];
    afinaConnections()->test($this->id);

    expect(($this->view)()['last']['message'])->toBe('The api timed out');
});

it('keeps a stored secret out of the operation record of a payment health check', function (bool $throws) {
    $provider = new class () implements PaymentProviderInterface {
        public static bool $throws = false;

        public function manifest(): ProviderManifest
        {
            return new ProviderManifest('fakepay', 'Fake pay', '1.0', 'afina/tests', '1.0.0', [], ['EUR'], ['card'], [ProviderManifest::CAPABILITY_CREATE], sandbox: true);
        }

        public function health(Elcreator\aFina\Connections\ConnectionInterface $connection): ProviderHealth
        {
            if (self::$throws) {
                throw new RuntimeException('Login with q~j timed out');
            }

            return new ProviderHealth(false, checks: ['echo' => 'sent q~j', 'q~j' => false, 'plain' => 'kept'], message: 'Login with q~j timed out');
        }

        public function create(PaymentRequest $request): PaymentResult
        {
            throw new LogicException('Not called.');
        }
    };
    $provider::$throws = $throws;
    $this->app->make(ProviderRegistry::class)->registerProvider($provider->manifest(), $provider::class);
    $id = $this->repo->upsert(new ConnectionChange('fakepay', 'payment', 'test', 'acct', 'active'))->id();
    // Synthetic: three characters that occur in no id, time or markup.
    $this->repo->replaceCredentials($id, 0, ['pin' => 'q~j']);
    $this->checks->plan();
    ($this->due)($id);
    ($this->run)();

    $operation = DB::table('afina_operations')->where('scope', 'finance.provider.health')->where('connection_id', $id)->first();

    expect((string) $operation->result . $operation->last_error)->not->toContain('q~j')
        ->and($operation->state)->toBe($throws ? 'unknown' : 'succeeded')
        ->and(($this->row)($id)->result)->toBe('no_answer')
        ->and($this->repo->get($id)->status())->toBe('active');

    if (!$throws) {
        expect(json_decode($operation->result, true)['checks']['plain'])->toBe('kept');
    }
})->with(['returned' => false, 'thrown' => true]);

it('masks a token issued during the check and the one it replaced', function () {
    // Synthetic, and of a form only the stored values give away.
    [$old, $new] = ['old-grant.fixture', 'new-grant.fixture'];
    $this->repo->replaceOAuthCredentials($this->id, ['access_token' => $old]);
    $revision = $this->repo->get($this->id)->credentialsRevision();
    FakeConnector::$during = fn ($c) => $this->repo->replaceOAuthCredentials($c->id(), ['access_token' => $new]);
    FakeConnector::$health = ['status' => 'error', 'message' => "Refused {$old} and then {$new}"];
    ($this->due)();

    expect(($this->run)()['tested'])->toBe(1)
        ->and($this->repo->get($this->id)->credentialsRevision())->toBe($revision)
        ->and(($this->view)()['last']['result'])->toBe('no_answer');

    $admin = new ConnectionAdmin($this->app, new Elcreator\aFina\Admin\Access(7), null);
    $answers = json_encode([($this->row)(), ($this->view)(), $admin->view($this->repo->get($this->id))], JSON_THROW_ON_ERROR);

    expect($answers)->not->toContain($old)->not->toContain($new)->toContain('Refused ******** and then ********');
});

it('withholds the text of a check, not its result, when the credentials cannot be read afterwards', function () {
    FakeConnector::$during = fn ($c) => DB::table('afina_connections')->where('id', $c->id())->update(['credentials' => 'unreadable']);
    FakeConnector::$health = ['status' => 'error', 'message' => 'timeout'];
    ($this->due)();

    expect(($this->run)()['tested'])->toBe(1)
        ->and(($this->view)()['last'])->toMatchArray(['result' => 'no_answer', 'message' => '********']);
});

it('masks a token issued during a payment health check in its operation record', function (bool $throws) {
    $provider = new class () implements PaymentProviderInterface {
        public static ?Closure $health = null;

        public function manifest(): ProviderManifest
        {
            return new ProviderManifest('fakepay', 'Fake pay', '1.0', 'afina/tests', '1.0.0', [], ['EUR'], ['card'], [ProviderManifest::CAPABILITY_CREATE], sandbox: true);
        }

        public function health(Elcreator\aFina\Connections\ConnectionInterface $connection): ProviderHealth
        {
            return (self::$health)($connection);
        }

        public function create(PaymentRequest $request): PaymentResult
        {
            throw new LogicException('Not called.');
        }
    };
    $provider::$health = function ($c) use ($throws) {
        $this->repo->replaceOAuthCredentials($c->id(), ['access_token' => 'issued-grant.fixture']);

        return $throws ? throw new RuntimeException('Refused issued-grant.fixture') : new ProviderHealth(false, message: 'Refused issued-grant.fixture');
    };
    $this->app->make(ProviderRegistry::class)->registerProvider($provider->manifest(), $provider::class);
    $id = $this->repo->upsert(new ConnectionChange('fakepay', 'payment', 'test', 'acct', 'active'))->id();
    $this->checks->plan();
    ($this->due)($id);
    ($this->run)();

    $operation = DB::table('afina_operations')->where('connection_id', $id)->first();

    expect((string) $operation->result . $operation->last_error)->toContain('Refused ********')->not->toContain('issued-grant');
})->with(['returned' => false, 'thrown' => true]);

it('keeps a rate limit reported during a test when the interval is shortened or it is tested by hand', function (string $how) {
    $limit = Carbon::now()->addDays(2)->getTimestamp() + 1;
    FakeConnector::$health = $how === 'kept' ? ['status' => 'active'] : ['status' => 'error', 'message' => '429'];
    FakeConnector::$during = function ($c) use ($how) {
        FakeConnector::$during = null;
        $this->repo->throttle($c->id(), Carbon::now()->addDays(2));

        if ($how === 'discarded') {
            DB::table('afina_connections')->where('id', $c->id())->update(['config_revision' => 99]);
        } elseif ($how === 'overtaken by hand') {
            FakeConnector::$health = ['status' => 'active'];
            afinaConnections()->test($c->id());
        }
    };
    ($this->due)();
    ($this->run)();
    FakeConnector::$health = ['status' => 'active'];

    if ($how === 'tested by hand') {
        afinaConnections()->test($this->id);
    }

    $this->app['config']->set('cms.settings.aFina.connection_checks.interval_days', 1);
    $this->checks->plan();
    $calls = FakeConnector::$calls;

    expect((int) ($this->row)()->failures)->toBe(0)
        ->and((int) ($this->row)()->next_ts)->toBe($limit)
        ->and($this->repo->get($this->id)->throttledUntil())->toBeNull();

    Carbon::setTestNow(Carbon::now()->addDay());
    ($this->run)();
    expect(FakeConnector::$calls)->toBe($calls);

    // Once it has passed, it holds nothing back.
    Carbon::setTestNow(Carbon::createFromTimestampUTC($limit));
    ($this->run)();
    expect(FakeConnector::$calls)->toBe($calls + 1)
        ->and((int) ($this->row)()->next_ts)->toBeLessThanOrEqual($limit + 86400);
})->with(['kept', 'discarded', 'tested by hand', 'overtaken by hand']);

it('lets a connection go whose automatic health check was left unknown', function () {
    $provider = new class () implements PaymentProviderInterface {
        public static int $calls = 0;

        public function manifest(): ProviderManifest
        {
            return new ProviderManifest('fakepay', 'Fake pay', '1.0', 'afina/tests', '1.0.0', [], ['EUR'], ['card'], [ProviderManifest::CAPABILITY_CREATE], sandbox: true);
        }

        public function health(Elcreator\aFina\Connections\ConnectionInterface $connection): ProviderHealth
        {
            return ++self::$calls === 1 ? throw new RuntimeException('timeout') : new ProviderHealth(true);
        }

        public function create(PaymentRequest $request): PaymentResult
        {
            throw new LogicException('Not called.');
        }
    };
    $this->app->make(ProviderRegistry::class)->registerProvider($provider->manifest(), $provider::class);
    $id = $this->repo->upsert(new ConnectionChange('fakepay', 'payment', 'test', 'acct', 'active'))->id();
    $this->checks->plan();
    ($this->due)($id);
    ($this->run)();
    ($this->due)($id);
    ($this->run)();
    $states = fn () => DB::table('afina_operations')->where('connection_id', $id)->orderBy('state')->pluck('state')->all();

    expect($states())->toBe(['succeeded', 'unknown'])
        ->and(afinaConnections()->deleteBlockers($this->repo->get($id)))->toBe([]);

    afinaConnections()->delete($id);

    // The record of the check stays.
    expect($states())->toBe(['succeeded', 'unknown']);
});

it('still keeps a connection with an unsettled operation of another kind', function (string $class, string $scope) {
    DB::table('afina_operations')->insert(['id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e09', 'idempotency_key' => 'blocker', 'class' => $class, 'scope' => $scope,
        'connection_id' => $this->id, 'state' => 'unknown', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

    expect(afinaConnections()->deleteBlockers($this->repo->get($this->id)))->toBe(['1 operations on it are not settled.'])
        ->and(fn () => afinaConnections()->delete($this->id))->toThrow(ConnectionRefused::class);
})->with([
    'a payment write' => ['financial_write', 'finance.payment.create'],
    'a write in the health scope' => ['normal_write', 'finance.provider.health'],
    'another read' => ['read', 'finance.payment.status'],
]);

it('plans no test for a connection that left while the plan was made', function (bool $deleted) {
    DB::table('afina_connection_checks')->delete();
    $done = false;
    // Another process, between the search for connections without a plan and their insert.
    DB::listen(function ($q) use (&$done, $deleted) {
        if (!$done && str_contains($q->sql, 'afina_connection_checks') && str_contains($q->sql, 'not in (select')) {
            $done = true;
            $deleted ? afinaConnections()->delete($this->id) : afinaConnections()->disable($this->id);
        }
    });
    $this->checks->plan();

    expect($done)->toBeTrue()
        ->and(DB::table('afina_connections')->where('id', $this->id)->exists())->toBe(!$deleted)
        ->and(($this->row)())->toBeNull();
})->with(['deleted' => true, 'disabled' => false]);

it('records a long account identifier of a payment health check as the provider gave it', function () {
    $provider = new class () implements PaymentProviderInterface {
        public function manifest(): ProviderManifest
        {
            return new ProviderManifest('fakepay', 'Fake pay', '1.0', 'afina/tests', '1.0.0', [], ['EUR'], ['card'], [ProviderManifest::CAPABILITY_CREATE], sandbox: true);
        }

        public function health(Elcreator\aFina\Connections\ConnectionInterface $connection): ProviderHealth
        {
            return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
        }

        public function create(PaymentRequest $request): PaymentResult
        {
            throw new LogicException('Not called.');
        }
    };
    $this->app->make(ProviderRegistry::class)->registerProvider($provider->manifest(), $provider::class);
    $account = str_repeat('0123456789abcdef', 2);
    $id = $this->repo->upsert(new ConnectionChange('fakepay', 'payment', 'test', $account, 'active'))->id();

    $health = $this->app->make(Elcreator\aFina\Finance\Payments\ConnectionTester::class)->test($id);

    expect($health->ok)->toBeTrue()
        ->and($health->accountKey)->toBe($account)
        ->and(json_decode(DB::table('afina_operations')->where('connection_id', $id)->value('result'), true)['account_key'])->toBe($account);
});
