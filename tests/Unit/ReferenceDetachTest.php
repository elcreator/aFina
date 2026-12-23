<?php

use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceConflictException;
use Elcreator\aFina\References\ReferenceContentionException;
use Elcreator\aFina\References\ReferenceErasedException;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->app = afinaBoot();
    $this->refs = new ExternalReferenceRepository();
    Carbon::setTestNow('2026-12-06 10:00:00.250');
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaDetachRef(string $order = 'A', string $connection = 'conn-1', string $environment = 'live'): ReferenceQuery
{
    return new ReferenceQuery('dolibarr', 'invoice', 'order', $order, $connection, $environment, 'shop');
}

function afinaDetachMigration(): object
{
    return require afinaPath('database/migrations/2027_01_09_000009_add_afina_external_refs_detach.php');
}

/** Whether $sql is a read that filters on `detached_key $operator ?`, with identifiers quoted as the current driver quotes them. */
function afinaReadsDetachKey(string $sql, string $operator): bool
{
    return str_contains($sql, 'select') && str_contains($sql, DB::getQueryGrammar()->wrap('detached_key') . " {$operator} ?");
}

/** Whether $sql reads a reference row by its id. */
function afinaReadsById(string $sql): bool
{
    return str_starts_with($sql, 'select') && str_contains($sql, DB::getQueryGrammar()->wrap('id') . ' = ?');
}

/** A row of afinaDetachRef() for another worker to write directly; live when $detachedKey is ''. */
function afinaDetachRow(string $id, string $externalId, string $detachedKey = '', int $revision = 1): array
{
    $q = afinaDetachRef();

    return [
        'id' => $id, 'provider' => $q->provider, 'connection_id' => $q->connectionId, 'environment' => $q->environment,
        'source' => $q->source, 'entity_type' => $q->entityType, 'local_type' => $q->localType, 'local_id' => $q->localId,
        'external_id' => $externalId, 'role' => $q->role, 'detached_key' => $detachedKey,
        'detached_at' => $detachedKey === '' ? null : '2026-01-01 00:00:00.000', 'detach_reason' => $detachedKey === '' ? null : 'unlinked',
        'revision' => $revision, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
    ];
}

/** Whether $sql is an exclusive locking read. */
function afinaLocksForUpdate(string $sql): bool
{
    return str_contains(strtolower($sql), ' for update');
}

/** Whether $sql is a locking read (SQLite's grammar leaves the lock clause out). */
function afinaLocks(string $sql): bool
{
    $sql = strtolower($sql);

    return str_contains($sql, ' for update') || str_contains($sql, ' for share') || str_contains($sql, ' lock in share mode');
}

it('keeps a detached binding with its time and reason, and no lookup returns it any more', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['via' => 'export']));
    Carbon::setTestNow('2026-12-07 08:30:00.125');
    $detached = $this->refs->detach(afinaDetachRef(), 'unlinked_in_service');
    $invoice = new ExternalIdentity('dolibarr', 'invoice', '7', 'conn-1', 'live');

    expect($live->isLive())->toBeTrue()
        ->and($detached->id)->toBe($live->id)
        ->and($detached->isLive())->toBeFalse()
        ->and($detached->detachedAt)->toBe('2026-12-07 08:30:00.125')
        ->and($detached->detachReason)->toBe('unlinked_in_service')
        ->and($detached->revision)->toBe($live->revision + 1)
        ->and($detached->externalId)->toBe('7')
        ->and($detached->metadata)->toBe(['via' => 'export'])
        ->and($this->refs->find(afinaDetachRef()))->toBeNull()
        ->and($this->refs->reverse($invoice))->toBe([])
        ->and($this->refs->reverse($invoice, true))->toBe([])
        ->and($this->refs->reverseMany('dolibarr', 'invoice', ['7'], 'conn-1', 'live'))->toBe([])
        ->and($this->refs->page('dolibarr', 'invoice', 'conn-1', 'live'))->toBe([])
        ->and($this->refs->existsForConnection('conn-1'))->toBeTrue()
        ->and(array_map(static fn ($r) => [$r->id, $r->isLive()], $this->refs->history(afinaDetachRef())))->toBe([[$live->id, false]])
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('detaches idempotently: a repeat answers the stored row unchanged, an unknown binding null', function () {
    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $first = $this->refs->detach(afinaDetachRef(), 'unlinked');
    Carbon::setTestNow('2026-12-08 09:00:00');
    $again = $this->refs->detach(afinaDetachRef(), 'another_reason');

    expect($again)->toEqual($first)
        ->and($again->detachReason)->toBe('unlinked')
        ->and($this->refs->detach(afinaDetachRef('B'), 'unlinked'))->toBeNull()
        ->and($this->refs->detach(afinaDetachRef('A', 'conn-2'), 'unlinked'))->toBeNull()
        ->and($this->refs->detach(afinaDetachRef('A', 'conn-1', 'test'), 'unlinked'))->toBeNull();
});

