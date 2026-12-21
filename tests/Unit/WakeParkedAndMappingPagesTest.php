<?php

require_once __DIR__ . '/../connections.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mcp\Tools\WakeTool;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * K43: the parked deliveries of one consumer woken after a change that is not an event (a mapping
 * saved, a connection changed), and mappings read page by page, by domain, without a cap.
 */

/** The consumer's delivery of a new order event, parked until tomorrow; the event may belong to a connection. */
function afinaK43Parked(string $consumer, string $order, ?string $connectionId = null): string
{
    $event = afinaMcpEvent($order);

    if ($connectionId !== null) {
        DB::table('afina_events')->where('event_id', $event)->update(['connection_id' => $connectionId]);
    }

    if (!DB::table('afina_deliveries')->where('event_id', $event)->where('consumer_id', $consumer)->exists()) {
        // A consumer of another environment gets no delivery of this live event: give it one.
        DB::table('afina_deliveries')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'event_id' => $event, 'consumer_id' => $consumer,
            'status' => DeliveryStatus::QUEUED, 'attempts' => 0, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    return afinaMcpDelivery($event, $consumer, ['status' => DeliveryStatus::PARKED, 'park_code' => 'AWAITING_ROUTE',
        'park_reason' => 'No connection takes this order yet.', 'parked_at' => Carbon::now(), 'next_at' => Carbon::now()->addDay()]);
}

function afinaK43Due(string $deliveryId): bool
{
    return !Carbon::parse((string) DB::table('afina_deliveries')->where('id', $deliveryId)->value('next_at'))->greaterThan(Carbon::now());
}

beforeEach(function () {
    $this->app = afinaConnectionsBoot();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->registry = $this->app->make(SubscriptionRegistry::class);
    $this->ops = $this->app->make(DeliveryOperations::class);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('makes the parked deliveries of one consumer due, leaves other consumers and other statuses alone, and is safe to repeat', function () {
    $this->registry->subscribe('azoho.router', ['OrderCreated']);
    $this->registry->subscribe('adolibarr.erp', ['OrderCreated']);
    $mine = afinaK43Parked('azoho.router', '813');
    $theirs = afinaMcpDelivery(DB::table('afina_deliveries')->where('id', $mine)->value('event_id'), 'adolibarr.erp', ['status' => DeliveryStatus::PARKED, 'next_at' => Carbon::now()->addDay()]);
    $retry = afinaMcpDelivery(afinaMcpEvent('814'), 'azoho.router', ['status' => DeliveryStatus::RETRY, 'next_at' => Carbon::now()->addHour()]);

    $first = $this->ops->wakeParked('azoho.router', null, 'routing fixed', 'manager:5');
    $again = $this->ops->wakeParked('azoho.router', null, 'again', 'manager:5');
    $kernel = $this->ops->wakeParked('azoho.router');

    expect($first)->toBe(1)
        ->and(afinaK43Due($mine))->toBeTrue()
        ->and(DB::table('afina_deliveries')->where('id', $mine)->value('status'))->toBe(DeliveryStatus::PARKED)
        ->and(afinaK43Due($theirs))->toBeFalse()
        // A retry keeps its backoff.
        ->and(afinaK43Due($retry))->toBeFalse()
        ->and($again)->toBe(0)
        ->and($kernel)->toBe(0)
        // Operator calls are recorded, a kernel call that woke nothing is not.
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->orderBy('created_at')->pluck('affected')->all())->toEqualCanonicalizing([1, 0])
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->value('scope'))->toBe('consumers=azoho.router')
        ->and(fn () => $this->ops->wakeParked('azoho.router', null, '', 'manager:5'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->ops->wakeParked(' '))->toThrow(InvalidArgumentException::class);
});

it('narrows to events of one connection or of none, and wakes at most a batch per call', function () {
    $this->registry->subscribe('azoho.router', ['OrderCreated']);
    $shop = afinaK43Parked('azoho.router', '813');
    $ours = afinaK43Parked('azoho.router', '814', 'conn-b');
    $other = afinaK43Parked('azoho.router', '815', 'conn-a');

    expect($this->ops->wakeParked('azoho.router', 'conn-b'))->toBe(2)
        ->and(afinaK43Due($shop))->toBeTrue()
        ->and(afinaK43Due($ours))->toBeTrue()
        ->and(afinaK43Due($other))->toBeFalse()
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->first())->toMatchArray(['actor_id' => 'afina', 'reason' => 'wake_parked', 'affected' => 2]);

    DB::table('afina_deliveries')->where('consumer_id', 'azoho.router')->update(['next_at' => Carbon::now()->addDay()]);
    $events = DB::table('afina_deliveries')->where('consumer_id', 'azoho.router')->first();
    $rows = [];

    for ($i = 0; $i < DeliveryOperations::WAKE_PARKED_BATCH + 2; $i++) {
        $rows[] = ['id' => sprintf('00000000-0000-4000-8000-%012d', $i), 'event_id' => sprintf('10000000-0000-4000-8000-%012d', $i), 'consumer_id' => 'azoho.router',
            'status' => DeliveryStatus::PARKED, 'attempts' => 0, 'next_at' => Carbon::now()->addDay(), 'created_at' => $events->created_at, 'updated_at' => $events->updated_at];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('afina_deliveries')->insert($chunk);
    }

    expect($this->ops->wakeParked('azoho.router'))->toBe(DeliveryOperations::WAKE_PARKED_BATCH)
        ->and($this->ops->wakeParked('azoho.router'))->toBe(5)
        ->and($this->ops->wakeParked('azoho.router'))->toBe(0);
});

it('wakes the consumers of a connection and the unbound ones of its environment after a change or an enable, never failing the change', function () {
    $c = afinaFakeConnection();
    $test = afinaFakeConnection('acme', 'test');
    $this->registry->subscribe('adolibarr.erp', ['OrderCreated'], $c->id());
    $this->registry->subscribe('adolibarr.other', ['OrderCreated'], $test->id());
    $this->registry->subscribe('azoho.router', ['OrderCreated']);
    $this->registry->subscribe('azoho.test', ['OrderCreated'], '', 'test');
    $bound = afinaK43Parked('adolibarr.erp', '813');
    $router = afinaK43Parked('azoho.router', '814');
    $otherConnection = afinaK43Parked('adolibarr.other', '815');
    $otherEnvironment = afinaK43Parked('azoho.test', '816');
    $manager = $this->app->make(ConnectionManager::class);

    $manager->update($c->id(), $c->configRevision(), ['base_url' => 'https://erp2.example.test']);

    expect(afinaK43Due($bound))->toBeTrue()
        ->and(afinaK43Due($router))->toBeTrue()
        ->and(afinaK43Due($otherConnection))->toBeFalse()
        ->and(afinaK43Due($otherEnvironment))->toBeFalse()
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->pluck('reason')->unique()->values()->all())->toBe(['connection_updated']);

    DB::table('afina_deliveries')->update(['next_at' => Carbon::now()->addDay()]);
    $manager->disable($c->id());
    $manager->enable($c->id());

    expect(afinaK43Due($bound))->toBeTrue();

    // A failing wake never fails the change: the recheck covers it.
    DB::table('afina_deliveries')->update(['next_at' => Carbon::now()->addDay()]);
    DB::statement('drop table afina_delivery_actions');
    $saved = $manager->update($c->id(), $this->repo->get($c->id())->configRevision(), ['base_url' => 'https://erp3.example.test']);

    expect($saved->connection->config()['base_url'])->toBe('https://erp3.example.test');
});

