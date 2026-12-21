<?php

require_once __DIR__ . '/../connections.php';
require_once __DIR__ . '/../mcp.php';

use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\ChoicesProvidingConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Console\ConnectionChoicesCommand;
use Elcreator\aFina\Mcp\Tools\ConnectionChoicesTool;
use Elcreator\aFina\Mcp\Tools\ConnectionSaveTool;

/** A field chosen after connect takes its values from the provider: shown in the form, and a changed value must be one of them. */

final class AfinaChoicesSource extends AbstractConnectionSource implements ChoicesProvidingConnectionSource
{
    public static bool $down = false;

    public static int $calls = 0;

    public static int $many = 0;

    public static string $failure = '';

    public function schemas(): array
    {
        return [new ConnectionSchema('fakechoices', 'erp', ['live'], [
            new ConnectionField('organization_id', label: 'Organization', boundAfterConnect: true, choicesAfterConnect: true),
            new ConnectionField('label'),
        ], 'Fake Choices'), new ConnectionSchema('fakerequired', 'erp', ['live'], [
            new ConnectionField('organization_id', label: 'Organization', required: true, boundAfterConnect: true, choicesAfterConnect: true),
            new ConnectionField('label', required: true),
        ], 'Fake Required')];
    }

    public function fieldChoices(Connection $connection, string $field): array
    {
        self::$calls++;

        if (self::$down) {
            throw new RuntimeException(self::$failure !== '' ? self::$failure : 'Service down, token=' . AFINA_MCP_MARKER);
        }

        if (self::$many > 0) {
            return array_map(static fn (int $i) => ['value' => (string) $i, 'label' => 'Org ' . $i], range(1, self::$many));
        }

        return [['value' => '111', 'label' => 'Acme Ltd'], ['value' => '222', 'label' => 'Beta Inc'], ['value' => '111', 'label' => 'dup'], ['value' => '', 'label' => 'empty']];
    }
}

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->app->make(ConnectionSources::class)->add(new AfinaChoicesSource());
    AfinaChoicesSource::$down = false;
    AfinaChoicesSource::$failure = '';
    AfinaChoicesSource::$calls = 0;
    AfinaChoicesSource::$many = 0;
    $_SESSION['mgrValidated'] = 1;
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaChoicesRefusal(callable $call): ConnectionRefused
{
    try {
        $call();
    } catch (ConnectionRefused $e) {
        return $e;
    }

    throw new RuntimeException('Not refused.');
}

function afinaChoicesConnection(string $status = 'active', string $account = 'acme'): Connection
{
    $c = afinaConnections()->create('fakechoices', '', 'live', $account, ['label' => 'x'])->connection;

    if ($c->status() !== $status) {
        $c = afinaConnections()->get($c->id());
        Illuminate\Support\Facades\DB::table('afina_connections')->where('id', $c->id())->update(['status' => $status]);
    }

    return afinaConnections()->get($c->id());
}

it('refuses choices on a field that is not a string bound after connect', function () {
    foreach ([
        fn () => new ConnectionField('a', 'string', choicesAfterConnect: true),
        fn () => new ConnectionField('a', 'int', boundAfterConnect: true, choicesAfterConnect: true),
    ] as $make) {
        expect($make)->toThrow(ConnectionException::class, 'Choices after connect');
    }

    $choosing = new ConnectionField('c', boundAfterConnect: true, choicesAfterConnect: true);

    foreach ([
        fn () => new ConnectionField('l', 'list', items: $choosing),
        fn () => new ConnectionField('o', 'object', fields: [$choosing]),
    ] as $nested) {
        expect($nested)->toThrow(ConnectionException::class, 'top-level');
    }

    expect((new ConnectionField('a', boundAfterConnect: true, choicesAfterConnect: true))->toArray())->toMatchArray(['choices_after_connect' => true])
        ->and((new ConnectionField('a', boundAfterConnect: true))->toArray())->not->toHaveKey('choices_after_connect');
});