it('takes a reason code of up to 64 characters and refuses an empty or longer one', function () {
    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));

    expect(fn () => $this->refs->detach(afinaDetachRef(), ' '))->toThrow(ReferenceException::class)
        ->and(fn () => $this->refs->detach(afinaDetachRef(), str_repeat('r', 65)))->toThrow(ReferenceException::class)
        ->and($this->refs->find(afinaDetachRef()))->not->toBeNull()
        ->and($this->refs->detach(afinaDetachRef(), str_repeat('r', 64))->detachReason)->toBe(str_repeat('r', 64));
});

it('revives a detached binding attached to the same remote id again, in one row', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['link' => 'linked']));
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    $revived = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $again = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));

    expect($revived->id)->toBe($live->id)
        ->and($revived->isLive())->toBeTrue()
        ->and($revived->detachReason)->toBeNull()
        ->and($revived->metadata)->toBe(['link' => 'linked'])
        ->and($revived->revision)->toBe($live->revision + 2)
        ->and($again)->toEqual($revived)
        ->and($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', '7', 'conn-1', 'live')))->toHaveCount(1)
        ->and(DB::table('afina_external_refs')->count())->toBe(1);

    // New metadata on a revival is revised like on any live binding.
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    expect($this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['link' => 'relinked']))->metadata)->toBe(['link' => 'relinked']);
});

it('binds a detached binding to another remote id in a new row, and never changes the remote id of a live one', function () {
    $first = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    $second = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '8'));
    $this->refs->attach(new ReferenceBinding(afinaDetachRef('B'), '9'));
    $this->refs->detach(afinaDetachRef('B'), 'unlinked');
    Carbon::setTestNow('2026-12-06 10:00:01');
    $this->refs->attach(new ReferenceBinding(afinaDetachRef('B'), '10'));
    $this->refs->detach(afinaDetachRef('B'), 'unlinked');

    expect($second->id)->not->toBe($first->id)
        ->and($this->refs->find(afinaDetachRef())->externalId)->toBe('8')
        ->and(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7')))->toThrow(ReferenceException::class, 'resolve explicitly')
        ->and(array_map(static fn ($r) => [$r->externalId, $r->isLive()], $this->refs->history(afinaDetachRef())))->toBe([['8', true], ['7', false]])
        ->and(array_map(static fn ($r) => $r->externalId, $this->refs->history(afinaDetachRef('B'))))->toBe(['10', '9']);

    // Back to the first remote id: its own row comes back, the second stays in history.
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    $back = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));

    expect($back->id)->toBe($first->id)
        ->and(DB::table('afina_external_refs')->where('local_id', 'A')->count())->toBe(2)
        ->and($this->refs->find(afinaDetachRef())->externalId)->toBe('7')
        ->and($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', '8', 'conn-1', 'live')))->toBe([]);
});

it('refuses to bind an erased subject again after a detach', function () {
    $this->refs->attach(new ReferenceBinding(afinaDetachRef('42'), 'cus_JANA'));
    $this->refs->detach(afinaDetachRef('42'), 'unlinked');
    (new Elcreator\aFina\Privacy\Erasures())->remember((string) Str::uuid(), ['cus_JANA']);

    expect(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef('42'), 'cus_JANA')))->toThrow(ReferenceException::class, 'erased')
        ->and($this->refs->find(afinaDetachRef('42')))->toBeNull();
});

