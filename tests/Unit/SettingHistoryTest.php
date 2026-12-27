<?php

require_once __DIR__ . '/../settings.php';

use AfinaTests\Settings\FakeRoutingKind;
use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Settings\SettingRedactor;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Every write of a setting leaves a version: who, why, when and what differs, without secrets. */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->mappings = $this->app->make(MappingRepository::class);
    $this->history = afinaSettingHistory();
    $this->write = fn (string $id, array $config) => $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'acme', 'active', $config, $this->repo->get($id)->configRevision()));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('records the connection form with its actor, reason and difference', function () {
    $c = afinaFakeConnection();
    afinaAdvance(60);
    afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp.example.test', 'timeout' => 30], [], 'manager:5', 'the service is slow');
    [$second, $first] = $this->history->revisions(ConnectionSettingKind::key($c));
    $change = $this->history->change($second->changeId);

    expect($first->revision)->toBe(1)
        ->and($first->diff)->toBe([['path' => '/base_url', 'change' => 'added', 'old' => null, 'new' => 'https://erp.example.test']])
        ->and($second->diff)->toBe([['path' => '/timeout', 'change' => 'added', 'old' => null, 'new' => 30]])
        ->and([$change->origin, $change->actor, $change->reason, $change->status])->toBe(['direct', 'manager:5', 'the service is slow', 'applied'])
        ->and($change->decidedAt->format('H:i:s'))->toBe('10:01:00')
        ->and($second->timeKnown)->toBeTrue();
});

it('keeps an absent reason and an unknown actor empty', function () {
    $this->mappings->put(new MappingChange('tax', 'SK-23', 'S23'));
    $change = $this->history->change($this->history->latest(MappingSettingKind::key('tax', 'SK-23'))->changeId);

    expect($change->actor)->toBeNull()->and($change->reason)->toBeNull()->and($change->origin)->toBe('direct');
});

it('makes no version of equal settings in another key order', function () {
    $this->mappings->put(new MappingChange('tax', 'SK-23', ['code' => 'S23', 'rate' => ['percent' => 23, 'since' => '2025-01-01']]));
    $this->mappings->put(new MappingChange('tax', 'SK-23', ['rate' => ['since' => '2025-01-01', 'percent' => 23], 'code' => 'S23'], expectedRevision: 1));

    expect($this->history->revisions(MappingSettingKind::key('tax', 'SK-23')))->toHaveCount(1)
        ->and(SettingRedactor::fingerprint(['b' => 1, 'a' => [1, 2]]))->toBe(SettingRedactor::fingerprint(['a' => [1, 2], 'b' => 1]))
        ->and(SettingRedactor::fingerprint(['2' => 'b', '1' => 'a']))->toBe(SettingRedactor::fingerprint(['1' => 'a', '2' => 'b']))
        ->and(SettingRedactor::fingerprint(['a' => [1, 2]]))->not->toBe(SettingRedactor::fingerprint(['a' => [2, 1]]))
        ->and(SettingRedactor::fingerprint(['a' => 1]))->not->toBe(SettingRedactor::fingerprint(['a' => '1']));
});

it('records who deleted a mapping and keeps the deleted value in the version before', function () {
    $this->mappings->put(new MappingChange('tax', 'SK-23', 'S23', metadata: ['saved_by' => 'manager:5', 'reason' => 'first setup']));
    $this->mappings->delete('', '', 'tax', 'SK-23', 1, 'manager:6', 'wrong code');
    [$gone, $was] = $this->history->revisions(MappingSettingKind::key('tax', 'SK-23'));

    expect($gone->value)->toBeNull()
        ->and($gone->diff)->toBe([['path' => '', 'change' => 'removed', 'old' => 'S23', 'new' => null]])
        ->and($this->history->change($gone->changeId)->actor)->toBe('manager:6')
        ->and($was->value)->toBe('S23')
        ->and($this->history->change($was->changeId)->reason)->toBe('first setup');
});

