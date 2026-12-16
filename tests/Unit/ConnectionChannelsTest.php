<?php

require_once __DIR__ . '/../connections.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\ConnectionCommand;
use Elcreator\aFina\Console\ConnectionCreateCommand;
use Elcreator\aFina\Console\ConnectionCredentialsCommand;
use Elcreator\aFina\Console\ConnectionDeleteCommand;
use Elcreator\aFina\Console\ConnectionDisableCommand;
use Elcreator\aFina\Console\ConnectionEnableCommand;
use Elcreator\aFina\Console\ConnectionTestCommand;
use Elcreator\aFina\Console\ConnectionUpdateCommand;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Mcp\Compat;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Mcp\Tools\ConnectionSaveTool;
use Elcreator\aFina\Mcp\Tools\ConnectionsTool;
use Elcreator\aFina\Mcp\Tools\ConnectionTestTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Support\CallPermissions;
use Illuminate\Support\Facades\DB;

/**
 * The manager module, the console and the agent tools all go through ConnectionManager: same
 * schema, same refusals. Secrets never appear on a page, in an answer, in output or in a log, and
 * agents get none in unless the owner switched it on.
 */

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    Compat::$missing = [];
});

afterEach(function () {
    Carbon::setTestNow();
    Compat::$missing = [];
    ConnectionCommand::$secretInput = null;
    ConnectionCommand::$env = null;
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaNoMarker(string $text, string $where): void
{
    expect(str_contains($text, AFINA_MCP_MARKER))->toBeFalse($where);
}

// ---------------------------------------------------------------- manager module

it('shows a viewer the connections without any connection form and refuses their changes', function () {
    $c = afinaFakeConnection();
    afinaMcpAs(7, [Permissions::VIEW]);

    $list = (string) afinaManagerGet(['tab' => 'connections'])->getContent();
    $edit = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    $add = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'fakeerp'])->getContent();
    $create = afinaManagerPost('connectionSave', ['action' => 'create', 'provider' => 'fakeerp', 'config' => ['base_url' => 'https://x.test']]);
    $test = afinaManagerPost('connectionTest', ['connection' => $c->id()]);

    foreach ([$list, $edit, $add] as $html) {
        expect($html)->not->toContain('method="post"')->not->toContain('Add connection')->not->toContain('erp.example.test');
        afinaNoMarker($html, 'viewer page');
    }

    expect($create->getStatusCode())->toBe(403)
        ->and($test->getStatusCode())->toBe(403)
        ->and(DB::table('afina_connections')->count())->toBe(1);
});

it('lets a manager add a connection from the provider form, then edit it without ever showing the secret', function () {
    $start = (string) afinaManagerGet(['tab' => 'connections'])->getContent();
    $form = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'fakeerp'])->getContent();

    $created = afinaManagerPost('connectionSave', ['action' => 'create', 'provider' => 'fakeerp', 'environment' => 'test', 'account' => 'acme',
        'config' => ['base_url' => 'https://erp.example.test', 'verify_tls' => '1', 'timeout' => '', 'mode' => ''], 'credentials' => ['api_key' => AFINA_MCP_MARKER],
        'return' => 'add=fakeerp']);
    $c = $this->repo->list('fakeerp')[0];
    parse_str((string) parse_url((string) $created->headers->get('Location'), PHP_URL_QUERY), $query);
    $edit = (string) afinaManagerGet($query)->getContent();

    $updated = afinaManagerPost('connectionSave', ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => (string) $c->configRevision(),
        'config' => ['base_url' => 'https://erp2.example.test', 'verify_tls' => '0', 'timeout' => '30', 'mode' => 'orders'], 'credentials' => ['api_key' => ''],
        'return' => 'edit=' . $c->id()]);

    expect($start)->toContain('Add connection')->toContain('Fake ERP (erp)')
        ->and($form)->toContain('New connection: Fake ERP')->toContain('name="credentials[api_key]"')->toContain('type="password"')->toContain('Base URL')
        ->and($created->getStatusCode())->toBe(303)
        ->and($query)->toBe(['tab' => 'connections', 'edit' => $c->id(), 'notice' => 'connection_create'])
        ->and($c->config())->toBe(['base_url' => 'https://erp.example.test', 'verify_tls' => true])
        ->and($c->status())->toBe('active')
        ->and($edit)->toContain('Connection created and checked')->toContain('Stored; leave empty to keep it')->toContain('https://erp.example.test')
        ->and($edit)->toContain('Check connection')->toContain('Disable')->toContain('Delete connection')
        ->and($updated->getStatusCode())->toBe(303)
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'verify_tls' => false, 'timeout' => 30, 'mode' => 'orders']))
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => AFINA_MCP_MARKER]);

    afinaNoMarker($form . $edit . (string) afinaManagerGet(['tab' => 'connections'])->getContent(), 'manager pages');
});

