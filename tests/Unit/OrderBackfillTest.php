<?php

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../manager.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Admin\WriteGate;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Mcp\Compat;
use Elcreator\aFina\Mcp\ToolProvider;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\Console\BackfillCommand;
use Elcreator\aFina\SCommerce\Console\ScanCommand;
use Elcreator\aFina\SCommerce\OrderBackfill;
use Elcreator\aFina\SCommerce\OrderBackfillException;
use Elcreator\aFina\SCommerce\OrderBackfillFilter;
use Elcreator\aFina\SCommerce\OrderBackfillJob;
use Elcreator\aFina\SCommerce\OrderScanner;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * K32: the scan starts at a baseline instead of sending the shop's history, and existing orders
 * are sent only by an explicit backfill (service, job, manager page, CLI and MCP tool).
 */

const AFINA_K32_NOW = '2026-12-06 10:00:00';

/** Inserts orders by query builder, so no observer sees them: id => [created_at, status, updated_at]. */
function afinaK32Orders(array $orders): void
{
    $rows = [];

    foreach ($orders as $id => [$created, $status, $updated]) {
        $rows[] = ['id' => $id, 'uuid' => null, 'user_id' => 0, 'user_info' => '{}', 'delivery_info' => '{}', 'products' => '[]', 'cost' => '10.00000',
            'currency' => 'EUR', 'payment_status' => 0, 'status' => $status, 'meta' => null, 'created_at' => $created, 'updated_at' => $updated, 'deleted_at' => null];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('s_orders')->insert($chunk);
    }

    afinaSyncSequence('s_orders');
}

/** $n orders 1..$n, created over the year before, all touched two minutes before AFINA_K32_NOW. */
function afinaK32History(int $n, int $status = 1): void
{
    $orders = [];

    for ($id = 1; $id <= $n; $id++) {
        $orders[$id] = [Carbon::parse('2025-12-01')->addHours($id)->format('Y-m-d H:i:s'), $status, '2026-12-06 09:58:00'];
    }

    afinaK32Orders($orders);
}

/** @return list<array{type: string, id: string, payload: array}> */
function afinaK32Events(): array
{
    return DB::table('afina_events')->orderBy('stream_seq')->get()
        ->map(static fn ($e) => ['type' => $e->event_type, 'id' => $e->source_entity_id, 'payload' => json_decode($e->payload, true)])->all();
}

function afinaK32Cursor(): array
{
    return json_decode((string) DB::table('afina_checkpoints')->where('consumer_id', 'scommerce.order-scan')->value('cursor'), true);
}

function afinaK32Backfill(): OrderBackfill
{
    return Container::getInstance()->make(OrderBackfill::class);
}

/** One drain pass of the job worker; $reporter sees each progress report. */
function afinaK32Drain(?callable $reporter = null): void
{
    Container::getInstance()->make(JobWorker::class)->run(10, null, $reporter);
}

function afinaK32Job(): JobStatus
{
    return Container::getInstance()->make(TaskQueue::class)->status(new JobId((string) afinaK32Backfill()->status()['job_id']));
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    Carbon::setTestNow(AFINA_K32_NOW);

    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->unsignedBigInteger('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->text('delivery_info')->nullable();
        $t->text('products')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->json('meta')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->string('status')->default('');
        $t->timestamps();
    });

    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($this->app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($this->app));
    $this->app->instance('events', new Dispatcher($this->app));

    $this->app->singleton(JobHandlerRegistry::class);
    $this->app->singleton(TaskQueue::class, static fn ($app) => new DatabaseTaskQueue($app->make(JobHandlerRegistry::class)));
    $this->app->singleton(JobWorker::class, static fn ($app) => new JobWorker($app->make(JobHandlerRegistry::class), new Heartbeat()));
    $this->app->instance(EventPublisher::class, new OutboxPublisher($this->app->make(SubscriptionRegistry::class), 'local'));
    $this->app->make(SubscriptionRegistry::class)->subscribe('adolibarr.erp', ['OrderCreated', 'OrderUpdated'], '');
    $this->app->make(SubscriptionRegistry::class)->subscribe('audit.log', ['PaymentCaptured'], '');

    SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);
    Compat::$missing = [];
});

