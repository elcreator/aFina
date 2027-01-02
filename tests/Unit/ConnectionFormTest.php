<?php

require_once __DIR__ . '/../connections.php';

use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\InvalidManifestException;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\ProviderException;
use Illuminate\Support\Facades\DB;

/**
 * The connection form asks for what it needs: required and optional fields are marked, required secrets are required
 * when a connection is added, what exists only afterwards is disabled, and connector and provider manifests may
 * declare the forms of their values like any other package.
 */
final class AfinaFormConnector implements ConnectorInterface
{
    public static function manifest(array $secret = [], array $public = [], string $accountPattern = '[a-z]{2,8}'): ConnectorManifest
    {
        return new ConnectorManifest('formerp', 'Form ERP', 'x/y', '1', 'erp', ['order'], [
            ['key' => 'base_url', 'type' => 'string', 'label' => 'Address', 'required' => true, 'pattern' => 'https?://\S+', 'help' => 'With https://'] + $public,
            ['key' => 'verify_tls', 'type' => 'bool', 'label' => 'Verify TLS', 'default' => true],
            ['key' => 'mode', 'type' => 'select', 'label' => 'Mode', 'required' => true, 'options' => ['a', 'b']],
            ['key' => 'note', 'type' => 'string', 'label' => 'Note'],
            ['key' => 'retries', 'type' => 'int', 'label' => 'Retries', 'default' => 0],
            ['key' => 'hook_id', 'type' => 'string', 'label' => 'Hook ID', 'after_create' => true],
        ], [
            ['key' => 'api_key', 'type' => 'string', 'label' => 'API key', 'required' => true] + $secret,
            ['key' => 'signing_secret', 'type' => 'string', 'label' => 'Signing secret', 'required' => true],
        ], [], ['live', 'test'], self::class, accountPattern: $accountPattern, accountHelp: 'Two to eight letters.');
    }

    public static function validateSettings(array $fields, string $environment): array
    {
        return $environment === 'live' && str_starts_with($fields['base_url'], 'http:') ? ['base_url' => 'Live needs https.'] : [];
    }

    public function capabilities(ConnectionInterface $connection): array
    {
        return [];
    }

    public function health(ConnectionInterface $connection): array
    {
        return ['ok' => false, 'steps' => [['id' => 'settings', 'status' => 'fail', 'code' => 'BAD_KEY', 'message_key' => 'aFina::global.oauth_outcome_client_refused'],
            ['id' => 'probe', 'status' => 'warn', 'code' => 'SLOW']]];
    }
}

function afinaFormProvider(array $fields = [], string $accountField = 'account_id'): ProviderManifest
{
    return new ProviderManifest('formpay', 'Form Pay', '1.0', 'x/pay', '1', $fields ?: [
        ['key' => 'account_id', 'type' => 'string', 'label' => 'Account ID', 'required' => true, 'pattern' => 'acct_[a-z0-9]+'],
        ['key' => 'secret_key', 'type' => 'secret', 'label' => 'Secret key', 'required' => true, 'pattern' => '[sr]k_(test|live)_\S+'],
        ['key' => 'webhook_secret', 'type' => 'secret', 'label' => 'Webhook secret', 'required' => true],
        ['key' => 'environment', 'type' => 'enum', 'label' => 'Mode', 'required' => true, 'options' => ['test', 'live']],
    ], sandbox: true, accountField: $accountField);
}