it('shows a refusal on the form and keeps nothing', function () {
    $bad = afinaManagerPost('connectionSave', ['action' => 'create', 'provider' => 'fakeerp', 'config' => ['base_url' => 'https://x.test', 'timeout' => 'soon'],
        'credentials' => ['api_key' => AFINA_MCP_MARKER], 'return' => 'add=fakeerp']);
    $c = afinaFakeConnection();
    $unconfirmed = afinaManagerPost('connectionSave', ['action' => 'delete', 'connection' => $c->id(), 'return' => 'edit=' . $c->id()]);

    expect($bad->getStatusCode())->toBe(422)
        ->and((string) $bad->getContent())->toContain('timeout is a whole number')->toContain('New connection: Fake ERP')
        ->and($unconfirmed->getStatusCode())->toBe(422)
        ->and((string) $unconfirmed->getContent())->toContain('Tick the confirmation')
        ->and(DB::table('afina_connections')->count())->toBe(1);

    afinaNoMarker((string) $bad->getContent(), 'refusal page');
});

it('disables, enables, checks and deletes from the edit panel', function () {
    $c = afinaFakeConnection();
    $disabled = afinaManagerPost('connectionSave', ['action' => 'disable', 'connection' => $c->id(), 'expected_revision' => (string) $c->configRevision(),
        'reason' => 'Supplier contract ended']);
    $panel = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    $list = (string) afinaManagerGet(['tab' => 'connections'])->getContent();
    afinaManagerPost('connectionSave', ['action' => 'enable', 'connection' => $c->id()]);
    FakeConnector::$health = ['ok' => false, 'message' => 'Service says no'];
    $tested = afinaManagerPost('connectionTest', ['connection' => $c->id()]);
    $after = (string) afinaManagerGet(['tab' => 'connections'])->getContent();
    $deleted = afinaManagerPost('connectionSave', ['action' => 'delete', 'connection' => $c->id(), 'confirm' => '1', 'reason' => 'gone']);

    expect($disabled->getStatusCode())->toBe(303)
        ->and($panel)->toContain('Enable')
        ->and($list)->toContain('Reason: Supplier contract ended')
        ->and($tested->headers->get('Location'))->toContain('notice=connection_test')
        ->and($after)->toContain('Service says no')
        ->and($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->not->toContain('edit=')
        ->and(DB::table('afina_connections')->count())->toBe(0);
});

it('shows a connection managed in config read-only', function () {
    $c = $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'cfg', 'pending_auth', ['base_url' => 'https://erp.example.test'], null, 'erp-main'));
    $html = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    $refused = afinaManagerPost('connectionSave', ['action' => 'disable', 'connection' => $c->id()]);

    expect($html)->toContain('Managed in config (erp-main)')->toContain('Check connection')
        ->and($html)->not->toContain('value="update"')->not->toContain('value="delete"')->not->toContain('value="disable"')
        ->and($refused->getStatusCode())->toBe(409)
        ->and($this->repo->get($c->id())->status())->toBe('pending_auth');
});