afterEach(function () {
    Carbon::setTestNow();
    Artisan::forgetBootstrappers();
    Compat::$missing = [];
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

// ---------------------------------------------------------------- the scan starts at a baseline

it('publishes nothing on the first scan of a shop with 500 orders and records the baseline at the newest order', function () {
    afinaK32History(499);
    // The highest id with an older touch time: the baseline id is the highest id, not the newest row's.
    afinaK32Orders([500 => ['2025-11-01 08:00:00', 1, '2026-01-01 00:00:00']]);
    $scanner = $this->app->make(OrderScanner::class);

    expect($scanner->scan())->toBe(0)
        ->and(afinaK32Events())->toBe([])
        ->and(afinaCanon(afinaK32Cursor()))->toBe(afinaCanon([
            'updated_at' => '2026-12-06 09:58:00', 'id' => 499, 'baseline_at' => AFINA_K32_NOW, 'baseline_id' => 500,
            'baseline_updated_at' => '2026-12-06 09:58:00', 'baseline_cursor_id' => 499,
        ]))
        ->and($scanner->baseline())->toBe(['at' => AFINA_K32_NOW, 'id' => 500]);

    // The overlap re-read reaches back five minutes, past the baseline: it must stay at the baseline.
    afinaAdvance(30);
    expect($scanner->scan())->toBe(0)->and($scanner->scan())->toBe(0)
        ->and(afinaK32Events())->toBe([])
        ->and(afinaK32Cursor())->toMatchArray(['updated_at' => '2026-12-06 09:58:00', 'id' => 499, 'baseline_id' => 500]);

    afinaK32Orders([501 => [Carbon::now()->format('Y-m-d H:i:s'), 1, Carbon::now()->format('Y-m-d H:i:s')]]);
    afinaAdvance(5);
    expect($scanner->scan())->toBe(1);

    DB::table('s_orders')->where('id', 7)->update(['status' => 3, 'updated_at' => Carbon::now()->format('Y-m-d H:i:s')]);
    afinaAdvance(5);

    expect($scanner->scan())->toBe(1)
        ->and($scanner->scan())->toBe(0)
        ->and(array_map(static fn ($e) => [$e['type'], $e['id']], afinaK32Events()))->toBe([['OrderCreated', '501'], ['OrderCreated', '7']])
        ->and(afinaK32Events()[1]['payload'])->not->toHaveKey('backfill')
        ->and(afinaK32Cursor())->toMatchArray(['baseline_at' => AFINA_K32_NOW, 'baseline_id' => 500]);
});

it('records an empty baseline on a shop without orders, so its first order is sent', function () {
    $scanner = $this->app->make(OrderScanner::class);

    expect($scanner->scan())->toBe(0)
        ->and(afinaK32Cursor())->toMatchArray(['updated_at' => '1970-01-01 00:00:00', 'id' => 0, 'baseline_id' => 0])
        ->and($scanner->baseline())->toBe(['at' => AFINA_K32_NOW, 'id' => 0]);

    afinaK32Orders([1 => [AFINA_K32_NOW, 1, AFINA_K32_NOW]]);

    expect($scanner->scan())->toBe(1)->and(afinaK32Backfill()->preview(new OrderBackfillFilter())['orders'])->toBe(0);
});

it('lets checkout paths that saw an order before the first scan keep their event, which the backfill then skips', function () {
    afinaK32History(2);
    // Placed at checkout between install and the first scan: the observer sends it, no cursor involved.
    $placed = FakeOrder::query()->create(['user_info' => [], 'delivery_info' => [], 'products' => [], 'cost' => '5', 'currency' => 'EUR', 'status' => 1]);
    $scanner = $this->app->make(OrderScanner::class);

    expect($scanner->scan())->toBe(0)
        ->and(array_map(static fn ($e) => [$e['type'], $e['id']], afinaK32Events()))->toBe([['OrderCreated', (string) $placed->id]])
        ->and($scanner->baseline()['id'])->toBe((int) $placed->id)
        ->and(afinaK32Backfill()->preview(new OrderBackfillFilter())['orders'])->toBe(2);

    afinaAdvance(400);
    expect($scanner->scan())->toBe(0)->and(afinaK32Events())->toHaveCount(1);
});

it('sends an existing order changed in the second of the baseline, and keeps the unchanged ones out', function () {
    afinaK32History(2);
    // Written in the very second the first scan runs, as the newest rows of the shop.
    afinaK32Orders([3 => ['2026-11-01 00:00:00', 1, AFINA_K32_NOW], 4 => ['2026-11-02 00:00:00', 1, AFINA_K32_NOW]]);
    $scanner = $this->app->make(OrderScanner::class);

    expect($scanner->scan())->toBe(0)->and(afinaK32Events())->toBe([])
        ->and($scanner->baseline())->toBe(['at' => AFINA_K32_NOW, 'id' => 4]);

    // A bulk write in that same second: its (updated_at, id) does not move past the baseline row.
    DB::table('s_orders')->where('id', 3)->update(['status' => 3, 'updated_at' => AFINA_K32_NOW]);

    expect($scanner->scan())->toBe(1)
        ->and(array_map(static fn ($e) => [$e['type'], $e['id']], afinaK32Events()))->toBe([['OrderCreated', '3']]);

    afinaAdvance(30);
    expect($scanner->scan())->toBe(0);
    afinaAdvance(400);
    expect($scanner->scan())->toBe(0)->and($scanner->scan())->toBe(0)
        ->and(afinaK32Events())->toHaveCount(1)
        ->and(afinaK32Cursor())->not->toHaveKey('baseline_seen')
        ->and(afinaK32Backfill()->preview(new OrderBackfillFilter())['orders'])->toBe(3);
});

it('keeps scanning from a cursor saved before K32, without a baseline, as before', function () {
    afinaK32History(3);
    DB::table('afina_checkpoints')->insert(['id' => (string) Str::uuid(), 'connection_id' => '', 'source' => 'scommerce', 'environment' => '',
        'consumer_id' => 'scommerce.order-scan', 'cursor_type' => 'updated_at_id', 'cursor' => json_encode(['updated_at' => '1970-01-01 00:00:00', 'id' => 0]),
        'revision' => 7, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);
    $scanner = $this->app->make(OrderScanner::class);

    expect($scanner->scan(2))->toBe(2)
        ->and($scanner->scan(2))->toBe(1)
        ->and(afinaCanon(afinaK32Cursor()))->toBe(afinaCanon(['updated_at' => '2026-12-06 09:55:00', 'id' => 0]))
        ->and($scanner->scan(10))->toBe(0)
        ->and(afinaCanon(afinaK32Cursor()))->toBe(afinaCanon(['updated_at' => '2026-12-06 09:55:00', 'id' => 0]))
        ->and($scanner->baseline())->toBeNull();

    // Without a baseline the backfill reaches up to the highest id when it starts.
    afinaK32Orders([4 => ['2026-12-01 00:00:00', 1, '2026-12-01 00:00:00']]);
    expect(afinaK32Backfill()->preview(new OrderBackfillFilter()))->toMatchArray(['orders' => 1, 'upper_id' => 4, 'baseline' => null]);
});

// ---------------------------------------------------------------- the backfill service

it('counts in a dry run without publishing, and lists the consumers of OrderCreated', function () {
    afinaK32History(500);
    $this->app->make(OrderScanner::class)->scan();

    expect(afinaK32Backfill()->preview(new OrderBackfillFilter()))->toBe([
        'orders' => 500, 'upper_id' => 500, 'baseline' => ['at' => AFINA_K32_NOW, 'id' => 500],
        'consumers' => [['consumer' => 'adolibarr.erp', 'environment' => 'live']],
    ])
        ->and(afinaK32Events())->toBe([])
        ->and(DB::table('afina_jobs')->count())->toBe(0)
        ->and(afinaK32Backfill()->status())->toBeNull();
});

it('lists only the consumers whose environment one of the matching orders reaches', function () {
    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->subscribe('sandbox.erp', ['OrderCreated'], '', 'test');
    $registry->subscribe('archive.all', [SubscriptionRegistry::ALL], '', SubscriptionRegistry::ALL);
    afinaK32History(3);
    afinaK32Orders([4 => ['2026-11-01 00:00:00', 2, '2026-11-01 00:00:00']]);
    DB::table('s_orders')->where('id', 4)->update(['meta' => json_encode(['integration' => ['environment' => 'test']])]);
    $this->app->make(OrderScanner::class)->scan();
    $consumers = static fn (array $in) => array_column(afinaK32Backfill()->preview(OrderBackfillFilter::fromInput($in))['consumers'], 'consumer');

    expect($consumers(['status' => '1']))->toBe(['adolibarr.erp', 'archive.all'])
        ->and($consumers(['status' => '2']))->toBe(['archive.all', 'sandbox.erp'])
        ->and($consumers([]))->toBe(['adolibarr.erp', 'archive.all', 'sandbox.erp'])
        ->and($consumers(['status' => '7']))->toBe([])
        ->and(afinaK32Backfill()->start(OrderBackfillFilter::fromInput(['status' => '1']), 'cli')['consumers'])->toBe(['adolibarr.erp', 'archive.all']);
});

it('sends every order before the baseline without a revision once, marked backfill, and nothing on a second run', function () {
    afinaK32History(450);
    $scanner = $this->app->make(OrderScanner::class);
    $scanner->scan();
    // Changed after the baseline: the scan sent it already, so the backfill skips it.
    DB::table('s_orders')->where('id', 7)->update(['status' => 3, 'updated_at' => '2026-12-06 10:00:05']);
    afinaAdvance(10);
    $scanner->scan();
    // After the baseline: not the backfill's.
    afinaK32Orders([451 => ['2026-12-06 10:00:20', 1, '2026-12-06 10:00:20']]);
    // Soft-deleted history stays out.
    DB::table('s_orders')->where('id', 9)->update(['deleted_at' => '2026-06-01 00:00:00']);

    $started = afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5', 'ERP went live');

    expect($started)->toMatchArray(['status' => 'queued', 'active' => true, 'total' => 448, 'done' => 0, 'upper_id' => 450, 'consumers' => ['adolibarr.erp'],
        'started_by' => 'manager:5', 'reason' => 'ERP went live'])
        ->and(afinaK32Events())->toHaveCount(1);

    afinaK32Drain();

    $events = array_slice(afinaK32Events(), 1);
    $ids = array_map(static fn ($e) => (int) $e['id'], $events);
    sort($ids);

    expect($events)->toHaveCount(448)
        ->and(array_unique(array_column($events, 'type')))->toBe(['OrderCreated'])
        ->and(array_unique(array_map(static fn ($e) => $e['payload']['backfill'] ?? null, $events)))->toBe([true])
        ->and($ids)->toBe(array_values(array_diff(range(1, 450), [7, 9])))
        ->and(afinaK32Backfill()->status())->toMatchArray(['status' => 'done', 'active' => false, 'done' => 448, 'published' => 448, 'errors' => 0, 'percent' => 100])
        ->and(afinaK32Job()->state)->toBe(JobStatus::SUCCEEDED)
        // The flag lives in the event only: the stored snapshot and the fingerprint are those of any other path.
        ->and(json_decode((string) DB::table('afina_source_journal')->where('aggregate_key', 'order:1')->value('after'), true))->not->toHaveKey('backfill')
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'adolibarr.erp')->where('lane', 'live')->count())->toBe(449);

    expect(afinaK32Backfill()->preview(new OrderBackfillFilter())['orders'])->toBe(0)
        ->and(fn () => afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5'))->toThrow(OrderBackfillException::class, 'No existing order');

    // A later change of a backfilled order is an ordinary update.
    DB::table('s_orders')->where('id', 1)->update(['status' => 4, 'updated_at' => Carbon::now()->addSeconds(30)->format('Y-m-d H:i:s')]);
    afinaAdvance(40);
    $scanner->scan();

    expect(array_slice(afinaK32Events(), -1)[0])->toMatchArray(['type' => 'OrderUpdated', 'id' => '1'])
        ->and(array_slice(afinaK32Events(), -1)[0]['payload'])->not->toHaveKey('backfill');
});

it('filters by creation period, status and ids', function () {
    afinaK32Orders([
        1 => ['2026-01-10 08:00:00', 1, '2026-01-10 08:00:00'],
        2 => ['2026-02-01 00:00:00', 2, '2026-02-01 00:00:00'],
        3 => ['2026-02-28 23:59:59', 1, '2026-03-01 00:00:00'],
        4 => ['2026-03-01 00:00:00', 1, '2026-03-01 00:00:00'],
        5 => ['2026-02-15 12:00:00', 5, '2026-02-15 12:00:00'],
    ]);
    $this->app->make(OrderScanner::class)->scan();
    $count = static fn (array $in) => afinaK32Backfill()->preview(OrderBackfillFilter::fromInput($in))['orders'];

    expect($count([]))->toBe(5)
        ->and($count(['from' => '2026-02-01', 'to' => '2026-02-28']))->toBe(3)
        ->and($count(['from' => '2026-02-01', 'to' => '2026-02-28', 'status' => '1,2']))->toBe(2)
        ->and($count(['status' => ['5']]))->toBe(1)
        ->and($count(['ids' => '1, 4']))->toBe(2)
        ->and(afinaK32Backfill()->statuses())->toBe([1 => 3, 2 => 1, 5 => 1])
        ->and(fn () => OrderBackfillFilter::fromInput(['from' => '2026-03-01', 'to' => '2026-02-01']))->toThrow(InvalidArgumentException::class, 'from is after to')
        ->and(fn () => OrderBackfillFilter::fromInput(['from' => '2026-02-30']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => OrderBackfillFilter::fromInput(['status' => 'paid']))->toThrow(InvalidArgumentException::class);

    afinaK32Backfill()->start(OrderBackfillFilter::fromInput(['from' => '2026-02-01', 'to' => '2026-02-28', 'status' => '1,2']), 'cli');
    afinaK32Drain();

    expect(array_column(afinaK32Events(), 'id'))->toBe(['2', '3'])
        ->and(afinaK32Backfill()->status()['filter'])->toBe(['from' => '2026-02-01', 'to' => '2026-02-28', 'statuses' => [1, 2], 'ids' => []]);
});

it('reports growing progress batch by batch, continuing in the next drain, and refuses a second run meanwhile', function () {
    afinaK32History(500);
    $this->app->make(OrderScanner::class)->scan();
    // One batch per drain run.
    $this->app->make(JobHandlerRegistry::class)->register(OrderBackfill::JOB_TYPE, new OrderBackfillJob(afinaK32Backfill(), 0));
    $reports = [];

    afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5');
    afinaK32Drain(function ($id, string $message, ?int $percent) use (&$reports) {
        $reports[] = $percent;
    });

    expect(afinaK32Backfill()->status())->toMatchArray(['status' => 'running', 'done' => 200, 'published' => 200, 'percent' => 40])
        ->and(afinaK32Job()->state)->toBe(JobStatus::QUEUED)
        ->and(afinaK32Job()->generation)->toBe(2)
        ->and(fn () => afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:6'))->toThrow(OrderBackfillException::class, 'already running');

    afinaK32Drain(function ($id, string $message, ?int $percent) use (&$reports) {
        $reports[] = $percent;
    });
    afinaK32Drain(function ($id, string $message, ?int $percent) use (&$reports) {
        $reports[] = $percent;
    });

    expect($reports)->toBe([40, 80, 100])
        ->and(afinaK32Backfill()->status())->toMatchArray(['status' => 'done', 'done' => 500, 'published' => 500])
        ->and(DB::table('afina_jobs')->count())->toBe(1)
        ->and(afinaK32Events())->toHaveCount(500);
});

it('cancels a run that waits for its next batch at once, and nothing more is sent', function () {
    afinaK32History(500);
    $this->app->make(OrderScanner::class)->scan();
    $this->app->make(JobHandlerRegistry::class)->register(OrderBackfill::JOB_TYPE, new OrderBackfillJob(afinaK32Backfill(), 0));

    afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5');
    afinaK32Drain();
    $cancelled = afinaK32Backfill()->cancel('manager:6', 'wrong period');
    afinaK32Drain();

    expect($cancelled)->toMatchArray(['status' => 'cancelled', 'active' => false, 'cancelled_by' => 'manager:6', 'cancel_reason' => 'wrong period', 'done' => 200])
        ->and(afinaK32Job()->state)->toBe(JobStatus::CANCELLED)
        ->and(afinaK32Events())->toHaveCount(200)
        ->and(fn () => afinaK32Backfill()->cancel('manager:6'))->toThrow(OrderBackfillException::class, 'No backfill is running');

    // A new run continues with what is left.
    expect(afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5')['total'])->toBe(300);
});

it('stops a running job between two batches when cancelled during a batch', function () {
    afinaK32History(500);
    $this->app->make(OrderScanner::class)->scan();
    afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5');
    $states = [];

    // The cancel lands while the first batch reports progress, as from the manager page meanwhile.
    afinaK32Drain(function () use (&$states) {
        if ($states === []) {
            $states[] = afinaK32Backfill()->cancel('manager:6')['status'];
        }
    });

    expect($states)->toBe(['cancelling'])
        ->and(afinaK32Backfill()->status())->toMatchArray(['status' => 'cancelled', 'done' => 200, 'published' => 200])
        ->and(afinaK32Job()->state)->toBe(JobStatus::CANCELLED)
        ->and(afinaK32Events())->toHaveCount(200);
});

it('closes a run whose job died, so a new one can start', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $job = afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5')['job_id'];
    DB::table('afina_jobs')->where('id', $job)->update(['status' => JobStatus::DEAD, 'active_key' => null, 'last_error' => 'RuntimeException: database gone']);

    expect(afinaK32Backfill()->status())->toMatchArray(['status' => 'failed', 'active' => false, 'error' => 'RuntimeException: database gone'])
        ->and(afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5'))->toMatchArray(['status' => 'queued', 'total' => 3]);
});

it('closes a cancelled run as cancelled even when its job settled as succeeded meanwhile', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $job = afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5')['job_id'];
    // Running when the cancel lands, then settled by a generation that no longer carried the cancel.
    DB::table('afina_jobs')->where('id', $job)->update(['status' => JobStatus::RUNNING, 'lease_token' => 't', 'lease_until' => '2026-12-06 10:05:00']);
    $cancelling = afinaK32Backfill()->cancel('manager:6')['status'];
    DB::table('afina_jobs')->where('id', $job)->update(['status' => JobStatus::SUCCEEDED, 'active_key' => null, 'lease_token' => null]);

    expect($cancelling)->toBe('cancelling')
        ->and(afinaK32Backfill()->status())->toMatchArray(['status' => 'cancelled', 'error' => null]);
});

it('leaves a run started meanwhile alone when a worker that lost its run ends its batch', function () {
    afinaK32History(5);
    $this->app->make(OrderScanner::class)->scan();
    $old = afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5')['job_id'];
    $next = null;
    // While the stale worker publishes its first order, its job is closed as dead and a new run starts.
    $publisher = new class ($this->app->make(EventPublisher::class), function () use ($old, &$next) {
        DB::table('afina_jobs')->where('id', $old)->update(['status' => JobStatus::DEAD, 'active_key' => null]);
        $next = afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:6');
    }) implements EventPublisher {
        public function __construct(private EventPublisher $inner, private ?\Closure $once)
        {
        }

        public function publish(\Elcreator\aFina\Events\IntegrationEvent $event): \Elcreator\aFina\Events\PublishResult
        {
            [$once, $this->once] = [$this->once, null];
            $once && $once();

            return $this->inner->publish($event);
        }
    };
    $stale = new OrderBackfill($this->app->make(\Elcreator\aFina\SCommerce\SCommerceAdapter::class), new \Elcreator\aFina\SCommerce\OrderIngest($publisher),
        $this->app->make(OrderScanner::class), $this->app->make(\Elcreator\aFina\Checkpoints\CheckpointRepository::class),
        $this->app->make(TaskQueue::class), $this->app->make(SubscriptionRegistry::class));

    $over = $stale->step(2);

    expect($next['job_id'])->not->toBe($old)
        ->and(afinaK32Backfill()->status())->toMatchArray(['status' => 'queued', 'job_id' => $next['job_id'], 'done' => 0, 'published' => 0, 'started_by' => 'manager:6'])
        ->and(json_decode((string) DB::table('afina_checkpoints')->where('consumer_id', 'scommerce.order-backfill')->value('cursor'), true)['after_id'])->toBe(0)
        // The stale worker stops: the run it served is over.
        ->and($over)->toBeTrue();

    afinaK32Drain();

    expect(afinaK32Backfill()->status())->toMatchArray(['status' => 'done', 'done' => 3, 'published' => 3])
        ->and(afinaK32Events())->toHaveCount(5);
});

it('keeps secrets out of the reasons it stores and shows', function () {
    afinaK32History(1);
    $this->app->make(OrderScanner::class)->scan();

    $started = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['reason' => 'go api_key=' . AFINA_MCP_MARKER, 'confirm' => true])['json'];
    $cancelled = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['cancel' => true, 'reason' => 'stop token=' . AFINA_MCP_MARKER])['json'];

    expect($started)->not->toContain(AFINA_MCP_MARKER)
        ->and($cancelled)->not->toContain(AFINA_MCP_MARKER)
        ->and((string) DB::table('afina_checkpoints')->where('consumer_id', 'scommerce.order-backfill')->value('cursor'))->not->toContain(AFINA_MCP_MARKER);
});

it('keeps the backfill marker in the observe view, so a consumer without the payload still tells history apart', function () {
    afinaK32History(1);
    $this->app->make(OrderScanner::class)->scan();
    afinaK32Backfill()->start(new OrderBackfillFilter(), 'cli');
    afinaK32Drain();

    $record = $this->app->make(EventStore::class)->find((string) DB::table('afina_events')->value('event_id'));
    $view = (new Minimiser())->project($record, 'adolibarr.erp');

    expect($view->event->payload)->toMatchArray(['backfill' => true, 'environment' => 'live'])
        ->and(array_column($view->redactions, 'path'))->not->toContain('/backfill')->toContain('/lines');
});

it('registers the job type whether the registry was resolved before or after the adapter', function () {
    $app = afinaBoot();
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    $app->singleton(JobHandlerRegistry::class);
    $before = $app->make(JobHandlerRegistry::class);
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    $late = afinaBoot();
    $late->instance('events', new Dispatcher($late));
    $late->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    $late->singleton(JobHandlerRegistry::class);
    SCommerceBootstrap::register($late, FakeOrder::class, FakeOrderPayment::class);

    expect($before->has(OrderBackfill::JOB_TYPE))->toBeTrue()
        ->and($late->make(JobHandlerRegistry::class)->has(OrderBackfill::JOB_TYPE))->toBeTrue()
        ->and($late->make(JobHandlerRegistry::class)->handler(OrderBackfill::JOB_TYPE))->toBeInstanceOf(OrderBackfillJob::class);
});

// ---------------------------------------------------------------- CLI, MCP and the manager page use the same service

it('counts, starts, shows and cancels from the CLI through the same service', function () {
    afinaK32History(5);
    $this->app->make(OrderScanner::class)->scan();
    $command = static fn (array $options) => afinaRunCommand(new BackfillCommand(), $options, afinaK32Backfill());

    $dry = $command(['--dry-run' => true, '--status' => ['1'], '--from' => '2025-12-01']);
    $none = $command(['--show' => true]);
    $bad = $command(['--dry-run' => true, '--to' => '31.12.2025']);
    $start = $command(['--force' => true, '--id' => ['1,2', '3'], '--reason' => 'ERP went live']);
    $again = $command(['--force' => true]);
    $cancel = $command(['--cancel' => true, '--reason' => 'stop']);

    expect($dry[0])->toBe(0)
        ->and($dry[1])->toContain('[afina:scommerce:backfill] 5 orders up to id 5 not sent yet.')->toContain('[afina:scommerce:backfill] consumers: adolibarr.erp')
        ->and($none)->toBe([0, '[afina:scommerce:backfill] no backfill has run.'])
        ->and($bad[0])->toBe(1)->and($bad[1])->toContain('to is a date as YYYY-MM-DD')
        ->and($start[0])->toBe(0)->and($start[1])->toContain('queued: 0 of 3 orders (0%)')
        ->and($again[0])->toBe(1)->and($again[1])->toContain('already queued')
        ->and($cancel[0])->toBe(0)->and($cancel[1])->toContain('cancelled: 0 of 3 orders')
        ->and(afinaK32Events())->toBe([])
        ->and(afinaK32Backfill()->status())->toMatchArray(['started_by' => 'cli', 'reason' => 'ERP went live', 'cancelled_by' => 'cli', 'filter' => ['from' => null, 'to' => null, 'statuses' => [], 'ids' => [1, 2, 3]]]);
});

it('offers the backfill tools while the order adapter is active; dry run, start with confirm, status and cancel', function () {
    afinaK32History(4);
    $this->app->make(OrderScanner::class)->scan();

    $dry = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['dry_run' => true, 'status' => '1'])['data'];
    $unconfirmed = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['reason' => 'ERP went live'])['data'];
    $started = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['reason' => 'ERP went live', 'confirm' => true])['data'];
    $second = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['reason' => 'again', 'confirm' => true])['data'];
    $status = afinaMcpCall(Tools\ScommerceBackfillStatusTool::class)['data'];
    $cancel = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['cancel' => true, 'reason' => 'not now'])['data'];

    afinaMcpAs(7, [Permissions::VIEW]);
    $viewerDry = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['dry_run' => true])['data'];
    $viewerStatus = afinaMcpCall(Tools\ScommerceBackfillStatusTool::class)['data'];

    expect((new ToolProvider())->tools())->toContain(Tools\ScommerceBackfillTool::class, Tools\ScommerceBackfillStatusTool::class)
        ->and($dry)->toMatchArray(['dry_run' => true, 'orders' => 4, 'upper_id' => 4, 'consumers' => [['consumer' => 'adolibarr.erp', 'environment' => 'live']]])
        ->and($unconfirmed['error'])->toBe('invalid')
        ->and($started['backfill'])->toMatchArray(['status' => 'queued', 'total' => 4, 'started_by' => 'mcp:' . AFINA_MCP_MANAGER, 'reason' => 'ERP went live'])
        ->and($second['error'])->toBe('afina.conflict')
        ->and($status['backfill']['status'])->toBe('queued')
        ->and($status['statuses'])->toBe([1 => 4])
        ->and($cancel['backfill'])->toMatchArray(['status' => 'cancelled', 'cancelled_by' => 'mcp:' . AFINA_MCP_MANAGER])
        ->and($viewerDry['error'])->toBe('forbidden')
        ->and($viewerStatus['backfill']['status'])->toBe('cancelled')
        ->and(afinaK32Events())->toBe([]);
});

