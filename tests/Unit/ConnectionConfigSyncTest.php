<?php

require_once __DIR__ . '/../connections.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\ConnectionsSyncCommand;
use Illuminate\Support\Facades\DB;

/**
 * `afina:connections:sync`: config entries become config-managed connections, secrets come from
 * the named environment variables only, a second run changes nothing and a removed entry is
 * disabled, never deleted, when its provider is in the run's scope.
 */

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->env = ['ERP_KEY' => AFINA_MCP_MARKER];
    $this->sync = fn (array $entries, ?array $providers = null) => (new ConnectionConfigSync($this->repo, afinaConnections(), fn (string $name) => $this->env[$name] ?? null))->sync($entries, 'config', $providers);
    $this->entry = ['key' => 'erp-main', 'provider' => 'fakeerp', 'environment' => 'live', 'account_key' => 'acme',
        'config' => ['base_url' => 'https://erp.example.test', 'timeout' => 10], 'credentials_env' => ['api_key' => 'ERP_KEY']];
});

afterEach(function () {
    Carbon::setTestNow();
});

it('creates a config-managed connection with its secret from the environment and checks it', function () {
    $report = ($this->sync)([$this->entry]);
    $c = $this->repo->getByConfigKey('erp-main');

    expect($report)->toMatchArray(['created' => ['erp-main'], 'updated' => [], 'disabled' => [], 'unchanged' => [], 'failed' => [], 'warnings' => []])
        ->and($c->managedBy())->toBe('config')
        ->and($c->type())->toBe('erp')
        ->and($c->status())->toBe('active')
        ->and(afinaCanon($c->config()))->toBe(afinaCanon(['base_url' => 'https://erp.example.test', 'timeout' => 10]))
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => AFINA_MCP_MARKER])
        ->and(FakeConnector::$calls)->toBe(1)
        ->and(json_encode($report))->not->toContain(AFINA_MCP_MARKER);
});

it('changes nothing on a second run, then updates what changed in config or env', function () {
    ($this->sync)([$this->entry]);
    $before = DB::table('afina_connections')->first();

    $again = ($this->sync)([$this->entry]);
    $same = DB::table('afina_connections')->first();

    $this->env['ERP_KEY'] = 'rotated-key-5678';
    $rotated = ($this->sync)([$this->entry]);
    $changed = ($this->sync)([['config' => ['base_url' => 'https://erp2.example.test']] + $this->entry]);
    $c = $this->repo->getByConfigKey('erp-main');

    expect($again['unchanged'])->toBe(['erp-main'])
        ->and((array) $same)->toBe((array) $before)
        ->and($rotated['updated'])->toBe(['erp-main'])
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => 'rotated-key-5678'])
        ->and($changed['updated'])->toBe(['erp-main'])
        ->and($c->config())->toBe(['base_url' => 'https://erp2.example.test'])
        ->and(FakeConnector::$calls)->toBe(3);
});

it('disables a connection whose entry is gone, and takes it back when the entry returns', function () {
    ($this->sync)([$this->entry]);
    $removed = ($this->sync)([], ['fakeerp']);
    $gone = $this->repo->getByConfigKey('erp-main');
    $twice = ($this->sync)([], ['fakeerp']);
    $back = ($this->sync)([$this->entry]);

    expect($removed['disabled'])->toBe(['erp-main'])
        ->and($gone->status())->toBe('disabled')
        ->and($gone->statusReason())->toBe('removed_from_config')
        ->and($this->repo->getByConfigKey('erp-main')->statusReason())->toBeNull()
        ->and($twice['disabled'])->toBe([])
        ->and($back['updated'])->toBe(['erp-main'])
        ->and($this->repo->getByConfigKey('erp-main')->status())->toBe('active')
        ->and(DB::table('afina_connections')->count())->toBe(1);
});

