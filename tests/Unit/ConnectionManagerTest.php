<?php

require_once __DIR__ . '/../connections.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSource;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ConnectionManager: the one place that creates and changes connections. Fields follow the
 * provider's schema, secrets only ever reach the encrypted credentials, a check after each change
 * sets the status, and a connection in use cannot be deleted.
 */

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaRefusal(callable $call): ConnectionRefused
{
    try {
        $call();
    } catch (ConnectionRefused $e) {
        return $e;
    }

    throw new RuntimeException('Not refused.');
}

it('lists connector and payment provider schemas, secrets marked', function () {
    $schemas = [];

    foreach (afinaConnections()->schemas() as $schema) {
        $schemas[$schema->provider] = $schema->toArray();
    }

    expect(array_keys($schemas))->toBe([FakeConnector::ID, MockPaymentProvider::ID])
        ->and($schemas['fakeerp']['type'])->toBe('erp')
        ->and($schemas['fakeerp']['environments'])->toBe(['live', 'test'])
        ->and(array_column($schemas['fakeerp']['fields'], 'secret', 'key'))->toBe(['base_url' => false, 'verify_tls' => false, 'timeout' => false, 'mode' => false, 'notes' => false, 'api_key' => true])
        ->and($schemas['fakeerp']['fields'][3])->toMatchArray(['type' => 'enum', 'options' => ['orders', 'invoices']])
        ->and($schemas['mock'])->toMatchArray(['type' => 'payment', 'environments' => ['live', 'test']])
        ->and($schemas['mock']['fields'])->toBe([['key' => 'webhook_secret', 'type' => 'string', 'required' => true, 'secret' => true, 'options' => [], 'label' => 'webhook_secret', 'help' => '', 'after_create' => true]]);
});

it('creates a connection by the schema, typed, with the secret only in the encrypted credentials, and checks it', function () {
    $saved = afinaConnections()->create('fakeerp', '', 'live', 'acme',
        ['base_url' => ' https://erp.example.test ', 'verify_tls' => '0', 'timeout' => '15', 'mode' => 'orders'], ['api_key' => AFINA_MCP_MARKER]);
    $c = $saved->connection;
    $row = DB::table('afina_connections')->where('id', $c->id())->first();

    expect($c->status())->toBe('active')
        ->and($c->type())->toBe('erp')
        ->and($c->managedBy())->toBe('ui')
        ->and(afinaCanon($c->config()))->toBe(afinaCanon(['base_url' => 'https://erp.example.test', 'verify_tls' => false, 'timeout' => 15, 'mode' => 'orders']))
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => AFINA_MCP_MARKER])
        ->and($saved->check->status)->toBe('active')
        ->and(FakeConnector::$calls)->toBe(1)
        ->and(json_encode($row))->not->toContain(AFINA_MCP_MARKER)
        ->and(json_decode((string) $row->health, true))->toMatchArray(['status' => 'active', 'checked' => true, 'checked_at' => '2026-12-06T10:00:00.000Z']);
});

it('refuses unknown providers, fields, wrong types, secrets in config and missing required settings, storing nothing', function () {
    $m = afinaConnections();
    $cases = [
        'provider' => fn () => $m->create('nope', '', 'live', 'a', []),
        'type' => fn () => $m->create('fakeerp', 'payment', 'live', 'a', ['base_url' => 'x']),
        'environment' => fn () => $m->create('fakeerp', '', 'staging', 'a', ['base_url' => 'x']),
        'config.colour' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x', 'colour' => 'red']),
        'config.timeout' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x', 'timeout' => 'soon']),
        'config.verify_tls' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x', 'verify_tls' => 'maybe']),
        'config.mode' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x', 'mode' => 'all']),
        'config.api_key' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x', 'api_key' => AFINA_MCP_MARKER]),
        'config.base_url' => fn () => $m->create('fakeerp', '', 'live', 'a', ['timeout' => 5]),
        'credentials.base_url' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x'], ['base_url' => 'y']),
        'credentials.token' => fn () => $m->create('fakeerp', '', 'live', 'a', ['base_url' => 'x'], ['token' => 'y']),
        'account' => fn () => $m->create('fakeerp', '', 'live', "a\nb", ['base_url' => 'x']),
    ];

    foreach ($cases as $field => $call) {
        $e = afinaRefusal($call);
        expect($e->reason)->toBe(ConnectionRefused::INVALID, $field)
            ->and($e->field)->toBe($field)
            ->and($e->getMessage())->not->toContain(AFINA_MCP_MARKER);
    }

    expect(DB::table('afina_connections')->count())->toBe(0)
        ->and(FakeConnector::$calls)->toBe(0);
});

