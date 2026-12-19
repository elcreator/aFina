<?php

require_once __DIR__ . '/../settings.php';

use AfinaTests\Connections\FakeConnector;
use AfinaTests\Settings\FakeRoutingKind;
use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingImpact;
use Elcreator\aFina\Settings\SettingImpacts;
use Elcreator\aFina\Settings\SettingImpactSource;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingProposal;
use Illuminate\Support\Facades\DB;

/** Preview, then apply exactly that: all settings or none, never over a newer state, and no work set off. */

const AFINA_SETTING_TABLES = ['afina_connections', 'afina_mappings', 'afina_settings', 'afina_setting_revisions', 'afina_setting_changes'];

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->mappings = $this->app->make(MappingRepository::class);
    $this->connection = afinaFakeConnection();
    $this->erp = ConnectionSettingKind::key($this->connection);
    $this->tax = MappingSettingKind::key('tax', 'SK-23', $this->connection->id(), 'live');
    $this->rules = FakeRoutingKind::key();
    $this->set = [
        new SettingProposal($this->rules, [['match' => ['country' => ['SK']], 'provider' => 'books'], ['provider' => 'ledger']]),
        new SettingProposal($this->tax, 'S23'),
        new SettingProposal($this->erp, ['base_url' => 'https://erp.example.test', 'mode' => 'invoices']),
    ];
    $this->taxCode = fn () => $this->mappings->resolve(new MappingQuery('tax', 'SK-23', $this->connection->id(), 'live'))?->value;
    $this->config = fn () => $this->repo->get($this->connection->id())->config();
    $this->write = fn (array $config) => $this->repo->upsert(new ConnectionChange('fakeerp', 'erp', 'live', 'acme', 'active', $config, $this->repo->get($this->connection->id())->configRevision()));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('previews old and new values, scope and effects without writing', function () {
    $before = afinaRows(...AFINA_SETTING_TABLES);
    $preview = afinaSettings()->preview($this->set)->toArray();
    $items = array_column($preview['items'], null, 'label');
    $erp = $items['fakeerp acme (live)'];

    expect($preview['applicable'])->toBeTrue()
        ->and($erp['setting'])->toBe(['kind' => 'connection', 'id' => $this->connection->id(), 'environment' => 'live', 'connection_id' => $this->connection->id()])
        ->and($erp['current'])->toBe(['base_url' => 'https://erp.example.test'])
        ->and($erp['diff'])->toBe([['path' => '/mode', 'change' => 'added', 'old' => null, 'new' => 'invoices']])
        ->and($items['tax:SK-23']['diff'])->toBe([['path' => '', 'change' => 'added', 'old' => null, 'new' => 'S23']])
        ->and(array_column($erp['impact'], 'effect', 'area'))->toBe(['new_transactions' => 'new_version', 'issued_documents' => 'keeps_version', 'other' => 'unknown'])
        ->and(afinaRows(...AFINA_SETTING_TABLES))->toBe($before);
});

it('counts waiting work as unknown until its package answers', function () {
    $impacts = $this->app->make(SettingImpacts::class);
    $this->app->make(SubscriptionRegistry::class)->subscribe('fakeerp:orders', ['OrderCreated'], $this->connection->id(), 'live');
    afinaMcpDelivery(afinaMcpEvent('900'), 'fakeerp:orders', ['status' => 'parked']);
    $of = fn (string $area) => array_values(array_map(static fn (SettingImpact $i) => $i->toArray(),
        array_filter($impacts->of($this->tax, []), static fn (SettingImpact $i) => $i->area === $area)));
    $unknown = $of('queued_work');

    $source = new class implements SettingImpactSource {
        public bool $fails = false;

        public function impact(SettingKey $key, array $diff): ?array
        {
            return $this->fails ? throw new RuntimeException('down')
                : [new SettingImpact(SettingImpact::QUEUED, SettingImpact::NEW_VERSION, 'Waiting orders take the new code.', 1, 'fakeerp:orders')];
        }
    };
    $impacts->add($source);
    $told = $of('queued_work');
    $other = $of('other');
    $source->fails = true;

    expect($unknown)->toHaveCount(1)
        ->and($unknown[0])->toMatchArray(['effect' => 'unknown', 'count' => 1, 'workflow' => 'fakeerp:orders'])
        ->and(array_column($told, 'effect'))->toBe(['new_version'])
        ->and($other)->toBe([])
        ->and(array_column($of('queued_work'), 'effect'))->toBe(['unknown'])
        ->and(array_column($of('other'), 'effect'))->toBe(['unknown']);
});