it('refuses a start on an eMCP that cannot gate destructive tools, but still counts', function () {
    afinaK32History(2);
    $this->app->make(OrderScanner::class)->scan();
    Compat::$missing = ['DestructiveSite'];

    expect(afinaMcpCall(Tools\ScommerceBackfillTool::class, ['reason' => 'x', 'confirm' => true])['data']['error'])->toBe('refused')
        ->and(afinaMcpCall(Tools\ScommerceBackfillTool::class, ['dry_run' => true])['data']['orders'])->toBe(2)
        ->and(DB::table('afina_jobs')->count())->toBe(0);
});

it('leaves the backfill tools out and refuses the calls without the order adapter', function () {
    $app = afinaManagerBoot();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    expect((new ToolProvider())->tools())->not->toContain(Tools\ScommerceBackfillTool::class)
        ->and((new Tools\ScommerceBackfillStatusTool())->shouldRegister())->toBeFalse()
        ->and(afinaMcpCall(Tools\ScommerceBackfillStatusTool::class)['data']['error'])->toBe('refused')
        ->and((string) afinaManagerGet(['tab' => 'scommerce'])->getContent())->toContain('The sCommerce order adapter is not active on this site.');
});

it('passes every start through the write gate of its channel', function () {
    afinaK32History(2);
    $this->app->make(OrderScanner::class)->scan();
    $gate = new class implements WriteGate {
        public array $calls = [];

        public function check(bool $destructive): void
        {
            $this->calls[] = $destructive;

            throw AdminFailure::refused('gated');
        }
    };
    $operations = new Operations($this->app, Access::current(Access::MANAGER), $gate);

    expect(fn () => $operations->scommerceBackfill(['reason' => 'x', 'confirm' => true]))->toThrow(AdminFailure::class, 'gated')
        ->and(fn () => $operations->scommerceBackfillCancel(['reason' => 'x']))->toThrow(AdminFailure::class, 'gated')
        ->and($operations->scommerceBackfill(['dry_run' => true])['orders'])->toBe(2)
        ->and($gate->calls)->toBe([true, false])
        ->and(DB::table('afina_jobs')->count())->toBe(0);
});