it('keeps a connection pending_auth while its required secret is missing and the service refuses it', function () {
    $saved = afinaConnections()->create('fakeerp', '', 'test', '', ['base_url' => 'https://erp.example.test']);

    expect($saved->connection->status())->toBe('pending_auth')
        ->and($saved->missing)->toBe(['api_key'])
        ->and($saved->check->message)->toBe('Missing: api_key. No API key.')
        ->and(FakeConnector::$calls)->toBe(1);

    $after = afinaConnections()->setCredentials($saved->connection->id(), ['api_key' => AFINA_MCP_MARKER]);

    expect($after->connection->status())->toBe('active')->and($after->missing)->toBe([])->and(FakeConnector::$calls)->toBe(2);
});

it('keeps settings its package stored outside the schema, and lets the provider find a secret elsewhere', function () {
    // As aDolibarr writes them: the key comes from the environment variable named in api_key_env.
    $c = $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'legacy', 'active',
        ['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY', 'domains' => ['product']]));

    $tested = afinaConnections()->test($c->id());
    $replaced = afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp2.example.test']);
    $merged = afinaConnections()->update($c->id(), $replaced->connection->configRevision(), $replaced->connection->config() + ['timeout' => 5]);
    $changed = afinaRefusal(fn () => afinaConnections()->update($c->id(), $merged->connection->configRevision(), ['base_url' => 'x', 'api_key_env' => 'OTHER']));

    expect($tested->connection->status())->toBe('active')
        ->and($tested->missing)->toBe([])
        ->and(afinaCanon($replaced->connection->config()))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'api_key_env' => 'ERP_KEY', 'domains' => ['product']]))
        ->and(afinaCanon($merged->connection->config()))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'timeout' => 5, 'api_key_env' => 'ERP_KEY', 'domains' => ['product']]))
        ->and($merged->connection->status())->toBe('active')
        ->and($changed->field)->toBe('config.api_key_env');
});

it('sets the status the check reports and keeps known secrets out of its reason', function () {
    $c = afinaFakeConnection();

    FakeConnector::$health = ['status' => 'error', 'steps' => [['id' => 'status', 'status' => 'fail', 'code' => 'UNAUTHORIZED']]];
    $failed = afinaConnections()->test($c->id());

    FakeConnector::$health = ['status' => 'degraded'];
    $degraded = afinaConnections()->test($c->id())->connection->status();

    FakeConnector::$throw = new RuntimeException('401 for key ' . AFINA_MCP_MARKER . ' at https://erp.example.test');
    $thrown = afinaConnections()->test($c->id());

    expect($failed->connection->status())->toBe('error')
        ->and($failed->check->message)->toBe('status: UNAUTHORIZED')
        ->and($failed->check->checks)->toBe(['status' => 'fail'])
        ->and($degraded)->toBe('degraded')
        ->and($thrown->connection->status())->toBe('error')
        ->and($thrown->check->message)->toStartWith('RuntimeException: 401 for key ')
        ->and($thrown->check->message)->not->toContain(AFINA_MCP_MARKER)
        ->and(json_encode(DB::table('afina_connections')->get()))->not->toContain(AFINA_MCP_MARKER)
        ->and($thrown->connection->configRevision())->toBe($c->configRevision());
});

it('never moves a disabled connection by a check, and enables it back into a checked status', function () {
    $c = afinaFakeConnection();
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00.250', 'UTC'));
    $disabled = afinaConnections()->disable($c->id(), $c->configRevision(), 'paused by the owner, key ' . AFINA_MCP_MARKER);
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'UTC'));
    $again = afinaConnections()->disable($c->id(), null, 'again');

    FakeConnector::$health = ['status' => 'error'];
    $tested = afinaConnections()->test($c->id());
    FakeConnector::$health = ['ok' => true];
    $enabled = afinaConnections()->enable($c->id());

    // A status move: an edit form opened before the disable still saves.
    expect($disabled->status())->toBe('disabled')
        ->and($disabled->configRevision())->toBe($c->configRevision())
        ->and($disabled->statusReason())->toStartWith('paused by the owner, key ')
        ->and($disabled->statusReason())->not->toContain(AFINA_MCP_MARKER)
        ->and($again->statusReason())->toBe($disabled->statusReason())
        ->and($again->statusChangedAt())->toEqual($disabled->statusChangedAt())
        ->and($tested->connection->status())->toBe('disabled')
        ->and($tested->connection->statusReason())->toBe($disabled->statusReason())
        ->and($tested->check->status)->toBe('error')
        ->and($enabled->connection->status())->toBe('active')
        ->and($enabled->connection->statusReason())->toBeNull()
        ->and($enabled->connection->configRevision())->toBe($c->configRevision());
});