it('guards the connection routes with the core CSRF check', function () {
    $c = afinaFakeConnection();
    $missing = afinaManagerRoute('POST', '/connections/save', ['action' => 'disable', 'connection' => $c->id()]);
    $ok = afinaManagerRoute('POST', '/connections/save', ['action' => 'disable', 'connection' => $c->id(), '_token' => AFINA_MANAGER_TOKEN]);

    expect($missing->getStatusCode())->toBe(403)
        ->and($ok->getStatusCode())->toBe(303)
        ->and($this->repo->get($c->id())->status())->toBe('disabled');
});

// ---------------------------------------------------------------- console

it('creates and changes connections from the console with secrets from stdin or env only', function () {
    ConnectionCommand::$secretInput = fopen('php://memory', 'r+');
    fwrite(ConnectionCommand::$secretInput, json_encode(['api_key' => AFINA_MCP_MARKER]));
    rewind(ConnectionCommand::$secretInput);

    [$code, $out] = afinaRunCommand(new ConnectionCreateCommand(), ['provider' => 'fakeerp', '--account' => 'acme',
        '--config' => ['base_url=https://erp.example.test', 'timeout=5'], '--stdin' => true], afinaConnections());
    $c = $this->repo->list('fakeerp')[0];

    [$inline, $inlineOut] = afinaRunCommand(new ConnectionCreateCommand(), ['provider' => 'fakeerp', '--account' => 'b',
        '--config' => ['base_url=https://erp.example.test', 'api_key=' . AFINA_MCP_MARKER]], afinaConnections());

    ConnectionCommand::$env = static fn (string $name) => $name === 'NEW_KEY' ? 'env-key-0001' : null;
    [$credCode] = afinaRunCommand(new ConnectionCredentialsCommand(), ['connection' => $c->id(), '--env' => ['api_key=NEW_KEY']], afinaConnections());
    [$noSource, $noSourceOut] = afinaRunCommand(new ConnectionCredentialsCommand(), ['connection' => $c->id()], afinaConnections());
    [$updCode] = afinaRunCommand(new ConnectionUpdateCommand(), ['connection' => $c->id(), '--config' => ['timeout=20'], '--unset' => ['verify_tls']], afinaConnections());

    expect($code)->toBe(0)
        ->and($out)->toContain('status active')->toContain('credentials stored')
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => 'env-key-0001'])
        ->and($inline)->toBe(1)
        ->and($inlineOut)->toContain('api_key is a secret')
        ->and($credCode)->toBe(0)
        ->and($noSource)->toBe(1)
        ->and($noSourceOut)->toContain('--stdin or --env')
        ->and($updCode)->toBe(0)
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['base_url' => 'https://erp.example.test', 'timeout' => 20]))
        ->and(DB::table('afina_connections')->count())->toBe(1);

    afinaNoMarker($out . $inlineOut, 'console output');
});

it('disables, enables, tests and deletes from the console, deleting only with --force', function () {
    $c = afinaFakeConnection();
    $m = afinaConnections();

    [$disable, $disableOut] = afinaRunCommand(new ConnectionDisableCommand(), ['connection' => $c->id(), '--reason' => 'maintenance'], $m);
    $reason = $this->repo->get($c->id())->statusReason();
    [$enable] = afinaRunCommand(new ConnectionEnableCommand(), ['connection' => $c->id()], $m);
    FakeConnector::$health = ['status' => 'error', 'message' => 'Down'];
    [$test, $testOut] = afinaRunCommand(new ConnectionTestCommand(), ['connection' => $c->id()], $m);
    [$unforced, $unforcedOut] = afinaRunCommand(new ConnectionDeleteCommand(), ['connection' => $c->id()], $m);
    [$deleted] = afinaRunCommand(new ConnectionDeleteCommand(), ['connection' => $c->id(), '--force' => true], $m);

    expect($disable)->toBe(0)->and($disableOut)->toContain('status disabled')->and($reason)->toBe('maintenance')
        ->and($enable)->toBe(0)
        ->and($test)->toBe(1)->and($testOut)->toContain('status error')->toContain('Check: Down')
        ->and($unforced)->toBe(1)->and($unforcedOut)->toContain('--force')
        ->and($deleted)->toBe(0)
        ->and(DB::table('afina_connections')->count())->toBe(0);
});