it('wakes the parked deliveries of a connection after its secrets are saved on their own (the credentials form)', function () {
    $c = afinaFakeConnection();
    $this->registry->subscribe('adolibarr.erp', ['OrderCreated'], $c->id());
    $parked = afinaK43Parked('adolibarr.erp', '817');

    $this->app->make(ConnectionManager::class)->setCredentials($c->id(), ['api_key' => 'repaired-key-1234']);

    expect(afinaK43Due($parked))->toBeTrue()
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->pluck('reason')->unique()->values()->all())->toBe(['connection_updated']);
});

it('wakes the consumers of a mapping\'s connection after the mapping is saved, as the service provider wires it', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->singleton(ConnectionSources::class, static fn () => new ConnectionSources());
    $this->app->instance(\Elcreator\aFina\Security\Crypt::class, new \Elcreator\aFina\Security\Crypt(\Elcreator\aFina\Security\Crypt::generateKey()));
    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->subscribe('adolibarr.erp', ['OrderCreated'], 'conn-a');
    $registry->subscribe('adolibarr.other', ['OrderCreated'], 'conn-b');
    $woken = afinaK43Parked('adolibarr.erp', '813');
    $left = afinaK43Parked('adolibarr.other', '814');

    $this->app->make(MappingRepository::class)->put(new MappingChange('product', 'SKU-1', ['id' => 7], 'conn-a', 'live'));

    expect(afinaK43Due($woken))->toBeTrue()
        ->and(afinaK43Due($left))->toBeFalse()
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->value('reason'))->toBe('mapping_saved');
});