it('reads the choices cleaned, and refuses before connect, for another field or when the provider fails', function () {
    $c = afinaChoicesConnection();
    $m = afinaConnections();

    expect($m->fieldChoices($c->id(), 'organization_id'))->toBe([['value' => '111', 'label' => 'Acme Ltd'], ['value' => '222', 'label' => 'Beta Inc']])
        ->and(afinaChoicesRefusal(fn () => $m->fieldChoices($c->id(), 'label'))->reason)->toBe(ConnectionRefused::INVALID);

    AfinaChoicesSource::$down = true;
    $down = afinaChoicesRefusal(fn () => $m->fieldChoices($c->id(), 'organization_id'));

    expect($down->reason)->toBe(ConnectionRefused::CHOICES_UNAVAILABLE)
        ->and($down->getMessage())->toContain('Service down')->not->toContain(AFINA_MCP_MARKER);

    foreach (['pending_auth', 'disabled'] as $status) {
        $other = afinaChoicesConnection($status, 'acct-' . $status);

        expect(afinaChoicesRefusal(fn () => $m->fieldChoices($other->id(), 'organization_id'))->reason)->toBe(ConnectionRefused::NOT_CONNECTED);
    }
});

it('saves a value among the choices, refuses one outside them or an unreachable provider, and keeps an unchanged value without asking', function () {
    $m = afinaConnections();
    $c = afinaChoicesConnection();

    $outside = afinaChoicesRefusal(fn () => $m->update($c->id(), $c->configRevision(), ['label' => 'x', 'organization_id' => '999']));
    $c = $m->update($c->id(), $c->configRevision(), ['label' => 'x', 'organization_id' => '222'])->connection;

    AfinaChoicesSource::$down = true;
    AfinaChoicesSource::$calls = 0;
    $same = $m->update($c->id(), $c->configRevision(), ['label' => 'y', 'organization_id' => '222'])->connection;
    $blind = afinaChoicesRefusal(fn () => $m->update($c->id(), $same->configRevision(), ['label' => 'y', 'organization_id' => '111']));

    expect([$outside->reason, $outside->field])->toBe([ConnectionRefused::INVALID, 'config.organization_id'])
        ->and(afinaCanon($c->config()))->toBe(['label' => 'x', 'organization_id' => '222'])
        ->and($same->config()['organization_id'])->toBe('222')
        ->and($blind->reason)->toBe(ConnectionRefused::CHOICES_UNAVAILABLE)
        ->and($m->get($c->id())->config()['organization_id'])->toBe('222')
        ->and(AfinaChoicesSource::$calls)->toBe(1);
});

it('does not take a value for such a field on create', function () {
    $e = afinaChoicesRefusal(fn () => afinaConnections()->create('fakechoices', '', 'live', 'new', ['organization_id' => '111']));

    expect($e->field)->toBe('config.organization_id');
});

it('keeps the stored value in config sync without asking the provider', function () {
    $m = afinaConnections();
    $c = afinaChoicesConnection();
    $c = $m->update($c->id(), $c->configRevision(), ['label' => 'x', 'organization_id' => '111'])->connection;
    AfinaChoicesSource::$calls = 0;
    AfinaChoicesSource::$down = true;
    $entry = ['key' => 'k', 'provider' => 'fakechoices', 'environment' => 'live', 'account_key' => 'cfg', 'config' => ['label' => 'a', 'organization_id' => '222']];
    $sync = (new ConnectionConfigSync($this->app->make(ConnectionRepository::class), $m, fn (string $name) => null));
    $first = $sync->sync([$entry], 'config');
    $id = \Illuminate\Support\Facades\DB::table('afina_connections')->where('config_key', 'k')->value('id');

    expect($first['failed'])->toBe([])
        ->and($m->get($id)->config()['organization_id'])->toBe('222')
        ->and($m->get($c->id())->config()['organization_id'])->toBe('111')
        ->and(AfinaChoicesSource::$calls)->toBe(0);
});

it('shows a select, the failure or the before-connect hint in the form, and posts the stored value back', function () {
    $c = afinaChoicesConnection();
    $m = afinaConnections();
    // A value that was stored, then dropped from the provider's list.
    \Illuminate\Support\Facades\DB::table('afina_connections')->where('id', $c->id())->update(['config' => json_encode(['label' => 'x', 'organization_id' => '777'])]);
    $ok = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    AfinaChoicesSource::$down = true;
    $down = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    $pending = afinaChoicesConnection('pending_auth', 'acct-pending');
    $before = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $pending->id()])->getContent();
    $add = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'fakechoices'])->getContent();

    expect($ok)->toContain('Acme Ltd (111)')->toContain('<option value="777" selected>777 (not in the provider')
        ->and($down)->toContain('Choices unavailable. The choices for organization_id could not be read from fakechoices: Service down')->not->toContain(AFINA_MCP_MARKER)
        ->toContain('<input type="hidden" name="config[organization_id]" value="777">')
        ->and($before)->toContain('available after the connection is authorized')->not->toContain('<select name="config[organization_id]"')
        ->and($add)->toContain('available after the connection is authorized');
});