it('names the configuration file as the origin of synced connections, and a run without changes adds nothing', function () {
    $sync = new ConnectionConfigSync($this->repo, afinaConnections(), static fn () => AFINA_MCP_MARKER);
    $entry = ['key' => 'erp-main', 'provider' => 'fakeerp', 'environment' => 'live', 'account_key' => 'acme', 'config' => ['base_url' => 'https://erp.example.test'], 'credentials_env' => ['api_key' => 'ERP_KEY']];
    $sync->sync([$entry]);
    $sync->sync([$entry]);
    $sync->sync([['config' => ['base_url' => 'https://new.example.test']] + $entry]);
    $revisions = $this->history->revisions(ConnectionSettingKind::key($this->repo->getByConfigKey('erp-main')));

    expect($revisions)->toHaveCount(2)
        ->and($revisions[0]->managedBy)->toBe('file')
        ->and($this->history->change($revisions[0]->changeId)->origin)->toBe('file')
        ->and($this->history->change($revisions[0]->changeId)->actor)->toBe('config');
});

it('records a setting stored before the history, and one written past aFina, without guessing who and when', function () {
    $c = afinaFakeConnection();
    DB::table('afina_setting_revisions')->delete();
    DB::table('afina_setting_changes')->delete();
    afinaSettings()->observe();
    DB::table('afina_connections')->where('id', $c->id())->update(['config' => json_encode(['base_url' => 'https://moved.example.test'])]);
    afinaAdvance(60);
    afinaSettings()->observe();
    afinaSettings()->observe();
    $revisions = $this->history->revisions(ConnectionSettingKind::key($c));
    [$outside, $baseline] = $revisions;
    $found = $this->history->change($outside->changeId);

    expect($revisions)->toHaveCount(2)
        ->and([$baseline->diff, $baseline->timeKnown, $this->history->change($baseline->changeId)->origin])->toBe([null, false, 'baseline'])
        ->and($outside->diff)->toBe([['path' => '/base_url', 'change' => 'changed', 'old' => 'https://erp.example.test', 'new' => 'https://moved.example.test']])
        ->and($outside->timeKnown)->toBeFalse()
        ->and([$found->origin, $found->actor, $found->reason])->toBe(['outside', null, null]);
});

it('locks no row while nothing was changed', function () {
    afinaFakeConnection();
    $statements = afinaLockedStatements();
    afinaSettings()->observe();

    expect(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'for update')))->toBe([]);
});

it('separates a change made past aFina from the save that follows it', function () {
    $this->mappings->put(new MappingChange('tax', 'SK-23', 'S23'));
    DB::table('afina_mappings')->update(['target_value' => '"S20"']);
    $this->mappings->put(new MappingChange('tax', 'SK-23', 'S5', expectedRevision: 1));

    expect(array_map(fn ($r) => [$r->value, $this->history->change($r->changeId)->origin], $this->history->revisions(MappingSettingKind::key('tax', 'SK-23'))))
        ->toBe([['S5', 'direct'], ['S20', 'outside'], ['S23', 'direct']]);
});

it('records a setting moved into a configuration file', function () {
    afinaDecide([new SettingProposal(FakeRoutingKind::key(), [['provider' => 'books']])]);
    FakeRoutingKind::$file = ['live' => [['provider' => 'ledger']]];
    afinaSettings()->observe();
    $latest = $this->history->latest(FakeRoutingKind::key());

    expect($latest->managedBy)->toBe('file')->and($latest->value)->toBe([['provider' => 'ledger']])
        ->and($this->history->change($latest->changeId)->origin)->toBe('file')
        ->and($this->history->change($latest->changeId)->actor)->toBeNull();
});