it('only checks on enable when the connection is not disabled or paused', function () {
    $c = afinaFakeConnection();
    FakeConnector::$health = ['status' => 'degraded', 'message' => 'slow'];
    $enabled = afinaConnections()->enable($c->id(), $c->configRevision());

    expect($enabled->connection->status())->toBe('degraded')
        ->and($enabled->check->message)->toBe('slow')
        ->and(afinaRefusal(fn () => afinaConnections()->enable($c->id(), $c->configRevision() + 1))->reason)->toBe(ConnectionRefused::CONFLICT);
});

it('compares the revision of a disable or enable under the row lock of the status move', function (string $action) {
    $c = afinaFakeConnection();

    if ($action === 'enable') {
        $this->repo->transitionStatus($c->id(), 'disabled');
    }

    $bumped = false;
    // A settings save lands after the connection was read for the action and before its status moves.
    DB::listen(function ($query) use (&$bumped, $c) {
        if (!$bumped && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select') && str_contains(afinaPlainSql($query->sql), 'afina_connections') && in_array($c->id(), $query->bindings, true)) {
            $bumped = true;
            DB::table('afina_connections')->where('id', $c->id())->increment('config_revision');
        }
    });

    $refused = afinaRefusal(fn () => $action === 'disable'
        ? afinaConnections()->disable($c->id(), $c->configRevision(), 'stop')
        : afinaConnections()->enable($c->id(), $c->configRevision()));

    expect($bumped)->toBeTrue()
        ->and($refused->reason)->toBe(ConnectionRefused::CONFLICT)
        ->and($this->repo->get($c->id())->status())->toBe($action === 'disable' ? 'active' : 'disabled');
})->with(['disable', 'enable']);

it('moves the status by a check like a status transition: new time, no stale reason, same revision', function () {
    $c = afinaFakeConnection();
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    $this->repo->transitionStatus($c->id(), 'needs_reauth', 'invalid_grant');
    Carbon::setTestNow(Carbon::parse('2026-12-07 11:00:00', 'UTC'));
    $passed = afinaConnections()->test($c->id());

    expect($passed->connection->status())->toBe('active')
        ->and($passed->connection->statusReason())->toBeNull()
        ->and($passed->connection->statusChangedAt()?->format('H:i'))->toBe('11:00')
        ->and($passed->connection->configRevision())->toBe($c->configRevision());

    Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
    $this->repo->transitionStatus($c->id(), 'needs_reauth', 'invalid_grant');
    Carbon::setTestNow(Carbon::parse('2026-12-07 13:00:00', 'UTC'));
    FakeConnector::$health = ['status' => 'needs_reauth', 'message' => 'grant revoked'];
    $kept = afinaConnections()->test($c->id());

    // A check reporting the status the connection is in keeps the connector's reason and time.
    expect($kept->connection->status())->toBe('needs_reauth')
        ->and($kept->connection->statusReason())->toBe('invalid_grant')
        ->and($kept->connection->statusChangedAt()?->format('H:i'))->toBe('12:00')
        ->and($kept->check->message)->toBe('grant revoked');
});

it('checks again when the credentials were replaced during the check, so old keys never decide about new ones', function () {
    $c = afinaFakeConnection();
    FakeConnector::$calls = 0;
    // The old key is fine; the key stored meanwhile is not.
    FakeConnector::$during = function () use ($c) {
        FakeConnector::$during = null;
        $this->repo->replaceCredentials($c->id(), $c->credentialsRevision(), ['api_key' => 'second-key-1234']);
        FakeConnector::$health = ['status' => 'error', 'message' => 'Unknown key.'];
    };
    $saved = afinaConnections()->test($c->id());

    expect($saved->connection->status())->toBe('error')
        ->and($saved->check->message)->toBe('Unknown key.')
        ->and(FakeConnector::$calls)->toBe(2)
        ->and($this->repo->lastCheck($c->id()))->toMatchArray(['status' => 'error', 'credentials_revision' => $c->credentialsRevision() + 1]);
});

