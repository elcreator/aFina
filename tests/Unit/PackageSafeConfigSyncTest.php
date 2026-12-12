<?php

require_once __DIR__ . '/../connections.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Console\ConnectionsSyncCommand;
use Elcreator\aFina\Mcp\Tools\ConnectionSaveTool;
use Illuminate\Support\Facades\DB;

/**
 * K43: config sync a package with OAuth connections can use. It keeps what the package stored,
 * leaves fields bound after connect alone, disables only within its providers, takes structured
 * settings typed by the schema, and lets the source refuse settings before anything is written,
 * in sync, the manager and the agent tools alike. Also the binding and config key finders.
 */

/** A Zoho-like kind: an organization bound after OAuth, a list of services and an object of overrides; refuses the label `bad`. */
final class AfinaK43Source extends AbstractConnectionSource
{
    /** @var list<array{0: array<string, mixed>, 1: string, 2: ?string}> */
    public array $validated = [];

    public function schemas(): array
    {
        return [new ConnectionSchema('k43crm', 'crm', ['live', 'test'], [
            new ConnectionField('label'),
            new ConnectionField('data_centre', 'enum', true, options: ['eu', 'com']),
            new ConnectionField('organization_id', required: true, boundAfterConnect: true),
            new ConnectionField('services', 'list', items: new ConnectionField('service', 'enum', options: ['books', 'inventory', 'crm'])),
            new ConnectionField('overrides', 'object', fields: [
                new ConnectionField('tax_code', required: true),
                new ConnectionField('rounding', 'int'),
            ]),
            new ConnectionField('extra', 'object'),
            new ConnectionField('client_secret', secret: true),
        ])];
    }

    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        $this->validated[] = [$fields, $environment, $current?->id()];

        if (($fields['api_domain'] ?? '') === 'https://www.zohoapis.com' && ($fields['data_centre'] ?? '') === 'eu') {
            // A relation between a declared setting and one the package wrote.
            return ['data_centre' => 'does not match the API domain'];
        }

        return ($fields['label'] ?? '') === 'bad' ? ['label' => 'is not allowed here'] : [];
    }
}

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->source = new AfinaK43Source();
    $this->app->make(ConnectionSources::class)->add($this->source);
    $this->sync = fn (array $entries, ?array $providers = null) => (new ConnectionConfigSync($this->repo, afinaConnections(), static fn () => null))->sync($entries, 'config', $providers);
    $this->entry = ['key' => 'crm-main', 'provider' => 'k43crm', 'environment' => 'live', 'account_key' => 'acme',
        'config' => ['label' => 'Main', 'data_centre' => 'eu']];
    $this->erp = ['key' => 'erp-main', 'provider' => 'fakeerp', 'environment' => 'live', 'account_key' => 'acme',
        'config' => ['base_url' => 'https://erp.example.test']];
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaK43Refusal(callable $call): ConnectionRefused
{
    try {
        $call();
    } catch (ConnectionRefused $e) {
        return $e;
    }

    throw new RuntimeException('Not refused.');
}

/** Writes settings as the package itself does after OAuth: straight to the repository, under the row lock. */
function afinaK43PackageWrites(ConnectionRepository $repo, string $id, array $settings): Connection
{
    return $repo->withLock($id, static fn (Connection $c) => $repo->upsert(new ConnectionChange($c->provider(), $c->type(), $c->environment(), $c->accountKey(),
        $c->status(), $settings + $c->config(), $c->configRevision(), $c->configKey())));
}

