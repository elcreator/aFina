<?php

require_once __DIR__ . '/../connections.php';

use AfinaTests\Connections\FakeConnector;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Illuminate\Support\Facades\DB;

/**
 * A provider declares the form of its account keys and of its text settings; aFina refuses anything else on every
 * path (screen, CLI, MCP, config sync, a package binding a deferred key) and the form shows the form before posting.
 */

const AFINA_KEY_PATTERN = '[a-z0-9][a-z0-9_\-]{0,63}';

final class AfinaPatternSource extends AbstractConnectionSource
{
    public function __construct(private readonly bool $deferred = false)
    {
    }

    public function schemas(): array
    {
        return [new ConnectionSchema($this->deferred ? 'fakepatterndeferred' : 'fakepattern', 'erp', ['live', 'test'], [
            new ConnectionField('region', 'string', label: 'Region', help: 'Two lower-case letters.', pattern: '[a-z]{2}'),
            new ConnectionField('token', 'string', secret: true, label: 'Token', pattern: 'tok_[A-Za-z0-9]+'),
        ], 'Fake Pattern', deferredAccount: $this->deferred, accountPattern: $this->deferred ? 'acct_[0-9]+' : AFINA_KEY_PATTERN,
            accountHelp: 'Lower-case letters, digits, dashes or underscores.')];
    }
}

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->deferred = new AfinaPatternSource(true);
    $this->app->make(ConnectionSources::class)->add(new AfinaPatternSource());
    $this->app->make(ConnectionSources::class)->add($this->deferred);
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaPatternRefusal(callable $call): ConnectionRefused
{
    try {
        $call();
    } catch (ConnectionRefused $e) {
        return $e;
    }

    throw new RuntimeException('Not refused.');
}

it('refuses a pattern that does not compile or sits on a field that is not a string', function () {
    $bad = [
        fn () => new ConnectionField('a', 'string', pattern: '[a-z'),
        fn () => new ConnectionField('a', 'int', pattern: '[0-9]+'),
        fn () => new ConnectionField('a', 'string', pattern: str_repeat('a', ConnectionField::MAX_PATTERN_LENGTH + 1)),
        fn () => new ConnectionSchema('p', 'erp', ['live'], [], accountPattern: '(unclosed'),
    ];

    foreach ($bad as $i => $make) {
        expect(fn () => $make())->toThrow(ConnectionException::class);
    }
});

it('matches the whole value, never a part of it', function () {
    $field = new ConnectionField('a', pattern: '[a-z]{2}');
    $schema = new ConnectionSchema('p', 'erp', ['live'], [], accountPattern: AFINA_KEY_PATTERN);

    expect([$field->accepts('eu'), $field->accepts('eur'), $field->accepts("eu\n"), $field->accepts('xeu')])->toBe([true, false, false, false])
        ->and(array_map($schema->acceptsAccount(...), ['books-eu', '20109039383', 'Zoho Books', 'UPPER', '', '-lead', str_repeat('a', 65)]))
        ->toBe([true, true, false, false, false, false, false])
        ->and((new ConnectionSchema('p', 'erp', ['live'], []))->acceptsAccount('Any Thing'))->toBeTrue();
});

it('refuses an account key, a setting or a secret out of the provider form, storing nothing and echoing no secret', function () {
    $m = afinaConnections();
    $cases = [
        'account' => [fn () => $m->create('fakepattern', '', 'live', 'Zoho Books'), fn () => $m->create('fakepattern', '', 'live', ''),
            fn () => $m->create('fakepattern', '', 'live', 'Shop')],
        'config.region' => [fn () => $m->create('fakepattern', '', 'live', 'shop', ['region' => 'EU'])],
        'credentials.token' => [fn () => $m->create('fakepattern', '', 'live', 'shop', [], ['token' => AFINA_MCP_MARKER])],
    ];

    foreach ($cases as $field => $calls) {
        foreach ($calls as $call) {
            $e = afinaPatternRefusal($call);
            expect($e->reason)->toBe(ConnectionRefused::INVALID, $field)
                ->and($e->field)->toBe($field)
                ->and($e->getMessage())->not->toContain(AFINA_MCP_MARKER);
        }
    }

    $saved = $m->create('fakepattern', '', 'live', 'shop-eu', ['region' => 'eu'], ['token' => 'tok_1']);

    expect(afinaPatternRefusal(fn () => $m->create('fakepattern', '', 'live', 'Zoho Books'))->getMessage())->toContain(AFINA_KEY_PATTERN)
        ->and($saved->connection->accountKey())->toBe('shop-eu')
        ->and($saved->connection->config())->toBe(['region' => 'eu'])
        ->and(DB::table('afina_connections')->count())->toBe(1);
});

