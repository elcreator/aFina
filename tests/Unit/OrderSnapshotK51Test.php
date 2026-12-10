<?php

require_once __DIR__ . '/../manager.php';

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Commerce\ShippingMethod;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\SCommerce\OrderMapper;

/**
 * K51: line gtin, order discountNet, shippingMethod and the order source registry; the stored fingerprints
 * of orders without these fields stay matchable.
 */

/** OrderSnapshot::fingerprint() of afinaK51Row() as 0.1.12 computed it, before K51. */
const AFINA_PRE_K51_FINGERPRINT = 'sha256:933464686ea1f46c3d94074a2742427df81d4169d70a2966116fb7bf1293d253';

function afinaK51Row(array $line = [], array $delivery = ['method' => 'courier', 'cost' => 3.9], array $totals = []): array
{
    return [
        'id' => 51, 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e51', 'user_id' => 9,
        'user_info' => json_encode(['id' => 9, 'first_name' => 'Jana', 'last_name' => 'Novakova', 'email' => 'jana@example.com']),
        'delivery_info' => json_encode($delivery),
        'products' => json_encode([array_replace(['line_key' => '7:0', 'product_id' => 7, 'option_id' => 0, 'sku' => 'A-1', 'product_sku' => 'A-1',
            'title' => 'Chair', 'quantity' => 2, 'priceAsFloat' => 10.5, 'sumAsFloat' => 21.0], $line)]),
        'totals' => json_encode($totals), 'payment_info' => json_encode([]),
        'meta' => json_encode(['integration' => ['environment' => 'live']]),
        'cost' => '24.90000', 'currency' => 'czk', 'payment_status' => 0, 'status' => 1,
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', 'deleted_at' => null,
    ];
}

function afinaK51Snapshot(array ...$args): OrderSnapshot
{
    return (new OrderMapper())->snapshot(afinaK51Row(...$args));
}

it('reads the gtin of a line, digits only, and nothing else', function () {
    $gtin = fn (mixed $value) => afinaK51Snapshot(['gtin' => $value])->lines[0]->gtin;

    expect($gtin('8 590-1234 56789'))->toBe('8590123456789')
        ->and(afinaK51Snapshot(['ean' => '4006381333931'])->lines[0]->gtin)->toBe('4006381333931')
        ->and(afinaK51Snapshot(['gtin' => '', 'ean' => '4006381333931'])->lines[0]->gtin)->toBe('4006381333931')
        ->and(afinaK51Snapshot(['gtin' => 'n/a', 'ean' => '4006381333931'])->lines[0]->gtin)->toBe('4006381333931')
        ->and($gtin('ABC-1'))->toBeNull()
        ->and($gtin(''))->toBeNull()
        ->and($gtin(null))->toBeNull()
        ->and(afinaK51Snapshot()->lines[0]->gtin)->toBeNull()
        ->and(afinaK51Snapshot(['gtin' => '4006381333931'])->lines[0]->toArray()['gtin'])->toBe('4006381333931');
});

it('reads the order discount net and the shipping method', function () {
    $snapshot = afinaK51Snapshot([], ['method' => 'courier', 'method_name' => 'Courier', 'tax_code' => 'S21'], ['discount_gross' => 12.1, 'discount_net' => 10]);
    $bare = afinaK51Snapshot([], []);

    expect($snapshot->totals->discountNet)->toEqual(new Money(1000, 'CZK'))
        ->and($snapshot->totals->toArray()['discount_net'])->toBe($snapshot->totals->discountNet->toArray())
        ->and($snapshot->shippingMethod)->toEqual(new ShippingMethod('courier', 'Courier', 'S21'))
        ->and($snapshot->toArray()['shipping_method'])->toBe(['code' => 'courier', 'name' => 'Courier', 'tax_code' => 'S21'])
        ->and($snapshot->shipping['method'])->toBe('courier')
        ->and($bare->shippingMethod)->toBeNull()
        ->and($bare->toArray()['shipping_method'])->toBeNull()
        ->and(afinaK51Snapshot()->shippingMethod)->toEqual(new ShippingMethod('courier'))
        ->and($snapshot->withRevision(3)->shippingMethod)->toBe($snapshot->shippingMethod);
});

it('keeps the fingerprints stored before K51 matchable for an order without the new fields', function () {
    $snapshot = afinaK51Snapshot([], []);
    $data = $snapshot->toArray();
    unset($data['revision'], $data['updated_at'], $data['shipping_method']);
    $data['lines'] = array_map(static fn (array $line) => array_diff_key($line, ['gtin' => 1]), $data['lines']);

    expect($snapshot->fingerprint())->not->toBe(Jcs::hash($data))
        ->and($snapshot->priorFingerprints())->toContain(Jcs::hash($data))
        ->and(in_array(AFINA_PRE_K51_FINGERPRINT, $snapshot->priorFingerprints(), true))->toBeTrue();
});