it('keeps the settings the package stored outside the schema when the entry changes, and writes nothing on a run without changes', function () {
    ($this->sync)([$this->entry]);
    $c = $this->repo->findByConfigKey('crm-main');
    afinaK43PackageWrites($this->repo, $c->id(), ['api_domain' => 'https://www.zohoapis.eu', 'org_snapshot' => ['name' => 'Acme', 'currency' => 'EUR']]);

    $changed = ($this->sync)([['config' => ['label' => 'Renamed', 'data_centre' => 'eu']] + $this->entry]);
    $after = $this->repo->get($c->id());
    $again = ($this->sync)([['config' => ['label' => 'Renamed', 'data_centre' => 'eu']] + $this->entry]);

    expect($changed['updated'])->toBe(['crm-main'])
        ->and(afinaCanon($after->config()))->toBe(afinaCanon(['label' => 'Renamed', 'data_centre' => 'eu', 'api_domain' => 'https://www.zohoapis.eu', 'org_snapshot' => ['name' => 'Acme', 'currency' => 'EUR']]))
        ->and($again['unchanged'])->toBe(['crm-main'])
        ->and($this->repo->get($c->id())->configRevision())->toBe($after->configRevision());
});

it('never overwrites a stored field bound after connect, reports a differing config value, and fills it while it is empty', function () {
    // Required, but bound after connect: not needed up front.
    $created = ($this->sync)([$this->entry]);
    $c = $this->repo->findByConfigKey('crm-main');
    afinaK43PackageWrites($this->repo, $c->id(), ['organization_id' => '20000000001']);

    $differs = ($this->sync)([['config' => ['label' => 'Main', 'data_centre' => 'eu', 'organization_id' => '999']] + $this->entry]);
    $same = ($this->sync)([['config' => ['label' => 'Main', 'data_centre' => 'eu', 'organization_id' => '20000000001']] + $this->entry]);
    $fresh = ($this->sync)([['key' => 'crm-test', 'environment' => 'test', 'config' => ['data_centre' => 'eu', 'organization_id' => '555']] + $this->entry]);

    expect($created['created'])->toBe(['crm-main'])
        ->and($c->status())->toBe('pending_auth')
        ->and($differs['unchanged'])->toBe(['crm-main'])
        ->and($differs['warnings'])->toBe(['crm-main: organization_id is bound after connecting and keeps its stored value; the config value differs.'])
        ->and($this->repo->get($c->id())->config()['organization_id'])->toBe('20000000001')
        ->and($same['warnings'])->toBe([])
        ->and($fresh['created'])->toBe(['crm-test'])
        ->and($this->repo->findByConfigKey('crm-test')->config()['organization_id'])->toBe('555');
});

it('disables only config-managed connections of the providers in its entries or of those given', function () {
    ($this->sync)([$this->entry, $this->erp]);
    $crm = $this->repo->findByConfigKey('crm-main');

    // A package's own run, as aZoho would do it: its list only, its provider as the scope.
    $package = ($this->sync)([$this->entry], ['k43crm']);
    $empty = ($this->sync)([]);
    $other = ($this->sync)([['key' => 'erp-2', 'account_key' => 'beta'] + $this->erp]);

    expect($package['disabled'])->toBe([])
        ->and($empty['disabled'])->toBe([])
        ->and($other['disabled'])->toBe(['erp-main'])
        ->and($this->repo->get($crm->id())->status())->not->toBe('disabled')
        ->and(($this->sync)([], ['k43crm'])['disabled'])->toBe(['crm-main'])
        ->and($this->repo->get($crm->id())->status())->toBe('disabled');
});

it('applies only the providers given with --provider and skips the other entries', function () {
    $this->app['config']->set('cms.settings.aFina.connections', [$this->entry, $this->erp]);
    $this->repo->upsert(new ConnectionChange('k43crm', 'crm', 'live', 'old', 'active', ['data_centre' => 'eu'], null, 'crm-old'));
    $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'old', 'active', ['base_url' => 'x'], null, 'erp-old'));
    $sync = new ConnectionConfigSync($this->repo, afinaConnections(), static fn () => null);

    [$code, $out] = afinaRunCommand(new ConnectionsSyncCommand(), ['--provider' => ['k43crm']], $sync);

    expect($code)->toBe(0)
        ->and($out)->toContain('created   crm-main')->toContain('disabled  crm-old')->toContain('skipped   erp-main')->not->toContain('erp-old')
        ->and($this->repo->findByConfigKey('erp-main'))->toBeNull()
        ->and($this->repo->findByConfigKey('erp-old')->status())->toBe('active');
});