it('wakes the parked deliveries of a consumer through the agent tool, manage only and audited', function () {
    $c = afinaFakeConnection();
    $this->registry->subscribe('azoho.router', ['OrderCreated']);
    $parked = afinaK43Parked('azoho.router', '813');

    afinaMcpAs(7, [Permissions::VIEW]);
    $denied = afinaMcpCall(WakeTool::class, ['consumer' => 'azoho.router', 'reason' => 'routing fixed']);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $unknown = afinaMcpCall(WakeTool::class, ['consumer' => 'azoho.router', 'connection' => 'nope', 'reason' => 'routing fixed']);
    $answer = afinaMcpCall(WakeTool::class, ['consumer' => 'azoho.router', 'connection' => $c->publicId(), 'reason' => 'routing fixed']);

    expect($denied['ok'])->toBeFalse()
        ->and($unknown['ok'])->toBeFalse()
        ->and($answer['data'])->toBe(['consumer' => 'azoho.router', 'connection' => $c->id(), 'woken' => 1, 'more' => false])
        ->and(afinaK43Due($parked))->toBeTrue()
        ->and(DB::table('afina_delivery_actions')->where('action', 'wake_parked')->first())->toMatchArray(['reason' => 'routing fixed', 'affected' => 1]);
});

it('pages through the mappings of a connection by domain, every one once, and keeps list() as it was', function () {
    $mappings = new MappingRepository();

    foreach (['product', 'tax', 'payment_method'] as $domain) {
        for ($i = 1; $i <= 7; $i++) {
            $mappings->put(new MappingChange($domain, sprintf('K-%02d', $i), ['id' => $i], 'conn-a', 'live'));
        }
    }

    $mappings->put(new MappingChange('product', 'K-01', ['id' => 1], 'conn-a', 'live', source: 'feed'));
    $mappings->put(new MappingChange('product', 'K-99', ['id' => 99], 'conn-b', 'live'));
    $gone = $mappings->put(new MappingChange('tax', 'K-08', ['id' => 8], 'conn-a', 'live'));
    $mappings->put(new MappingChange('tax', 'K-08', null, 'conn-a', 'live', expectedRevision: $gone->revision, tombstone: true));

    $seen = [];
    $pages = 0;
    $cursor = null;

    do {
        $page = $mappings->page('conn-a', 'live', 3, ['product', 'tax'], $cursor);
        $pages++;

        foreach ($page->items as $item) {
            $seen[] = "{$item->domain}:{$item->sourceKey}:{$item->source}";
        }

        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toHaveCount(15)
        ->and(array_unique($seen))->toBe($seen)
        ->and($seen[0])->toBe('product:K-01:')
        ->and($seen[1])->toBe('product:K-01:feed')
        ->and($seen)->not->toContain('tax:K-08:')
        ->and($pages)->toBe(5)
        ->and($mappings->page('conn-a', 'live', 100)->items)->toHaveCount(22)
        ->and($mappings->page('conn-a', 'live', 100)->nextCursor)->toBeNull()
        ->and($mappings->page('conn-a', 'live', 100, [])->items)->toBe([])
        ->and(fn () => $mappings->page('conn-a', 'live', 3, null, 'not-a-cursor'))->toThrow(MappingException::class)
        ->and(count($mappings->list('conn-a', 'live')))->toBe(22)
        ->and(count($mappings->list('conn-a', 'live', 5)))->toBe(5)
        ->and(array_unique(array_map(static fn ($m) => $m->domain, $mappings->list('conn-a', 'live', 200, ['tax']))))->toBe(['tax'])
        ->and($mappings->list('conn-a', 'live', 200, []))->toBe([]);
});