it('offers no pre-K51 fingerprint for an order that carries a new field', function (array $line, array $delivery, array $totals) {
    expect(afinaK51Snapshot($line, $delivery, $totals)->priorFingerprints())->toBe([]);
})->with([
    'gtin' => [['gtin' => '4006381333931'], [], []],
    'shipping method' => [[], ['method' => 'courier'], []],
    'discount net' => [[], [], ['discount_net' => 5]],
]);

it('gives an old consumer the old shape plus the new optional keys', function () {
    $line = new OrderLine('k', 1, 0, 's', 's', 'n', '1', new Money(100, 'EUR'), new Money(100, 'EUR'), true, true);

    expect($line->gtin)->toBeNull()
        ->and((new OrderTotals())->discountNet)->toBeNull()
        ->and((new ShippingMethod('x'))->name)->toBeNull();
});

it('registers the order sources, trimmed and once', function () {
    $sources = new OrderSources();
    $sources->register('scommerce');
    $sources->register(' ');
    $sources->register('scommerce');

    expect($sources->names())->toBe(['scommerce'])->and($sources->has('scommerce'))->toBeTrue()->and($sources->has('demo'))->toBeFalse()
        ->and((new OrderSources())->names())->toBe([]);
});

it('refuses a mapping for an unknown order source and accepts a known one or an empty registry', function () {
    $app = afinaManagerBoot();
    $connection = afinaMcpConnection();
    $save = fn (string $source) => afinaManagerPost('mappingSave', ['connection' => $connection->id(), 'domain' => 'product_sku', 'key' => 'K-' . ($source ?: 'none'),
        'value' => 'x', 'source' => $source, 'reason' => 'owner'])->getStatusCode();

    expect($save('demo-shp'))->toBe(303);

    $app->singleton(OrderSources::class);
    $app->make(OrderSources::class)->register('scommerce');

    expect($save('demo-shp'))->toBe(422)->and($save('scommerce'))->toBe(303)->and($save(''))->toBe(303);
});

/** The fingerprint 0.1.12 stored for the same content: no K51 keys, and null totals when only the new key was set. */
function afinaPreK51Fingerprint(OrderSnapshot $snapshot): string
{
    $data = $snapshot->toArray();
    unset($data['revision'], $data['updated_at'], $data['shipping_method']);
    $data['lines'] = array_map(static fn (array $line) => array_diff_key($line, ['gtin' => 1]), $data['lines']);

    if (is_array($data['totals'])) {
        unset($data['totals']['discount_net']);
        $data['totals'] = array_filter($data['totals'], static fn ($v) => $v !== null) === [] ? null : $data['totals'];
    }

    return Jcs::hash($data);
}

it('matches the pre-K51 fingerprint of every old snapshot shape, so no unchanged order is republished', function (array $payment, array $line, array $delivery, array $totals) {
    $row = array_replace(afinaK51Row($line, $delivery, $totals), ['payment_info' => json_encode($payment)]);
    $snapshot = (new OrderMapper())->snapshot($row);
    $prior = $snapshot->priorFingerprints();

    $hasNew = $line !== [] || $delivery !== [] || isset($totals['discount_net']);

    // An order that carries a new field is published once after the upgrade: no prior fingerprint.
    if ($hasNew) {
        expect($prior)->toBe([]);

        return;
    }

    expect($prior)->toContain(afinaPreK51Fingerprint($snapshot))
        ->and($prior)->not->toContain($snapshot->fingerprint());

    // An order with a payment method matches nothing older than the version before K51: they lack the method.
    if ($snapshot->paymentMethod !== null) {
        expect($prior)->toBe([afinaPreK51Fingerprint($snapshot)]);
    }
})->with(function () {
    foreach (['without method' => [], 'with method' => ['method' => 'bank_invoice']] as $m => $payment) {
        foreach (['no totals' => [], 'other totals' => ['discount_gross' => 12.1, 'grand_total' => 24.9], 'only discount_net' => ['discount_net' => 5],
            'discount_net and others' => ['discount_net' => 5, 'discount_gross' => 6]] as $t => $totals) {
            foreach (['no new fields' => [[], []], 'gtin' => [['gtin' => '4006381333931'], []], 'shipping' => [[], ['method' => 'courier']],
                'gtin and shipping' => [['gtin' => '4006381333931'], ['method' => 'courier']]] as $f => [$line, $delivery]) {
                yield "$m / $t / $f" => [$payment, $line, $delivery, $totals];
            }
        }
    }
});