it('shows the manager the count and the consumers, starts after confirmation and shows progress with a cancel button', function () {
    afinaK32History(3);
    afinaK32Orders([4 => ['2026-02-01 00:00:00', 2, '2026-02-01 00:00:00']]);
    $this->app->make(OrderScanner::class)->scan();

    $page = (string) afinaManagerGet(['tab' => 'scommerce'])->getContent();
    $preview = (string) afinaManagerGet(['tab' => 'scommerce', 'preview' => '1', 'status' => '1'])->getContent();
    $refused = afinaManagerPost('backfillStart', ['status' => '1', 'reason' => 'ERP went live', 'return' => 'preview=1&status=1']);
    $started = afinaManagerPost('backfillStart', ['status' => '1', 'reason' => 'ERP went live', 'confirm' => '1', 'return' => 'preview=1&status=1']);
    $location = (string) $started->headers->get('Location');
    $running = (string) afinaManagerGet(['tab' => 'scommerce', 'preview' => '1', 'status' => '1', 'notice' => 'backfill_started'])->getContent();

    expect($page)->toContain('Existing orders')->toContain('Load existing orders…')->toContain('name="preview"')
        ->not->toContain('scommerce/backfill"')
        ->and($page)->toContain('<span class="af-badge">1: 3</span>')->toContain('<span class="af-badge">2: 1</span>')
        ->and($preview)->toContain('3 existing orders match that aFina has not sent yet (up to order 4).')
        ->toContain('Sent to:')->toContain('adolibarr.erp')->not->toContain('audit.log')
        ->toContain('scommerce/backfill"')->toContain('name="status" value="1"')->toContain('Send 3 existing orders')
        ->toContain('name="_token" value="' . AFINA_MANAGER_TOKEN . '"')
        ->and($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('Tick the confirmation')
        ->and($started->getStatusCode())->toBe(303)
        ->and($location)->toContain('tab=scommerce')->toContain('notice=backfill_started')
        ->and($running)->toContain('Loading existing orders has started.')->toContain('Current backfill')->toContain('Queued')
        ->toContain('0 of 3 orders (0%)')->toContain('manager:' . AFINA_MCP_MANAGER)->toContain('ERP went live')
        ->toContain('scommerce/backfill/cancel')->not->toContain('Send 3 existing orders')->not->toContain('Load existing orders…')
        ->and(afinaK32Backfill()->status()['started_by'])->toBe('manager:' . AFINA_MCP_MANAGER);

    $cancel = afinaManagerPost('backfillCancel', ['reason' => 'later']);
    $after = (string) afinaManagerGet(['tab' => 'scommerce', 'notice' => 'backfill_cancelled'])->getContent();

    expect($cancel->getStatusCode())->toBe(303)
        ->and($after)->toContain('Cancel requested')->toContain('Last backfill')->toContain('Cancelled')->toContain('Load existing orders…')
        ->and(afinaK32Events())->toBe([]);
});

it('shows a viewer the state only, and refuses their start and cancel with nothing queued', function () {
    afinaK32History(2);
    $this->app->make(OrderScanner::class)->scan();
    afinaMcpAs(7, [Permissions::VIEW]);

    $page = (string) afinaManagerGet(['tab' => 'scommerce', 'preview' => '1'])->getContent();
    $start = afinaManagerPost('backfillStart', ['reason' => 'x', 'confirm' => '1']);

    expect($page)->toContain('Existing orders')->toContain('Read only')->not->toContain('method="post"')->not->toContain('Load existing orders…')
        ->and($start->getStatusCode())->toBe(403)
        ->and(DB::table('afina_jobs')->count())->toBe(0);
});

it('has an English string for every backfill status the page shows', function () {
    $lang = require afinaPath('lang/en/global.php');

    foreach ([...OrderBackfill::ACTIVE, OrderBackfill::DONE, OrderBackfill::CANCELLED, OrderBackfill::FAILED] as $status) {
        expect($lang)->toHaveKey('ui_backfill_status_' . $status);
    }
});

it('logs the class and order id of an order it could not ingest, keeps the last error class in the run state, and carries on', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5');
    $publisher = new class ($this->app->make(EventPublisher::class)) implements EventPublisher {
        public function __construct(private EventPublisher $inner)
        {
        }

        public function publish(\Elcreator\aFina\Events\IntegrationEvent $event): \Elcreator\aFina\Events\PublishResult
        {
            if ($event->source_entity_id === '2') {
                throw new \RuntimeException('secret payload body');
            }

            return $this->inner->publish($event);
        }
    };
    $logger = new class extends \Psr\Log\AbstractLogger {
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = $context;
        }
    };
    $run = new OrderBackfill($this->app->make(\Elcreator\aFina\SCommerce\SCommerceAdapter::class), new \Elcreator\aFina\SCommerce\OrderIngest($publisher),
        $this->app->make(OrderScanner::class), $this->app->make(\Elcreator\aFina\Checkpoints\CheckpointRepository::class),
        $this->app->make(TaskQueue::class), $this->app->make(SubscriptionRegistry::class), null, $logger);

    afinaQa18Drain($run);

    // Once in the run, once in the automatic retry at its end.
    expect($logger->records)->toBe(array_fill(0, 2, ['order' => '2', 'exception' => \RuntimeException::class]))
        ->and(afinaK32Backfill()->status())->toMatchArray(['done' => 3, 'published' => 2, 'errors' => 1, 'last_error' => \RuntimeException::class]);
});