it('keeps no outcome when the credentials change during the second check too', function () {
    $c = afinaFakeConnection();
    $before = $this->repo->lastCheck($c->id());
    FakeConnector::$calls = 0;
    FakeConnector::$health = ['status' => 'error', 'message' => 'Unknown key.'];
    FakeConnector::$during = fn () => $this->repo->replaceCredentials($c->id(), $this->repo->get($c->id())->credentialsRevision(), ['api_key' => 'key-number-' . FakeConnector::$calls]);
    $saved = afinaConnections()->test($c->id());

    expect(FakeConnector::$calls)->toBe(2)
        ->and($saved->connection->status())->toBe('active')
        ->and($saved->check->checked)->toBeFalse()
        ->and($saved->check->message)->toContain('changed during the check')
        ->and($this->repo->lastCheck($c->id()))->toBe($before);
});

it('keeps the outcome of a check that stored settings itself', function () {
    $c = afinaFakeConnection();
    FakeConnector::$calls = 0;
    FakeConnector::$health = ['status' => 'degraded', 'message' => 'Slow.'];
    FakeConnector::$during = fn (Connection $now) => $this->repo->upsert(new ConnectionChange($now->provider(), $now->type(), $now->environment(), $now->accountKey(),
        $now->status(), $now->config() + ['account_snapshot' => 'x'], $now->configRevision()));
    $saved = afinaConnections()->test($c->id());

    expect($saved->connection->status())->toBe('degraded')
        ->and($saved->connection->configRevision())->toBe($c->configRevision() + 1)
        ->and(FakeConnector::$calls)->toBe(1);
});

it('saves settings without undoing a status moved meanwhile', function () {
    $racy = new class () implements ConnectionSource {
        public ?Closure $onSchemas = null;

        public function schemas(): array
        {
            if ($this->onSchemas !== null) {
                [$hook, $this->onSchemas] = [$this->onSchemas, null];
                $hook();
            }

            return [new ConnectionSchema('racy', 'erp', ['live'], [new ConnectionField('base_url', required: true)])];
        }

        public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
        {
            return null;
        }

        public function deleteBlockers(Connection $connection): array
        {
            return [];
        }
    };
    $this->app->make(ConnectionSources::class)->add($racy);
    $c = afinaConnections()->create('racy', '', 'live', 'acme', ['base_url' => 'https://erp.example.test'])->connection;
    // Fires while update() looks up the schema, after it read the connection.
    $racy->onSchemas = fn () => $this->repo->transitionStatus($c->id(), 'disabled', 'disabled elsewhere');

    $saved = afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp2.example.test']);
    $stored = $this->repo->get($c->id());

    expect($saved->connection->status())->toBe('disabled')
        ->and($stored->status())->toBe('disabled')
        ->and($stored->statusReason())->toBe('disabled elsewhere')
        ->and($stored->config()['base_url'])->toBe('https://erp2.example.test')
        ->and($stored->configRevision())->toBe($c->configRevision() + 1);
});

