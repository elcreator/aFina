<?php

require_once __DIR__ . '/../oauth.php';

use AfinaTests\OAuth\FakeOAuthServer;
use AfinaTests\OAuth\FakeOAuthSource;
use Carbon\Carbon;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connections\OAuth\GrantVetoingConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Facts\FactCandidate;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Like Stripe Connect: the account id comes with the grant; a bound connection accepts grants of its account only. */
final class AfinaDeferredSource extends AbstractConnectionSource implements GrantVetoingConnectionSource
{
    public function schemas(): array
    {
        return [new ConnectionSchema('fakedeferred', 'payment', ['live', 'test'], [
            new ConnectionField('client_id', 'string', true, true, label: 'Client id'),
            new ConnectionField('client_secret', 'string', true, true, label: 'Client secret'),
        ], 'Fake Deferred', deferredAccount: true)];
    }

    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        return new OAuthProfile(authorizeUrl: FakeOAuthServer::AUTHORIZE, tokenUrl: FakeOAuthServer::TOKEN, pkce: OAuthProfile::PKCE_NONE,
            claims: ['org_id']);
    }

    public function acceptGrant(Connection $connection, array $claims): ?string
    {
        return $connection->accountKeyProvisional() || ($claims['org_id'] ?? '') === $connection->accountKey() ? null : 'account_changed';
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        return (new FakeOAuthSource())->check($connection, $actorId);
    }
}

final class AfinaBindLog extends Psr\Log\AbstractLogger
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

beforeEach(function () {
    $this->server = afinaOAuthBoot();
    $app = Illuminate\Container\Container::getInstance();
    $this->source = new AfinaDeferredSource();
    $sources = new ConnectionSources();
    $sources->add(new ConnectorConnectionSource($app->make(ConnectorRegistry::class)));
    $sources->add(new FakeOAuthSource());
    $sources->add($this->source);
    $app->instance(ConnectionSources::class, $sources);
    $this->log = new AfinaBindLog();
    $this->manager = new ConnectionManager(afinaOAuthRepo(), $sources, logger: $this->log);
    $this->create = fn (string $environment = 'live', string $account = '') => $this->manager->create('fakedeferred', '', $environment, $account, [],
        ['client_id' => AFINA_OAUTH_CLIENT, 'client_secret' => AFINA_OAUTH_SECRET])->connection;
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
    Carbon::setTestNow();
});

it('creates keyless connections of a deferred schema under provisional keys, one each, and others as before', function () {
    $first = ($this->create)();
    $second = ($this->create)();
    $given = ($this->create)('live', 'acct_given');
    $books = afinaConnections()->create(FakeOAuthSource::BOOKS, '', 'live', '', ['label' => 'Books'])->connection;
    $prefixed = ($this->refused)(fn () => ($this->create)('live', Connection::PROVISIONAL_ACCOUNT_PREFIX . 'x'));

    expect($first->accountKeyProvisional())->toBeTrue()
        ->and($first->accountKey())->toBe(Connection::PROVISIONAL_ACCOUNT_PREFIX . $first->id())
        ->and($second->accountKeyProvisional())->toBeTrue()
        ->and($second->accountKey())->not->toBe($first->accountKey())
        ->and($first->toArray()['account_key_provisional'])->toBeTrue()
        ->and($given->accountKeyProvisional())->toBeFalse()
        ->and($given->accountKey())->toBe('acct_given')
        ->and($books->accountKeyProvisional())->toBeFalse()
        ->and($books->accountKey())->toBe('')
        ->and($prefixed->reason)->toBe(ConnectionRefused::INVALID)
        ->and($this->source->schemas()[0]->toArray()['deferred_account'])->toBeTrue();
});

it('binds the real key once: a repeat with the same key changes nothing, another key is refused', function () {
    $connection = ($this->create)();
    $bound = $this->manager->bindAccountKey($connection->id(), ' acct_1 ', $this->source);
    $row = (array) DB::table('afina_connections')->where('id', $connection->id())->first();

    $again = $this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source);
    $other = ($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), 'acct_2', $this->source));

    expect($bound->accountKey())->toBe('acct_1')
        ->and($bound->accountKeyProvisional())->toBeFalse()
        ->and($row['account_key_bound_at'])->not->toBeNull()
        ->and($again->accountKey())->toBe('acct_1')
        ->and((array) DB::table('afina_connections')->where('id', $connection->id())->first())->toBe($row)
        ->and($other->reason)->toBe(ConnectionRefused::ACCOUNT_BOUND)
        ->and(afinaOAuthRepo()->get($connection->id())->accountKey())->toBe('acct_1');
});