it('takes structured settings typed by the schema, from arrays or JSON, and a second run changes nothing', function () {
    $structured = ['label' => 'Main', 'data_centre' => 'eu', 'services' => ['books', 'inventory'],
        'overrides' => ['rounding' => '2', 'tax_code' => 'VAT20'], 'extra' => ['mappings_file' => 'zoho.json', 'flags' => ['a' => true]]];

    $report = ($this->sync)([['config' => $structured] + $this->entry]);
    $c = $this->repo->findByConfigKey('crm-main');
    $again = ($this->sync)([['config' => $structured] + $this->entry]);
    $json = afinaConnections()->create('k43crm', '', 'test', 'json', ['data_centre' => 'com', 'services' => '["crm"]', 'overrides' => '{}', 'extra' => '[]'])->connection;

    expect($report['created'])->toBe(['crm-main'])
        ->and(afinaCanon($c->config()))->toBe(afinaCanon(['label' => 'Main', 'data_centre' => 'eu', 'services' => ['books', 'inventory'],
            'overrides' => ['tax_code' => 'VAT20', 'rounding' => 2], 'extra' => ['mappings_file' => 'zoho.json', 'flags' => ['a' => true]]]))
        ->and($again['unchanged'])->toBe(['crm-main'])
        // An empty object or list counts as left out.
        ->and(afinaCanon($json->config()))->toBe(['data_centre' => 'com', 'services' => ['crm']]);
});

it('refuses a structured value that does not fit its schema before anything is written', function (array $config, string $field) {
    $report = ($this->sync)([['config' => ['data_centre' => 'eu'] + $config] + $this->entry]);
    $manager = afinaK43Refusal(fn () => afinaConnections()->create('k43crm', '', 'live', 'other', ['data_centre' => 'eu'] + $config));

    expect($report['failed'])->toHaveKey('crm-main')
        ->and($manager->field)->toBe($field)
        ->and(DB::table('afina_connections')->count())->toBe(0);
})->with([
    'unknown list item' => [['services' => ['books', 'mail']], 'config.services.1'],
    'object for a list' => [['services' => ['a' => 'books']], 'config.services'],
    'unknown key' => [['overrides' => ['tax_code' => 'VAT20', 'colour' => 'red']], 'config.overrides'],
    'missing required key' => [['overrides' => ['rounding' => 2]], 'config.overrides'],
    'wrong nested type' => [['overrides' => ['tax_code' => 'VAT20', 'rounding' => 'half']], 'config.overrides.rounding'],
    'bad JSON' => [['services' => '["books"'], 'config.services'],
    'too large' => [['extra' => ['blob' => str_repeat('x', 1990), 'more' => array_fill(0, 10, str_repeat('y', 1990))]], 'config.extra'],
    'JSON list for an object' => [['extra' => '["a", "b"]'], 'config.extra'],
    'JSON object for a list' => [['services' => '{"0": "books"}'], 'config.services'],
    'JSON object for a nested list' => [['extra' => '{"x": 1}', 'services' => '[{"0": "books"}]'], 'config.services.0'],
]);

it('keeps the JSON container: an object with numeric keys is an object, and an array of any keys may be one', function () {
    $c = afinaConnections()->create('k43crm', '', 'live', 'acme', ['data_centre' => 'eu', 'extra' => '{"0": "zero", "1": {"2": "two"}}'])->connection;
    $array = afinaConnections()->create('k43crm', '', 'test', 'acme', ['data_centre' => 'eu', 'extra' => ['zero', 'one']])->connection;

    expect($c->config()['extra'])->toBe([0 => 'zero', 1 => [2 => 'two']])
        // A PHP array cannot say which it is: a list-shaped one is taken as an object of numeric keys.
        ->and($array->config()['extra'])->toBe(['zero', 'one']);
});