it('keeps secrets out of the history wherever they were typed', function () {
    $c = afinaFakeConnection();
    $opaque = str_repeat('a1B2c3D4', 5);
    ($this->write)($c->id(), [
        'base_url' => 'https://shop:pa55word@erp.example.test/api',
        'notes' => 'key is ' . AFINA_MCP_MARKER,
        'api_token' => 'short',
        'nested' => ['list' => ['plain', $opaque]],
        'timeout' => 10,
    ]);
    $latest = $this->history->latest(ConnectionSettingKind::key($c));
    $stored = afinaRows('afina_setting_revisions', 'afina_setting_changes');

    expect($latest->value['base_url'])->toBe(SecretMask::MASK)
        ->and($latest->hidden)->toEqualCanonicalizing(['/base_url', '/notes', '/api_token', '/nested/list/1'])
        ->and($latest->value['nested']['list'][0])->toBe('plain')
        ->and($latest->value['timeout'])->toBe(10)
        ->and($stored)->not->toContain('pa55word')->not->toContain(AFINA_MCP_MARKER)->not->toContain('short')->not->toContain($opaque);
});

it('hides a credential copied into a public setting of the same save', function () {
    // Plain words: only the supplied credential tells that they are secret.
    [$first, $second, $fromFile, $later] = ['meadow brook lane', 'copper kettle hill', 'winter orchard gate', 'silver harbour road'];
    $config = static fn (string $notes) => ['base_url' => 'https://erp.example.test', 'notes' => "uses {$notes}"];
    $created = afinaConnections()->create('fakeerp', '', 'live', 'acme', $config($first), ['api_key' => $first])->connection;
    afinaConnections()->update($created->id(), $created->configRevision(), $config($second), ['api_key' => $second]);
    $env = $fromFile;
    $sync = new ConnectionConfigSync($this->repo, afinaConnections(), static function () use (&$env) { return $env; });
    $entry = ['key' => 'erp-main', 'provider' => 'fakeerp', 'environment' => 'live', 'account_key' => 'other', 'credentials_env' => ['api_key' => 'ERP_KEY']];
    $sync->sync([$entry + ['config' => $config($fromFile)]]);
    $env = $later;
    $sync->sync([$entry + ['config' => $config($later)]]);
    $stored = afinaRows('afina_setting_revisions', 'afina_setting_changes');

    expect($this->history->revisions(ConnectionSettingKind::key($created)))->toHaveCount(2)
        ->and($this->history->revisions(ConnectionSettingKind::key($this->repo->getByConfigKey('erp-main'))))->toHaveCount(2)
        ->and($this->history->latest(ConnectionSettingKind::key($created))->hidden)->toBe(['/notes'])
        ->and($stored)->not->toContain($first)->not->toContain($second)->not->toContain($fromFile)->not->toContain($later);
});

it('hides a setting that becomes a credential in the same save, also where it stood before', function () {
    $c = afinaFakeConnection();
    DB::table('afina_connections')->where('id', $c->id())->update(['config' => json_encode(['base_url' => 'https://erp.example.test', 'notes' => 'meadow brook lane'])]);
    afinaConnections()->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp.example.test'], ['api_key' => 'meadow brook lane']);

    expect($this->history->latest(ConnectionSettingKind::key($c))->diff)->toBe([['path' => '/notes', 'change' => 'removed', 'old' => SecretMask::MASK, 'new' => null, 'hidden' => true]])
        ->and(afinaRows('afina_setting_revisions'))->not->toContain('meadow');
});

it('keeps a place hidden after the secret was replaced', function () {
    $c = afinaFakeConnection();
    ($this->write)($c->id(), ['base_url' => 'https://erp.example.test', 'notes' => AFINA_MCP_MARKER]);
    $this->repo->replaceCredentials($c->id(), $this->repo->get($c->id())->credentialsRevision(), ['api_key' => 'another-key']);
    afinaSettings()->observe();
    ($this->write)($c->id(), ['base_url' => 'https://erp.example.test', 'notes' => AFINA_MCP_MARKER, 'timeout' => 5]);

    expect($this->history->revisions(ConnectionSettingKind::key($c)))->toHaveCount(3)
        ->and(afinaRows('afina_setting_revisions'))->not->toContain(AFINA_MCP_MARKER);
});