it('pages through the live references of one scope by id, every one once', function () {
    $now = Carbon::now();
    $row = static fn (string $local, string $connection = 'conn-1', string $environment = 'live', string $entity = 'invoice', string $provider = 'dolibarr', string $detached = '') => [
        'id' => $id = (string) Str::uuid(), 'provider' => $provider, 'connection_id' => $connection, 'environment' => $environment, 'source' => 'shop',
        'entity_type' => $entity, 'local_type' => 'order', 'local_id' => $local, 'external_id' => 'inv-' . $local, 'role' => '', 'metadata' => null,
        'revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'detached_key' => $detached === '' ? '' : $id, 'detached_at' => $detached === '' ? null : $now,
        'detach_reason' => $detached === '' ? null : $detached,
    ];
    $rows = array_map(static fn (int $i) => $row((string) $i), range(1, 1200));
    $rows[] = $row('9001', connection: 'conn-2');
    $rows[] = $row('9002', environment: 'test');
    $rows[] = $row('9003', entity: 'order');
    $rows[] = $row('9004', provider: 'zoho');
    $rows[] = $row('9005', detached: 'unlinked');

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('afina_external_refs')->insert($chunk);
    }

    $pages = [];
    $after = '';

    do {
        $page = $this->refs->page('dolibarr', 'invoice', 'conn-1', 'live', $after);
        $pages[] = $page;
        $after = $page === [] ? $after : end($page)->id;
    } while ($page !== []);

    $seen = array_map(static fn ($r) => $r->id, array_merge(...$pages));
    $expected = DB::table('afina_external_refs')->where('connection_id', 'conn-1')->where('environment', 'live')->where('entity_type', 'invoice')
        ->where('provider', 'dolibarr')->where('detached_key', '')->orderBy('id')->pluck('id')->all();

    expect(array_map('count', $pages))->toBe([500, 500, 200, 0])
        ->and($seen)->toBe($expected)
        ->and(count(array_unique($seen)))->toBe(1200)
        ->and($this->refs->page('dolibarr', 'invoice', 'conn-1', 'live', '', 2000))->toHaveCount(500)
        ->and($this->refs->page('dolibarr', 'invoice', 'conn-1', 'live', '', 0))->toHaveCount(1)
        ->and($this->refs->page('dolibarr', 'invoice', 'conn-1', 'live', $expected[1198], 10))->toHaveCount(1)
        ->and($this->refs->page('dolibarr', 'invoice', 'conn-2', 'live')[0]->local->localId)->toBe('9001');
});

it('adds the detach columns with existing rows live, repeats, and rolls back only without detached rows', function () {
    $migration = afinaDetachMigration();
    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('afina_external_refs', 'detached_key'))->toBeFalse()
        ->and(Schema::hasIndex('afina_external_refs', 'afina_external_refs_local_unique'))->toBeTrue();

    $now = Carbon::now();
    DB::table('afina_external_refs')->insert(['id' => (string) Str::uuid(), 'provider' => 'dolibarr', 'connection_id' => 'conn-1', 'environment' => 'live',
        'source' => 'shop', 'entity_type' => 'invoice', 'local_type' => 'order', 'local_id' => 'A', 'external_id' => '7', 'role' => '', 'revision' => 1,
        'created_at' => $now, 'updated_at' => $now]);

    $migration->up();
    $migration->up();

    expect($this->refs->find(afinaDetachRef())?->isLive())->toBeTrue()
        ->and(Schema::hasIndex('afina_external_refs', 'afina_external_refs_binding_unique'))->toBeTrue()
        ->and(Schema::hasIndex('afina_external_refs', 'afina_external_refs_local_unique'))->toBeFalse()
        ->and(Schema::hasIndex('afina_external_refs', 'afina_external_refs_page'))->toBeTrue();

    $this->refs->detach(afinaDetachRef(), 'unlinked');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Detached external references exist')
        ->and(Schema::hasColumn('afina_external_refs', 'detached_key'))->toBeTrue();
});

