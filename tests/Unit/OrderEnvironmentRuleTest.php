<?php

require_once __DIR__ . '/../Support/FakeModels.php';

use AfinaTests\Fake\FakeOrder;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;

/** QA06: the order mapper and the checkout payments read one environment rule, the one sCommerce uses. */
dataset('afina_environment_contexts', [
    'no meta' => [null, 'live'],
    'no integration' => [['other' => 1], 'live'],
    'live' => [['integration' => ['environment' => 'live']], 'live'],
    'test' => [['integration' => ['environment' => 'test']], 'test'],
    'empty context' => [['integration' => []], 'test'],
    'context without environment' => [['integration' => ['actorId' => 4]], 'test'],
    'unknown value' => [['integration' => ['environment' => 'staging']], 'test'],
]);

it('gives the same environment on the mapper and the payment path', function (?array $meta, string $expected) {
    $row = ['meta' => $meta === null ? null : json_encode($meta)];
    $order = (new FakeOrder())->setRawAttributes($row);

    expect(OrderMapper::environmentOf($row))->toBe($expected)
        ->and(CheckoutPayments::context($order)[0])->toBe($expected);
})->with('afina_environment_contexts');

it('has no refusal code for a live order without a connection, which availability() rules out', function () {
    expect(defined(CheckoutPayments::class . '::NO_CONNECTION'))->toBeFalse();
});
