<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxException;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

function afinaOutboxEvent(array $override = []): IntegrationEvent
{
    return IntegrationEvent::fromArray(array_replace([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => 'OrderCreated',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'order',
        'source_entity_id' => '1001',
        'occurred_at' => '2026-10-19T10:00:00.000Z',
        'recorded_at' => '2026-10-19T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => ['total' => ['amount_minor' => 50000, 'currency' => 'EUR']],
    ], $override));
}

/** @return list<int> */
function afinaStreamSeqs(EventStore $store, int $after = 0): array
{
    return array_map(static fn ($record) => $record->stream_seq, $store->after($after));
}

function afinaCounter(?string $connection = null): int
{
    return (int) DB::connection($connection)->table('afina_sequences')->where('name', 'stream')->value('value');
}

beforeEach(function () {
    $this->app = afinaBoot();
    $this->subscriptions = new SubscriptionRegistry();
    $this->subscriptions->subscribe('afina.remote.v1', [SubscriptionRegistry::ALL]);
    $this->subscriptions->subscribe('adolibarr.c1.orders.v1', ['OrderCreated', 'OrderUpdated'], 'c1');
    $this->subscriptions->subscribe('azoho.c2.payments.v1', ['PaymentCaptured'], 'c2');
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
    $this->store = new EventStore();
});

it('stores the event and one queued delivery per subscribed consumer', function () {
    $event = afinaOutboxEvent();

    $result = $this->publisher->publish($event);

    expect($result->duplicate)->toBeFalse()
        ->and($result->joinedTransaction)->toBeFalse()
        ->and($result->consumers)->toBe(['adolibarr.c1.orders.v1', 'afina.remote.v1'])
        ->and($result->record->stream_seq)->toBe(1)
        ->and($result->record->aggregate_seq)->toBe(1)
        ->and($result->record->aggregate_key)->toBe('shop/order/1001')
        ->and($result->record->residency)->toBe('eu')
        ->and($result->record->payload_hash)->toBe(Jcs::hash($event->payload));

    $deliveries = DB::table('afina_deliveries')->orderBy('consumer_id')->get();
    expect($deliveries->pluck('consumer_id')->all())->toBe(['adolibarr.c1.orders.v1', 'afina.remote.v1'])
        ->and($deliveries->pluck('event_id')->unique()->all())->toBe([$event->event_id])
        ->and($deliveries->pluck('status')->unique()->all())->toBe(['queued']);

    $row = DB::table('afina_events')->first();
    expect($row->connection_id)->toBeNull()
        ->and(Carbon::parse($row->occurred_at)->format('Y-m-d H:i:s.v'))->toBe('2026-10-19 10:00:00.000')
        ->and($row->canonical_bytes)->toBe($event->toJson())
        ->and($row->canonical_hash)->toBe('sha256:' . hash('sha256', $event->toJson()))
        ->and($this->store->find($event->event_id)->toArray())->toEqual($result->record->toArray());
});

it('writes an event without subscribers and no deliveries', function () {
    $result = $this->publisher->publish(afinaOutboxEvent(['event_type' => 'StockChanged', 'source_entity_type' => 'product']));

    expect($result->consumers)->toBe(['afina.remote.v1']);

    $this->subscriptions->unsubscribe('afina.remote.v1');
    $result = $this->publisher->publish(afinaOutboxEvent(['event_type' => 'StockChanged', 'source_entity_type' => 'product']));

    expect($result->consumers)->toBe([])
        ->and(DB::table('afina_events')->count())->toBe(2)
        ->and(DB::table('afina_deliveries')->count())->toBe(1);
});