it('lets only the source that answers for the provider bind, and refuses empty, control and provisional keys', function () {
    $connection = ($this->create)();

    $stranger = ($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), 'acct_1', new AfinaDeferredSource()));
    $plain = ($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), 'acct_1', new FakeOAuthSource()));
    $invalid = array_map(fn (string $key) => ($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), $key, $this->source))->reason,
        ['', '  ', "acct\n1", str_repeat('a', 192), Connection::PROVISIONAL_ACCOUNT_PREFIX . 'other']);
    $missing = ($this->refused)(fn () => $this->manager->bindAccountKey((string) Str::uuid(), 'acct_1', $this->source));

    expect($stranger->reason)->toBe(ConnectionRefused::NOT_OWNER)
        ->and($plain->reason)->toBe(ConnectionRefused::NOT_OWNER)
        ->and($invalid)->toBe(array_fill(0, 5, ConnectionRefused::INVALID))
        ->and($missing->reason)->toBe(ConnectionRefused::NOT_FOUND)
        ->and(afinaOAuthRepo()->get($connection->id())->accountKeyProvisional())->toBeTrue();
});

it('refuses a key another connection of the environment holds, changing neither and warning the operator', function () {
    $holder = $this->manager->bindAccountKey(($this->create)()->id(), 'acct_1', $this->source);
    $waiting = ($this->create)();
    $before = DB::table('afina_connections')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

    $taken = ($this->refused)(fn () => $this->manager->bindAccountKey($waiting->id(), 'acct_1', $this->source));
    $otherEnvironment = $this->manager->bindAccountKey(($this->create)('test')->id(), 'acct_1', $this->source);

    expect($taken->reason)->toBe(ConnectionRefused::ACCOUNT_TAKEN)
        ->and($taken->details)->toBe([$holder->id()])
        ->and(DB::table('afina_connections')->whereIn('id', [$holder->id(), $waiting->id()])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->toBe($before)
        ->and($this->log->records)->toHaveCount(1)
        ->and($this->log->records[0][0])->toBe('warning')
        ->and($this->log->records[0][2])->toMatchArray(['connection_id' => $waiting->id(), 'other_connection_id' => $holder->id()])
        ->and($otherEnvironment->accountKey())->toBe('acct_1');
});

it('moves rows recorded under the provisional key with the binding, and only those', function () {
    $connection = ($this->create)();
    $other = ($this->create)();
    $provisional = $connection->accountKey();
    $now = Carbon::now();
    $operation = fn (Connection $c) => DB::table('afina_operations')->insert(['id' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
        'class' => 'write', 'connection_id' => $c->id(), 'environment' => 'live', 'account_key' => $c->accountKey(), 'state' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
    $fact = fn (Connection $c, string $receipt) => DB::table('afina_facts')->insert(['fact_id' => $id = (string) Str::uuid(), 'kind' => 'payment.captured', 'producer' => 'test',
        'provider' => 'fakedeferred', 'account_key' => $c->accountKey(), 'environment' => 'live', 'receipt_id' => $receipt,
        'money' => '{"amount_minor":100,"currency":"EUR"}', 'occurred_at' => $now, 'state' => 'verified', 'created_at' => $now, 'updated_at' => $now]) ? $id : '';
    $alias = fn (Connection $c, string $factId) => DB::table('afina_event_aliases')->insert(['id' => (string) Str::uuid(), 'fact_id' => $factId, 'provider' => 'fakedeferred',
        'account_key' => $c->accountKey(), 'environment' => 'live', 'kind' => 'payment.captured', 'alias_type' => 'charge', 'alias_value' => 'ch_1', 'created_at' => $now, 'updated_at' => $now]);
    $receipt = fn (Connection $c) => DB::table('afina_finance_webhook_receipts')->insert(['connection_id' => $c->id(), 'provider' => 'fakedeferred',
        'account_key' => $c->accountKey(), 'environment' => 'live', 'provider_event_id' => 'evt_1', 'body_hash' => 'sha256:' . str_repeat('0', 64),
        'status' => 'quarantined', 'created_at' => $now, 'updated_at' => $now]);
    $operation($connection);
    $operation($other);
    $receipt($connection);
    $receipt($other);
    $alias($connection, $fact($connection, 'r1'));
    $alias($other, $fact($other, 'r1'));

    $this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source);

    foreach (['afina_operations', 'afina_finance_webhook_receipts', 'afina_facts', 'afina_event_aliases'] as $table) {
        expect(DB::table($table)->where('account_key', 'acct_1')->count())->toBe(1, $table)
            ->and(DB::table($table)->where('account_key', $provisional)->count())->toBe(0, $table)
            ->and(DB::table($table)->where('account_key', $other->accountKey())->count())->toBe(1, $table);
    }
});

it('stores operations and facts written with a stale provisional key under the key bound meanwhile', function () {
    $stale = ($this->create)();
    $registry = new DatabaseFactRegistry();
    $runner = new DatabaseOperationRunner(60);
    $operation = fn (string $account, string $key) => new OperationRequest(idempotencyKey: $key, class: OperationClass::NORMAL_WRITE,
        body: ['order' => '1'], scope: 'test.write', connectionId: $stale->id(), environment: 'live', accountKey: $account);
    $fact = fn (string $account, string $receipt) => new FactCandidate('payment.captured', 'test', 'fakedeferred', $account, 'live', $receipt,
        new Money(100, 'EUR'), '2026-12-01T10:00:00.000Z', aliases: ['charge' => 'ch_' . $receipt]);
    $before = $registry->record($fact($stale->accountKey(), 'r1'));

    $this->manager->bindAccountKey($stale->id(), 'acct_1', $this->source);
    // Writers that loaded the connection before the binding still hold its provisional key.
    $runner->run($operation($stale->accountKey(), 'op-1'), fn () => 'done');
    $created = $registry->record($fact($stale->accountKey(), 'r2'));
    $replay = $registry->record($fact($stale->accountKey(), 'r1'));

    foreach (['afina_operations', 'afina_facts', 'afina_event_aliases'] as $table) {
        expect(DB::table($table)->where('account_key', $stale->accountKey())->count())->toBe(0, $table)
            ->and(DB::table($table)->where('account_key', 'acct_1')->count())->toBeGreaterThan(0, $table);
    }

    expect($created->status)->toBe(CanonicalFactResult::CREATED)
        ->and($replay->status)->toBe(CanonicalFactResult::EXISTING)
        ->and($replay->factId)->toBe($before->factId)
        ->and($runner->run($operation('acct_1', 'op-1'), fn () => 'again')->executed)->toBeFalse()
        ->and(fn () => $runner->run($operation('acct_2', 'op-1'), fn () => 'other'))->toThrow(OperationConflictException::class);
});

it('matches a retry with a stale provisional key against an operation first recorded after the binding', function () {
    $stale = ($this->create)();
    $other = ($this->create)();
    $runner = new DatabaseOperationRunner(60);
    $operation = fn (string $account, string $connectionId) => new OperationRequest(idempotencyKey: 'op-1', class: OperationClass::NORMAL_WRITE,
        body: ['order' => '1'], scope: 'test.write', connectionId: $connectionId, environment: 'live', accountKey: $account);

    $this->manager->bindAccountKey($stale->id(), 'acct_1', $this->source);
    $first = $runner->run($operation('acct_1', $stale->id()), fn () => 'done');

    expect($first->executed)->toBeTrue()
        ->and($runner->run($operation($stale->accountKey(), $stale->id()), fn () => 'again')->executed)->toBeFalse()
        ->and(fn () => $runner->run($operation($other->accountKey(), $other->id()), fn () => 'other'))->toThrow(OperationConflictException::class)
        ->and(fn () => $runner->run($operation($other->accountKey(), $stale->id()), fn () => 'other'))->toThrow(OperationConflictException::class);
});

it('rolls the binding back, rows included, when the real key collides while it is written', function () {
    $connection = ($this->create)();
    $now = Carbon::now();
    $fact = fn (string $account) => DB::table('afina_facts')->insert(['fact_id' => (string) Str::uuid(), 'kind' => 'payment.captured', 'producer' => 'test',
        'provider' => 'fakedeferred', 'account_key' => $account, 'environment' => 'live', 'receipt_id' => 'r1',
        'money' => '{"amount_minor":100,"currency":"EUR"}', 'occurred_at' => $now, 'state' => 'verified', 'created_at' => $now, 'updated_at' => $now]);
    // A fact a deleted connection of this account left behind: binding would merge it, so the write fails as a whole.
    $fact('acct_1');
    $fact($connection->accountKey());

    $taken = ($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source));
    $stale = afinaOAuthRepo()->get($connection->id());

    expect($taken->reason)->toBe(ConnectionRefused::ACCOUNT_TAKEN)
        ->and($stale->accountKeyProvisional())->toBeTrue()
        ->and($stale->accountKey())->toBe($connection->accountKey())
        ->and(DB::table('afina_facts')->where('account_key', $connection->accountKey())->count())->toBe(1)
        ->and($this->log->records)->toHaveCount(1);

    // Two connections racing for one key past the check: the unique index lets only the first write.
    $first = ($this->create)('test');
    $second = ($this->create)('test');
    expect(afinaOAuthRepo()->bindAccountKey($first, 'acct_9'))->toBeTrue();
    expect(fn () => afinaOAuthRepo()->bindAccountKey($second, 'acct_9'))->toThrow(UniqueConstraintViolationException::class);
    expect(afinaOAuthRepo()->get($second->id())->accountKeyProvisional())->toBeTrue();
});

it('binds a connection once when two binds race: the later one sees it bound', function () {
    $connection = ($this->create)();
    $seenBefore = afinaOAuthRepo()->get($connection->id());

    $this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source);

    // The loser read the connection while it was still provisional: its compare-and-set writes nothing.
    expect(afinaOAuthRepo()->bindAccountKey($seenBefore, 'acct_2'))->toBeFalse()
        ->and(afinaOAuthRepo()->get($connection->id())->accountKey())->toBe('acct_1')
        ->and($this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source)->accountKey())->toBe('acct_1')
        ->and(($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), 'acct_2', $this->source))->reason)->toBe(ConnectionRefused::ACCOUNT_BOUND);
});