/** Payment providers as connections, without Finance's own tester. */
final class AfinaFormPay extends AbstractConnectionSource
{
    public function schemas(): array
    {
        return [FinanceConnectionSource::schemaOf(afinaFormProvider())];
    }

    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        return (new ReflectionClass(FinanceConnectionSource::class))->newInstanceWithoutConstructor()->validate($fields, $schema, $environment, $current);
    }
}

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $registry = new ConnectorRegistry();
    $registry->register(AfinaFormConnector::manifest());
    $this->app->make(ConnectionSources::class)->add(new ConnectorConnectionSource($registry));
    $this->app->make(ConnectionSources::class)->add(new AfinaFormPay());
    $this->erp = ['config' => ['base_url' => 'https://erp.example.test', 'verify_tls' => '1', 'mode' => 'a'], 'credentials' => ['api_key' => AFINA_MCP_MARKER]];
    $this->pay = ['config' => ['account_id' => 'acct_1', 'environment' => 'live'], 'credentials' => ['secret_key' => 'sk_live_1']];
    $this->post = fn (string $provider, string $account, array $in) => afinaManagerPost('connectionSave', ['action' => 'create', 'provider' => $provider, 'environment' => 'live', 'account' => $account] + $in);
    $this->refused = function (callable $call): ConnectionRefused {
        try {
            $call();
        } catch (ConnectionRefused $e) {
            return $e;
        }

        throw new RuntimeException('Not refused.');
    };
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

/** @return array<string, string> the markup of each label of the form, by its text */
function afinaFormLabels(string $html): array
{
    preg_match_all('~<label[^>]*>(.*?)</label>~s', $html, $m);
    $out = [];

    foreach ($m[1] as $label) {
        $out[trim(preg_replace('~\s*\(.*~s', '', strip_tags(preg_split('~<(input|select|textarea)~', $label)[0])))] = $label;
    }

    return $out;
}

it('marks required and optional fields and lets the browser insist on required secrets when a connection is added', function () {
    $add = afinaFormLabels((string) afinaManagerGet(['tab' => 'connections', 'add' => 'formerp'])->getContent());

    expect($add['Account'])->toContain('(required)')->toContain('pattern="[a-z]{2,8}"')->toContain(' required')->toContain('Two to eight letters.')
        ->and($add['Address'])->toContain('(required)')->toContain('pattern="https?://\S+"')
        ->and($add['Note'])->toContain('(optional)')->not->toContain(' required')
        ->and($add['API key'])->toContain('(required)')->toMatch('~<input type="password"[^>]* required~')
        ->and($add['Reason'])->toContain('(optional)')
        ->and($add['Verify TLS'])->not->toContain('(optional)')->not->toContain('(required)');
});

it('disables what is known only once the connection exists, on the add form alone', function () {
    $add = afinaFormLabels((string) afinaManagerGet(['tab' => 'connections', 'add' => 'formerp'])->getContent());
    ($this->post)('formerp', 'main', $this->erp);
    $id = (string) DB::table('afina_connections')->value('id');
    $edit = afinaFormLabels((string) afinaManagerGet(['tab' => 'connections', 'edit' => $id])->getContent());

    foreach (['Signing secret', 'Hook ID'] as $label) {
        expect($add[$label])->toContain('(after creating)')->toContain(' disabled ')->not->toContain('name=')
            ->and($edit[$label])->toContain('name=')->not->toContain(' disabled');
    }

    expect($edit['Signing secret'])->toContain('(required)')
        ->and($edit['Hook ID'])->toContain('(optional)')
        // Already added: an empty secret keeps the stored one.
        ->and($edit['API key'])->not->toMatch('~<input[^>]* required~');
});

it('starts with the package defaults and an empty required choice, so nothing is saved unseen', function () {
    $add = afinaFormLabels((string) afinaManagerGet(['tab' => 'connections', 'add' => 'formerp'])->getContent());

    expect($add['Verify TLS'])->toMatch('~type="checkbox"[^>]*checked~')
        ->and($add['Mode'])->toMatch('~<select[^>]* required~')->toContain('<option value=""></option>')
        // What applies when it is left empty, 0 as well.
        ->and($add['Retries'])->toContain('(default: 0)')->toContain('value="0"')->not->toContain('(optional)');
});