it('holds the form on update, on a new secret and in config sync too', function () {
    $m = afinaConnections();
    $c = $m->create('fakepattern', '', 'live', 'shop', ['region' => 'eu'], ['token' => 'tok_1'])->connection;
    $update = afinaPatternRefusal(fn () => $m->update($c->id(), $c->configRevision(), ['region' => 'Europe']));
    $secret = afinaPatternRefusal(fn () => $m->setCredentials($c->id(), ['token' => AFINA_MCP_MARKER]));
    $sync = (new ConnectionConfigSync($this->app->make(ConnectionRepository::class), $m, fn (string $name) => null))->sync([
        ['key' => 'bad-account', 'provider' => 'fakepattern', 'environment' => 'test', 'account_key' => 'Zoho Books', 'config' => ['region' => 'eu']],
        ['key' => 'bad-region', 'provider' => 'fakepattern', 'environment' => 'test', 'account_key' => 'shop-test', 'config' => ['region' => 'EU']],
        ['key' => 'good', 'provider' => 'fakepattern', 'environment' => 'test', 'account_key' => 'shop-test', 'config' => ['region' => 'eu']],
    ], 'config');

    expect([$update->field, $secret->field])->toBe(['config.region', 'credentials.token'])
        ->and($secret->getMessage())->not->toContain(AFINA_MCP_MARKER)
        ->and($m->get($c->id())->config())->toBe(['region' => 'eu'])
        ->and(array_keys($sync['failed']))->toBe(['bad-account', 'bad-region'])
        ->and($sync['failed']['bad-account'])->toContain(AFINA_KEY_PATTERN)
        ->and($sync['created'])->toBe(['good']);
});

it('leaves a deferred account provisional until its package binds a key of the provider form', function () {
    $m = afinaConnections();
    $provisional = $m->create('fakepatterndeferred', '', 'live', '')->connection;
    $refused = afinaPatternRefusal(fn () => $m->create('fakepatterndeferred', '', 'live', 'Acme'));
    $bindRefused = afinaPatternRefusal(fn () => $m->bindAccountKey($provisional->id(), 'acme', $this->deferred));
    $bound = $m->bindAccountKey($provisional->id(), 'acct_42', $this->deferred);

    expect($provisional->accountKeyProvisional())->toBeTrue()
        ->and([$refused->field, $bindRefused->field, $bindRefused->reason])->toBe(['account', 'account', ConnectionRefused::INVALID])
        ->and($bound->accountKey())->toBe('acct_42');
});

it('describes the patterns only where set, so a schema without them keeps its shape', function () {
    $schemas = [];

    foreach (afinaConnections()->schemas() as $schema) {
        $schemas[$schema->provider] = $schema->toArray();
    }

    expect($schemas['fakepattern'])->toMatchArray(['account_pattern' => AFINA_KEY_PATTERN, 'account_help' => 'Lower-case letters, digits, dashes or underscores.'])
        ->and(array_column($schemas['fakepattern']['fields'], 'pattern', 'key'))->toBe(['region' => '[a-z]{2}', 'token' => 'tok_[A-Za-z0-9]+'])
        ->and($schemas[FakeConnector::ID])->not->toHaveKey('account_pattern')
        ->and(array_filter($schemas[FakeConnector::ID]['fields'], static fn (array $f) => array_key_exists('pattern', $f)))->toBe([]);
});

it('shows the account form on the add page and refuses a key out of it from the screen', function () {
    $form = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'fakepattern'])->getContent();
    $deferred = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'fakepatterndeferred'])->getContent();
    $posted = afinaManagerPost('connectionSave', ['action' => 'create', 'provider' => 'fakepattern', 'environment' => 'live', 'account' => 'Zoho Books',
        'config' => ['region' => 'eu'], 'return' => 'add=fakepattern']);

    expect($form)->toContain('name="account" maxlength="191"')
        ->toContain('pattern="' . AFINA_KEY_PATTERN . '"')
        ->toContain('Lower-case letters, digits, dashes or underscores.')
        ->toContain('pattern="[a-z]{2}"')
        ->toContain('pattern="tok_[A-Za-z0-9]+"')
        ->and(preg_match('~name="account"[^>]*\brequired\b~', $form))->toBe(1)
        ->and(preg_match('~name="account"[^>]*\brequired\b~', $deferred))->toBe(0)
        ->and($posted->getStatusCode())->toBeLessThan(500)
        ->and(DB::table('afina_connections')->count())->toBe(0);
});