it('allows one live row per binding next to detached ones at the database', function () {
    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '8'));
    $live = (array) DB::table('afina_external_refs')->where('detached_key', '')->first();

    expect(fn () => DB::table('afina_external_refs')->insert(['id' => (string) Str::uuid(), 'external_id' => '9'] + $live))
        ->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

it('reads the detach key of a live row back as an empty string, unpadded', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));

    expect(DB::table('afina_external_refs')->where('id', $live->id)->value('detached_key'))->toBe('');
});

it('does not end a binding that another worker detached and revived between the read and the update', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $raced = false;

    // The first read of the live row is followed by a detach and a revive from another worker.
    DB::listen(function ($query) use (&$raced, $live) {
        if ($raced || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->where('id', $live->id)->update(['revision' => $live->revision + 2]);
    });

    $answered = $this->refs->detach(afinaDetachRef(), 'unlinked');

    expect($raced)->toBeTrue()
        ->and($answered->isLive())->toBeTrue()
        ->and($answered->revision)->toBe($live->revision + 2)
        ->and($this->refs->find(afinaDetachRef())?->id)->toBe($live->id);
});

it('revives inside a savepoint so a unique violation cannot abort an enclosing transaction', function () {
    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    $levels = [];
    DB::listen(function ($query) use (&$levels) {
        if (str_starts_with(strtolower($query->sql), 'update')) {
            $levels[] = DB::transactionLevel();
        }
    });

    DB::transaction(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7')));

    // Level 2 is a savepoint inside the caller's transaction.
    expect($levels)->toBe([2])
        ->and($this->refs->find(afinaDetachRef())?->isLive())->toBeTrue();
});

it('does not lower the revision of a row that was revived and detached again before the revival', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $this->refs->detach(afinaDetachRef(), 'unlinked');
    $raced = false;

    // After the revival reads the detached row, another worker revives and detaches it again.
    DB::listen(function ($query) use (&$raced, $live) {
        if ($raced || !afinaReadsDetachKey($query->sql, '<>')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->where('id', $live->id)->update(['revision' => $live->revision + 4]);
    });

    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));

    // The revival read the row again and revived the current version: still one row, never a duplicate.
    expect($raced)->toBeTrue()
        ->and(DB::table('afina_external_refs')->count())->toBe(1)
        ->and((int) DB::table('afina_external_refs')->where('id', $live->id)->value('revision'))->toBe($live->revision + 5)
        ->and($this->refs->find(afinaDetachRef())?->id)->toBe($live->id);
});

it('survives a detach between the live read and the metadata update of an attach', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 1]));
    $raced = false;

    DB::listen(function ($query) use (&$raced, $live) {
        if ($raced || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->where('id', $live->id)->update(['detached_key' => $live->id, 'detached_at' => '2026-01-01 00:00:00.000', 'detach_reason' => 'unlinked', 'revision' => $live->revision + 1]);
    });

    $attached = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 2]));

    expect($raced)->toBeTrue()
        ->and($attached->isLive())->toBeTrue()
        ->and($attached->metadata)->toBe(['a' => 2])
        ->and($attached->id)->toBe($live->id)
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('gives up with a reference error when other workers keep changing the binding', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 1]));

    // Every read of the row, by binding or by id (the retry's current read), is followed by a change from another worker.
    DB::listen(function ($query) use ($live) {
        if (afinaReadsDetachKey($query->sql, '=') || afinaReadsById($query->sql)) {
            DB::table('afina_external_refs')->where('id', $live->id)->increment('revision');
        }
    });

    expect(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 2])))
        ->toThrow(ReferenceException::class);
});