it('answers a value outside a long list with the number of choices, not with all of them', function () {
    $value = new ReflectionMethod(afinaConnections(), 'value');
    $refusal = static function (array $options) use ($value): string {
        try {
            $value->invoke(afinaConnections(), new ConnectionField('zone', 'enum', options: $options), 'Mars', 'config.zone');
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return '';
    };

    expect($refusal(['a', 'b']))->toContain('is one of: a, b')
        ->and($refusal(DateTimeZone::listIdentifiers()))->toContain('values the form lists')->not->toContain('Europe/Bratislava');
});

it('refuses a form without a required secret and stores nothing, while the console may bring it later', function () {
    $response = ($this->post)('formerp', 'main', ['credentials' => []] + $this->erp);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Enter API key.')
        ->and(DB::table('afina_connections')->count())->toBe(0);

    $saved = afinaConnections()->create('formerp', '', 'live', 'main', $this->erp['config']);

    expect($saved->missing)->toBe(['api_key', 'signing_secret'])
        ->and($saved->connection->status())->toBe('pending_auth');
});

it('holds a manifest\'s value forms, account form and own settings check on create', function () {
    $m = afinaConnections();
    $create = fn (string $account, array $config, string $environment = 'live') => fn () => $m->create('formerp', '', $environment, $account, $config + $this->erp['config']);
    $http = ($this->refused)($create('main', ['base_url' => 'http://erp.example.test']));

    expect(($this->refused)($create('', []))->field)->toBe('account')
        ->and(($this->refused)($create('Main 1', []))->field)->toBe('account')
        ->and(($this->refused)($create('main', ['base_url' => 'erp.example.test']))->field)->toBe('config.base_url')
        ->and($http->field)->toBe('config.base_url')
        ->and($http->getMessage())->toContain('Live needs https.')
        ->and($create('main', ['base_url' => 'http://erp.example.test'], 'test')()->connection->environment())->toBe('test');
});

it('says what a failed step means, not only its code', function () {
    $message = afinaConnections()->create('formerp', '', 'live', 'main', $this->erp['config'], ['api_key' => 'key-0001'])->check->message;

    expect($message)->toContain('The provider refused the OAuth app: check its client id and secret. (BAD_KEY)')
        ->toContain('probe: SLOW');
});

it('keeps a config entry working whose account was stored before the form was declared', function () {
    $repo = $this->app->make(ConnectionRepository::class);
    $entry = fn (string $key, string $account) => ['key' => $key, 'provider' => 'formerp', 'environment' => 'live', 'account_key' => $account, 'config' => $this->erp['config']];
    $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('formerp', 'erp', 'live', 'Old Name 1', 'active', ['base_url' => 'https://old.example.test', 'mode' => 'a'], null, 'old'));
    $report = (new ConnectionConfigSync($repo, afinaConnections(), fn (string $name) => null))->sync([$entry('old', 'Old Name 1'), $entry('new', 'New Name 1')], 'config');

    expect($report['updated'])->toBe(['old'])
        ->and(array_keys($report['failed']))->toBe(['new']);
});

it('takes the account from the setting that names it and asks for it once', function () {
    $m = afinaConnections();
    $add = afinaFormLabels((string) afinaManagerGet(['tab' => 'connections', 'add' => 'formpay'])->getContent());
    $c = $m->create('formpay', '', 'live', '', ...array_values($this->pay))->connection;
    $other = ($this->refused)(fn () => $m->create('formpay', '', 'test', 'shop', ['environment' => 'test'] + $this->pay['config'], []));
    $none = ($this->refused)(fn () => $m->create('formpay', '', 'test', 'acct_1', ['environment' => 'test']));
    $moved = ($this->refused)(fn () => $m->update($c->id(), $c->configRevision(), ['account_id' => 'acct_2', 'environment' => 'live']));

    expect($add)->not->toHaveKey('Account')->toHaveKey('Account ID')
        ->and($c->accountKey())->toBe('acct_1')
        ->and([$other->field, $none->field, $moved->field])->toBe(['account', 'config.account_id', 'config.account_id'])
        ->and($m->update($c->id(), $c->configRevision(), $this->pay['config'])->connection->accountKey())->toBe('acct_1');
});

it('still saves a connection whose account setting differed from its key before', function () {
    $repo = $this->app->make(ConnectionRepository::class);
    $c = $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('formpay', 'payment', 'live', 'shop', 'active', $this->pay['config']));

    expect(afinaConnections()->update($c->id(), $c->configRevision(), $this->pay['config'])->connection->accountKey())->toBe('shop');
});