it('reads secrets from stdin as JSON or key=value lines', function () {
    expect(ConnectionCommand::parseSecrets("# keys\napi_key=a=b\n\nother=c\n"))->toBe(['api_key' => 'a=b', 'other' => 'c'])
        ->and(ConnectionCommand::parseSecrets('{"api_key": "x"}'))->toBe(['api_key' => 'x'])
        ->and(ConnectionCommand::parseSecrets(''))->toBe([]);
});

// ---------------------------------------------------------------- MCP

it('lists the providers and their fields to agents, with no setting or secret of any connection', function () {
    afinaFakeConnection();
    $answer = afinaMcpCall(ConnectionsTool::class);

    expect($answer['ok'])->toBeTrue()
        ->and(array_column($answer['data']['providers'], 'provider'))->toBe(['fakeerp', 'mock'])
        ->and($answer['data']['connections'][0])->toMatchArray(['provider' => 'fakeerp', 'status' => 'active', 'config_revision' => 0, 'has_credentials' => true])
        ->and($answer['json'])->not->toContain('erp.example.test');

    afinaNoMarker($answer['json'], 'afina.connection.list');
});

it('shows a provider name that is a plain word as written, and an untranslated key as the fallback', function (string $name, string $fallback, string $shown) {
    $admin = new Elcreator\aFina\Admin\ConnectionAdmin(new Illuminate\Container\Container(), new Elcreator\aFina\Admin\Access(1));
    $label = new ReflectionMethod($admin, 'label');

    expect($label->invoke($admin, $name, $fallback))->toBe($shown);
})->with([
    'manifest name' => ['Stripe', 'stripe', 'Stripe'],
    'name with spaces' => ['Fake ERP', 'fakeerp', 'Fake ERP'],
    'field key' => ['webhook_secret', 'webhook_secret', 'webhook_secret'],
    'missing translation' => ['aFinaStripe::global.field_x', 'secret_key', 'secret_key'],
    'no name' => ['', 'stripe', 'stripe'],
]);

it('lets an agent create a connection without secrets and tells it where the owner enters them', function () {
    $answer = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'create', 'provider' => 'fakeerp', 'account' => 'acme',
        'config' => ['base_url' => 'https://erp.example.test'], 'reason' => 'owner asked']);

    expect($answer['ok'])->toBeTrue()
        ->and($answer['data']['connection'])->toMatchArray(['provider' => 'fakeerp', 'status' => 'pending_auth', 'has_credentials' => false])
        ->and($answer['data']['missing'])->toBe(['api_key'])
        ->and($answer['data']['secrets_hint'])->toContain('afina:connection:credentials ' . $answer['data']['connection']['id'])
        ->and(afinaMcpLog()->records)->toContain(['level' => 'info', 'message' => 'aFina connection change', 'context' => [
            'actor_id' => 'mcp:' . AFINA_MCP_MANAGER, 'action' => 'create', 'connection_id' => $answer['data']['connection']['id'], 'secrets' => [],
            'reason' => 'owner asked', 'outcome' => 'ok',
        ]]);
});

