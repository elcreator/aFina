<?php

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\TaxSplit;
use Elcreator\aFina\Guidance\WorkedExample;

/** @return list<int> net, tax and gross in minor units */
function afinaSplit(TaxSplit $s): array
{
    return [$s->net->amount_minor, $s->tax->amount_minor, $s->gross->amount_minor];
}

it('splits an amount at the currency\'s smallest unit', function (string $amount, string $currency, string $rate, array $inclusive, array $exclusive) {
    $money = Money::fromDecimalString($amount, $currency);

    expect(afinaSplit(TaxSplit::inclusive($money, $rate)))->toBe($inclusive)
        ->and(afinaSplit(TaxSplit::exclusive($money, $rate)))->toBe($exclusive);
})->with([
    '120 EUR at 20 %' => ['120', 'EUR', '20', [10000, 2000, 12000], [12000, 2400, 14400]],
    'rounding bites' => ['100', 'EUR', '19', [8403, 1597, 10000], [10000, 1900, 11900]],
    'a half goes up' => ['0.50', 'EUR', '5', [48, 2, 50], [50, 3, 53]],
    'a half goes away from zero' => ['-0.50', 'EUR', '5', [-48, -2, -50], [-50, -3, -53]],
    'no decimals' => ['1000', 'JPY', '10', [909, 91, 1000], [1000, 100, 1100]],
    'three decimals' => ['10.000', 'KWD', '7.5', [9302, 698, 10000], [10000, 750, 10750]],
    'a zero rate' => ['120', 'EUR', '0', [12000, 0, 12000], [12000, 0, 12000]],
    'the largest amount' => ['90071992547409.91', 'EUR', '0', [9007199254740991, 0, 9007199254740991], [9007199254740991, 0, 9007199254740991]],
]);

it('rounds as the checkout does', function () {
    foreach (['5', '8.5', '19', '20', '23'] as $rate) {
        for ($minor = 1; $minor <= 3000; $minor += 7) {
            // sCommerce's VatDisplay::net(), then its amounts as OrderMapper reads them.
            $net = (int) round(round($minor / 100 / (1 + (float) $rate / 100), 2) * 100);

            $difference = TaxSplit::inclusive(new Money($minor, 'EUR'), $rate)->net->amount_minor - $net;

            // Since PHP 8.4 round() takes some halves, stored a little below, down: 4.77 at 20 % is 3.97 there.
            if ($difference !== 0 && (PHP_VERSION_ID < 80400 || $difference !== 1)) {
                throw new RuntimeException("{$minor} at {$rate} %");
            }
        }
    }

    expect(true)->toBeTrue();
});

it('refuses a rate that is no percentage', function (string $rate) {
    TaxSplit::inclusive(new Money(100, 'EUR'), $rate);
})->with(['', '-1', '101', '100.0001', '20%', '1.23456', "20\n"])->throws(GuidanceException::class);

it('computes every kind of example from its own numbers', function () {
    $pricing = WorkedExample::from('pricing')->lines();
    $refund = WorkedExample::from(['type' => 'refund', 'amount' => '100', 'refund' => '33.33', 'rate' => '19'])->lines();
    $accounts = WorkedExample::from(['type' => 'payment_accounts', 'currency' => 'KWD'])->lines();

    expect($pricing['pricing_inclusive'])->toBe(['net' => '100.00 EUR', 'tax' => '20.00 EUR', 'gross' => '120.00 EUR'])
        ->and($pricing['pricing_exclusive'])->toBe(['net' => '120.00 EUR', 'tax' => '24.00 EUR', 'gross' => '144.00 EUR'])
        // The parts add up to the sale: 1597 - 532 = 1065 tax left.
        ->and($refund['refund_part'])->toBe(['net' => '28.01 EUR', 'tax' => '5.32 EUR', 'gross' => '33.33 EUR'])
        ->and($refund['refund_left'])->toBe(['net' => '56.02 EUR', 'tax' => '10.65 EUR', 'gross' => '66.67 EUR'])
        ->and($accounts['accounts_clearing'])->toBe(['amount' => '120.000 KWD', 'fee' => '3.000 KWD', 'payout' => '117.000 KWD', 'zero' => '0.000 KWD'])
        ->and(WorkedExample::from(['type' => 'pricing', 'currency' => 'JPY'])->lines()['pricing_rounding'])->toBe(['unit' => '1 JPY']);
});

it('has an English sentence for every line and places every amount in it', function () {
    $lang = require afinaPath('lang/en/guidance.php');

    foreach (WorkedExample::TYPES as $type) {
        foreach (WorkedExample::from($type)->lines() as $key => $amounts) {
            preg_match_all('/:([a-z]+)\b/', $lang[$key] ?? '', $m);
            expect($lang)->toHaveKey($key)->and(array_diff($m[1], array_keys($amounts)))->toBe([]);
        }
    }
});

it('refuses an example that does not add up', function (mixed $data) {
    WorkedExample::from($data);
})->with([
    'unknown kind' => ['loan'],
    'unknown argument' => [['type' => 'pricing', 'tax' => '20']],
    'a float' => [['type' => 'pricing', 'amount' => 120.5]],
    'too many decimals' => [['type' => 'pricing', 'amount' => '1.5', 'currency' => 'JPY']],
    'unknown currency' => [['type' => 'pricing', 'currency' => 'XXX']],
    'nothing' => [['type' => 'pricing', 'amount' => '0']],
    'more back than paid' => [['type' => 'refund', 'amount' => '20']],
    'a fee above the payment' => [['type' => 'payment_accounts', 'amount' => '2']],
])->throws(GuidanceException::class);