it('declares structured and bound fields only within the rules, and shows the new keys only when set', function () {
    $plain = new ConnectionField('base_url');
    $make = static fn (callable $f) => (function () use ($f) {
        try {
            $f();
        } catch (ConnectionException $e) {
            return $e->getMessage();
        }

        return 'accepted';
    })();

    expect($plain->toArray())->toBe(['key' => 'base_url', 'type' => 'string', 'required' => false, 'secret' => false, 'options' => [], 'label' => '', 'help' => ''])
        ->and((new ConnectionField('services', 'list', items: new ConnectionField('service'), boundAfterConnect: true))->toArray())
        ->toMatchArray(['bound_after_connect' => true, 'items' => ['key' => 'service', 'type' => 'string', 'required' => false, 'secret' => false, 'options' => [], 'label' => '', 'help' => '']])
        ->and($make(fn () => new ConnectionField('token', 'list', secret: true)))->toContain('Unsupported type')
        ->and($make(fn () => new ConnectionField('token', secret: true, boundAfterConnect: true)))->toContain('never bound after connect')
        ->and($make(fn () => new ConnectionField('items', 'string', items: new ConnectionField('x'))))->toContain('list fields only')
        ->and($make(fn () => new ConnectionField('list', 'list', items: new ConnectionField('x', secret: true))))->toContain('never secret')
        ->and($make(fn () => new ConnectionField('obj', 'object', fields: [new ConnectionField('pw', secret: true)])))->toContain('secret')
        ->and($make(fn () => new ConnectionField('obj', 'string', fields: [new ConnectionField('a')])))->toContain('object fields only');
});

it('lets the source refuse settings before they are written: in sync, on create and update in the manager, and through the agent tool', function () {
    $sync = ($this->sync)([['config' => ['label' => 'bad', 'data_centre' => 'eu']] + $this->entry]);
    $create = afinaK43Refusal(fn () => afinaConnections()->create('k43crm', '', 'live', 'acme', ['label' => 'bad', 'data_centre' => 'eu']));
    $c = afinaConnections()->create('k43crm', '', 'live', 'acme', ['label' => 'Good', 'data_centre' => 'eu'])->connection;
    $update = afinaK43Refusal(fn () => afinaConnections()->update($c->id(), $c->configRevision(), ['label' => 'bad', 'data_centre' => 'eu']));
    $mcp = afinaMcpCall(ConnectionSaveTool::class, ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => $c->configRevision(),
        'config' => ['label' => 'bad'], 'reason' => 'rename']);
    $configKept = ($this->sync)([['key' => 'crm-2', 'account_key' => 'beta'] + $this->entry]);
    $updateInSync = ($this->sync)([['key' => 'crm-2', 'account_key' => 'beta', 'config' => ['label' => 'bad', 'data_centre' => 'eu']] + $this->entry]);

    expect($sync['failed']['crm-main'])->toBe('The settings are not valid: label: is not allowed here')
        ->and($this->repo->findByConfigKey('crm-main'))->toBeNull()
        ->and($create->reason)->toBe(ConnectionRefused::INVALID)
        ->and($create->field)->toBe('config.label')
        ->and($create->details)->toBe(['label: is not allowed here'])
        ->and($update->field)->toBe('config.label')
        ->and($mcp['ok'])->toBeFalse()
        ->and($mcp['json'])->toContain('label: is not allowed here')
        ->and($this->repo->get($c->id())->config()['label'])->toBe('Good')
        ->and($this->repo->get($c->id())->configRevision())->toBe($c->configRevision())
        ->and($configKept['created'])->toBe(['crm-2'])
        ->and($updateInSync['failed']['crm-2'])->toContain('label: is not allowed here')
        ->and($this->repo->findByConfigKey('crm-2')->config())->toBe(['label' => 'Main', 'data_centre' => 'eu'])
        // The source sees the typed settings, the environment and, on update, the stored connection.
        ->and($this->source->validated[2])->toBe([['label' => 'Good', 'data_centre' => 'eu'], 'live', null])
        ->and($this->source->validated[3][2])->toBe($c->id());
});