it('shows ordinary addresses, ids and switches', function () {
    $plain = ['url' => 'https://erp.example.test/dolibarr/htdocs/api/index/with/a/long/path', 'id' => '2b6f0cc9-04ab-4f3e-9f0c-1c2d3e4f5a6b', 'auth_on' => true, 'token' => ''];

    expect(SettingRedactor::redact($plain)->value)->toBe($plain)
        ->and(SettingRedactor::redact(['pin_token' => 1234])->hidden)->toBe(['/pin_token']);
});

it('shows a long or token-like text only of a kind that publishes its texts, and never a known secret', function () {
    $value = ['long' => str_repeat('a b ', 2001), 'opaque' => str_repeat('a1', 20), 'named' => 'the meadow brook lane'];

    expect(SettingRedactor::redact($value)->hidden)->toBe(['/long', '/opaque'])
        ->and(SettingRedactor::redact($value, openText: 9000)->hidden)->toBe([])
        ->and(SettingRedactor::redact($value, openText: 8000)->hidden)->toBe(['/long'])
        ->and(SettingRedactor::redact($value, ['meadow brook lane'], ['/long'], 9000)->hidden)->toBe(['/long', '/named']);
});

it('records a change past aFina of a hidden value only', function (array $config, array $places) {
    $c = afinaFakeConnection();
    $key = ConnectionSettingKind::key($c);
    ($this->write)($c->id(), ['base_url' => 'https://erp.example.test', 'notes' => 'plain', 'api_key_env' => 'ERP_KEY']);
    DB::table('afina_connections')->where('id', $c->id())->update(['config' => json_encode($config + ['base_url' => 'https://erp.example.test', 'notes' => 'plain', 'api_key_env' => 'ERP_KEY'])]);
    $outside = afinaSettings()->preview([new SettingProposal($key, ['base_url' => 'https://new.example.test'])])->items[0]->outside;
    afinaSettings()->observe();
    afinaSettings()->observe();
    $revisions = $this->history->revisions($key);

    expect($outside)->toBeTrue()->and($revisions)->toHaveCount(3)
        ->and($this->history->change($revisions[0]->changeId)->origin)->toBe('outside')
        ->and(array_column($revisions[0]->diff, 'path'))->toBe($places)
        ->and(array_unique(array_column($revisions[0]->diff, 'old')))->toBe([SecretMask::MASK])
        ->and(json_encode([$revisions[0]->toArray(), $revisions[1]->toArray()]))->not->toContain('marks')
        ->and(afinaRows('afina_setting_revisions', 'afina_setting_changes'))->not->toContain('ERP_KEY')->not->toContain('OTHER_KEY')->not->toContain('pa55word');
})->with([
    'replaced' => [['api_key_env' => 'OTHER_KEY'], ['/api_key_env']],
    'emptied' => [['api_key_env' => ''], ['/api_key_env']],
    'typed over a plain one' => [['notes' => 'https://shop:pa55word@erp.example.test'], ['/notes']],
]);

it('keeps only a keyed mark of a hidden value, which a new key still knows', function () {
    $old = Crypt::generateKey();
    $this->app->instance(Crypt::class, new Crypt($old));
    $rules = FakeRoutingKind::key();
    $value = [['provider' => 'books', 'token' => '4711']];
    afinaDecide([new SettingProposal($rules, $value)]);
    $marks = $this->history->latest($rules)->marks;
    $new = Crypt::generateKey();
    $seen = function (Crypt $crypt) use ($rules): int {
        $this->app->instance(Crypt::class, $crypt);
        afinaSettings()->observe();

        return $this->history->latest($rules)->revision;
    };
    $rotated = $seen(new Crypt($new, [$old]));
    // The old key is gone: nothing tells of a change, and the setting's own revision number is the recorded one.
    $dropped = $seen(new Crypt($new));
    DB::table('afina_settings')->update(['value' => json_encode([['provider' => 'books', 'token' => '4712']])]);
    $blind = $seen(new Crypt($new));
    DB::table('afina_settings')->update(['version' => 2]);
    $written = $seen(new Crypt($new));
    DB::table('afina_settings')->update(['value' => json_encode([['provider' => 'books', 'token' => '4713']])]);

    expect(array_keys($marks))->toBe(['/0/token'])
        ->and(json_encode($marks))->not->toContain(SettingRedactor::fingerprint('4711'))->not->toContain(hash('sha256', '4711'))
        ->and([$rotated, $dropped, $blind, $written, $seen(new Crypt($new))])->toBe([1, 1, 1, 2, 3]);
});