it('refuses a payment mode unlike the environment of the connection', function () {
    $e = ($this->refused)(fn () => afinaConnections()->create('formpay', '', 'test', '', ...array_values($this->pay)));

    expect($e->field)->toBe('config.environment')->and($e->getMessage())->toContain('test environment');
});

it('asks for the environment of a payment connection once and stores it as the mode too', function () {
    $m = afinaConnections();
    $add = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'formpay'])->getContent();
    $c = $m->create('formpay', '', 'test', '', ['account_id' => 'acct_1'], ['secret_key' => 'sk_test_1'])->connection;
    $edit = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $c->id()])->getContent();
    $repo = $this->app->make(ConnectionRepository::class);
    $old = $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('formpay', 'payment', 'live', 'acct_9', 'active', ['account_id' => 'acct_9', 'environment' => 'test']));

    expect($add)->toContain('name="environment"')->not->toContain('config[environment]')
        ->and($c->config()['environment'])->toBe('test')
        ->and($edit)->toContain('config[account_id]')->not->toContain('config[environment]')
        ->and($m->update($c->id(), $c->configRevision(), ['account_id' => 'acct_1'])->connection->config()['environment'])->toBe('test')
        ->and((string) afinaManagerGet(['tab' => 'connections', 'edit' => $old->id()])->getContent())->toContain('config[environment]')
        ->and($m->update($old->id(), $old->configRevision(), ['account_id' => 'acct_9'])->connection->config()['environment'])->toBe('test');
});

it('lets a required setting known only after creating stay out until it was entered once', function () {
    $source = new class extends AbstractConnectionSource {
        public function schemas(): array
        {
            return [new ConnectionSchema('hookpay', 'payment', ['live', 'test'], [new ConnectionField('label'), new ConnectionField('webhook_id', required: true, afterCreate: true)])];
        }
    };
    $this->app->make(ConnectionSources::class)->add($source);
    $m = afinaConnections();
    $sync = $this->app->make(ConnectionConfigSync::class);
    $entry = ['key' => 'hook', 'provider' => 'hookpay', 'environment' => 'live', 'account_key' => 'shop', 'config' => ['label' => 'Shop']];
    $reports = [$sync->sync([$entry]), $sync->sync([$entry]), $sync->sync([['config' => ['label' => 'Shop 2']] + $entry])];
    $c = $m->create('hookpay', '', 'live', 'main', ['label' => 'A'])->connection;
    $c = $m->update($c->id(), $c->configRevision(), ['label' => 'B'])->connection;
    $c = $m->update($c->id(), $c->configRevision(), ['label' => 'B', 'webhook_id' => 'W1'])->connection;

    expect(array_column($reports, 'failed'))->toBe([[], [], []])
        ->and([$reports[0]['created'], $reports[2]['updated']])->toBe([['hook'], ['hook']])
        ->and(($this->refused)(fn () => $m->update($c->id(), $c->configRevision(), ['label' => 'C']))->field)->toBe('config.webhook_id');
});

it('refuses a manifest whose forms do not fit', function () {
    expect(fn () => AfinaFormConnector::manifest(accountPattern: '(open'))->toThrow(InvalidManifestException::class)
        ->and(fn () => AfinaFormConnector::manifest(secret: ['pattern' => '[a-z']))->toThrow(InvalidManifestException::class)
        ->and(fn () => AfinaFormConnector::manifest(public: ['default' => 5]))->toThrow(InvalidManifestException::class)
        ->and(fn () => afinaFormProvider(accountField: 'secret_key'))->toThrow(ProviderException::class)
        ->and(fn () => afinaFormProvider(accountField: 'nope'))->toThrow(ProviderException::class)
        ->and(fn () => new ConnectionField('a', 'enum', options: ['x'], default: 'y'))->toThrow(ConnectionException::class)
        ->and(fn () => new ConnectionField('a', secret: true, default: 'y'))->toThrow(ConnectionException::class);
});
