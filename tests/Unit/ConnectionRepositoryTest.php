<?php

use Elcreator\aFina\Connections\RevisionConflictException;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Support\Facades\DB;

const AFINA_REPO_SECRET = 'demo-token-9f8e7d6c5b4a39281706f5e4d3c2b1a0';

beforeEach(function () {
    $this->app = afinaBoot();
    $this->key = Crypt::generateKey();
    $this->repo = new ConnectionRepository(new Crypt($this->key));
    $this->change = new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active', ['url' => 'https://erp.example']);
});

it('creates a connection and returns it without credentials', function () {
    $connection = $this->repo->upsert($this->change);

    expect($connection->provider())->toBe('dolibarr')
        ->and($connection->config())->toBe(['url' => 'https://erp.example'])
        ->and($connection->hasCredentials())->toBeFalse()
        ->and($this->repo->get($connection->id())->id())->toBe($connection->id())
        ->and($this->repo->list('dolibarr'))->toHaveCount(1)
        ->and($this->repo->list('zoho'))->toHaveCount(0);
});

it('updates by binding with an expected revision and bumps it', function () {
    $first = $this->repo->upsert($this->change);

    $second = $this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'paused', null, 0));

    expect($second->id())->toBe($first->id())
        ->and($second->status())->toBe('paused')
        ->and($second->config())->toBe(['url' => 'https://erp.example'])
        ->and($second->configRevision())->toBe(1)
        ->and(fn () => $this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active', null, 0)))
        ->toThrow(ConnectionException::class, 'revision conflict');
});

it('treats a different environment as a new connection', function () {
    $this->repo->upsert($this->change);
    $this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'sandbox', 'acme'));

    expect($this->repo->list())->toHaveCount(2);
});

it('rejects unknown statuses and protects managed bindings', function () {
    expect(fn () => $this->repo->upsert(new ConnectionChange('p', 't', 'live', 'a', 'bogus')))->toThrow(ConnectionException::class);

    $this->repo->upsert(new ConnectionChange('p', 't', 'live', 'a', 'active', null, null, 'cfg.main'));

    expect(fn () => $this->repo->upsert(new ConnectionChange('p', 't', 'live', 'a', 'paused', null, 0)))
        ->toThrow(ConnectionException::class, 'configuration-managed');
    expect($this->repo->upsert(new ConnectionChange('p', 't', 'live', 'a', 'paused', null, 0, 'cfg.main'))->status())->toBe('paused');
});

it('stores credentials encrypted and merges write-only updates', function () {
    $id = $this->repo->upsert($this->change)->id();

    $connection = $this->repo->replaceCredentials($id, 0, ['api_key' => AFINA_REPO_SECRET, 'user' => 'bot']);
    $stored = DB::table('afina_connections')->where('id', $id)->value('credentials');

    expect($stored)->toStartWith('afn1:')->not->toContain(AFINA_REPO_SECRET)
        ->and($connection->credentialsRevision())->toBe(1)
        ->and(json_encode($connection->toArray()))->not->toContain(AFINA_REPO_SECRET)
        ->and($this->repo->credentials($id))->toBe(['api_key' => AFINA_REPO_SECRET, 'user' => 'bot']);

    $this->repo->replaceCredentials($id, 1, ['user' => null, 'token' => 't']);

    expect($this->repo->credentials($id))->toBe(['api_key' => AFINA_REPO_SECRET, 'token' => 't']);
});

it('refuses stale credential revisions without leaking the secret', function () {
    $id = $this->repo->upsert($this->change)->id();
    $this->repo->replaceCredentials($id, 0, ['api_key' => AFINA_REPO_SECRET]);

    try {
        $this->repo->replaceCredentials($id, 0, ['api_key' => AFINA_REPO_SECRET . '-new']);
        $this->fail('expected a conflict');
    } catch (ConnectionException $e) {
        expect($e->getMessage())->not->toContain(AFINA_REPO_SECRET);
    }

    expect($this->repo->credentials($id)['api_key'])->toBe(AFINA_REPO_SECRET);
});

it('does not decrypt credentials copied to another connection', function () {
    $a = $this->repo->upsert($this->change)->id();
    $b = $this->repo->upsert(new ConnectionChange('zoho', 'accounting', 'live', 'acme'))->id();
    $this->repo->replaceCredentials($a, 0, ['api_key' => AFINA_REPO_SECRET]);

    DB::table('afina_connections')->where('id', $b)->update([
        'credentials' => DB::table('afina_connections')->where('id', $a)->value('credentials'),
    ]);

    expect(fn () => $this->repo->credentials($b))->toThrow(\Elcreator\aFina\Security\CryptException::class);
});

it('fails on tampered stored credentials', function () {
    $id = $this->repo->upsert($this->change)->id();
    $this->repo->replaceCredentials($id, 0, ['api_key' => AFINA_REPO_SECRET]);
    $stored = DB::table('afina_connections')->where('id', $id)->value('credentials');
    $raw = base64_decode(substr($stored, 5));
    $raw[40] = chr(ord($raw[40]) ^ 1);
    DB::table('afina_connections')->where('id', $id)->update(['credentials' => 'afn1:' . base64_encode($raw)]);

    expect(fn () => $this->repo->credentials($id))->toThrow(\Elcreator\aFina\Security\CryptException::class);
});

