<?php

require_once __DIR__ . '/../settlement.php';

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Settlement\ConversionNumber;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementRecord;
use Elcreator\aFina\Settlement\SettlementReviews;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaManagerBoot();
    [$this->source, $this->importer, $this->queries] = afinaSettlements();
    $this->rate = new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05');
    // Reads the month with one movement as it is reported at that hour.
    $this->read = function (array $with, int $hour, string $amount = '92'): SettlementRecord {
        $this->source->asOf = sprintf('2027-03-10T%02d:00:00.000Z', $hour);
        $this->source->add(afinaMovement('txn_1', 'charge', $amount, '2027-01-05', $with))->balance('2027-01', '0', $amount);
        afinaReadMonth($this->importer, '2027-01');

        return $this->queries->find(afinaSettleScope(), 'txn_1');
    };
    $this->open = fn (): array => DB::table('afina_settlement_reviews')->whereNull('closed_at')->pluck('code')->all();
});

it('keeps the hash of a movement without the number', function () {
    $bare = afinaMovement('txn_1', 'charge', '92', '2027-01-05');
    $rated = afinaMovement('txn_1', 'charge', '92', '2027-01-05', ['fee' => '3.00', 'original' => afinaSettleMoney('100', 'USD'),
        'rate' => new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05')]);

    expect(Jcs::hash($bare->content()))->toBe('sha256:28ee6463f7a1b04db235fb3584324e4a7630ea3576862a7b0e8c8f663a1f5d65')->and(Jcs::hash($rated->content()))->toBe('sha256:717ab539e4de79e61b0695c6ffe71a7fa63ba8ce5c5ae1fa22bfc5df9d855e42');
});

it('comes back from content() as it was given', function (?string $unit, array $with) {
    $entry = afinaMovement('txn_1', 'charge', '92', '2027-01-05', $with + ['conversionNumber' => new ConversionNumber('0.9200', $unit)]);
    $back = SettlementEntry::fromContent('txn_1', $entry->content());

    expect($back)->toEqual($entry)->and($back->conversionNumber->number)->toBe('0.9200')->and($entry->content()['conversion_number'])
        ->toBe(['number' => '0.9200'] + ($unit === null ? [] : ['unit' => $unit]));
})->with([
    'alone, unit unknown' => [null, []],
    'alone, minor units' => [ConversionNumber::MINOR_UNITS, []],
    'beside the original amount' => [null, fn () => ['original' => afinaSettleMoney('100', 'USD')]],
    'beside a rate' => [ConversionNumber::MAJOR_UNITS, fn () => ['rate' => new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05')]],
]);

it('refuses what is no decimal number above zero', function (string $number) {
    expect(fn () => new ConversionNumber($number))->toThrow(InvalidArgumentException::class);
})->with(['0', '0.000', '-0.92', '+0.92', '', ' 0.92', "0.92\n", '.92', '0.', '0,92', '9.2e-1', '1.2.3', 'abc']);

it('refuses an unknown unit', function () {
    expect(fn () => new ConversionNumber('0.92', 'USD'))->toThrow(InvalidArgumentException::class);
});

it('takes a rate told later as news and keeps the number', function () {
    ($this->read)(['conversionNumber' => new ConversionNumber('0.92', ConversionNumber::MINOR_UNITS)], 8);
    $record = ($this->read)(['original' => afinaSettleMoney('100', 'USD'), 'rate' => $this->rate, 'conversionNumber' => new ConversionNumber('0.92')], 9);

    expect($record->origin)->toBe(SettlementRecord::REPORTED)->and($record->revision)->toBe(2)->and($record->entry->rate->text())->toBe('1 USD = 0.92 EUR')
        ->and($record->entry->conversionNumber->toArray())->toBe(['number' => '0.92', 'unit' => 'minor_units'])->and(($this->open)())->toBe([]);

    // A reading that may not see the currency again takes nothing back.
    $again = ($this->read)(['conversionNumber' => new ConversionNumber('0.92')], 10);
    expect($again->revision)->toBe(2)->and($again->entry->rate)->not->toBeNull();
});

it('takes another number without a correction, and without the unit of the old one', function () {
    ($this->read)(['rate' => $this->rate, 'conversionNumber' => new ConversionNumber('0.92', ConversionNumber::MINOR_UNITS)], 8);
    $record = ($this->read)(['conversionNumber' => new ConversionNumber('0.921')], 9);

    expect($record->origin)->toBe(SettlementRecord::REPORTED)->and($record->entry->conversionNumber->toArray())->toBe(['number' => '0.921'])
        ->and($record->entry->rate)->not->toBeNull()->and(($this->open)())->toBe([]);
});

it('does not keep the number of an amount that was corrected', function () {
    ($this->read)(['conversionNumber' => new ConversionNumber('0.92')], 8);
    $record = ($this->read)([], 9, '93');

    expect($record->origin)->toBe(SettlementRecord::CORRECTED)->and($record->entry->conversionNumber)->toBeNull();
});

it('shows the number in a review apart from a rate', function () {
    (new Elcreator\aFina\aFinaServiceProvider($this->app))->register();
    $number = new ConversionNumber('0.92', ConversionNumber::MINOR_UNITS);
    $this->source->add(
        afinaMovement('txn_1', 'charge', '92', '2027-01-05', ['fee' => '', 'net' => afinaSettleMoney('90'), 'conversionNumber' => $number]),
        afinaMovement('txn_2', 'charge', '92', '2027-01-06', ['fee' => '', 'net' => afinaSettleMoney('90'), 'conversionNumber' => new ConversionNumber('0.92'), 'rate' => $this->rate]),
        afinaMovement('txn_3', 'charge', '92', '2027-01-07', ['fee' => '', 'net' => afinaSettleMoney('90'), 'conversionNumber' => new ConversionNumber('0.92'), 'original' => afinaSettleMoney('100', 'USD')]),
        afinaMovement('txn_4', 'charge', '92', '2027-01-08', ['fee' => '', 'net' => afinaSettleMoney('90')]),
        afinaMovement('txn_5', 'conversion', '92', '2027-01-09', ['conversionNumber' => new ConversionNumber('1.5')]),
        afinaMovement('txn_6', 'conversion', '92', '2027-01-10', ['transfer' => 'fx_1', 'conversionNumber' => new ConversionNumber('1.6')]),
    )->balance('2027-01', '0', '544');
    afinaReadMonth($this->importer, '2027-01');
    $items = $this->app->make(ReviewSources::class)->get(SettlementReviews::KEY)->open(1);
    $shown = array_filter($items[0]->toArray()['details'], static fn (string $key) => str_starts_with($key, 'conversion_number'), ARRAY_FILTER_USE_KEY);

    expect($items)->toHaveCount(1)->and(array_values($shown))->toBe([
        '0.92: number given by the provider, currency not named; it applies to minor units, such as cents; txn_1',
        '0.92: number given by the provider; the rate is 1 USD = 0.92 EUR; txn_2',
        '0.92: number given by the provider, not known as a rate; txn_3',
        '1.5: number given by the provider, currency not named; txn_5',
        '1.6: number given by the provider, currency not named; txn_6',
    ]);
});

it('names the movements of a review opened before they were named, without replacing it', function () {
    (new Elcreator\aFina\aFinaServiceProvider($this->app))->register();
    $read = fn (int $hour) => ($this->read)(['fee' => '', 'net' => afinaSettleMoney('90'), 'conversionNumber' => new ConversionNumber('0.92')], $hour);
    $read(8);
    $review = DB::table('afina_settlement_reviews')->whereNull('closed_at')->sole();
    $legacy = array_map(static fn (array $f): array => array_diff_key($f, ['movements' => true]), json_decode($review->findings, true));
    DB::table('afina_settlement_reviews')->where('id', $review->id)->update(['findings' => json_encode($legacy)]);

    $read(9);
    $details = $this->app->make(ReviewSources::class)->get(SettlementReviews::KEY)->find((string) $review->id)?->toArray()['details'];

    expect($details)->toHaveKey('conversion_number.1')->and(DB::table('afina_settlement_reviews')->pluck('id')->all())->toBe([$review->id]);
});