it('updates the settings at the revision seen, replaces the whole set and refuses a stale revision', function () {
    $c = afinaFakeConnection();
    $saved = afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp2.example.test', 'timeout' => 9]);
    $stale = afinaRefusal(fn () => afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp3.example.test']));

    expect(afinaCanon($saved->connection->config()))->toBe(afinaCanon(['base_url' => 'https://erp2.example.test', 'timeout' => 9]))
        ->and($saved->connection->configRevision())->toBe($c->configRevision() + 1)
        ->and($stale->reason)->toBe(ConnectionRefused::CONFLICT)
        ->and($this->repo->get($c->id())->config()['base_url'])->toBe('https://erp2.example.test');
});

it('replaces a secret at the credentials revision, refusing an empty or stale one', function () {
    $c = afinaFakeConnection();
    afinaConnections()->setCredentials($c->id(), ['api_key' => 'second-key-1234']);

    expect($this->repo->credentials($c->id()))->toBe(['api_key' => 'second-key-1234'])
        ->and(afinaRefusal(fn () => afinaConnections()->setCredentials($c->id(), ['api_key' => '']))->field)->toBe('credentials')
        ->and(afinaRefusal(fn () => afinaConnections()->setCredentials($c->id(), ['api_key' => 'x'], 0))->reason)->toBe(ConnectionRefused::CONFLICT)
        ->and(afinaConnections()->storedSecretKeys($c->id()))->toBe(['api_key']);
});

it('refuses a second connection for the same binding', function () {
    afinaFakeConnection('acme');

    expect(afinaRefusal(fn () => afinaFakeConnection('acme'))->reason)->toBe(ConnectionRefused::EXISTS)
        ->and(afinaFakeConnection('acme', 'test')->environment())->toBe('test');
});

it('refuses to delete a connection with waiting deliveries, unsettled operations or payments, and deletes it once settled', function () {
    $c = afinaFakeConnection();
    $this->app->make(SubscriptionRegistry::class)->subscribe('fake.erp', ['OrderCreated'], $c->id());
    $event = afinaMcpEvent('900');
    $delivery = afinaMcpDelivery($event, 'fake.erp', ['status' => DeliveryStatus::RETRY]);
    DB::table('afina_operations')->insert(['id' => (string) Str::uuid(), 'idempotency_key' => 'k1', 'class' => 'NORMAL_WRITE', 'connection_id' => $c->id(),
        'state' => 'unknown', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

    $busy = afinaRefusal(fn () => afinaConnections()->delete($c->id()));

    DB::table('afina_deliveries')->where('id', $delivery)->update(['status' => DeliveryStatus::SUCCEEDED]);
    DB::table('afina_operations')->update(['state' => 'succeeded']);
    afinaMcpPayment($c);
    $payments = afinaRefusal(fn () => afinaConnections()->delete($c->id()));

    DB::table('afina_transactions')->delete();
    DB::table('afina_payments')->delete();
    afinaConnections()->delete($c->id(), $this->repo->get($c->id())->configRevision());

    expect($busy->reason)->toBe(ConnectionRefused::IN_USE)
        ->and($busy->details)->toBe(['1 deliveries of its consumers (fake.erp) are still waiting.', '1 operations on it are not settled.'])
        ->and($payments->details)->toBe(['1 payments refer to it; refunds and payment records need it.'])
        ->and(DB::table('afina_connections')->where('id', $c->id())->exists())->toBeFalse();
});

it('rechecks the poller lease under the row locks of the delete itself', function () {
    $c = afinaFakeConnection();
    $now = Carbon::now();
    // A lease taken after the manager's blocker check: the repository's delete must still refuse.
    DB::table('afina_checkpoints')->insert(['id' => (string) Str::uuid(), 'connection_id' => $c->id(), 'environment' => 'live', 'consumer_id' => 'fake.poller',
        'cursor_type' => 'updated_at', 'lease_token' => 'lease', 'lease_until' => $now->copy()->addMinute()->format('Y-m-d H:i:s.v'), 'created_at' => $now, 'updated_at' => $now]);

    expect(fn () => $this->repo->delete($c->id(), $this->repo->get($c->id())->configRevision()))->toThrow(Elcreator\aFina\Connections\ConnectionBusyException::class)
        ->and($this->repo->get($c->id()))->not->toBeNull()
        ->and(DB::table('afina_checkpoints')->where('connection_id', $c->id())->count())->toBe(1);
});

it('refuses to delete a connection with external references or a running poller, then deletes its cursors and keeps its mappings and receipts', function () {
    $c = afinaFakeConnection();
    $other = afinaFakeConnection('other');
    $now = Carbon::now();
    $ref = fn (string $connectionId) => DB::table('afina_external_refs')->insert(['id' => (string) Str::uuid(), 'provider' => 'fakeerp', 'connection_id' => $connectionId,
        'environment' => 'live', 'entity_type' => 'invoice', 'local_type' => 'order', 'local_id' => '813', 'external_id' => 'INV-1', 'created_at' => $now, 'updated_at' => $now]);
    $cursor = fn (string $connectionId, ?string $leaseUntil) => DB::table('afina_checkpoints')->insert(['id' => (string) Str::uuid(), 'connection_id' => $connectionId,
        'environment' => 'live', 'consumer_id' => 'fake.poller', 'cursor_type' => 'updated_at', 'lease_token' => $leaseUntil === null ? null : 'lease',
        'lease_until' => $leaseUntil, 'created_at' => $now, 'updated_at' => $now]);
    $ref($c->id());
    $ref($other->id());
    $cursor($c->id(), $now->copy()->addMinute()->format('Y-m-d H:i:s.v'));
    $cursor($other->id(), null);
    DB::table('afina_mappings')->insert(['id' => (string) Str::uuid(), 'domain' => 'product', 'source_key' => 'SKU-1', 'target_value' => '"42"',
        'connection_id' => $c->id(), 'environment' => 'live', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('afina_webhook_receipts')->insert(['id' => (string) Str::uuid(), 'connection_id' => $c->id(), 'provider' => 'fakeerp', 'dedup_key' => 'evt-1',
        'body_hash' => 'sha256:x', 'body_size' => 2, 'state' => 'processed', 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

    $busy = afinaRefusal(fn () => afinaConnections()->delete($c->id()));

    DB::table('afina_external_refs')->where('connection_id', $c->id())->delete();
    DB::table('afina_checkpoints')->where('connection_id', $c->id())->update(['lease_until' => $now->copy()->subMinute()->format('Y-m-d H:i:s.v')]);
    afinaConnections()->delete($c->id());

    expect($busy->reason)->toBe(ConnectionRefused::IN_USE)
        ->and($busy->details)->toBe([
            '1 external references link its records to records at the service; they are kept for good, and a new connection would not find them and could create duplicates.',
            'A poller holds its checkpoint lease right now.',
        ])
        ->and(DB::table('afina_connections')->where('id', $c->id())->exists())->toBeFalse()
        ->and(DB::table('afina_checkpoints')->pluck('connection_id')->all())->toBe([$other->id()])
        ->and(DB::table('afina_external_refs')->pluck('connection_id')->all())->toBe([$other->id()])
        ->and(DB::table('afina_mappings')->where('connection_id', $c->id())->count())->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->where('connection_id', $c->id())->count())->toBe(1);
});

it('keeps connections managed in config read-only for every change but a check', function () {
    $c = $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'cfg', 'pending_auth', ['base_url' => 'https://erp.example.test'], null, 'erp-main'));
    $m = afinaConnections();

    foreach ([
        fn () => $m->update($c->id(), $c->configRevision(), ['base_url' => 'x']),
        fn () => $m->setCredentials($c->id(), ['api_key' => 'x']),
        fn () => $m->disable($c->id()),
        fn () => $m->enable($c->id()),
        fn () => $m->delete($c->id()),
    ] as $call) {
        expect(afinaRefusal($call)->reason)->toBe(ConnectionRefused::MANAGED_IN_CONFIG);
    }

    expect($m->test($c->id())->connection->status())->toBe('pending_auth');
});

it('checks a payment connection through the Finance connection tester', function () {
    $saved = afinaConnections()->create('mock', '', 'test', 'acct_demo', [], ['webhook_secret' => AFINA_MCP_MARKER]);

    expect($saved->connection->status())->toBe('active')
        ->and($saved->connection->type())->toBe('payment')
        ->and($this->app->make(MockPaymentProvider::class)->healthChecks)->toBe(1)
        ->and(DB::table('afina_operations')->where('connection_id', $saved->connection->id())->value('scope'))->toBe('finance.provider.health');
});

it('saves settings and secrets of an update together: a credentials conflict leaves the settings as they were', function () {
    $c = afinaFakeConnection();
    $bumped = false;
    // Another save of the secrets lands while the settings of this update are written.
    DB::listen(function ($query) use (&$bumped, $c) {
        if (!$bumped && str_starts_with(strtolower($query->sql), 'update') && str_contains(afinaPlainSql($query->sql), 'afina_connections') && in_array($c->id(), $query->bindings, true)) {
            $bumped = true;
            DB::table('afina_connections')->where('id', $c->id())->increment('credentials_revision');
        }
    });

    $refused = afinaRefusal(fn () => afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp2.example.test'], ['api_key' => 'second-key-1234']));
    $stored = $this->repo->get($c->id());

    expect($bumped)->toBeTrue()
        ->and($refused->reason)->toBe(ConnectionRefused::CONFLICT)
        ->and($refused->field)->toBe('credentials_revision')
        ->and($stored->config())->toBe($c->config())
        ->and($stored->configRevision())->toBe($c->configRevision())
        ->and($this->repo->credentials($c->id()))->toBe(['api_key' => AFINA_MCP_MARKER]);
});