it('applies several settings as one decision', function () {
    $change = afinaDecide($this->set);
    $revisions = afinaSettingHistory()->revisionsOf($change->id);

    expect([$change->status, $change->origin, $change->actor, $change->reason])->toBe(['applied', 'decision', 'manager:5', 'new accountant'])
        ->and(array_map(static fn ($r) => $r->key->kind, $revisions))->toEqualCanonicalizing(['connection', 'mapping', 'invoice_routing'])
        ->and(($this->config)())->toEqual(['base_url' => 'https://erp.example.test', 'mode' => 'invoices'])
        ->and(($this->taxCode)())->toBe('S23')
        ->and(FakeRoutingKind::$applied)->toBe(['live'])
        ->and($change->impact)->toHaveCount(3);
});

it('stores nothing when one setting of the set fails', function (string $fault, string $outcome) {
    match ($fault) {
        'a refused value' => FakeRoutingKind::$known = ['books'],
        'a failing write' => FakeRoutingKind::$failWrite = new RuntimeException('disk full'),
        'a setting of a file' => FakeRoutingKind::$file = ['live' => [['provider' => 'ledger']]],
    };
    $before = afinaRows(...AFINA_SETTING_TABLES);

    try {
        afinaDecide($this->set);
        $got = 'applied';
    } catch (SettingException $e) {
        $got = $e->reason;
    } catch (RuntimeException $e) {
        $got = $e->getMessage();
    }

    expect($got)->toBe($outcome)->and(afinaRows(...AFINA_SETTING_TABLES))->toBe($before)->and(FakeRoutingKind::$applied)->toBe([]);
})->with([['a refused value', 'invalid'], ['a failing write', 'disk full'], ['a setting of a file', 'managed_elsewhere']]);

it('shows a setting of a configuration file as a conflict and says where it is changed', function () {
    FakeRoutingKind::$file = ['live' => [['provider' => 'ledger']]];
    $preview = afinaSettings()->preview([new SettingProposal($this->rules, [['provider' => 'books']])])->toArray();

    expect($preview['applicable'])->toBeFalse()
        ->and($preview['items'][0])->toMatchArray(['managed_by' => 'file', 'where' => 'cms.settings.aExample.routing', 'current' => [['provider' => 'ledger']]])
        ->and($preview['items'][0]['problem']['reason'])->toBe('managed_elsewhere');
});

it('refuses the second of two edits made from the same state', function () {
    $mine = [new SettingProposal($this->tax, 'S23')];
    $theirs = [new SettingProposal($this->tax, 'S5')];
    $myToken = afinaSettings()->preview($mine)->token;
    afinaSettings()->apply($theirs, afinaSettings()->preview($theirs)->token, 'manager:6');

    expect(afinaSettingRefusal(fn () => afinaSettings()->apply($mine, $myToken, 'manager:5')))->toBe('stale')
        ->and(($this->taxCode)())->toBe('S5');
});

it('refuses an edit that moved between the check and the lock', function () {
    $proposals = [new SettingProposal($this->rules, [['provider' => 'books']]), new SettingProposal($this->tax, 'S23')];
    $token = afinaSettings()->preview($proposals)->token;
    $moved = false;
    // The other manager commits right before this one opens its transaction.
    DB::connection()->beforeStartingTransaction(function () use (&$moved) {
        if (!$moved) {
            $moved = true;
            DB::table('afina_settings')->insert(['kind' => 'invoice_routing', 'setting_id' => 'rules', 'environment' => 'live', 'value' => '[{"provider":"ledger"}]', 'version' => 1]);
        }
    });

    expect(afinaSettingRefusal(fn () => afinaSettings()->apply($proposals, $token, 'manager:5')))->toBe('stale')
        ->and($moved)->toBeTrue()
        ->and(($this->taxCode)())->toBeNull();
});

