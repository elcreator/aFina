<?php

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;

it('serializes canonically and round-trips', function () {
    $m = new Money(50000, 'CZK');

    expect(Jcs::encode($m->toArray()))->toBe('{"amount_minor":50000,"currency":"CZK"}')
        ->and(Money::fromArray($m->toArray()))->toEqual($m);
});

it('does exact integer arithmetic', function () {
    $a = new Money(1050, 'EUR');

    expect($a->add(new Money(-50, 'EUR'))->amount_minor)->toBe(1000)
        ->and($a->subtract(new Money(1050, 'EUR'))->amount_minor)->toBe(0)
        ->and($a->multiply(3)->amount_minor)->toBe(3150)
        ->and($a->negate()->amount_minor)->toBe(-1050)
        ->and($a->compare(new Money(1, 'EUR')))->toBe(1);
});

it('fails on overflow', function (Closure $op) {
    $op();
})->throws(MoneyException::class)->with([
    'construct above range' => [fn () => new Money(Jcs::MAX_SAFE_INT + 1, 'USD')],
    'add' => [fn () => (new Money(Jcs::MAX_SAFE_INT, 'USD'))->add(new Money(1, 'USD'))],
    'subtract' => [fn () => (new Money(-Jcs::MAX_SAFE_INT, 'USD'))->subtract(new Money(1, 'USD'))],
    'multiply in range of int64 but not safe' => [fn () => (new Money(Jcs::MAX_SAFE_INT, 'USD'))->multiply(2)],
    'multiply beyond int64' => [fn () => (new Money(4000000000, 'USD'))->multiply(PHP_INT_MAX)],
    'PHP_INT_MIN' => [fn () => new Money(PHP_INT_MIN, 'USD')],
]);

it('rejects bad currency, mismatch and malformed arrays', function (Closure $op) {
    $op();
})->throws(MoneyException::class)->with([
    'unknown currency' => [fn () => new Money(1, 'XXX')],
    'lowercase currency' => [fn () => new Money(1, 'usd')],
    'mismatch' => [fn () => (new Money(1, 'USD'))->add(new Money(1, 'EUR'))],
    'float amount' => [fn () => Money::fromArray(['amount_minor' => 1.0, 'currency' => 'USD'])],
    'string amount' => [fn () => Money::fromArray(['amount_minor' => '1', 'currency' => 'USD'])],
    'extra key' => [fn () => Money::fromArray(['amount_minor' => 1, 'currency' => 'USD', 'x' => 1])],
    'missing key' => [fn () => Money::fromArray(['amount_minor' => 1])],
]);

it('parses provider decimal strings exactly using the currency exponent', function () {
    expect(Money::fromDecimalString('12.34', 'USD')->amount_minor)->toBe(1234)
        ->and(Money::fromDecimalString('12', 'USD')->amount_minor)->toBe(1200)
        ->and(Money::fromDecimalString('-0.05', 'USD')->amount_minor)->toBe(-5)
        ->and(Money::fromDecimalString('12.500', 'USD')->amount_minor)->toBe(1250)
        ->and(Money::fromDecimalString('1.234', 'KWD')->amount_minor)->toBe(1234)
        ->and(Money::fromDecimalString('500', 'JPY')->amount_minor)->toBe(500)
        ->and(Money::fromDecimalString('0.00', 'USD')->amount_minor)->toBe(0)
        ->and(Money::fromDecimalString('0.1', 'USD')->amount_minor)->toBe(10);
});

it('rejects inexact or out-of-range decimal strings', function (string $text, string $currency) {
    Money::fromDecimalString($text, $currency);
})->throws(MoneyException::class)->with([
    ['1.234', 'USD'],
    ['1.5', 'JPY'],
    ['1e3', 'USD'],
    ['.5', 'USD'],
    ['', 'USD'],
    ['90071992547409.92', 'USD'],
    ['99999999999999999999', 'JPY'],
]);

it('renders decimal strings by exponent', function () {
    expect((new Money(5, 'USD'))->toDecimalString())->toBe('0.05')
        ->and((new Money(-1234, 'KWD'))->toDecimalString())->toBe('-1.234')
        ->and((new Money(500, 'JPY'))->toDecimalString())->toBe('500')
        ->and((new Money(0, 'EUR'))->toDecimalString())->toBe('0.00');
});