it('takes no secret from an agent unless the owner switched it on, and then only as a confirmed destructive call', function () {
    $c = afinaFakeConnection();
    $args = ['action' => 'credentials', 'connection' => $c->id(), 'credentials' => ['api_key' => 'agent-key-0001'], 'reason' => 'owner gave the key'];

    $off = afinaMcpCall(ConnectionSaveTool::class, $args);
    $createOff = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'create', 'provider' => 'fakeerp', 'account' => 'x',
        'config' => ['base_url' => 'https://erp.example.test'], 'credentials' => ['api_key' => 'agent-key-0001'], 'reason' => 'x']);

    $this->app['config']->set('cms.settings.aFina.mcp.connection_secrets', true);
    $ungated = afinaMcpCall(ConnectionSaveTool::class, $args);
    CallPermissions::$destructive = true;
    $unconfirmed = afinaMcpCall(ConnectionSaveTool::class, $args);
    $ok = afinaMcpCall(ConnectionSaveTool::class, $args + ['confirm' => true]);

    expect($off['data'])->toMatchArray(['error' => 'refused', 'status' => 403])
        ->and($off['data']['message'])->toContain('mcp.connection_secrets')->toContain('afina:connection:credentials ' . $c->id())
        ->and($createOff['data']['error'])->toBe('refused')
        ->and(DB::table('afina_connections')->count())->toBe(1)
        ->and($ungated['data'])->toMatchArray(['error' => 'refused', 'status' => 403])
        ->and($unconfirmed['data']['error'])->toBe('invalid')
        ->and($ok['ok'])->toBeTrue()
        ->and($ok['data']['connection']['credentials_revision'])->toBe(2)
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => 'agent-key-0001'])
        ->and(json_encode(afinaMcpLog()->records))->not->toContain('agent-key-0001');

    afinaNoMarker(json_encode([$off, $ok, afinaMcpLog()->records]), 'agent answers and logs');
});

it('deletes through an agent only through the destructive gate, with confirm', function () {
    $c = afinaFakeConnection();
    $args = ['action' => 'delete', 'connection' => $c->id(), 'reason' => 'duplicate'];

    $ungated = afinaMcpCall(ConnectionSaveTool::class, $args + ['confirm' => true]);
    CallPermissions::$destructive = true;
    $unconfirmed = afinaMcpCall(ConnectionSaveTool::class, $args);
    Compat::$missing = ['DestructiveSite'];
    $oldEmcp = afinaMcpCall(ConnectionSaveTool::class, $args + ['confirm' => true]);
    Compat::$missing = [];
    $deleted = afinaMcpCall(ConnectionSaveTool::class, $args + ['confirm' => true]);

    expect($ungated['data']['message'])->toContain('mcp:destructive')
        ->and($unconfirmed['data']['error'])->toBe('invalid')
        ->and($oldEmcp['data']['message'])->toContain('too old')
        ->and($deleted['data'])->toBe(['action' => 'delete', 'connection' => ['id' => $c->id()], 'deleted' => true])
        ->and(DB::table('afina_connections')->count())->toBe(0);
});

it('updates by naming only the changed settings, and needs the revision', function () {
    $c = afinaFakeConnection();
    $unexplained = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => 0, 'config' => ['timeout' => 7]]);
    $missing = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'config' => ['timeout' => 7], 'reason' => 'x']);
    $ok = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => 0, 'config' => ['timeout' => 7], 'reason' => 'x']);
    $stale = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => 0, 'config' => ['timeout' => 8], 'reason' => 'x']);

    expect($unexplained['data']['errors'])->toHaveKey('reason')
        ->and($missing['data']['errors'])->toHaveKey('expected_revision')
        ->and($ok['data']['connection']['config_revision'])->toBe(1)
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['base_url' => 'https://erp.example.test', 'timeout' => 7]))
        ->and($stale['data'])->toMatchArray(['error' => 'afina.conflict', 'current_config_revision' => 1]);
});

it('checks a connection for an agent with afina_manage only', function () {
    $c = afinaFakeConnection();
    FakeConnector::$health = ['status' => 'needs_reauth', 'message' => 'Key revoked'];
    $tested = afinaMcpCall(ConnectionTestTool::class, ['connection' => $c->id()]);
    afinaMcpAs(7, [Permissions::VIEW]);
    $viewer = afinaMcpCall(ConnectionTestTool::class, ['connection' => $c->id()]);
    $viewerSave = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'disable', 'connection' => $c->id(), 'reason' => 'x']);

    expect($tested['data']['connection']['status'])->toBe('needs_reauth')
        ->and($tested['data']['check'])->toBe(['status' => 'needs_reauth', 'checked' => true, 'message' => 'Key revoked', 'checks' => []])
        ->and($viewer['data']['error'])->toBe('forbidden')
        ->and($viewerSave['data']['error'])->toBe('forbidden')
        ->and($this->repo->get($c->id())->status())->toBe('needs_reauth');
});

// ---------------------------------------------------------------- shared rules

