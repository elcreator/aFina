<?php

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\InvalidManifestException;

final class AfinaFakeConnector implements ConnectorInterface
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

function afinaConnectorManifest(array $override = []): ConnectorManifest
{
    $args = $override + [
        'id' => 'dolibarr',
        'labelKey' => 'aFina::global.connector_dolibarr',
        'package' => 'elcreator/adolibarr',
        'version' => '1.0.0',
        'type' => 'erp',
        'domains' => ['orders', 'invoices'],
        'publicSettings' => [['key' => 'url', 'type' => 'string', 'label' => 'k', 'required' => true]],
        'secretSettings' => [['key' => 'api_key', 'type' => 'string', 'label' => 'k', 'required' => true]],
        'operations' => ['export_order' => ['class' => 'normal_write', 'scopes' => ['erp.order.create']]],
        'environments' => ['live', 'sandbox'],
        'connectorClass' => AfinaFakeConnector::class,
    ];

    return new ConnectorManifest(...$args);
}

it('registers, gets and lists manifests', function () {
    $registry = new ConnectorRegistry();
    $registry->register(afinaConnectorManifest());
    $registry->register(afinaConnectorManifest(['id' => 'zoho', 'type' => 'accounting']));

    expect($registry->get('zoho')->type)->toBe('accounting')
        ->and($registry->has('dolibarr'))->toBeTrue()
        ->and($registry->all())->toHaveCount(2)
        ->and($registry->get('dolibarr')->secretKeys())->toBe(['api_key']);
});

it('rejects a duplicate id and an unknown connector', function () {
    $registry = new ConnectorRegistry();
    $registry->register(afinaConnectorManifest());

    expect(fn () => $registry->register(afinaConnectorManifest()))->toThrow(InvalidManifestException::class, 'already registered')
        ->and(fn () => $registry->get('nope'))->toThrow(InvalidManifestException::class, 'not registered');
});

it('rejects invalid manifests', function (array $override) {
    expect(fn () => afinaConnectorManifest($override))->toThrow(InvalidManifestException::class);
})->with([
    'bad id' => [['id' => 'Bad Id']],
    'empty label' => [['labelKey' => ' ']],
    'schema version' => [['schemaVersion' => 99]],
    'no environments' => [['environments' => []]],
    'unknown class' => [['connectorClass' => 'Missing\\Connector']],
    'class without interface' => [['connectorClass' => stdClass::class]],
    'duplicate key across public and secret' => [['secretSettings' => [['key' => 'url', 'type' => 'string']]]],
    'unknown field type' => [['publicSettings' => [['key' => 'url', 'type' => 'eval']]]],
    'operation without scopes' => [['operations' => ['x' => ['class' => 'read']]]],
    'operation with empty scopes' => [['operations' => ['x' => ['class' => 'read', 'scopes' => []]]]],
    'operation with a PHP class instead of an operation class' => [['operations' => ['x' => ['class' => stdClass::class, 'scopes' => ['erp.order.read']]]]],
    'money operation with an unknown kind' => [['operations' => ['x' => ['class' => 'financial_write', 'money' => 'payout', 'scopes' => ['payments.payout']]]]],
    'money kind on a non-financial operation' => [['operations' => ['x' => ['class' => 'normal_write', 'money' => 'refund', 'scopes' => ['erp.order.create']]]]],
]);

it('accepts a money operation that declares its kind', function () {
    $manifest = afinaConnectorManifest(['operations' => ['give_back' => ['class' => 'financial_write', 'money' => 'refund', 'scopes' => ['payments.refund']]]]);

    expect($manifest->operations['give_back']['money'])->toBe('refund');
});