it('finds the version in force at a moment and keeps the history of a deleted connection', function () {
    $c = afinaFakeConnection();
    $key = ConnectionSettingKind::key($c);
    afinaAdvance(3600);
    afinaConnections()->delete($c->id(), null, 'manager:5', 'closed');

    expect($this->history->at($key, Carbon::now()->subSeconds(60))->value)->toBe(['base_url' => 'https://erp.example.test'])
        ->and($this->history->at($key, Carbon::now())->value)->toBeNull()
        ->and($this->history->at($key, Carbon::now()->subDay()))->toBeNull()
        ->and($this->history->change($this->history->latest($key)->changeId)->actor)->toBe('manager:5');
});

it('saves settings as before while the migration has not run', function () {
    foreach (['afina_setting_uses', 'afina_setting_revisions', 'afina_setting_changes', 'afina_settings'] as $table) {
        Schema::drop($table);
    }

    $c = afinaFakeConnection();
    $this->mappings->put(new MappingChange('tax', 'SK-23', 'S23'));

    expect($this->repo->get($c->id())->config())->toBe(['base_url' => 'https://erp.example.test'])
        ->and(afinaSettings()->activateDue())->toBe(['applied' => [], 'review' => []])
        ->and($this->history->latest(ConnectionSettingKind::key($c)))->toBeNull()
        ->and(afinaSettingRefusal(fn () => afinaSettings()->preview([new SettingProposal(FakeRoutingKind::key(), [])])))->toBe('not_found');
});

/** The longest scope the mapping columns take, and one that is not UTF-8. */
dataset('mapping scopes', [
    'four-byte characters' => [static fn (int $length) => str_repeat("\u{1F9FE}", $length)],
    'characters JSON escapes' => [static fn (int $length) => str_repeat("\x01", $length)],
    'quotes and separators' => [static fn (int $length) => substr(str_repeat("\"\\/", $length), 0, $length)],
    'bytes that are not UTF-8' => [static fn (int $length) => str_repeat("\xE9", $length)],
]);

it('saves, records and deletes a mapping whose scope fills its columns', function (Closure $text, bool $migrated) {
    if (afinaOnServer() && !mb_check_encoding($text(1), 'UTF-8')) {
        $this->markTestSkipped('a server text column refuses bytes that are not UTF-8');
    }

    foreach ($migrated ? [] : ['afina_setting_uses', 'afina_setting_revisions', 'afina_setting_changes', 'afina_settings'] as $table) {
        Schema::drop($table);
    }

    [$domain, $sourceKey, $connection, $environment, $source] = array_map($text, [64, 191, 36, 32, 64]);
    $this->mappings->put(new MappingChange($domain, $sourceKey, 'S20', $connection, $environment, $source));
    $this->mappings->put(new MappingChange($domain, $sourceKey, 'S23', $connection, $environment, $source, expectedRevision: 1));
    $gone = $this->mappings->delete($connection, $environment, $domain, $sourceKey, 2, 'manager:5', 'closed', $source);
    $key = MappingSettingKind::key($domain, $sourceKey, $connection, $environment, $source);

    expect($gone->tombstone)->toBeTrue()
        ->and($migrated ? array_column($this->history->revisions($key), 'value') : null)->toBe($migrated ? [null, 'S23', 'S20'] : null)
        ->and($this->history->latest($key)?->key->id)->toBe($migrated ? $key->id : null);
})->with('mapping scopes')->with(['with the history' => [true], 'before its migration' => [false]]);