it('revives a row that another worker attached and detached after the revival looked, instead of adding a second one', function () {
    $raced = false;
    $other = (string) Str::uuid();

    // The revival finds nothing; then another worker attaches and detaches the same remote id.
    DB::listen(function ($query) use (&$raced, $other) {
        if ($raced || !afinaReadsDetachKey($query->sql, '<>')) {
            return;
        }

        $raced = true;
        $q = afinaDetachRef();
        DB::table('afina_external_refs')->insert([
            'id' => $other, 'provider' => $q->provider, 'connection_id' => $q->connectionId, 'environment' => $q->environment,
            'source' => $q->source, 'entity_type' => $q->entityType, 'local_type' => $q->localType, 'local_id' => $q->localId,
            'external_id' => '7', 'role' => $q->role, 'detached_key' => $other, 'detached_at' => '2026-01-01 00:00:00.000',
            'detach_reason' => 'unlinked', 'revision' => 2, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
    });

    $attached = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));

    expect($raced)->toBeTrue()
        ->and($attached->id)->toBe($other)
        ->and($attached->isLive())->toBeTrue()
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('retries a lost metadata update inside a caller transaction by reading the row it lost on, with a lock', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 1]));
    $raced = false;
    $sql = [];

    DB::listen(function ($query) use (&$raced, &$sql, $live) {
        $sql[] = $query->sql;

        if ($raced || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->where('id', $live->id)->increment('revision');
    });

    $attached = DB::transaction(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 2])));
    $lost = array_search(true, array_map(fn ($q) => str_starts_with($q, 'update') && str_contains($q, 'metadata'), $sql), true);
    $retryRead = $sql[$lost + 1] ?? '';

    expect($raced)->toBeTrue()
        ->and($attached->metadata)->toBe(['a' => 2])
        ->and($attached->revision)->toBe($live->revision + 2)
        ->and(afinaReadsById($retryRead))->toBeTrue()
        ->and(afinaOnServer() ? afinaLocks($retryRead) : true)->toBeTrue();
});

it('answers the row of an attach that won the binding inside a caller transaction', function () {
    $raced = false;
    $other = (string) Str::uuid();

    // The binding reads as empty; then another worker attaches the same remote id first.
    DB::listen(function ($query) use (&$raced, $other) {
        if ($raced || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->insert(afinaDetachRow($other, '7'));
    });

    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });

    $attached = DB::transaction(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7')));
    $locking = array_values(array_filter($sql, 'afinaLocks'));

    // The binding is read for the winner's id alone (with a shared lock on MySQL, which keeps to the unique index), then
    // the row by id with an exclusive lock.
    $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    $last = end($locking) ?: '';

    expect($raced)->toBeTrue()
        ->and($attached->id)->toBe($other)
        ->and(DB::table('afina_external_refs')->count())->toBe(1)
        ->and(count($locking))->toBe(afinaOnServer() ? ($mysql ? 2 : 1) : 0)
        ->and(afinaOnServer() ? afinaReadsById($last) && afinaLocksForUpdate($last) : true)->toBeTrue()
        ->and($mysql ? afinaLocksForUpdate($locking[0]) : false)->toBeFalse();
});

it('updates the metadata of an attach that won the binding inside a caller transaction, reading only its id from the binding', function () {
    $raced = false;
    $other = (string) Str::uuid();

    DB::listen(function ($query) use (&$raced, $other) {
        if ($raced || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->insert(['metadata' => json_encode(['a' => 1])] + afinaDetachRow($other, '7'));
    });

    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });

    $attached = DB::transaction(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 2])));
    // Reads of the live binding: the first plain one, then the retry's after the lost insert (a failed query is not logged).
    $scope = array_keys(array_filter($sql, fn ($q) => afinaReadsDetachKey($q, '=')));
    $scopeRead = $sql[$scope[1]];
    $rowRead = $sql[$scope[1] + 1] ?? '';

    // Two losers holding a shared lock on the winner's row would deadlock on the update: the binding read selects the id
    // alone, which InnoDB serves from the unique index, and the row is locked for the update by id.
    expect($raced)->toBeTrue()
        ->and($attached->id)->toBe($other)
        ->and($attached->metadata)->toBe(['a' => 2])
        ->and($scopeRead)->toStartWith('select ' . DB::getQueryGrammar()->wrap('id') . ' from')
        ->and(afinaReadsById($rowRead))->toBeTrue()
        ->and(afinaOnServer() ? !afinaLocksForUpdate($scopeRead) && afinaLocksForUpdate($rowRead) : true)->toBeTrue();
});