it('rewrites rows under the current key on rotation and on read', function () {
    $ids = [];

    foreach (['a', 'b', 'c'] as $account) {
        $ids[$account] = $this->repo->upsert(new ConnectionChange('p', 't', 'live', $account))->id();
        $this->repo->replaceCredentials($ids[$account], 0, ['api_key' => AFINA_REPO_SECRET . $account]);
    }

    $oldStored = DB::table('afina_connections')->where('id', $ids['a'])->value('credentials');
    $newKey = Crypt::generateKey();
    $rotating = new ConnectionRepository(new Crypt($newKey, [$this->key]));

    // A read migrates its row.
    expect($rotating->credentials($ids['a'])['api_key'])->toBe(AFINA_REPO_SECRET . 'a')
        ->and(DB::table('afina_connections')->where('id', $ids['a'])->value('credentials'))->not->toBe($oldStored);

    expect($rotating->rotateCredentials())->toBe(['rewritten' => 2, 'current' => 1, 'unreadable' => []]);

    // The old key is no longer needed.
    $current = new ConnectionRepository(new Crypt($newKey));

    foreach ($ids as $account => $id) {
        expect($current->credentials($id)['api_key'])->toBe(AFINA_REPO_SECRET . $account);
    }

    // Revisions are untouched: rotation is not a credential change.
    expect($current->get($ids['b'])->credentialsRevision())->toBe(1);
});

it('reports unreadable rows during rotation and keeps them', function () {
    $good = $this->repo->upsert($this->change)->id();
    $bad = $this->repo->upsert(new ConnectionChange('zoho', 'accounting', 'live', 'x'))->id();
    $this->repo->replaceCredentials($good, 0, ['k' => 'v']);
    $this->repo->replaceCredentials($bad, 0, ['k' => 'v']);
    DB::table('afina_connections')->where('id', $bad)->update(['credentials' => 'afn1:' . base64_encode(random_bytes(40))]);

    $report = (new ConnectionRepository(new Crypt(Crypt::generateKey(), [$this->key])))->rotateCredentials();

    expect($report)->toBe(['rewritten' => 1, 'current' => 0, 'unreadable' => [$bad]]);
});

it('runs an effect under a lock and rolls back on failure', function () {
    $id = $this->repo->upsert($this->change)->id();

    expect($this->repo->withLock($id, fn ($c) => $c->id()))->toBe($id);

    expect(fn () => $this->repo->withLock($id, function () use ($id) {
        DB::table('afina_connections')->where('id', $id)->update(['status' => 'error']);
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);

    expect($this->repo->get($id)->status())->toBe('active')
        ->and(fn () => $this->repo->withLock('missing', fn () => 1))->toThrow(ConnectionException::class);
});

it('generates a unique public id that differs from the internal id', function () {
    $a = $this->repo->upsert($this->change);
    $b = $this->repo->upsert(new ConnectionChange('zoho', 'accounting', 'live', 'acme'));

    expect($a->publicId())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->and($a->publicId())->not->toBe($a->id())->not->toBe($b->publicId())
        ->and($this->repo->getByPublicId($a->publicId())->id())->toBe($a->id())
        ->and($this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'paused', null, 0))->publicId())->toBe($a->publicId())
        ->and($a->toArray()['public_id'])->toBe($a->publicId())
        ->and(fn () => $this->repo->getByPublicId('missing'))->toThrow(ConnectionException::class)
        ->and(fn () => DB::table('afina_connections')->where('id', $b->id())->update(['public_id' => $a->publicId()]))
        ->toThrow(\Illuminate\Database\QueryException::class);
});

it('records managed_by and keeps ui and config bindings apart', function () {
    $ui = $this->repo->upsert($this->change);
    $cfg = $this->repo->upsert(new ConnectionChange('p', 't', 'live', 'a', 'active', null, null, 'cfg.main'));

    expect($ui->managedBy())->toBe('ui')->and($cfg->managedBy())->toBe('config')
        ->and(fn () => $this->repo->upsert(new ConnectionChange('p', 't', 'live', 'a', 'paused', null, 0)))
        ->toThrow(ConnectionException::class, 'configuration-managed')
        ->and(fn () => $this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'paused', null, 0, 'cfg.other')))
        ->toThrow(ConnectionException::class, 'managed in the UI');
});

it('accepts the degraded status', function () {
    $id = $this->repo->upsert($this->change)->id();

    expect($this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'degraded', null, 0))->status())->toBe('degraded');
});

it('reads credentials without the row lock or a key rewrite when asked to peek', function () {
    $id = $this->repo->upsert($this->change)->id();
    $this->repo->replaceCredentials($id, 0, ['api_key' => AFINA_REPO_SECRET]);
    $opened = 0;
    DB::connection()->getEventDispatcher()->listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$opened) {
        $opened++;
    });

    expect($this->repo->peekCredentials($id))->toBe(['api_key' => AFINA_REPO_SECRET])
        ->and($opened)->toBe(0);
});

it('throws a typed revision conflict for stale settings, credentials and deletes', function () {
    $id = $this->repo->upsert($this->change)->id();
    $this->repo->replaceCredentials($id, 0, ['api_key' => AFINA_REPO_SECRET]);

    expect(fn () => $this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active', null, 5)))->toThrow(RevisionConflictException::class)
        ->and(fn () => $this->repo->replaceCredentials($id, 0, ['api_key' => 'x']))->toThrow(RevisionConflictException::class)
        ->and(fn () => $this->repo->delete($id, 5))->toThrow(RevisionConflictException::class)
        ->and(is_subclass_of(RevisionConflictException::class, ConnectionException::class))->toBeTrue();
});