it('refuses settings when the validation itself fails, and asks no source that does not validate', function () {
    $broken = new class () extends AbstractConnectionSource {
        public function schemas(): array
        {
            return [new ConnectionSchema('k43broken', 'crm', ['live'], [new ConnectionField('label')])];
        }

        public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
        {
            throw new RuntimeException('database ' . AFINA_MCP_MARKER);
        }
    };
    $this->app->make(ConnectionSources::class)->add($broken);

    $refused = afinaK43Refusal(fn () => afinaConnections()->create('k43broken', '', 'live', 'a', ['label' => 'x']));
    $plain = afinaFakeConnection();

    expect($refused->getMessage())->toBe('The settings of k43broken could not be validated (RuntimeException).')
        ->and(DB::table('afina_connections')->where('provider', 'k43broken')->count())->toBe(0)
        ->and($plain->status())->toBe('active')
        ->and(FakeConnector::$calls)->toBe(1);
});

it('finds a connection by its binding and by its config key', function () {
    ($this->sync)([$this->entry]);
    $ui = afinaFakeConnection('acme', 'test');

    expect($this->repo->find('k43crm', 'acme', 'live')?->configKey())->toBe('crm-main')
        ->and($this->repo->find('fakeerp', 'acme', 'test')?->id())->toBe($ui->id())
        ->and($this->repo->find('fakeerp', 'acme', 'live'))->toBeNull()
        ->and($this->repo->find('fakeerp', 'test', 'acme'))->toBeNull()
        ->and($this->repo->findByConfigKey('crm-main')?->provider())->toBe('k43crm')
        ->and($this->repo->findByConfigKey('nope'))->toBeNull();
});

it('keeps what the package writes between the sync read and its row lock', function () {
    ($this->sync)([$this->entry]);
    $c = $this->repo->findByConfigKey('crm-main');
    $wrote = false;
    // The package records its OAuth outcome after the sync read the connection and before it locks the row.
    DB::listen(function ($query) use (&$wrote, $c) {
        if (!$wrote && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select') && str_contains(afinaPlainSql($query->sql), 'config_key = ?')) {
            $wrote = true;
            afinaK43PackageWrites($this->repo, $c->id(), ['api_domain' => 'https://www.zohoapis.eu', 'organization_id' => '20000000001']);
        }
    });

    $report = ($this->sync)([['config' => ['label' => 'Renamed', 'data_centre' => 'eu', 'organization_id' => '999']] + $this->entry]);

    expect($wrote)->toBeTrue()
        ->and($report['updated'])->toBe(['crm-main'])
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['label' => 'Renamed', 'data_centre' => 'eu', 'organization_id' => '20000000001', 'api_domain' => 'https://www.zohoapis.eu']));
});

it('validates the settings merged again under the row lock, so a package write in between cannot slip past the validator', function () {
    ($this->sync)([$this->entry]);
    $c = $this->repo->findByConfigKey('crm-main');
    $wrote = false;
    DB::listen(function ($query) use (&$wrote, $c) {
        if (!$wrote && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select') && str_contains(afinaPlainSql($query->sql), 'config_key = ?')) {
            $wrote = true;
            afinaK43PackageWrites($this->repo, $c->id(), ['api_domain' => 'https://www.zohoapis.com']);
        }
    });

    $report = ($this->sync)([['config' => ['label' => 'Renamed', 'data_centre' => 'eu']] + $this->entry]);

    expect($wrote)->toBeTrue()
        ->and($report['failed']['crm-main'])->toBe('The settings are not valid: data_centre: does not match the API domain')
        ->and(afinaCanon($this->repo->get($c->id())->config()))->toBe(afinaCanon(['api_domain' => 'https://www.zohoapis.com', 'label' => 'Main', 'data_centre' => 'eu']));
});