it('changes a mapping with a full scope by a decision and takes it back', function () {
    $text = static fn (int $length) => str_repeat("\u{1F9FE}", $length);
    $key = MappingSettingKind::key($text(64), $text(191), '', $text(32), $text(64));
    $other = MappingSettingKind::key($text(64), $text(190) . 'x', '', $text(32), $text(64));
    afinaDecide([new SettingProposal($key, 'S20'), new SettingProposal($other, 'S5')]);
    $change = afinaDecide([new SettingProposal($key, 'S23')]);
    afinaDecide(afinaSettings()->revert($change->id));

    expect(array_column($this->history->revisions($key), 'value'))->toBe(['S20', 'S23', 'S20'])
        ->and(array_column($this->history->revisions($other), 'value'))->toBe(['S5']);
});

it('keeps settings with long ids apart in their indexed column', function () {
    $keys = array_map(static fn (string $end) => new SettingKey('invoice_routing', str_repeat("\u{1F9FE}", 300) . $end, 'live'), ['a', 'b']);
    afinaDecide([new SettingProposal($keys[0], [['provider' => 'books']]), new SettingProposal($keys[1], [['provider' => 'ledger']]), new SettingProposal(FakeRoutingKind::key(), [])]);
    $ids = DB::table('afina_settings')->pluck('setting_id')->all();

    expect(array_map(fn (SettingKey $key) => $this->app->make(SettingKinds::class)->get('invoice_routing')->read($key)->value[0]['provider'], $keys))->toBe(['books', 'ledger'])
        ->and($ids)->toContain('rules', 'sha256:' . $keys[0]->hash)
        ->and(max(array_map(mb_strlen(...), $ids)))->toBeLessThanOrEqual(191);
});

it('replaces settings whose stored JSON is broken', function () {
    $c = afinaFakeConnection();
    $this->mappings->put(new MappingChange('tax', 'SK', 'S20'));
    DB::table('afina_mappings')->update(['target_value' => '{"a":']);
    DB::table('afina_connections')->update(['config' => '{"a":']);
    $this->mappings->put(new MappingChange('tax', 'SK', 'S23', expectedRevision: 1));
    $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'acme', 'active', ['base_url' => 'https://new.example.test'], 0));

    expect($this->history->latest(MappingSettingKind::key('tax', 'SK'))->value)->toBe('S23')
        ->and($this->history->latest(ConnectionSettingKind::key($c))->value)->toBe(['base_url' => 'https://new.example.test']);
})->skip(afinaOnServer(), 'a server json column refuses the malformed text this test stores');

it('saves and records settings nested as deep as JSON allows', function () {
    // A JSON column of MySQL takes 100 levels, one of MariaDB 32, and the history stores the value inside its own object.
    $server = DB::connection()->getDriverName() === 'mysql' ? (string) DB::connection()->selectOne('select version() as v')->v : null;
    $levels = $server === null ? 500 : (stripos($server, 'mariadb') !== false ? 28 : 100);
    $deep = static fn (string $leaf) => array_reduce(range(1, $levels), static fn (mixed $inner) => ['x' => $inner], $leaf);
    $this->mappings->put(new MappingChange('rules', 'all', $deep('a')));
    $this->mappings->put(new MappingChange('rules', 'all', $deep('b'), expectedRevision: 1));
    $last = $this->history->latest(MappingSettingKind::key('rules', 'all'));

    expect($last->value)->toBe($deep('b'))->and($last->diff)->toBe([['path' => str_repeat('/x', $levels), 'change' => 'changed', 'old' => 'a', 'new' => 'b']]);
});

