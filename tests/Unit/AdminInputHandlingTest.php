<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\ConnectionAdmin;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Delivery\DeliveryException;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Manager\Tabs;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingException;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\SCommerce\OrderBackfillFilter;
use Illuminate\Support\Facades\DB;

/** QA07: admin operations read their input strictly and classify failures by a typed reason, not by message text. */

beforeEach(function () {
    $this->app = afinaMcpBoot();
    $this->connection = afinaMcpConnection();
    $this->app->make(SubscriptionRegistry::class)->subscribe('adolibarr.erp', ['OrderCreated'], $this->connection->id());
    $this->ops = afinaMcpOps();
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaQa07Dead(string $consumer, string $order, string $error): void
{
    afinaMcpDelivery(afinaMcpEvent($order), $consumer, ['status' => DeliveryStatus::DEAD, 'completed_at' => Carbon::now(), 'last_error' => $error]);
}

function afinaQa07Save(array $extra = []): array
{
    return afinaMcpOps()->mappingSave($extra + ['connection' => afinaMcpConnectionId(), 'domain' => 'product_sku', 'key' => 'sku_1', 'value' => '17', 'reason' => 'x']);
}

function afinaMcpConnectionId(): string
{
    return DB::table('afina_connections')->value('id');
}

it('counts dead deliveries of a mapping key without LIKE wildcards matching other keys', function () {
    afinaQa07Dead('adolibarr.erp', '901', 'Permanent: [product_sku:skuX1]');
    afinaQa07Dead('adolibarr.erp', '902', 'Permanent: [product_sku:50%]');
    afinaQa07Dead('adolibarr.erp', '903', 'Permanent: [product_sku:sku_1]');

    expect(afinaQa07Save()['still_dead'])->toBe(1)
        ->and(afinaQa07Save(['key' => '5%', 'expected_revision' => null])['still_dead'])->toBe(0);
});

it('rejects a malformed expected_revision on save and delete instead of reading it as 0', function (string $value) {
    afinaQa07Save();

    foreach (['mappingSave' => ['value' => '18'], 'mappingDelete' => ['confirm' => true]] as $method => $extra) {
        try {
            $this->ops->$method(['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'sku_1', 'reason' => 'x', 'expected_revision' => $value] + $extra);
            $this->fail("{$method} accepted {$value}");
        } catch (AdminFailure $e) {
            expect($e->error)->toBe('invalid')->and($e->extra['errors'])->toHaveKey('expected_revision');
        }
    }
})->with(['abc', '1.5', '-1', '1e2']);

it('rejects an unknown lane filter of the delivery list', function () {
    expect(fn () => $this->ops->deliveries(['lane' => 'bogus']))->toThrow(AdminFailure::class, 'live or history')
        ->and($this->ops->deliveries(['lane' => 'history'])['deliveries'])->toBeArray();
});

it('types mapping failures by reason, not by message text', function () {
    $repository = $this->app->make(MappingRepository::class);
    $repository->put(new MappingChange('tax', 'vat20', '7', $this->connection->id(), 'live'));

    try {
        $repository->put(new MappingChange('tax', 'vat20', '8', $this->connection->id(), 'live', expectedRevision: 9));
    } catch (MappingException $e) {
        expect($e->reason)->toBe(MappingException::REVISION);
    }

    try {
        $repository->delete($this->connection->id(), 'live', 'tax', 'none', 1, 'u', 'r');
    } catch (MappingException $e) {
        expect($e->reason)->toBe(MappingException::MISSING);
    }

    $stale = fn () => $this->ops->mappingSave(['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'vat20', 'value' => '8', 'reason' => 'x', 'expected_revision' => 9]);
    $gone = fn () => $this->ops->mappingDelete(['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'none', 'reason' => 'x', 'expected_revision' => 1, 'confirm' => true]);

    expect($stale)->toThrow(AdminFailure::class)->and($gone)->toThrow(AdminFailure::class);

    try {
        $gone();
    } catch (AdminFailure $e) {
        expect($e->error)->toBe('not_found');
    }

    try {
        $stale();
    } catch (AdminFailure $e) {
        expect($e->error)->toBe('afina.conflict');
    }
});

it('types delivery action failures by reason', function () {
    $id = afinaMcpDelivery(afinaMcpEvent('910'), 'adolibarr.erp', ['status' => DeliveryStatus::SUCCEEDED, 'completed_at' => Carbon::now()]);
    $ops = $this->app->make(\Elcreator\aFina\Delivery\DeliveryOperations::class);

    foreach ([[$id, DeliveryException::STATE], [(string) \Illuminate\Support\Str::uuid(), DeliveryException::MISSING]] as [$target, $reason]) {
        try {
            $ops->retryNow($target, 'u', 'r');
            $this->fail('no exception');
        } catch (DeliveryException $e) {
            expect($e->reason)->toBe($reason);
        }
    }
});

it('names the field of an invalid backfill filter', function (array $input, string $field) {
    try {
        OrderBackfillFilter::fromInput($input);
        $this->fail('accepted');
    } catch (\InvalidArgumentException $e) {
        expect($e)->toBeInstanceOf(\Elcreator\aFina\SCommerce\InvalidOrderBackfillFilter::class)->and($e->field)->toBe($field);
    }
})->with([
    [['from' => 'x'], 'from'], [['to' => 'x'], 'to'], [['from' => '2026-02-02', 'to' => '2026-01-01'], 'from'],
    [['status' => 'a'], 'status'], [['ids' => 'a'], 'ids'], [['ids' => range(1, 1001)], 'ids'],
]);

it('reports a backfill filter failure against the filter field', function () {
    $this->app->instance(\Elcreator\aFina\SCommerce\OrderBackfill::class, (new ReflectionClass(\Elcreator\aFina\SCommerce\OrderBackfill::class))->newInstanceWithoutConstructor());

    expect(fn () => $this->ops->scommerceBackfill(['dry_run' => true, 'ids' => 'a']))->toThrow(AdminFailure::class);

    try {
        $this->ops->scommerceBackfill(['dry_run' => true, 'ids' => 'a']);
    } catch (AdminFailure $e) {
        expect($e->extra['errors'])->toHaveKey('ids');
    }
});

it('has no unused error code wrapper and one page size', function () {
    expect(method_exists(Operations::class, 'errorCode'))->toBeFalse()
        ->and(defined(Tabs::class . '::PAGE_SIZE'))->toBeFalse();
});

it('lists the consumers of the deliveries tab without the per-consumer action queries', function () {
    DB::enableQueryLog();
    $ids = (new Tabs($this->ops))->deliveries([])['consumers'];
    $actions = array_filter(DB::getQueryLog(), static fn (array $q) => str_contains($q['query'], 'afina_delivery_actions'));
    DB::disableQueryLog();

    expect($ids)->toBe(array_column($this->ops->consumers([])['consumers'], 'consumer'))->and($ids)->toContain('adolibarr.erp')
        ->and($actions)->toBeEmpty();
});

it('reads the revision of connection input by one shared rule', function () {
    $admin = new ReflectionMethod(ConnectionAdmin::class, 'revision');

    expect(class_exists(\Elcreator\aFina\Admin\Input::class))->toBeTrue()
        ->and(\Elcreator\aFina\Admin\Input::revision(['r' => '3'], 'r'))->toBe(3)
        ->and(\Elcreator\aFina\Admin\Input::revision(['r' => ''], 'r'))->toBeNull()
        ->and($admin->isPrivate())->toBeTrue();
});