it('refuses a token of another proposal and a preview outdated by a write past aFina', function () {
    $token = afinaSettings()->preview([new SettingProposal($this->tax, 'S23')])->token;
    $other = afinaSettingRefusal(fn () => afinaSettings()->apply([new SettingProposal($this->tax, 'S5')], $token, 'manager:5'));
    $erp = [new SettingProposal($this->erp, ['base_url' => 'https://erp.example.test', 'timeout' => 5])];
    $token = afinaSettings()->preview($erp)->token;
    DB::table('afina_connections')->update(['config' => json_encode(['base_url' => 'https://moved.example.test'])]);

    expect($other)->toBe('stale')
        ->and(afinaSettingRefusal(fn () => afinaSettings()->apply($erp, $token, 'manager:5')))->toBe('stale')
        ->and(afinaSettings()->preview($erp)->toArray()['items'][0]['changed_outside'])->toBeTrue();
});

it('answers a form sent twice with the first decision', function () {
    $token = afinaSettings()->preview($this->set)->token;
    $first = afinaSettings()->apply($this->set, $token, 'manager:5');
    $again = afinaSettings()->apply($this->set, $token, 'manager:5');

    expect($again->id)->toBe($first->id)
        ->and(afinaSettingHistory()->revisions($this->tax))->toHaveCount(1)
        ->and(afinaSettingRefusal(fn () => afinaSettings()->apply($this->set, $token, 'manager:6')))->toBe('stale');
});

it('refuses equal settings in another order, an empty or doubled set and a decision without an actor', function () {
    $this->mappings->put(new MappingChange('tax', 'SK-23', ['code' => 'S23', 'rate' => 23], $this->connection->id(), 'live'));
    $same = [new SettingProposal($this->tax, ['rate' => 23, 'code' => 'S23'])];
    $preview = afinaSettings()->preview($same);

    expect($preview->applicable())->toBeFalse()
        ->and(afinaSettingRefusal(fn () => afinaSettings()->apply($same, $preview->token, 'manager:5')))->toBe('nothing_to_change')
        ->and(afinaSettingRefusal(fn () => afinaSettings()->apply($this->set, afinaSettings()->preview($this->set)->token, ' ')))->toBe('invalid')
        ->and(afinaSettingRefusal(fn () => afinaSettings()->preview([])))->toBe('invalid')
        ->and(afinaSettingRefusal(fn () => afinaSettings()->preview([...$same, ...$same])))->toBe('invalid');
});

it('takes a change back as a new version and keeps the earlier ones', function () {
    afinaDecide([new SettingProposal($this->tax, 'S20')]);
    $wrong = afinaDecide($this->set);
    $back = afinaSettings()->revert($wrong->id);
    $revert = afinaSettings()->apply($back, afinaSettings()->preview($back)->token, 'manager:5', 'wrong code', reverts: $wrong->id);

    expect(array_map(static fn ($r) => $r->value, afinaSettingHistory()->revisions($this->tax)))->toBe(['S20', 'S23', 'S20'])
        ->and($revert->revertsId)->toBe($wrong->id)
        ->and(($this->config)())->toBe(['base_url' => 'https://erp.example.test'])
        // The rules came with the change: taking it back removes them.
        ->and(afinaSettingHistory()->latest($this->rules)->value)->toBeNull();
});

it('removes a mapping by a decision and brings it back', function () {
    afinaDecide([new SettingProposal($this->tax, 'S23')]);
    $removed = afinaDecide([new SettingProposal($this->tax, null)]);
    $gone = ($this->taxCode)();
    afinaDecide(afinaSettings()->revert($removed->id));

    expect($gone)->toBeNull()->and(($this->taxCode)())->toBe('S23');
});

it('keeps a hidden value that comes back masked and never stores a mask', function () {
    ($this->write)(['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY']);
    $shown = afinaSettings()->preview([new SettingProposal($this->erp, ['base_url' => 'https://erp.example.test'])])->toArray()['items'][0]['current'];
    $change = afinaDecide([new SettingProposal($this->erp, ['timeout' => 5] + $shown)]);

    expect($shown['api_key_env'])->toBe(SecretMask::MASK)
        ->and(($this->config)())->toMatchArray(['api_key_env' => 'ERP_KEY', 'timeout' => 5])
        ->and(json_encode($change->toArray()))->not->toContain('ERP_KEY')
        ->and(afinaSettingRefusal(fn () => afinaDecide([new SettingProposal($this->erp, ['notes' => SecretMask::MASK, 'base_url' => 'https://erp.example.test'])])))->toBe('hidden_value');
});