it('counts connections from before the migration as bound', function () {
    $connection = ($this->create)('live', 'acct_old');
    Schema::table('afina_connections', fn ($table) => $table->dropColumn('account_key_bound_at'));

    expect(afinaOAuthRepo()->get($connection->id())->accountKeyProvisional())->toBeFalse();

    (require afinaPath('database/migrations/2026_12_22_000001_add_afina_connection_account_bound.php'))->up();

    expect(DB::table('afina_connections')->where('id', $connection->id())->value('account_key_bound_at'))->not->toBeNull()
        ->and(afinaOAuthRepo()->get($connection->id())->accountKeyProvisional())->toBeFalse()
        ->and(($this->refused)(fn () => $this->manager->bindAccountKey($connection->id(), 'acct_new', $this->source))->reason)->toBe(ConnectionRefused::ACCOUNT_BOUND);
});

it('refuses a reconnect with a grant of another account once the key is bound, keeping the old grant', function () {
    $this->server->jwtClaims = ['org_id' => 'acct_1'];
    $connection = ($this->create)();

    expect(afinaOAuthConnected($connection)->outcome)->toBe(OAuthConnect::CONNECTED);
    $bound = $this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source);
    $first = afinaOAuthStored($bound)[OAuthCredentials::ACCESS_TOKEN];

    $this->server->jwtClaims = ['org_id' => 'acct_2'];
    $refused = afinaOAuthConnected($bound);

    expect($refused->outcome)->toBe(OAuthConnect::GRANT_REFUSED)
        ->and($refused->detail)->toBe('account_changed')
        ->and(afinaOAuthStored($bound)[OAuthCredentials::ACCESS_TOKEN])->toBe($first)
        ->and(afinaOAuthRepo()->get($connection->id())->accountKey())->toBe('acct_1')
        ->and(afinaOAuthRepo()->get($connection->id())->status())->toBe('active');

    $this->server->jwtClaims = ['org_id' => 'acct_1'];
    expect(afinaOAuthConnected($bound)->outcome)->toBe(OAuthConnect::CONNECTED);
});