it('describes the field in the JSON view and lists the choices over the console and the agent tool', function () {
    $c = afinaChoicesConnection();
    $providers = afinaMcpOps()->connectionAdmin()->providers();
    $view = array_values(array_filter($providers, static fn (array $p) => $p['provider'] === 'fakechoices'))[0]['fields'];
    [$code, $out] = afinaRunCommand(new ConnectionChoicesCommand(), ['connection' => $c->id(), 'field' => 'organization_id'], afinaConnections());
    $tool = afinaMcpCall(ConnectionChoicesTool::class, ['connection' => $c->id(), 'field' => 'organization_id']);
    AfinaChoicesSource::$down = true;
    $failed = afinaMcpCall(ConnectionChoicesTool::class, ['connection' => $c->id(), 'field' => 'organization_id']);
    $save = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => $c->configRevision(),
        'config' => ['label' => 'x', 'organization_id' => '222']]);

    expect($view[0])->toMatchArray(['bound_after_connect' => true, 'choices_after_connect' => true])
        ->and($view[1])->not->toHaveKey('choices_after_connect')
        ->and($code)->toBe(0)->and($out)->toContain("111\tAcme Ltd")
        ->and($tool['data']['choices'][1])->toBe(['value' => '222', 'label' => 'Beta Inc'])
        ->and($failed['ok'])->toBeFalse()->and($failed['json'])->not->toContain(AFINA_MCP_MARKER)
        ->and($save['ok'])->toBeFalse()->and($save['json'])->not->toContain(AFINA_MCP_MARKER);
});

it('lists the choices of a connection that is pending only for the required field it chooses', function () {
    $m = afinaConnections();
    $required = $m->create('fakerequired', '', 'live', 'acme', ['label' => 'x'])->connection;

    expect($required->status())->toBe('pending_auth')
        ->and(array_column($m->fieldChoices($required->id(), 'organization_id'), 'value'))->toBe(['111', '222']);

    $saved = $m->update($required->id(), $required->configRevision(), ['label' => 'x', 'organization_id' => '222']);

    expect($saved->connection->config()['organization_id'])->toBe('222');
});

it('checks a value against every choice but shows a capped list, and refuses an answer too long to hold', function () {
    $m = afinaConnections();
    $c = afinaChoicesConnection();
    AfinaChoicesSource::$many = ConnectionSources::MAX_CHOICES + 100;

    $saved = $m->update($c->id(), $c->configRevision(), ['label' => 'x', 'organization_id' => (string) (ConnectionSources::MAX_CHOICES + 50)])->connection;

    $shown = count($m->fieldChoices($c->id(), 'organization_id'));
    AfinaChoicesSource::$many = ConnectionSources::HARD_MAX_CHOICES + 1;
    $refused = afinaChoicesRefusal(fn () => $m->update($c->id(), $saved->configRevision(), ['label' => 'x', 'organization_id' => '5']));

    expect($shown)->toBe(ConnectionSources::MAX_CHOICES)
        ->and($saved->config()['organization_id'])->toBe('550')
        ->and($refused->reason)->toBe(ConnectionRefused::CHOICES_UNAVAILABLE)->and($refused->getMessage())->toContain('more than');
});

it('scrubs the stored secrets of the connection from a provider error, even short plain ones', function () {
    $m = afinaConnections();
    $c = afinaChoicesConnection();
    app(ConnectionRepository::class)->replaceCredentials($c->id(), 0, ['api_secret' => 'hunter42', 'code' => 4321, 'pin' => 'q7', 'empty' => '']);
    AfinaChoicesSource::$down = true;
    AfinaChoicesSource::$failure = 'Login failed for hunter42 (code 4321)';

    $message = afinaChoicesRefusal(fn () => $m->fieldChoices($c->id(), 'organization_id'))->getMessage();

    expect($message)->toContain('Login failed for ******** (code ********)');
});