it('keeps settings a package stored outside the schema through the form, the console and the agent tools', function () {
    $c = $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'legacy', 'active',
        ['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY', 'domains' => ['product']]));
    $kept = ['api_key_env' => 'ERP_KEY', 'domains' => ['product']];

    $form = afinaManagerPost('connectionSave', ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => '0',
        'config' => ['base_url' => 'https://erp2.example.test', 'verify_tls' => '0', 'timeout' => '', 'mode' => '', 'notes' => '']]);
    $afterForm = $this->repo->get($c->id())->config();
    [$cli] = afinaRunCommand(new ConnectionUpdateCommand(), ['connection' => $c->id(), '--config' => ['timeout=12']], afinaConnections());
    $afterCli = $this->repo->get($c->id())->config();
    $mcp = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => 2, 'config' => ['mode' => 'orders'], 'reason' => 'x']);

    expect($form->getStatusCode())->toBe(303)
        ->and(afinaCanon($afterForm))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'verify_tls' => false] + $kept))
        ->and($cli)->toBe(0)
        ->and(afinaCanon($afterCli))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'verify_tls' => false, 'timeout' => 12] + $kept))
        ->and($mcp['ok'])->toBeTrue()
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'verify_tls' => false, 'timeout' => 12, 'mode' => 'orders'] + $kept))
        ->and($this->repo->get($c->id())->status())->toBe('active');
});

it('fills the edit form with the stored settings as they are, so saving it unchanged changes nothing', function () {
    $notes = "Line one\n  token=abcdef0123456789abcdef0123456789 & <b>";
    $c = afinaConnections()->create('fakeerp', '', 'live', 'acme', ['base_url' => 'https://user:pw@erp.example.test', 'notes' => $notes], ['api_key' => AFINA_MCP_MARKER])->connection;

    $fields = array_column(afinaMcpOps()->connectionAdmin()->edit(['connection' => $c->id()])['fields'], 'value', 'key');
    $html = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    afinaManagerPost('connectionSave', ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => (string) $c->configRevision(),
        'config' => ['base_url' => $fields['base_url'], 'verify_tls' => '0', 'timeout' => '', 'mode' => '', 'notes' => $fields['notes']], 'credentials' => ['api_key' => '']]);

    expect($fields)->toMatchArray(['base_url' => 'https://user:pw@erp.example.test', 'notes' => $notes, 'api_key' => null])
        ->and($html)->toContain(htmlspecialchars($notes, ENT_QUOTES))
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['base_url' => 'https://user:pw@erp.example.test', 'verify_tls' => false, 'notes' => $notes]));

    afinaNoMarker($html, 'edit form');
});

it('refuses connection writes on an eMCP that cannot gate writes', function () {
    $c = afinaFakeConnection();
    Compat::$missing = ['WritesSite'];

    $save = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'disable', 'connection' => $c->id(), 'reason' => 'x']);
    $test = afinaMcpCall(ConnectionTestTool::class, ['connection' => $c->id()]);

    expect($save['data']['message'])->toContain('too old to gate write')
        ->and($test['data']['message'])->toContain('too old to gate write')
        ->and($this->repo->get($c->id())->status())->toBe('active');
});

it('wires the connection services and the Finance kinds as the service providers register them', function () {
    $app = afinaMcpBoot();
    (new aFinaServiceProvider($app))->register();
    (new FinanceServiceProvider($app))->register();
    // The provider binds the key from the environment; the test has none.
    $app->instance(\Elcreator\aFina\Security\Crypt::class, new \Elcreator\aFina\Security\Crypt(\Elcreator\aFina\Security\Crypt::generateKey()));
    $app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    $providers = array_map(static fn ($s) => $s->provider, $app->make(ConnectionSources::class)->schemas());

    expect($providers)->toBe(['mock'])
        ->and($app->make(ConnectionManager::class))->toBeInstanceOf(ConnectionManager::class)
        ->and($app->make(ConnectionConfigSync::class))->toBeInstanceOf(ConnectionConfigSync::class);
});