it('lets config sync keep a keyless entry of a deferred provider before and after the binding', function () {
    $sync = fn (array $entry) => (new ConnectionConfigSync(afinaOAuthRepo(), $this->manager, fn (string $name) => null))->sync([$entry], 'config', ['fakedeferred']);
    $entry = ['key' => 'pay-main', 'provider' => 'fakedeferred', 'environment' => 'live'];

    $created = $sync($entry);
    $connection = afinaOAuthRepo()->getByConfigKey('pay-main');
    $before = $sync($entry);
    $this->manager->bindAccountKey($connection->id(), 'acct_1', $this->source);
    $after = $sync($entry);
    $same = $sync($entry + ['account_key' => 'acct_1']);
    $changed = $sync($entry + ['account_key' => 'acct_2']);

    expect($created['created'])->toBe(['pay-main'])
        ->and($connection->accountKeyProvisional())->toBeTrue()
        ->and($before['failed'])->toBe([])
        ->and($after['failed'])->toBe([])
        ->and($after['unchanged'])->toBe(['pay-main'])
        ->and($same['failed'])->toBe([])
        ->and($changed['failed'])->toHaveKey('pay-main')
        ->and(afinaOAuthRepo()->getByConfigKey('pay-main')->accountKey())->toBe('acct_1');
});