/** A backfill whose publisher throws for the order ids in $flaky->fail (id => attempts left, null for always), logs what it sends and calls $flaky->hook(id) first, when set. */
function afinaQa18Backfill(object $flaky): OrderBackfill
{
    $app = Container::getInstance();
    $publisher = new class ($app->make(EventPublisher::class), $flaky) implements EventPublisher {
        public function __construct(private EventPublisher $inner, private object $flaky)
        {
        }

        public function publish(\Elcreator\aFina\Events\IntegrationEvent $event): \Elcreator\aFina\Events\PublishResult
        {
            $id = (int) $event->source_entity_id;
            $this->flaky->seen[] = $id;

            if (isset($this->flaky->hook)) {
                ($this->flaky->hook)($id);
            }

            if (array_key_exists($id, $this->flaky->fail)) {
                if ($this->flaky->fail[$id] !== null && --$this->flaky->fail[$id] < 0) {
                    unset($this->flaky->fail[$id]);

                    return $this->inner->publish($event);
                }

                throw new \RuntimeException('down');
            }

            return $this->inner->publish($event);
        }
    };
    $run = new OrderBackfill($app->make(\Elcreator\aFina\SCommerce\SCommerceAdapter::class), new \Elcreator\aFina\SCommerce\OrderIngest($publisher),
        $app->make(OrderScanner::class), $app->make(\Elcreator\aFina\Checkpoints\CheckpointRepository::class),
        $app->make(TaskQueue::class), $app->make(SubscriptionRegistry::class));
    $app->instance(OrderBackfill::class, $run);

    return $run;
}