it('shows an object field with numeric keys as a JSON object in the manager form', function () {
    $c = afinaConnections()->create('k43crm', '', 'live', 'acme', ['data_centre' => 'eu', 'extra' => '{"0": "zero"}'])->connection;
    $edit = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();

    preg_match('/<textarea name="config\[extra\]"[^>]*>(.*?)<\/textarea>/s', $edit, $m);

    expect(json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES)))->toEqual((object) ['0' => 'zero']);
});

it('renders structured settings as JSON in the manager form, never insists on a bound field, and saves the form back unchanged', function () {
    $c = afinaConnections()->create('k43crm', '', 'live', 'acme', ['label' => 'Main', 'data_centre' => 'eu', 'services' => ['books'],
        'overrides' => ['tax_code' => 'VAT20', 'rounding' => 2]])->connection;
    $add = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'k43crm'])->getContent();
    $edit = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    preg_match_all('/<textarea name="config\[(\w+)\]"[^>]*>(.*?)<\/textarea>/s', $edit, $m);
    $posted = array_combine($m[1], array_map(static fn (string $v) => html_entity_decode($v, ENT_QUOTES), $m[2]));

    $saved = afinaManagerPost('connectionSave', ['action' => 'update', 'connection' => $c->id(), 'expected_revision' => (string) $c->configRevision(),
        'config' => ['label' => 'Main', 'data_centre' => 'eu', 'organization_id' => ''] + $posted, 'return' => 'edit=' . $c->id()]);
    $stored = $this->repo->get($c->id());

    expect(array_keys($posted))->toBe(['services', 'overrides', 'extra'])
        ->and(json_decode($posted['services'], true))->toBe(['books'])
        ->and(afinaCanon(json_decode($posted['overrides'], true)))->toBe(afinaCanon(['tax_code' => 'VAT20', 'rounding' => 2]))
        ->and($add)->toMatch('/name="config\[organization_id\]"(?![^>]*required)[^>]*>/')
        ->and($add)->toMatch('/name="config\[data_centre\]"[^>]*required/')
        ->and($saved->getStatusCode())->toBe(303)
        ->and(afinaCanon($stored->config()))->toBe(afinaCanon($c->config()))
        ->and($stored->configRevision())->toBe($c->configRevision());
});

it('treats stored nested settings that only differ in key order as unchanged, in sync and in the manager', function () {
    $structured = ['label' => 'Main', 'data_centre' => 'eu', 'extra' => ['flags' => ['a' => true, 'b' => false], 'mappings_file' => 'zoho.json']];
    ($this->sync)([['config' => $structured] + $this->entry]);
    $c = $this->repo->findByConfigKey('crm-main');
    $reordered = ['mappings_file' => 'zoho.json', 'flags' => ['b' => false, 'a' => true]];
    DB::table('afina_connections')->where('id', $c->id())->update(['config' => json_encode(['extra' => $reordered] + $c->config())]);
    $revision = $this->repo->get($c->id())->configRevision();

    $again = ($this->sync)([['config' => $structured] + $this->entry]);
    $ui = afinaConnections()->create('k43crm', '', 'test', 'ui-acct', $structured)->connection;
    DB::table('afina_connections')->where('id', $ui->id())->update(['config' => json_encode(['extra' => $reordered] + $ui->config())]);
    $saved = afinaConnections()->update($ui->id(), $ui->configRevision(), $structured);

    expect($saved->connection->configRevision())->toBe($ui->configRevision())
        ->and($again['unchanged'])->toBe(['crm-main'])
        ->and($again['updated'])->toBe([])
        ->and($this->repo->get($c->id())->configRevision())->toBe($revision);
});