it('leaves out a difference much longer than the setting', function () {
    $key = MappingSettingKind::key('accounts', 'all');
    $this->mappings->put(new MappingChange('accounts', 'all', ['token' => 'first-one', 'ids' => []]));
    $this->mappings->put(new MappingChange('accounts', 'all', ['token' => 'first-one', 'ids' => range(1, 20000)], expectedRevision: 1));

    expect($this->history->latest($key)->value['ids'])->toBe(range(1, 20000))
        ->and($this->history->latest($key)->diff)->toBe([['path' => '', 'change' => 'changed', 'old' => null, 'new' => null, 'omitted' => true]])
        // Whether the hidden value changed is not known any more.
        ->and(afinaSettingRefusal(fn () => afinaSettings()->proposal($key, 1)))->toBe('hidden_value');
});

it('records a write again when a version it did not see took its number', function () {
    $this->mappings->put(new MappingChange('tax', 'SK', 'S20'));
    $hits = 0;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$hits): void {
        if (str_starts_with(afinaPlainSql($sql), 'insert into afina_setting_revisions ') && $hits++ === 0) {
            throw new UniqueConstraintViolationException('default', $sql, $bindings, new Exception('duplicate'));
        }
    });
    $this->mappings->put(new MappingChange('tax', 'SK', 'S23', expectedRevision: 1));

    expect($hits)->toBe(2)
        ->and(array_column($this->history->revisions(MappingSettingKind::key('tax', 'SK')), 'value'))->toBe(['S23', 'S20'])
        ->and(DB::table('afina_setting_changes')->count())->toBe(2);
});

it('keeps text every database takes', function () {
    $this->mappings->put(new MappingChange('tax', 'SK', "S20 \u{1F9FE}"));
    $decision = new SettingDecision("manager\0:\xE9", "new\0 accountant \xE9");
    $text = new ReflectionMethod(SettingRecorder::class, 'text');
    $db = DB::getFacadeRoot();
    $on = static function (string $charset) use ($text): string {
        DB::swap(new class ($charset) {
            public function __construct(private string $charset)
            {
            }

            public function connection(): MySqlConnection
            {
                return new MySqlConnection(static fn () => null, '', '', ['driver' => 'mysql', 'charset' => $this->charset]);
            }
        });

        return $text->invoke(null, "bill \u{1F9FE} \u{20AC}");
    };

    try {
        $texts = [$on('utf8'), $on('utf8mb4')];
    } finally {
        DB::swap($db);
    }

    expect(DB::table('afina_setting_revisions')->value('value'))->toBe('"S20 \ud83e\uddfe"')
        ->and([$decision->actor, $decision->reason])->toBe(['manager:?', 'new accountant ?'])
        ->and($texts)->toBe(["bill ? \u{20AC}", "bill \u{1F9FE} \u{20AC}"]);
});

it('reads no credentials for the history before its migration, and saves with unreadable ones after it', function (bool $migrated) {
    foreach ($migrated ? [] : ['afina_setting_uses', 'afina_setting_revisions', 'afina_setting_changes', 'afina_settings'] as $table) {
        Schema::drop($table);
    }

    $c = afinaFakeConnection();
    $crypt = $this->app->make(Crypt::class);
    $context = (new ReflectionMethod(ConnectionRepository::class, 'context'))->invoke($this->repo, $c->id());
    DB::table('afina_connections')->update(['credentials' => $crypt->encrypt('"text"', $context)]);

    $reads = 0;
    DB::listen(static function ($query) use (&$reads): void {
        $reads += (int) str_contains(afinaPlainSql($query->sql), 'select credentials');
    });
    ($this->write)($c->id(), ['base_url' => 'https://new.example.test']);

    expect($this->repo->get($c->id())->config())->toBe(['base_url' => 'https://new.example.test'])
        ->and($reads > 0)->toBe($migrated);
})->with(['after the migration' => [true], 'before the migration' => [false]]);

it('has room for every id a kind gives, and an index only on the hash', function () {
    $indexed = array_merge(...array_column(Schema::getIndexes('afina_setting_revisions'), 'columns'));

    expect(Schema::getColumnType('afina_setting_revisions', 'target_id'))->toBe('text')
        ->and($indexed)->toContain('target')->not->toContain('target_id');
});