it('goes back around a hidden value that stayed and refuses when it changed', function () {
    ($this->write)(['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY']);
    ($this->write)(['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY', 'timeout' => 5]);
    afinaDecide([afinaSettings()->proposal($this->erp, 2)]);
    $kept = ($this->config)();
    ($this->write)(['base_url' => 'https://erp.example.test', 'api_key_env' => 'OTHER_KEY']);

    expect($kept)->toEqual(['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY'])
        ->and(afinaSettingRefusal(fn () => afinaSettings()->proposal($this->erp, 2)))->toBe('hidden_value');
});

it('never takes a hidden value changed past aFina for the one of an earlier version', function () {
    ($this->write)(['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY']);
    $change = afinaDecide([new SettingProposal($this->erp, ['base_url' => 'https://erp.example.test', 'api_key_env' => 'ERP_KEY', 'timeout' => 5])]);
    $proposals = [new SettingProposal($this->erp, ['base_url' => 'https://new.example.test', 'api_key_env' => SecretMask::MASK])];
    $token = afinaSettings()->preview($proposals)->token;
    // The setting's own revision number stays.
    DB::table('afina_connections')->update(['config' => json_encode(['base_url' => 'https://erp.example.test', 'api_key_env' => 'OTHER_KEY', 'timeout' => 5])]);

    expect(afinaSettingRefusal(fn () => afinaSettings()->revert($change->id)))->toBe('hidden_value')
        ->and(afinaSettingRefusal(fn () => afinaSettings()->apply($proposals, $token, 'manager:5')))->toBe('stale');

    afinaSettings()->observe();

    expect(afinaSettingRefusal(fn () => afinaSettings()->revert($change->id)))->toBe('hidden_value')
        ->and(($this->config)()['api_key_env'])->toBe('OTHER_KEY');
});

it('touches no event, delivery, document or operation and tells no mapping listener', function () {
    $told = 0;
    $this->mappings->onSaved(function () use (&$told) {
        $told++;
    });
    $this->app->make(SubscriptionRegistry::class)->subscribe('fakeerp:orders', ['OrderCreated'], $this->connection->id(), 'live');
    $this->app->make(SubscriptionRegistry::class)->subscribe('fakeerp:other', ['OrderCreated'], $this->connection->id(), 'live');
    $event = afinaMcpEvent('901');
    afinaMcpDelivery($event, 'fakeerp:orders', ['status' => 'dead', 'last_error' => 'UNMAPPED_TAX [tax:SK-23]']);
    afinaMcpDelivery($event, 'fakeerp:other', ['status' => 'parked']);
    $work = ['afina_events', 'afina_deliveries', 'afina_documents', 'afina_operations', 'afina_jobs'];
    $before = afinaRows(...$work);
    $change = afinaDecide($this->set);
    afinaDecide(afinaSettings()->revert($change->id));
    $after = afinaRows(...$work);
    $quiet = $told;
    $this->mappings->put(new MappingChange('tax', 'CZ-21', 'C21', $this->connection->id(), 'live'));

    expect($after)->toBe($before)->and($quiet)->toBe(0)->and($told)->toBe(1);
});

it('keeps a change whose check afterwards fails, and refuses to run inside a transaction', function () {
    FakeConnector::$throw = new RuntimeException('no answer');
    $change = afinaDecide([new SettingProposal($this->erp, ['base_url' => 'https://erp.example.test', 'timeout' => 5])]);

    expect($change->status)->toBe('applied')
        ->and(($this->config)()['timeout'])->toBe(5)
        ->and(fn () => DB::transaction(fn () => afinaDecide($this->set)))->toThrow(LogicException::class);
});

it('knows a connection by its full key only', function () {
    foreach (['', 'another'] as $connectionId) {
        $wrong = new SettingKey('connection', $this->connection->id(), 'live', $connectionId);

        expect(afinaSettingRefusal(fn () => afinaSettings()->preview([new SettingProposal($wrong, ['timeout' => 5])])))->toBe(SettingException::INVALID)
            ->and(afinaSettingHistory()->latest($wrong))->toBeNull();
    }
});

it('does not reach a setting of another environment', function () {
    $wrong = new SettingKey('connection', $this->connection->id(), 'test', $this->connection->id());
    $mapping = MappingSettingKind::key('tax', 'SK-23', $this->connection->id(), 'test');

    expect(afinaSettingRefusal(fn () => afinaSettings()->preview([new SettingProposal($wrong, ['base_url' => 'https://x.example.test'])])))->toBe('not_found')
        ->and(afinaSettingRefusal(fn () => afinaDecide([new SettingProposal($mapping, 'S23')])))->toBe('invalid');
});