it('revives the current version of a row detached during the metadata update, without locking the binding range', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 1]));
    $raced = false;
    $locking = [];

    DB::listen(function ($query) use (&$raced, &$locking, $live) {
        afinaLocks($query->sql) && $locking[] = $query->sql;

        if ($raced || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        DB::table('afina_external_refs')->where('id', $live->id)
            ->update(['detached_key' => $live->id, 'detached_at' => '2026-01-01 00:00:00.000', 'detach_reason' => 'unlinked', 'revision' => $live->revision + 1]);
    });

    $attached = DB::transaction(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 2])));

    // Only the known row is locked, by id: never the binding's live range, which is empty here, nor a remote id.
    expect($raced)->toBeTrue()
        ->and($attached->id)->toBe($live->id)
        ->and($attached->isLive())->toBeTrue()
        ->and($attached->metadata)->toBe(['a' => 2])
        ->and(array_filter($locking, fn ($q) => !afinaReadsById($q)))->toBe([])
        ->and(count($locking))->toBe(afinaOnServer() ? 1 : 0)
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('takes no lock when an attach of a new binding wins at once inside a caller transaction', function () {
    $locking = [];
    DB::listen(function ($query) use (&$locking) {
        afinaLocks($query->sql) && $locking[] = $query->sql;
    });

    DB::transaction(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7')));

    expect($locking)->toBe([]);
});

/**
 * Runs $test with a second session `peer` standing for another worker. Server databases only: on SQLite the peer
 * cannot commit while the caller's transaction reads.
 */
function afinaDetachRace(object $case, callable $test): void
{
    $file = tempnam(sys_get_temp_dir(), 'afina-refs');
    $case->app = afinaBoot($file);
    $peer = DB::connection('peer');

    try {
        $test($peer);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        while ($peer->transactionLevel() > 0) {
            $peer->rollBack();
        }
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
}

/** Calls $race once, right after the first read of the live binding on the caller's session. */
function afinaDetachOnFirstRead(callable $race): void
{
    $raced = false;
    DB::listen(function ($query) use (&$raced, $race) {
        if ($raced || $query->connectionName === 'peer' || !afinaReadsDetachKey($query->sql, '=')) {
            return;
        }

        $raced = true;
        $race();
    });
}

it('succeeds on its retry when another session changes the binding once under the caller snapshot', function () {
    afinaDetachRace($this, function ($peer) {
        $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 1]));
        // The caller's transaction has read the table: on MySQL its repeatable-read snapshot starts here.
        DB::beginTransaction();
        DB::table('afina_external_refs')->count();
        afinaDetachOnFirstRead(fn () => $peer->table('afina_external_refs')->where('id', $live->id)
            ->update(['metadata' => json_encode(['a' => 3]), 'revision' => $live->revision + 1]));

        $attached = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['a' => 2]));
        // The retry locked only its row: a neighbouring new binding goes in at once (short lock wait).
        $peer->table('afina_external_refs')->insert(['local_id' => 'B', 'external_id' => '8'] + afinaDetachRow((string) Str::uuid(), ''));
        DB::commit();

        expect($attached->metadata)->toBe(['a' => 2])
            ->and($attached->revision)->toBe($live->revision + 2)
            ->and($this->refs->find(afinaDetachRef())?->metadata)->toBe(['a' => 2]);
    });
})->skip(!afinaOnServer(), 'needs a second session that commits while the caller holds its snapshot');