/** Steps until the run is over, retry phase included. */
function afinaQa18Drain(OrderBackfill $run, int $limit = 10): bool
{
    do {
        $over = $run->step($limit);
    } while (!$over);

    return $over;
}

it('records the failed order with its error class while the run goes on, and the automatic retry at the end sends a transient failure', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => 1], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');

    expect($run->step(2))->toBeFalse()
        ->and($run->status())->toMatchArray(['status' => 'running', 'errors' => 1, 'failed' => [2 => \RuntimeException::class], 'failed_overflow' => 0]);

    // The scan is over; the retry of the failed order is a step of its own.
    expect($run->step(2))->toBeFalse()
        ->and($run->status())->toMatchArray(['status' => 'running', 'failed' => [2 => \RuntimeException::class]]);

    expect($run->step(2))->toBeTrue()
        ->and($run->status())->toMatchArray(['status' => 'done', 'done' => 3, 'published' => 3, 'errors' => 0, 'failed' => [], 'percent' => 100])
        ->and($flaky->seen)->toBe([1, 2, 3, 2]);
});

it('keeps a permanent failure recorded and ends as completed with errors', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');

    expect(afinaQa18Drain($run))->toBeTrue()
        ->and($run->status())->toMatchArray(['status' => 'completed_with_errors', 'active' => false, 'done' => 3, 'published' => 2, 'errors' => 1,
            'failed' => [2 => \RuntimeException::class], 'last_error' => \RuntimeException::class])
        // Once in the run, once in the automatic retry: never more.
        ->and($flaky->seen)->toBe([1, 2, 3, 2]);
});