it('joins the caller transaction, so a rollback leaves no event, delivery or used number', function () {
    try {
        DB::transaction(function () {
            DB::table('afina_jobs')->insert(['id' => 'source-write', 'job_type' => 't', 'status' => 'queued']);
            $result = $this->publisher->publish(afinaOutboxEvent());

            expect($result->joinedTransaction)->toBeTrue()
                ->and(DB::table('afina_events')->count())->toBe(1);

            throw new RuntimeException('source write failed');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('source write failed');
    }

    expect(DB::table('afina_jobs')->count())->toBe(0)
        ->and(DB::table('afina_events')->count())->toBe(0)
        ->and(DB::table('afina_deliveries')->count())->toBe(0)
        ->and(afinaCounter())->toBe(0)
        ->and($this->publisher->publish(afinaOutboxEvent())->record->stream_seq)->toBe(1);
});

it('commits with the caller transaction', function () {
    DB::transaction(function () {
        DB::table('afina_jobs')->insert(['id' => 'source-write', 'job_type' => 't', 'status' => 'queued']);
        $this->publisher->publish(afinaOutboxEvent());
    });

    expect(DB::table('afina_jobs')->count())->toBe(1)
        ->and(afinaStreamSeqs($this->store))->toBe([1])
        ->and(DB::table('afina_deliveries')->count())->toBe(2);
});

it('verifies the source connection by identity', function () {
    // Even on the same PDO, a second connection object tracks its own transactions.
    $other = new SQLiteConnection(DB::connection()->getPdo());

    expect($this->publisher->joins(DB::connection()))->toBeTrue()
        ->and($this->publisher->joins($other))->toBeFalse();
});

it('takes the stream lock first, inside a transaction even without a caller one', function () {
    $log = [];
    DB::connection()->listen(function (QueryExecuted $query) use (&$log) {
        $log[] = [$query->sql, $query->connection->transactionLevel()];
    });

    $this->publisher->publish(afinaOutboxEvent());

    // Identifier quoting differs per driver (double quotes, backticks).
    $sql = array_map(static fn ($q) => str_replace(['"', '`'], '', $q[0]), $log);

    expect($sql[0])->toStartWith('update afina_sequences set value = value + 1')
        ->and(array_unique(array_column($log, 1)))->toBe([1])
        ->and(array_search(true, array_map(static fn ($q) => str_starts_with($q, 'insert into afina_events'), $sql), true))
        ->toBeGreaterThan(0);
});

it('numbers each aggregate on its own and the stream across all of them', function () {
    $publish = fn (string $id) => $this->publisher->publish(afinaOutboxEvent(['source_entity_id' => $id]))->record;

    $records = [$publish('1'), $publish('2'), $publish('1'), $publish('1'), $publish('2')];

    expect(array_map(static fn ($r) => $r->stream_seq, $records))->toBe([1, 2, 3, 4, 5])
        ->and(array_map(static fn ($r) => $r->aggregate_seq, $records))->toBe([1, 1, 2, 3, 2])
        ->and($this->publisher->publish(afinaOutboxEvent(['source' => 'erp', 'source_entity_id' => '1']))->record->aggregate_seq)
        ->toBe(1);
});

it('returns the stored record for a repeated event and refuses a reused id with other content', function () {
    $event = afinaOutboxEvent();
    $first = $this->publisher->publish($event);

    $again = $this->publisher->publish($event);

    expect($again->duplicate)->toBeTrue()
        ->and($again->record->toArray())->toEqual($first->record->toArray())
        ->and($again->consumers)->toBe($first->consumers)
        ->and(afinaCounter())->toBe(1)
        ->and(fn () => $this->publisher->publish(afinaOutboxEvent(['event_id' => $event->event_id, 'payload' => ['x' => 1]])))
        ->toThrow(OutboxException::class, 'different content')
        ->and(DB::table('afina_events')->count())->toBe(1)
        ->and(DB::table('afina_deliveries')->count())->toBe(2)
        ->and($this->publisher->publish(afinaOutboxEvent())->record->stream_seq)->toBe(2);
});

it('fails closed without the stream counter row', function () {
    DB::table('afina_sequences')->delete();

    expect(fn () => $this->publisher->publish(afinaOutboxEvent()))->toThrow(OutboxException::class, 'counter')
        ->and(DB::table('afina_events')->count())->toBe(0);
});

it('rejects an empty residency', function () {
    expect(fn () => new OutboxPublisher($this->subscriptions, ''))->toThrow(InvalidArgumentException::class);
});

it('is bound in the container with the configured residency', function () {
    $this->app['config']->set('cms.settings.aFina', ['residency' => 'eu-central']);
    (new aFinaServiceProvider($this->app))->register();

    $result = $this->app->make(EventPublisher::class)->publish(afinaOutboxEvent());

    expect($result->record->residency)->toBe('eu-central')
        ->and($this->app->make(SubscriptionRegistry::class))->toBe($this->app->make(SubscriptionRegistry::class));
});

it('never lets a reader move past a position that commits later', function () {
    // Simulates the order an allocate-early/commit-late allocator would produce:
    // B (seq 2) is visible while A (seq 1) is not yet. Removing A's row stands in
    // for A's open transaction; putting it back is A's commit.
    $a = $this->publisher->publish(afinaOutboxEvent());
    $this->publisher->publish(afinaOutboxEvent());
    $rowA = (array) DB::table('afina_events')->where('event_id', $a->record->event->event_id)->first();
    DB::table('afina_events')->where('stream_seq', 1)->delete();

    expect(afinaStreamSeqs($this->store))->toBe([]);

    DB::table('afina_events')->insert($rowA);

    expect(afinaStreamSeqs($this->store))->toBe([1, 2])
        ->and(afinaStreamSeqs($this->store, 1))->toBe([2])
        ->and($this->store->after(0, 1))->toHaveCount(1);
});

describe('two sessions on one database', function () {
    // SQLite has one writer at a time, so two transactions can never both hold
    // uncommitted writes here, even with an auto-increment allocator; the
    // engine-independent part is that the counter UPDATE is the first statement
    // (see above), which on InnoDB is the row lock. Here B's publish fails at
    // once (busy_timeout 0) where InnoDB would make it wait for A's commit.
    beforeEach(function () {
        $this->file = AFINA_TEST_ROOT . '/outbox-' . bin2hex(random_bytes(4)) . '.sqlite';
        touch($this->file);
        $this->app = afinaBoot($this->file);
        $this->sessionA = new OutboxPublisher($this->subscriptions, 'eu');
        $this->sessionB = new OutboxPublisher($this->subscriptions, 'eu', 'peer');
        $this->reader = new EventStore('peer');
    });

    afterEach(function () {
        DB::disconnect();
        DB::disconnect('peer');
        @unlink($this->file);
    });

    it('cannot let B take a number while A is uncommitted', function () {
        $a = afinaOutboxEvent();
        $b = afinaOutboxEvent(['source_entity_id' => '1002']);

        DB::beginTransaction();
        $first = $this->sessionA->publish($a)->record->stream_seq;
        $blocked = null;

        try {
            $this->sessionB->publish($b);
        } catch (QueryException $e) {
            $blocked = $e;
        }

        expect($first)->toBe(1)
            ->and($blocked !== null && afinaIsLockTimeout($blocked))->toBeTrue()
            ->and(afinaStreamSeqs($this->reader))->toBe([]);
        DB::commit();

        expect($this->sessionB->publish($b)->record->stream_seq)->toBe(2)
            ->and(array_map(static fn ($r) => $r->event->event_id, $this->reader->after(0)))
            ->toBe([$a->event_id, $b->event_id]);
    });

    it('gives B the number A returned on rollback', function () {
        DB::beginTransaction();
        $this->sessionA->publish(afinaOutboxEvent());
        DB::rollBack();

        $b = afinaOutboxEvent(['source_entity_id' => '1002']);

        expect($this->sessionB->publish($b)->record->stream_seq)->toBe(1)
            ->and(afinaCounter('peer'))->toBe(1)
            ->and(afinaStreamSeqs($this->reader))->toBe([1])
            ->and(DB::connection('peer')->table('afina_deliveries')->count())->toBe(2);
    });
});