it('answers the row another session attached first under the caller snapshot', function () {
    afinaDetachRace($this, function ($peer) {
        $other = (string) Str::uuid();
        DB::beginTransaction();
        DB::table('afina_external_refs')->count();
        afinaDetachOnFirstRead(fn () => $peer->table('afina_external_refs')->insert(afinaDetachRow($other, '7')));

        $attached = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
        DB::commit();

        expect($attached->id)->toBe($other)
            ->and($attached->isLive())->toBeTrue()
            ->and(DB::table('afina_external_refs')->count())->toBe(1);
    });
})->skip(!afinaOnServer(), 'needs a second session that commits while the caller holds its snapshot');

it('lets another session attach a neighbouring new binding while the caller transaction is open', function () {
    afinaDetachRace($this, function ($peer) {
        DB::beginTransaction();
        $this->refs->attach(new ReferenceBinding(afinaDetachRef('A'), '7'));

        // A gap lock of the caller would make this insert wait and fail at once (short lock wait).
        $peer->table('afina_external_refs')->insert(['local_id' => 'B', 'external_id' => '8'] + afinaDetachRow((string) Str::uuid(), ''));
        DB::commit();

        expect(DB::table('afina_external_refs')->count())->toBe(2);
    });
})->skip(!afinaOnServer(), 'needs a second session while the caller transaction is open');

/** The refusal $call throws, or null. */
function afinaReferenceRefusal(Closure $call): ?ReferenceException
{
    try {
        $call();
    } catch (ReferenceException $refusal) {
        return $refusal;
    }

    return null;
}

it('keeps invalid input the plain reference refusal', function () {
    $missing = afinaReferenceRefusal(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '')));
    $reason = afinaReferenceRefusal(fn () => $this->refs->detach(afinaDetachRef(), ' '));

    expect(get_class($missing))->toBe(ReferenceException::class)
        ->and($missing->getMessage())->toBe('Provider, entity type, local identity and external id are required.')
        ->and(get_class($reason))->toBe(ReferenceException::class)
        ->and($reason->getMessage())->toBe('A detach needs a reason code of at most 64 characters.');
});

it('types the refusal of another external id as a conflict of the local identity', function () {
    $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $refusal = afinaReferenceRefusal(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '8')));

    expect($refusal)->toBeInstanceOf(ReferenceConflictException::class)
        ->and($refusal->taken)->toBe(ReferenceConflictException::LOCAL_IDENTITY)
        ->and($refusal->getMessage())->toBe('Binding order:A already references another invoice; resolve explicitly.');
});

it('types the refusal of an erased subject', function () {
    (new Elcreator\aFina\Privacy\Erasures())->remember((string) Str::uuid(), ['A']);
    $refusal = afinaReferenceRefusal(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7')));

    expect($refusal)->toBeInstanceOf(ReferenceErasedException::class)
        ->and($refusal->getMessage())->toBe('The subject was erased; the binding is refused.');
});

it('types lost races as contention', function () {
    $live = $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7'));
    $busy = false;
    $reads = 0;

    // Another worker changes the row after every read of it, so every write loses.
    DB::listen(function ($query) use (&$busy, &$reads, $live) {
        if ($busy || !(afinaReadsDetachKey($query->sql, '=') || afinaReadsById($query->sql))) {
            return;
        }

        $busy = true;
        $reads++;
        DB::table('afina_external_refs')->where('id', $live->id)->increment('revision');
        $busy = false;
    });

    $refusal = afinaReferenceRefusal(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7', ['via' => 'export'])));

    expect($reads)->toBe(5)
        ->and($refusal)->toBeInstanceOf(ReferenceContentionException::class)
        ->and($refusal->getMessage())->toBe('Binding order:A keeps changing; try again.');
});

it('types a binding that disappears while it is attached as contention', function () {
    DB::listen(function ($query) {
        if (str_starts_with($query->sql, 'insert')) {
            DB::table('afina_external_refs')->delete();
        }
    });

    $refusal = afinaReferenceRefusal(fn () => $this->refs->attach(new ReferenceBinding(afinaDetachRef(), '7')));

    expect($refusal)->toBeInstanceOf(ReferenceContentionException::class)
        ->and($refusal->getMessage())->toBe('The binding disappeared while it was attached.');
});
