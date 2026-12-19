<?php

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Fx\FxException;

function afinaRate(string $base, string $quote, string $rate, int $per = 1): ExchangeRate
{
    return new ExchangeRate($base, $quote, $rate, 'ECB', '2027-01-15', per: $per);
}

function afinaFxReason(Closure $call): ?string
{
    try {
        $call();
    } catch (FxException $e) {
        return $e->reason;
    }

    return null;
}

it('converts exactly in both directions of one quotation', function (string $base, string $quote, string $rate, int $per, int $amount, string $from, int $expected) {
    $money = afinaRate($base, $quote, $rate, $per)->convert(new Money($amount, $from));

    expect($money->amount_minor)->toBe($expected)->and($money->currency)->toBe($from === $base ? $quote : $base);
})->with([
    'direct quote' => ['USD', 'EUR', '0.9', 1, 10000, 'USD', 9000],
    'inverse quote, divided and not multiplied' => ['EUR', 'USD', '1.1111111111', 1, 10000, 'USD', 9000],
    'JPY has no minor unit' => ['EUR', 'JPY', '160.50', 1, 10000, 'EUR', 16050],
    'JPY back to EUR' => ['EUR', 'JPY', '160.50', 1, 16050, 'JPY', 10000],
    'a quote per 100 JPY' => ['JPY', 'CZK', '15.23', 100, 10000, 'JPY', 152300],
    'KWD has three decimals' => ['KWD', 'EUR', '2.95', 1, 1234, 'KWD', 364],
    'EUR to KWD' => ['KWD', 'EUR', '2.95', 1, 295, 'EUR', 1000],
    'half a minor unit away from zero' => ['USD', 'EUR', '0.5', 1, 1, 'USD', 1],
    'the same for a negative amount' => ['USD', 'EUR', '0.5', 1, -1, 'USD', -1],
    'just under a half' => ['USD', 'EUR', '0.499999999999999999', 1, 1, 'USD', 0],
    'beyond 64 bits inside the product' => ['USD', 'EUR', '0.123456789012345678', 1, 9000000000000000, 'USD', 1111111101111111],
]);

it('refuses a rate that says nothing', function (array $args) {
    new ExchangeRate(...$args);
})->throws(InvalidArgumentException::class)->with([
    'zero' => [['USD', 'EUR', '0.000', 'ECB', '2027-01-15']],
    'negative' => [['USD', 'EUR', '-0.9', 'ECB', '2027-01-15']],
    'exponent form' => [['USD', 'EUR', '9e-1', 'ECB', '2027-01-15']],
    'one currency' => [['EUR', 'EUR', '1', 'ECB', '2027-01-15']],
    'unknown currency' => [['USD', 'XYZ', '1', 'ECB', '2027-01-15']],
    'no source' => [['USD', 'EUR', '0.9', '', '2027-01-15']],
    'no real date' => [['USD', 'EUR', '0.9', 'ECB', '2027-02-30']],
    'per zero' => [['USD', 'EUR', '0.9', 'ECB', '2027-01-15', null, 0]],
]);

it('refuses a currency outside the pair and a result out of range', function () {
    expect(afinaFxReason(fn () => afinaRate('USD', 'EUR', '0.9')->convert(new Money(1, 'CZK'))))->toBe(FxException::CURRENCY)
        ->and(afinaFxReason(fn () => afinaRate('USD', 'EUR', '999999999999')->convert(new Money(9000000000000000, 'USD'))))->toBe(FxException::CURRENCY);
});

it('compares rates by value, whatever the notation', function () {
    expect(afinaRate('USD', 'EUR', '0.90')->sameRate(afinaRate('USD', 'EUR', '0.9')))->toBeTrue()
        ->and(afinaRate('EUR', 'USD', '1.25')->sameRate(afinaRate('USD', 'EUR', '0.8')))->toBeTrue()
        ->and(afinaRate('JPY', 'CZK', '15.23', 100)->sameRate(afinaRate('JPY', 'CZK', '0.1523')))->toBeTrue()
        ->and(afinaRate('USD', 'EUR', '0.9')->sameRate(afinaRate('EUR', 'USD', '0.9')))->toBeFalse()
        ->and(afinaRate('USD', 'EUR', '0.9')->sameRate(afinaRate('USD', 'CZK', '0.9')))->toBeFalse();
});

it('reads and writes the rate of document totals without a change', function () {
    $stored = ['rate' => '25.210', 'source' => 'CNB', 'date' => '2027-01-14', 'method' => 'day_before_supply'];
    $totals = new DocumentTotals(new Money(10000, 'EUR'), vatInTaxCurrency: new Money(52941, 'CZK'), exchangeRate: $stored);
    $rate = ExchangeRate::ofDocument($totals);

    expect($rate->text())->toBe('1 EUR = 25.210 CZK')
        ->and($rate->forDocument('EUR'))->toBe($stored)
        ->and(ExchangeRate::fromArray($rate->toArray()))->toEqual($rate)
        ->and(ExchangeRate::ofDocument(new DocumentTotals(new Money(1, 'EUR'))))->toBeNull();
});

it('does not guess the tax currency of an older document', function () {
    $totals = new DocumentTotals(new Money(10000, 'EUR'), exchangeRate: ['rate' => '25.21', 'source' => 'CNB', 'date' => '2027-01-14']);

    expect(afinaFxReason(fn () => ExchangeRate::ofDocument($totals)))->toBe(FxException::CURRENCY)
        ->and(ExchangeRate::ofDocument($totals, 'CZK')->quote)->toBe('CZK');
});

it('turns another quotation into the document form only when that is exact', function () {
    expect(afinaRate('JPY', 'CZK', '15.23', 100)->forDocument('JPY')['rate'])->toBe('0.1523')
        ->and(afinaRate('EUR', 'USD', '1.25')->forDocument('USD')['rate'])->toBe('0.8')
        ->and(afinaRate('EUR', 'USD', '0.05')->forDocument('USD')['rate'])->toBe('20')
        ->and(afinaRate('EUR', 'USD', '0.00000000001')->forDocument('USD')['rate'])->toBe('100000000000')
        ->and(afinaFxReason(fn () => afinaRate('EUR', 'USD', '1.1')->forDocument('USD')))->toBe(FxException::INEXACT)
        ->and(afinaFxReason(fn () => afinaRate('EUR', 'USD', '0.000000000001')->forDocument('USD')))->toBe(FxException::INEXACT);
});

it('keeps the content hash of documents recorded before this contract', function () {
    $change = new DocumentChange('efaktura', 'live', LegalDocument::INVOICE, 'X1', totals: new DocumentTotals(new Money(10000, 'USD'),
        exchangeRate: ['rate' => '0.9', 'source' => 'efaktura_invoice', 'date' => '2027-01-14']));

    expect($change->contentHash())->toBe('sha256:a207a56ce194fbebea6de699600967ff924e0a73eaf607c404e2c1855f197d38');
});