it('shows only the exception class when a provider error holds a stored secret too short to mask', function (string|int $pin) {
    $m = afinaConnections();
    $c = afinaChoicesConnection();
    app(ConnectionRepository::class)->replaceCredentials($c->id(), 0, ['api_secret' => 'hunter42', 'pin' => $pin]);
    AfinaChoicesSource::$down = true;
    AfinaChoicesSource::$failure = "Login failed for hunter42 (pin {$pin})";

    $message = afinaChoicesRefusal(fn () => $m->fieldChoices($c->id(), 'organization_id'))->getMessage();
    $form = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();

    expect($message)->toBe('The choices for organization_id could not be read from fakechoices: RuntimeException')
        ->and($form)->toContain('fakechoices: RuntimeException')->not->toContain('Login failed');
})->with(['one character' => '~', 'three characters' => 'q7x', 'a number' => 739]);

it('shows only the exception class when the stored secrets cannot be read to check a provider error', function () {
    $m = afinaConnections();
    $c = afinaChoicesConnection();
    app(ConnectionRepository::class)->replaceCredentials($c->id(), 0, ['api_secret' => 'hunter42']);
    \Illuminate\Support\Facades\DB::table('afina_connections')->where('id', $c->id())->update(['credentials' => 'unreadable']);
    AfinaChoicesSource::$down = true;
    AfinaChoicesSource::$failure = 'Login failed for hunter42';

    $message = afinaChoicesRefusal(fn () => $m->fieldChoices($c->id(), 'organization_id'))->getMessage();

    expect($message)->toBe('The choices for organization_id could not be read from fakechoices: RuntimeException');
});

it('reaches choices beyond the display limit by search and offset, and says the list is incomplete', function () {
    $m = afinaConnections();
    $c = afinaChoicesConnection();
    AfinaChoicesSource::$many = ConnectionSources::MAX_CHOICES + 100;

    $first = $m->choicePage($c->id(), 'organization_id');
    $rest = $m->choicePage($c->id(), 'organization_id', '', ConnectionSources::MAX_CHOICES);
    $found = $m->choicePage($c->id(), 'organization_id', 'org 590');

    expect($first['incomplete'])->toBeTrue()->and($first['total'])->toBe(600)->and(count($first['choices']))->toBe(500)
        ->and(array_column($rest['choices'], 'value')[0])->toBe('501')->and(count($rest['choices']))->toBe(100)
        ->and($found['choices'])->toBe([['value' => '590', 'label' => 'Org 590']])->and($found['total'])->toBe(1)->and($found['incomplete'])->toBeFalse();
});

it('offers a text input and says so when the list is longer than the display limit, never marking a value past it unlisted', function () {
    $c = afinaChoicesConnection();
    AfinaChoicesSource::$many = ConnectionSources::MAX_CHOICES + 100;
    \Illuminate\Support\Facades\DB::table('afina_connections')->where('id', $c->id())->update(['config' => json_encode(['label' => 'x', 'organization_id' => '550'])]);

    $form = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    [$code, $out] = afinaRunCommand(new ConnectionChoicesCommand(), ['connection' => $c->id(), 'field' => 'organization_id', '--search' => 'Org 59'], afinaConnections());
    [, $all] = afinaRunCommand(new ConnectionChoicesCommand(), ['connection' => $c->id(), 'field' => 'organization_id'], afinaConnections());
    $tool = afinaMcpCall(ConnectionChoicesTool::class, ['connection' => $c->id(), 'field' => 'organization_id', 'offset' => 500]);

    expect(preg_match('/<input type="text" name="config\[organization_id\]"[^>]* maxlength="(\d+)"/', $form, $input))->toBe(1)
        ->and((int) $input[1])->toBe(ConnectionField::MAX_LENGTH);
    expect($form)->toContain('<input type="text" name="config[organization_id]" value="550"')->toContain('Showing 500 of 600 choices')
        ->not->toContain('not in the provider')
        ->and($out)->toContain("590\tOrg 590")->not->toContain('Incomplete list')
        ->and($all)->toContain('Incomplete list: 500 shown from offset 0 of 600')
        ->and($tool['data']['total'])->toBe(600)->and($tool['data']['incomplete'])->toBeTrue()->and(count($tool['data']['choices']))->toBe(100);
});