it('bounds the recorded failed ids and counts the rest', function () {
    afinaK32History(1003);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => array_fill_keys(range(1, 1003), null), 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');

    do {
        $over = $run->step(200);
    } while (!$over);

    $state = $run->status();

    expect($state['status'])->toBe('completed_with_errors')
        ->and($state['failed'])->toHaveCount(OrderBackfill::MAX_FAILED)
        ->and($state['failed_overflow'])->toBe(3)
        ->and($state['errors'])->toBe(1003);
});

it('sends again only the recorded failed orders, and repeating it sends nothing twice', function () {
    afinaK32History(4);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null, 3 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);

    expect(fn () => $run->retryFailed('cli'))->toThrow(OrderBackfillException::class, 'no failed orders');

    $run->start(new OrderBackfillFilter(), 'manager:5');
    afinaQa18Drain($run);
    $flaky->fail = [];
    $flaky->seen = [];

    $queued = $run->retryFailed('cli', 'ERP is back');
    afinaQa18Drain($run);

    expect($queued)->toMatchArray(['status' => 'queued', 'total' => 2, 'started_by' => 'cli', 'reason' => 'ERP is back', 'retry_of_failed' => true, 'filter' => ['from' => null, 'to' => null, 'statuses' => [], 'ids' => [2, 3]]])
        ->and($run->status())->toMatchArray(['status' => 'done', 'published' => 2, 'errors' => 0, 'failed' => []])
        ->and($flaky->seen)->toBe([2, 3])
        ->and(fn () => $run->retryFailed('cli'))->toThrow(OrderBackfillException::class, 'no failed orders')
        ->and(collect(afinaK32Events())->where('type', 'OrderCreated')->pluck('id')->sort()->values()->all())->toBe(['1', '2', '3', '4']);
});

it('keeps the unprocessed failed orders recorded when a retry is cancelled or its job fails mid-way', function () {
    afinaK32History(4);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null, 3 => null, 4 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    afinaQa18Drain($run);
    $flaky->fail = [];

    $queued = $run->retryFailed('cli');
    expect($queued['failed'])->toHaveCount(3);

    // One order handled, two not reached yet.
    $run->step(1);
    expect($run->status()['failed'])->toBe([3 => \RuntimeException::class, 4 => \RuntimeException::class]);

    $run->cancel('cli');
    $run->step(1);
    expect($run->status())->toMatchArray(['status' => 'cancelled', 'failed' => [3 => \RuntimeException::class, 4 => \RuntimeException::class]]);

    // The retry button still offers them; a job failure mid-way keeps them as well.
    $run->retryFailed('cli');
    $run->step(1);
    $run->finish('failed', 'worker died');

    expect($run->status()['failed'])->toBe([4 => \RuntimeException::class])
        ->and($run->retryFailed('cli')['failed'])->toBe([4 => \RuntimeException::class]);
});

it('does not count an order another path published during the automatic retry', function () {
    afinaK32History(2);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => 1], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    $run->step(10);
    expect($run->status()['failed'])->toHaveKey(2);

    // Another path publishes the order between the retry's known() check and its ingest.
    $armed = true;
    $db = \Illuminate\Support\Facades\DB::connection();
    $db->listen(function ($query) use (&$armed, $db) {
        if ($armed && str_contains($query->sql, 's_orders') && str_contains($query->sql, 'in (')) {
            $armed = false;
            $row = (array) $db->table('s_orders')->where('id', 2)->first();
            (new \Elcreator\aFina\SCommerce\OrderIngest($this->app->make(EventPublisher::class)))->ingest($row, true);
        }
    });
    afinaQa18Drain($run);

    expect($run->status())->toMatchArray(['status' => 'done', 'published' => 1, 'failed' => []]);
});

it('refuses a retry of failed orders while a run is active', function () {
    afinaK32History(2);
    $this->app->make(OrderScanner::class)->scan();
    $run = afinaQa18Backfill((object) ['fail' => [1 => null], 'seen' => []]);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    $run->step(1);

    expect($run->status()['failed'])->toBe([1 => \RuntimeException::class])
        ->and(fn () => $run->retryFailed('cli'))->toThrow(OrderBackfillException::class, 'already');
});

it('retries the failed orders from the CLI, the MCP tool and the manager page behind the same gate as a start', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    afinaQa18Drain($run);
    $flaky->fail = [];

    $shown = afinaRunCommand(new BackfillCommand(), ['--show' => true], $run);
    $page = (string) afinaManagerGet(['tab' => 'scommerce'])->getContent();
    $unconfirmed = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['retry_failed' => true, 'reason' => 'ERP is back'])['data'];
    $noReason = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['retry_failed' => true, 'confirm' => true])['data'];
    $refusedPage = afinaManagerPost('backfillRetryFailed', ['reason' => 'ERP is back']);

    expect($shown[1])->toContain('completed_with_errors')->toContain('failed orders: 2 (RuntimeException)')->toContain('--retry-failed')
        ->and($page)->toContain('Done, some orders failed')->toContain('Send 1 failed orders again')->toContain('scommerce/backfill/retry-failed')
        ->and($unconfirmed['error'])->toBe('invalid')
        ->and($noReason['error'])->toBe('invalid')
        ->and($refusedPage->getStatusCode())->toBe(422)
        ->and($run->status()['status'])->toBe('completed_with_errors');

    $started = afinaManagerPost('backfillRetryFailed', ['reason' => 'ERP is back', 'confirm' => '1']);

    expect($started->getStatusCode())->toBe(303)
        ->and((string) $started->headers->get('Location'))->toContain('notice=backfill_retry_started')
        ->and($run->status())->toMatchArray(['status' => 'queued', 'total' => 1, 'retry_of_failed' => true]);
});

it('retries through the MCP tool and the CLI when failures remain recorded', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    afinaQa18Drain($run);
    $flaky->fail = [];

    $tool = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['retry_failed' => true, 'reason' => 'ERP is back', 'confirm' => true])['data'];
    afinaQa18Drain($run);
    $cli = afinaRunCommand(new BackfillCommand(), ['--retry-failed' => true, '--force' => true], $run);

    expect($tool['backfill'])->toMatchArray(['status' => 'queued', 'total' => 1, 'retry_of_failed' => true, 'started_by' => 'mcp:' . AFINA_MCP_MANAGER])
        ->and($cli[0])->toBe(1)
        ->and($cli[1])->toContain('no failed orders');
});

