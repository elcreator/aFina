<?php

use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingDeleted;
use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaBoot();
    $this->refs = new ExternalReferenceRepository();
    $this->maps = new MappingRepository();
});

function afinaRef(string $localId = '10', string $env = 'live', string $role = '', string $local = 'order'): ReferenceQuery
{
    return new ReferenceQuery('dolibarr', 'invoice', $local, $localId, 'conn-1', $env, 'shop', $role);
}

it('attaches and finds a reference within its scope only', function () {
    $this->refs->attach(new ReferenceBinding(afinaRef('10', 'live'), 'INV-1', ['via' => 'import']));

    expect($this->refs->find(afinaRef('10', 'live'))->externalId)->toBe('INV-1')
        ->and($this->refs->find(afinaRef('10', 'live'))->metadata)->toBe(['via' => 'import'])
        ->and($this->refs->find(afinaRef('10', 'test')))->toBeNull()
        ->and($this->refs->find(afinaRef('11', 'live')))->toBeNull()
        ->and($this->refs->find(afinaRef('10', 'live', 'refund')))->toBeNull();
});

it('keeps test and live references apart for the same local entity', function () {
    $this->refs->attach(new ReferenceBinding(afinaRef('10', 'live'), 'LIVE-1'));
    $this->refs->attach(new ReferenceBinding(afinaRef('10', 'test'), 'TEST-1'));

    expect($this->refs->find(afinaRef('10', 'live'))->externalId)->toBe('LIVE-1')
        ->and($this->refs->find(afinaRef('10', 'test'))->externalId)->toBe('TEST-1')
        ->and($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', 'TEST-1', 'conn-1', 'live')))->toBe([]);
});

it('never overwrites a binding that holds another remote id', function () {
    $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1'));

    expect(fn () => $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-2')))
        ->toThrow(ReferenceException::class, 'resolve explicitly');
    expect($this->refs->find(afinaRef())->externalId)->toBe('INV-1')
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('attaches the same binding idempotently and revises changed metadata', function () {
    $first = $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1', ['a' => 1]));
    $again = $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1', ['a' => 1]));
    $changed = $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1', ['a' => 2]));
    $kept = $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1'));

    expect($again->id)->toBe($first->id)->and($again->revision)->toBe(1)
        ->and($changed->revision)->toBe(2)->and($changed->metadata)->toBe(['a' => 2])
        ->and($kept->revision)->toBe(2)
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('keeps the revision when the same metadata comes with its keys in another order', function () {
    $metadata = ['via' => 'import', 'no' => '7', 'at' => ['line' => 1, 'doc' => 2]];
    $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1', $metadata));
    // MySQL gives the keys back in its own order.
    $same = $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1', $metadata));
    $reordered = $this->refs->attach(new ReferenceBinding(afinaRef(), 'INV-1', ['at' => ['doc' => 2, 'line' => 1], 'no' => '7', 'via' => 'import']));

    expect([$same->revision, $reordered->revision])->toBe([1, 1]);
});

it('allows verified aliases and returns all of them on reverse lookup', function () {
    $this->refs->attach(new ReferenceBinding(afinaRef('user-5', 'live', '', 'user'), 'CUST-9'));
    $this->refs->attach(new ReferenceBinding(afinaRef('guest-7', 'live', '', 'guest'), 'CUST-9'));
    $this->refs->attach(new ReferenceBinding(afinaRef('guest-8', 'live', '', 'guest'), 'CUST-8'));

    $found = $this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', 'CUST-9', 'conn-1', 'live'));
    $locals = array_map(fn ($r) => $r->local->localType . ':' . $r->local->localId, $found);
    sort($locals);

    expect($locals)->toBe(['guest:guest-7', 'user:user-5']);
});

it('keeps several shipments of one order apart by role', function () {
    $this->refs->attach(new ReferenceBinding(afinaRef('10', 'live', 'shipment:1'), 'SH-1'));
    $this->refs->attach(new ReferenceBinding(afinaRef('10', 'live', 'shipment:2'), 'SH-2'));

    expect($this->refs->find(afinaRef('10', 'live', 'shipment:2'))->externalId)->toBe('SH-2')
        ->and($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', 'SH-1', 'conn-1', 'live', 'shipment:2')))->toBe([])
        ->and($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', 'SH-1', 'conn-1', 'live', 'shipment:1')))->toHaveCount(1);
});

it('compares external ids case-sensitively', function () {
    $this->refs->attach(new ReferenceBinding(afinaRef('1'), 'pay_Ab'));
    $this->refs->attach(new ReferenceBinding(afinaRef('2'), 'pay_aB'));

    expect($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', 'pay_Ab', 'conn-1', 'live')))->toHaveCount(1)
        ->and($this->refs->reverse(new ExternalIdentity('dolibarr', 'invoice', 'pay_aB', 'conn-1', 'live')))->toHaveCount(1);
});

it('requires the identifying parts of a binding', function () {
    expect(fn () => $this->refs->attach(new ReferenceBinding(afinaRef(), '')))->toThrow(ReferenceException::class);
});

it('resolves a mapping in exact scope and keeps test and live apart', function () {
    $this->maps->put(new MappingChange('tax', 'vat20', ['code' => 'A'], 'conn-1', 'live'));
    $this->maps->put(new MappingChange('tax', 'vat20', ['code' => 'T'], 'conn-1', 'test'));

    expect($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-1', 'live'))->value)->toBe(['code' => 'A'])
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-1', 'test'))->value)->toBe(['code' => 'T'])
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-1', 'sandbox', allowDefault: true)))->toBeNull()
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-2', 'live')))->toBeNull();
});

it('falls back to the wildcard and then only to an explicitly allowed default', function () {
    $this->maps->put(new MappingChange('tax', '*', 'wild', 'conn-1', 'live'));
    $this->maps->put(new MappingChange('tax', 'vat20', 'default', '', 'live'));
    $this->maps->put(new MappingChange('tax', 'vat20', 'test-default', '', 'test'));

    expect($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-1', 'live'))->value)->toBe('wild')
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-2', 'live'))) ->toBeNull()
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-2', 'live', allowDefault: true))->value)->toBe('default')
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20', 'conn-2', 'test', allowDefault: true))->value)->toBe('test-default')
        ->and($this->maps->getExact(new MappingQuery('tax', 'vat20', 'conn-1', 'live')))->toBeNull();
});

it('versions mappings, guards revisions and managed_by, and tombstones removals', function () {
    $first = $this->maps->put(new MappingChange('tax', 'vat20', 1));

    expect($first->revision)->toBe(1)
        ->and(fn () => $this->maps->put(new MappingChange('tax', 'vat20', 2)))->toThrow(MappingException::class, 'revision conflict')
        ->and(fn () => $this->maps->put(new MappingChange('tax', 'vat20', 2, expectedRevision: 1, managedBy: 'config')))
        ->toThrow(MappingException::class, 'managed by local');

    $second = $this->maps->put(new MappingChange('tax', 'vat20', 2, expectedRevision: 1));
    $gone = $this->maps->put(new MappingChange('tax', 'vat20', null, expectedRevision: 2, tombstone: true));

    expect($second->revision)->toBe(2)->and($gone->revision)->toBe(3)->and($gone->tombstone)->toBeTrue()
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20')))->toBeNull()
        ->and($this->maps->getExact(new MappingQuery('tax', 'vat20'))->tombstone)->toBeTrue();
});

it('ignores a stale remote replay', function () {
    $this->maps->put(new MappingChange('tax', 'k', 'v5', managedBy: 'hosted', origin: 'remote', remoteVersion: 5));

    $replay = $this->maps->put(new MappingChange('tax', 'k', 'v4', expectedRevision: 1, managedBy: 'hosted', origin: 'remote', remoteVersion: 4));

    expect($replay->value)->toBe('v5')->and($replay->revision)->toBe(1);
});

it('fires the saved hook after commit with identity, not on a stale replay', function () {
    $events = [];
    $this->maps->onSaved(function (MappingSaved $e) use (&$events) {
        $events[] = [$e->domain, $e->sourceKey, $e->revision, $e->environment];
    });

    $this->maps->put(new MappingChange('tax', 'vat20', 1, environment: 'live'));
    $this->maps->put(new MappingChange('tax', 'vat20', 2, environment: 'live', expectedRevision: 1));

    expect($events)->toBe([['tax', 'vat20', 1, 'live'], ['tax', 'vat20', 2, 'live']]);

    $this->maps->put(new MappingChange('tax', 'r', 1, managedBy: 'hosted', origin: 'remote', remoteVersion: 3));
    $this->maps->put(new MappingChange('tax', 'r', 0, expectedRevision: 1, managedBy: 'hosted', origin: 'remote', remoteVersion: 2));

    expect($events)->toHaveCount(3);
});

it('defers the hook until the outer transaction commits and drops it on rollback', function () {
    DB::connection()->setTransactionManager(new Illuminate\Database\DatabaseTransactionsManager());
    $seen = [];
    $this->maps->onSaved(function (MappingSaved $e) use (&$seen) {
        $seen[] = $e->sourceKey;
    });

    try {
        DB::transaction(function () {
            $this->maps->put(new MappingChange('tax', 'rolled', 1));
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect($seen)->toBe([]);

    DB::transaction(function () use (&$seen) {
        $this->maps->put(new MappingChange('tax', 'kept', 1));
        expect($seen)->toBe([]);
    });

    expect($seen)->toBe(['kept']);
});

it('lets every listener run and surfaces the first failure', function () {
    $ran = 0;
    $this->maps->onSaved(function () use (&$ran) {
        $ran++;
        throw new RuntimeException('listener failed');
    });
    $this->maps->onSaved(function () use (&$ran) {
        $ran++;
    });

    expect(fn () => $this->maps->put(new MappingChange('tax', 'k', 1)))->toThrow(RuntimeException::class, 'listener failed');
    expect($ran)->toBe(2)
        ->and($this->maps->getExact(new MappingQuery('tax', 'k')))->not->toBeNull();
});

it('deletes a local mapping with the current revision as an audited tombstone', function () {
    $this->maps->put(new MappingChange('product_sku', 'A-1', 17, 'conn-1', 'live'));
    $this->maps->put(new MappingChange('product_sku', 'A-1', 18, 'conn-1', 'live', expectedRevision: 1));
    $deleted = [];
    $saved = [];
    $this->maps->onDeleted(function (MappingDeleted $e) use (&$deleted) {
        $deleted[] = [$e->domain, $e->sourceKey, $e->connectionId, $e->environment, $e->revision, $e->actorId];
    });
    $this->maps->onSaved(function (MappingSaved $e) use (&$saved) {
        $saved[] = $e->sourceKey;
    });

    expect(fn () => $this->maps->delete('conn-1', 'live', 'product_sku', 'A-1', 1, 'mcp:5', 'wrong id'))->toThrow(MappingException::class, 'revision conflict')
        ->and(fn () => $this->maps->delete('conn-1', 'live', 'product_sku', 'A-1', 2, 'mcp:5', '  '))->toThrow(MappingException::class, 'reason')
        ->and(fn () => $this->maps->delete('conn-1', 'test', 'product_sku', 'A-1', 2, 'mcp:5', 'wrong id'))->toThrow(MappingException::class, 'does not exist')
        ->and(DB::table('afina_mapping_actions')->count())->toBe(0);

    $gone = $this->maps->delete('conn-1', 'live', 'product_sku', 'A-1', 2, 'mcp:5', 'wrong id token=sk_live_abcdef0123456789');

    expect($gone)->toMatchObject(['tombstone' => true, 'revision' => 3, 'value' => null])
        ->and($this->maps->resolve(new MappingQuery('product_sku', 'A-1', 'conn-1', 'live')))->toBeNull()
        ->and($this->maps->list('conn-1', 'live'))->toBe([])
        ->and($deleted)->toBe([['product_sku', 'A-1', 'conn-1', 'live', 3, 'mcp:5']])
        ->and($saved)->toBe([])
        ->and((array) DB::table('afina_mapping_actions')->first(['mapping_id', 'action', 'domain', 'source_key', 'environment', 'revision', 'actor_id']))
        ->toBe(['mapping_id' => $gone->id, 'action' => 'delete', 'domain' => 'product_sku', 'source_key' => 'A-1', 'environment' => 'live', 'revision' => 3, 'actor_id' => 'mcp:5'])
        ->and(DB::table('afina_mapping_actions')->value('reason'))->toStartWith('wrong id')->not->toContain('sk_live_abcdef0123456789')
        ->and(fn () => $this->maps->delete('conn-1', 'live', 'product_sku', 'A-1', 3, 'mcp:5', 'again'))->toThrow(MappingException::class, 'does not exist');

    $back = $this->maps->put(new MappingChange('product_sku', 'A-1', 19, 'conn-1', 'live', expectedRevision: 3));

    expect($back->revision)->toBe(4)->and($back->tombstone)->toBeFalse()->and($saved)->toBe(['A-1']);
});

it('refuses to delete a mapping managed by config or the hosted service', function () {
    $this->maps->put(new MappingChange('tax', 'vat20', 1, managedBy: 'config'));

    expect(fn () => $this->maps->delete('', '', 'tax', 'vat20', 1, 'mcp:5', 'cleanup'))->toThrow(MappingException::class, 'managed by config')
        ->and($this->maps->resolve(new MappingQuery('tax', 'vat20'))->value)->toBe(1);
});

it('compares mapping source keys case-sensitively', function () {
    $this->maps->put(new MappingChange('pay', 'pay_Ab', 1));
    $this->maps->put(new MappingChange('pay', 'pay_aB', 2));

    expect($this->maps->resolve(new MappingQuery('pay', 'pay_aB'))->value)->toBe(2)
        ->and(DB::table('afina_mappings')->count())->toBe(2);
});