it('never writes back a status read before a settings change, and takes a connection back only through a status move', function () {
    ($this->sync)([$this->entry]);
    $c = $this->repo->getByConfigKey('erp-main');
    $moved = false;
    // A connector pauses the connection after the sync read it and before the sync writes.
    DB::listen(function ($query) use (&$moved, $c) {
        if (!$moved && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select') && str_contains(afinaPlainSql($query->sql), 'config_key = ?')) {
            $moved = true;
            $this->repo->transitionStatus($c->id(), 'paused', 'rate_limited');
        }
    });

    $report = ($this->sync)([['config' => ['base_url' => 'https://erp2.example.test']] + $this->entry]);
    $paused = $this->repo->get($c->id());

    ($this->sync)([], ['fakeerp']);
    $disabled = $this->repo->get($c->id());
    $back = ($this->sync)([['config' => ['base_url' => 'https://erp2.example.test']] + $this->entry]);
    $enabled = $this->repo->get($c->id());

    expect($moved)->toBeTrue()
        ->and($report['updated'])->toBe(['erp-main'])
        ->and($paused->status())->toBe('paused')
        ->and($paused->statusReason())->toBe('rate_limited')
        ->and($paused->config()['base_url'])->toBe('https://erp2.example.test')
        ->and($disabled->status())->toBe('disabled')
        ->and($back['updated'])->toBe(['erp-main'])
        ->and($enabled->status())->toBe('active')
        // Taking it back is a status move: the config revision stays.
        ->and($enabled->configRevision())->toBe($disabled->configRevision());
});

it('keeps the stored secret when its variable is unset and warns by name only', function () {
    ($this->sync)([$this->entry]);
    unset($this->env['ERP_KEY']);
    $report = ($this->sync)([$this->entry]);

    expect($report['unchanged'])->toBe(['erp-main'])
        ->and($report['warnings'])->toBe(['erp-main: the environment variable ERP_KEY is not set; the stored api_key stays.'])
        ->and($this->repo->credentials($this->repo->getByConfigKey('erp-main')->id()))->toBe(['api_key' => AFINA_MCP_MARKER]);
});

it('reports bad entries one by one and goes on with the others', function () {
    $ui = afinaFakeConnection('taken');
    $report = ($this->sync)([
        ['key' => 'bad key!'] + $this->entry,
        ['key' => 'secret-in-config', 'config' => ['base_url' => 'x', 'api_key' => 'inline']] + $this->entry,
        ['key' => 'bad-env', 'account_key' => 'other', 'credentials_env' => ['base_url' => 'ERP_KEY']] + $this->entry,
        ['key' => 'ui-binding', 'account_key' => 'taken'] + $this->entry,
        $this->entry,
        $this->entry,
    ]);

    expect(array_keys($report['failed']))->toBe(['bad key!', 'secret-in-config', 'bad-env', 'ui-binding', 'erp-main'])
        ->and($report['created'])->toBe(['erp-main'])
        ->and($report['failed']['erp-main'])->toBe('The key is used by an earlier entry.')
        ->and($report['failed']['ui-binding'])->toContain($ui->id())
        ->and(json_encode($report))->not->toContain('inline')->not->toContain(AFINA_MCP_MARKER);
});

it('refuses to move a config key to another binding', function () {
    ($this->sync)([$this->entry]);
    $report = ($this->sync)([['environment' => 'test'] + $this->entry]);

    expect($report['failed']['erp-main'])->toContain('a binding never changes')
        ->and($this->repo->getByConfigKey('erp-main')->environment())->toBe('live');
});

it('runs from the command with cms.settings.aFina.connections, printing keys and outcomes only', function () {
    $this->app['config']->set('cms.settings.aFina.connections', [['credentials_env' => []] + $this->entry]);
    $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'old', 'active', ['base_url' => 'x'], null, 'erp-old'));
    $sync = new ConnectionConfigSync($this->repo, afinaConnections(), fn () => null);

    [$code, $out] = afinaRunCommand(new ConnectionsSyncCommand(), [], $sync);

    expect($code)->toBe(0)
        ->and($out)->toContain('created   erp-main')->toContain('disabled  erp-old')
        ->and($this->repo->getByConfigKey('erp-main')->status())->toBe('pending_auth');
});

it('compares nested settings without regard to object key order but keeps list order', function () {
    $same = fn ($a, $b) => Elcreator\aFina\Connections\ConfigEquality::same($a, $b);

    expect($same(['a' => ['x' => 1, 'y' => ['p' => 1, 'q' => 2]], 'b' => 2], ['b' => 2, 'a' => ['y' => ['q' => 2, 'p' => 1], 'x' => 1]]))->toBeTrue()
        ->and($same(['l' => [1, 2]], ['l' => [2, 1]]))->toBeFalse()
        ->and($same(['a' => 1], ['a' => '1']))->toBeFalse()
        ->and($same(['a' => []], ['a' => ['k' => 1]]))->toBeFalse();
});