it('keeps the unlisted failures outstanding when the recorded ones are retried', function () {
    afinaK32History(1003);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => array_fill_keys(range(1, 1003), null), 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');

    do {
        $over = $run->step(200);
    } while (!$over);

    $flaky->fail = [];
    $queued = $run->retryFailed('cli');

    do {
        $over = $run->step(200);
    } while (!$over);

    expect($queued['failed_overflow'])->toBe(3)
        ->and($run->status())->toMatchArray(['status' => 'completed_with_errors', 'published' => 1000, 'errors' => 0, 'failed' => [], 'failed_overflow' => 3])
        ->and(fn () => $run->retryFailed('cli'))->toThrow(OrderBackfillException::class, 'full backfill');
});

it('previews a retry of the failed orders on a dry run and queues nothing', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    afinaQa18Drain($run);
    $flaky->fail = [];
    $flaky->seen = [];

    $dry = afinaMcpCall(Tools\ScommerceBackfillTool::class, ['retry_failed' => true, 'dry_run' => true, 'reason' => 'x', 'confirm' => true])['data'];

    expect($dry)->toMatchArray(['dry_run' => true, 'retry_failed' => true, 'orders' => 1, 'ids' => [2]])
        ->and($run->status()['status'])->toBe('completed_with_errors')
        ->and($flaky->seen)->toBe([]);
});

it('previews the failed-order retry on a CLI dry run and queues nothing, even with --force', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    afinaQa18Drain($run);
    $flaky->fail = [];
    $flaky->seen = [];

    $cli = afinaRunCommand(new BackfillCommand(), ['--retry-failed' => true, '--dry-run' => true, '--force' => true], $run);

    expect($cli[0])->toBe(0)
        ->and($cli[1])->toContain('1 failed orders would be sent again')->toContain('nothing queued')
        ->and($run->status()['status'])->toBe('completed_with_errors')
        ->and($flaky->seen)->toBe([]);
});

it('retries the failed orders in checkpointed batches, and the progress survives a step boundary', function () {
    afinaK32History(4);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [1 => 1, 2 => 1, 3 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');

    expect($run->step(10))->toBeFalse()
        ->and($flaky->seen)->toBe([1, 2, 3, 4]);

    // One order per step: the first is sent and saved before the others are touched.
    expect($run->step(1))->toBeFalse()
        ->and($flaky->seen)->toBe([1, 2, 3, 4, 1])
        ->and($run->status())->toMatchArray(['status' => 'running', 'published' => 2, 'errors' => 2, 'failed' => [2 => \RuntimeException::class, 3 => \RuntimeException::class]]);

    expect($run->step(1))->toBeFalse()
        ->and($run->step(1))->toBeTrue()
        ->and($flaky->seen)->toBe([1, 2, 3, 4, 1, 2, 3])
        ->and($run->status())->toMatchArray(['status' => 'completed_with_errors', 'published' => 3, 'errors' => 1, 'failed' => [3 => \RuntimeException::class]]);
});

it('stops the automatic retry when the run is cancelled during it, sending nothing more', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [1 => null, 2 => null, 3 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    $run->step(10);
    $run->step(1);
    $seen = $flaky->seen;
    $run->cancel('manager:6');

    expect($run->step(1))->toBeTrue()
        ->and($flaky->seen)->toBe($seen)
        ->and($run->status()['status'])->toBeIn(['cancelling', 'cancelled'])
        ->and($run->step(1))->toBeTrue()
        ->and($flaky->seen)->toBe($seen);
});

it('does not start the automatic retry when the run was cancelled during its last batch', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    $flaky->hook = static function (int $id) use ($run) {
        if ($id === 3) {
            $run->cancel('manager:6');
        }
    };

    expect($run->step(10))->toBeTrue()
        ->and($flaky->seen)->toBe([1, 2, 3])
        ->and($run->status()['status'])->toBeIn(['cancelling', 'cancelled']);
});

it('no longer counts as errors a failed order that was deleted before the automatic retry', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    $flaky = (object) ['fail' => [2 => null], 'seen' => []];
    $run = afinaQa18Backfill($flaky);
    $run->start(new OrderBackfillFilter(), 'manager:5');
    $flaky->hook = static function (int $id) {
        if ($id === 3) {
            \AfinaTests\Fake\FakeOrder::query()->whereKey(2)->forceDelete();
        }
    };

    afinaQa18Drain($run);

    expect($run->status())->toMatchArray(['status' => 'done', 'published' => 2, 'errors' => 0, 'failed' => []]);
});

it('has English strings for the completed-with-errors status and the retry button', function () {
    $lang = require afinaPath('lang/en/global.php');

    expect($lang)->toHaveKeys(['ui_backfill_status_' . OrderBackfill::DONE_WITH_ERRORS, 'ui_backfill_failed_orders', 'ui_backfill_failed_more', 'ui_backfill_retry_failed', 'notice_backfill_retry_started']);
});

it('builds the backfill even when the site logger binding throws on resolution', function () {
    $app = afinaBoot();
    $app->instance('events', new Dispatcher($app));
    $app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    $app->singleton(JobHandlerRegistry::class);
    $app->bind(\Psr\Log\LoggerInterface::class, static fn () => throw new \RuntimeException('no logger'));
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);

    expect($app->make(OrderBackfill::class))->toBeInstanceOf(OrderBackfill::class);
});

it('keeps ingesting and counts the error when the logger throws on the warning', function () {
    afinaK32History(3);
    $this->app->make(OrderScanner::class)->scan();
    afinaK32Backfill()->start(new OrderBackfillFilter(), 'manager:5');
    $publisher = new class ($this->app->make(EventPublisher::class)) implements EventPublisher {
        public function __construct(private EventPublisher $inner)
        {
        }

        public function publish(\Elcreator\aFina\Events\IntegrationEvent $event): \Elcreator\aFina\Events\PublishResult
        {
            if ($event->source_entity_id === '2') {
                throw new \RuntimeException('boom');
            }

            return $this->inner->publish($event);
        }
    };
    $logger = new class extends \Psr\Log\AbstractLogger {
        public function log($level, string|\Stringable $message, array $context = []): void
        {
            throw new \RuntimeException('logger down');
        }
    };
    $run = new OrderBackfill($this->app->make(\Elcreator\aFina\SCommerce\SCommerceAdapter::class), new \Elcreator\aFina\SCommerce\OrderIngest($publisher),
        $this->app->make(OrderScanner::class), $this->app->make(\Elcreator\aFina\Checkpoints\CheckpointRepository::class),
        $this->app->make(TaskQueue::class), $this->app->make(SubscriptionRegistry::class), null, $logger);

    afinaQa18Drain($run);

    expect(afinaK32Backfill()->status())->toMatchArray(['done' => 3, 'published' => 2, 'errors' => 1, 'last_error' => \RuntimeException::class]);
});
