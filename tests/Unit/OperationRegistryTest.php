<?php

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\LocalAuthorization;
use Elcreator\aFina\Operations\OperationDescriptor;
use Elcreator\aFina\Operations\OperationHandlerInterface;
use Elcreator\aFina\Operations\OperationHandlers;
use Elcreator\aFina\Operations\OperationRegistry;
use Elcreator\aFina\Operations\OperationSourceInterface;

final class AfinaOpsConnector implements ConnectorInterface
{
    public function capabilities(ConnectionInterface $connection): array
    {
        return [];
    }

    public function health(ConnectionInterface $connection): array
    {
        return [];
    }
}

function afinaOpsManifest(string $id, array $operations): ConnectorManifest
{
    return new ConnectorManifest($id, 'aFina::global.module_name', 'elcreator/test', '1.0.0', 'erp', ['orders'], [], [], $operations, ['live'], AfinaOpsConnector::class);
}

beforeEach(function () {
    $this->app = afinaBoot();
    $this->connectors = new ConnectorRegistry();
    $this->connectors->register(afinaOpsManifest('dolibarr', [
        'export_order' => ['class' => 'normal_write', 'scopes' => ['erp.order.create']],
        'read_customer' => ['class' => OperationClass::READ, 'scopes' => ['erp.customer.read', 'erp.customer.read']],
        'sync_stock' => ['class' => 'normal_write', 'scopes' => ['erp.stock.read', 'erp.stock.write']],
    ]));
    $this->registry = new OperationRegistry($this->connectors);
});

it('lists manifest operations with class, scope and connector', function () {
    $rows = array_map(static fn (OperationDescriptor $d) => [$d->connector, $d->operation, $d->class, $d->scope], $this->registry->all());

    expect($rows)->toBe([
        ['dolibarr', 'export_order', 'NORMAL_WRITE', 'erp.order.create'],
        ['dolibarr', 'read_customer', 'READ', 'erp.customer.read'],
        ['dolibarr', 'sync_stock', 'NORMAL_WRITE', 'erp.stock.read'],
        ['dolibarr', 'sync_stock', 'NORMAL_WRITE', 'erp.stock.write'],
    ])
        ->and($this->registry->find('dolibarr', 'sync_stock'))->toHaveCount(2)
        ->and($this->registry->all()[0]->operationClass())->toBe(OperationClass::NORMAL_WRITE)
        ->and($this->registry->all()[0]->toArray())->toBe(['operation' => 'export_order', 'class' => 'NORMAL_WRITE', 'scope' => 'erp.order.create', 'schema_version' => 1]);
});

it('picks up connectors registered after it was built', function () {
    $this->connectors->register(afinaOpsManifest('zoho', [
        'create_invoice' => ['class' => 'normal_write', 'scopes' => ['accounting.invoice.create']],
    ]));

    expect(array_map(static fn ($d) => $d->connector, $this->registry->all()))->toContain('zoho');
});

it('adds package operations and refuses duplicates', function () {
    $this->registry->register(new OperationDescriptor('relay_refund', 'financial_write', 'payments.refund', 1, ''));

    expect($this->registry->all()[0]->operation)->toBe('relay_refund')
        ->and($this->registry->all()[0]->class)->toBe('FINANCIAL_WRITE')
        ->and((new OperationDescriptor('x', 'NORMAL_WRITE', 'erp.order.create'))->operationClass())->toBe(OperationClass::NORMAL_WRITE)
        ->and(fn () => $this->registry->register(new OperationDescriptor('relay_refund', 'FINANCIAL_WRITE', 'payments.refund')))
        ->toThrow(InvalidArgumentException::class, 'already registered')
        ->and(fn () => new OperationDescriptor('x', 'harmless', 'erp.order.read'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new OperationDescriptor('x', 'read', ''))->toThrow(InvalidArgumentException::class);
});

it('carries the declared money kind from a manifest and a registration', function () {
    $this->connectors->register(afinaOpsManifest('stripe', [
        'give_back' => ['class' => 'financial_write', 'money' => 'refund', 'scopes' => ['payments.refund']],
    ]));
    $this->registry->register(new OperationDescriptor('settle', 'FINANCIAL_WRITE', 'payments.settle', 1, '', 'capture'));

    $found = $this->registry->find('stripe', 'give_back')[0];

    expect($found->money)->toBe('refund')
        ->and($found->toArray())->toMatchArray(['money' => 'refund'])
        ->and($this->registry->find('', 'settle')[0]->money)->toBe('capture')
        ->and($this->registry->find('dolibarr', 'export_order')[0]->toArray())->not->toHaveKey('money')
        ->and(fn () => new OperationDescriptor('x', 'FINANCIAL_WRITE', 'payments.payout', 1, '', 'payout'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new OperationDescriptor('x', 'NORMAL_WRITE', 'erp.order.create', 1, '', 'refund'))->toThrow(InvalidArgumentException::class);
});

it('keeps local checkout scopes out of what hello announces', function () {
    $this->registry->register(new OperationDescriptor('start_checkout', 'financial_write', 'payments.initiate'));
    $this->registry->register(new OperationDescriptor('authorize', 'financial_write', 'payments.authorize'));

    $announced = array_map(static fn ($d) => $d->scope, $this->registry->operations());

    expect($this->registry->all())->toHaveCount(6)
        ->and($announced)->not->toContain('payments.initiate')
        ->and($announced)->not->toContain('payments.authorize')
        ->and($announced)->toHaveCount(4);
});

it('is the container operation source', function () {
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(OperationSourceInterface::class))->toBe($this->app->make(OperationRegistry::class));
});

final class AfinaOpsHandler implements OperationHandlerInterface
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function handle(OperationDescriptor $descriptor, array $arguments, LocalAuthorization $authorization): array
    {
        return ['ran' => $descriptor->operation];
    }
}

it('keeps one runner per operation, built on first use', function () {
    (new aFinaServiceProvider($this->app))->register();
    $handlers = $this->app->make(OperationHandlers::class);
    $handlers->register('dolibarr', 'sync_customer', AfinaOpsHandler::class);
    AfinaOpsHandler::$built = 0;

    expect($handlers->has('dolibarr', 'sync_customer'))->toBeTrue()
        ->and($handlers->has('', 'sync_customer'))->toBeFalse()
        ->and(AfinaOpsHandler::$built)->toBe(0)
        ->and($handlers->get('dolibarr', 'sync_customer'))->toBe($handlers->get('dolibarr', 'sync_customer'))
        ->and(AfinaOpsHandler::$built)->toBe(1)
        ->and($handlers->get('dolibarr', 'other'))->toBeNull()
        ->and($this->app->make(OperationHandlers::class))->toBe($handlers)
        ->and(fn () => $handlers->register('dolibarr', 'sync_customer', new AfinaOpsHandler()))->toThrow(InvalidArgumentException::class);
});
