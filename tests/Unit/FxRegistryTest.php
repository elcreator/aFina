<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Fx\FxEntry;
use Elcreator\aFina\Fx\FxException;
use Elcreator\aFina\Fx\FxFindings;
use Elcreator\aFina\Fx\FxQueries;
use Elcreator\aFina\Fx\FxRecord;
use Elcreator\aFina\Fx\FxRegistry;
use Elcreator\aFina\Fx\FxReviews;
use Elcreator\aFina\Review\ReviewException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2027-02-01 10:00:00');
    $this->fx = new FxRegistry();
    $this->queries = new FxQueries();
    $this->reviews = new FxReviews($this->fx, $this->queries);
});

afterEach(fn () => Carbon::setTestNow());

function afinaFxMoney(string $amount, string $currency = 'EUR'): Money
{
    return Money::fromDecimalString($amount, $currency);
}

function afinaFxRate(string $rate = '0.9', string $base = 'USD', string $quote = 'EUR', string $source = 'ECB'): ExchangeRate
{
    return new ExchangeRate($base, $quote, $rate, $source, '2027-01-15');
}

/** An invoice of USD 100 valued at EUR 90 unless told otherwise. */
function afinaFxInvoice(array $with = []): FxEntry
{
    return new FxEntry(...$with + ['provider' => 'zoho', 'environment' => 'live', 'purpose' => FxEntry::DOCUMENT, 'eventKey' => 'invoice:1',
        'original' => afinaFxMoney('100', 'USD'), 'currency' => 'EUR', 'value' => afinaFxMoney('90'), 'rate' => afinaFxRate()]);
}

/** A settlement of that invoice. */
function afinaFxSettlement(string $invoice, array $with = []): FxEntry
{
    return new FxEntry(...$with + ['provider' => 'stripe', 'environment' => 'live', 'purpose' => FxEntry::SETTLEMENT, 'eventKey' => 'txn:1',
        'original' => afinaFxMoney('100', 'USD'), 'currency' => 'EUR', 'value' => afinaFxMoney('92'), 'settles' => $invoice]);
}

function afinaFxReasonOf(Closure $call): ?string
{
    try {
        $call();
    } catch (FxException $e) {
        return $e->reason;
    }

    return null;
}

function afinaFxCodes(): array
{
    return DB::table('afina_fx_reviews')->whereNull('closed_at')->orderBy('id')->pluck('code')->all();
}

it('tells the EUR 2 gain of a USD 100 invoice apart from the fee', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, ['rate' => afinaFxRate('0.92'), 'fees' => [new PaymentFee(afinaFxMoney('3'))],
        'net' => afinaFxMoney('89'), 'differenceBy' => FxEntry::BY_CONNECTOR]));
    $difference = $this->queries->difference($settled->id);

    expect($settled->ready())->toBeTrue()
        ->and($difference->total->toDecimalString())->toBe('2.00')
        ->and($difference->exchange->toDecimalString())->toBe('2.00')
        ->and($difference->rounding->amount_minor)->toBe(0)
        ->and($difference->charged->toDecimalString())->toBe('3.00')
        ->and($difference->returned->amount_minor)->toBe(0)
        ->and($difference->postable()['exchange']->toDecimalString())->toBe('2.00')
        ->and(afinaFxCodes())->toBe([]);
});

it('gives an ERP that calculates the difference its inputs and nothing to post', function (?string $by) {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, ['difference' => afinaFxMoney('2'), 'differenceBy' => $by]));
    $difference = $this->queries->difference($settled->id);

    expect($difference->postable())->toBeNull()
        ->and($difference->reported->toDecimalString())->toBe('2.00')
        ->and($difference->inputs()['settled_value'])->toBe(['amount_minor' => 9000, 'currency' => 'EUR'])
        ->and($difference->inputs()['settled_rate']['rate'])->toBe('0.9')
        ->and($difference->inputs()['value'])->toBe(['amount_minor' => 9200, 'currency' => 'EUR']);
})->with(['the ERP posts' => [FxEntry::BY_ERP], 'nobody said who posts' => [null]]);

it('releases the whole carrying value over partial receipts, to the cent', function () {
    // EUR 100.00 over three thirds of USD 1.00: 33.33 + 33.34 + 33.33.
    $invoice = $this->fx->record(afinaFxInvoice(['original' => afinaFxMoney('0.03', 'USD'), 'value' => afinaFxMoney('100'), 'rate' => null]));
    $carrying = [];

    foreach ([1, 2, 3] as $n) {
        $part = $this->fx->record(afinaFxSettlement($invoice->id, ['eventKey' => "txn:{$n}", 'original' => afinaFxMoney('0.01', 'USD'), 'value' => afinaFxMoney('33.40')]));
        $carrying[] = $this->queries->difference($part->id)->carrying->amount_minor;
    }

    expect($carrying)->toBe([3333, 3334, 3333])->and(array_sum($carrying))->toBe(10000)
        ->and(array_map(fn ($r) => $r->eventKey, $this->queries->settling($invoice->id)))->toBe(['txn:1', 'txn:2', 'txn:3']);
});

it('turns the sign for money paid out', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $credit = $this->fx->record(afinaFxInvoice(['purpose' => FxEntry::CORRECTION, 'eventKey' => 'credit:1', 'original' => afinaFxMoney('40', 'USD'),
        'value' => null, 'rate' => null, 'corrects' => $invoice->id]));
    $refund = $this->fx->record(afinaFxSettlement($credit->id, ['purpose' => FxEntry::PAYMENT, 'direction' => FxEntry::OUT, 'original' => afinaFxMoney('40', 'USD'), 'value' => afinaFxMoney('37')]));

    expect($credit->rate->rate)->toBe('0.9')->and($credit->rateOrigin)->toBe(FxRecord::CORRECTED)->and($credit->valued()->toDecimalString())->toBe('36.00')
        ->and($this->queries->difference($refund->id)->total->toDecimalString())->toBe('-1.00');
});

it('counts money both ways', function (array $parts, array $expected, array $codes = [], bool $credit = false) {
    $target = $this->fx->record(afinaFxInvoice()); // USD 100 at EUR 90

    if ($credit) {
        $target = $this->fx->record(afinaFxInvoice(['purpose' => FxEntry::CORRECTION, 'eventKey' => 'credit:1', 'original' => afinaFxMoney('40', 'USD'),
            'value' => null, 'rate' => null, 'corrects' => $target->id])); // USD 40 at EUR 36
    }

    $ids = [];

    foreach ($parts as $n => [$direction, $usd, $eur]) {
        $ids[] = $this->fx->record(afinaFxSettlement($target->id, ['purpose' => FxEntry::PAYMENT, 'eventKey' => "pay:{$n}", 'direction' => $direction,
            'original' => afinaFxMoney($usd, 'USD'), 'value' => afinaFxMoney($eur)]))->id;
    }

    // [settled before, carrying value, total difference]
    $actual = array_map(function (string $id) {
        $difference = $this->queries->difference($id);

        return [$difference->inputs()['settled_before']['amount_minor'] / 100, $difference->carrying->amount_minor / 100, $difference->total->amount_minor / 100];
    }, $ids);

    expect($actual)->toEqual($expected)->and(array_map(fn ($id) => $this->queries->find($id)->reviewCode, $ids))->toBe(array_replace(array_fill(0, count($ids), null), $codes));
})->with([
    'payment' => [[['in', '100', '92']], [[0, 90, 2]]],
    'partial payments' => [[['in', '40', '37'], ['in', '60', '55']], [[0, 36, 1], [40, 54, 1]]],
    'full refund' => [[['in', '100', '92'], ['out', '100', '95']], [[0, 90, 2], [100, 90, -5]]],
    'partial refunds' => [[['in', '100', '92'], ['out', '30', '28'], ['out', '70', '66']], [[0, 90, 2], [100, 27, -1], [70, 63, -3]]],
    'payments around a partial refund' => [[['in', '50', '46'], ['out', '20', '19'], ['in', '70', '64']], [[0, 45, 1], [50, 18, -1], [30, 63, 1]]],
    'chargeback, then won' => [[['in', '100', '92'], ['out', '100', '93'], ['in', '100', '91']], [[0, 90, 2], [100, 90, -3], [0, 90, 1]]],
    'chargeback, won, then refunded' => [[['in', '100', '92'], ['out', '100', '92'], ['in', '100', '92'], ['out', '100', '92']],
        [[0, 90, 2], [100, 90, -2], [0, 90, 2], [100, 90, -2]]],
    'refund known before the payment' => [[['out', '100', '95'], ['in', '100', '92']], [[0, 90, -5], [-100, 90, 2]]],
    'partial refund known before the payment' => [[['out', '30', '28'], ['in', '100', '92']], [[0, 27, -1], [-30, 90, 2]]],
    'refund known before a payment in parts' => [[['out', '100', '92'], ['in', '50', '46'], ['in', '50', '46']], [[0, 90, -2], [-100, 45, 1], [-50, 45, 1]]],
    'refund known before the second part of the payment' => [[['in', '50', '46'], ['out', '100', '92'], ['in', '50', '46']], [[0, 45, 1], [50, 90, -2], [-50, 45, 1]]],
    'a payment counted twice, then paid back' => [[['in', '100', '92'], ['in', '100', '92'], ['out', '100', '92']],
        [[0, 90, 2], [100, 0, 92], [200, 0, -92]], [1 => FxFindings::OVERSETTLED, 2 => FxFindings::OVERSETTLED]],
    'too much refunded before the payment' => [[['out', '150', '138'], ['in', '100', '92']], [[0, 90, -48], [-150, 45, 47]], [FxFindings::OVERSETTLED, FxFindings::OVERSETTLED]],
    'refunded twice' => [[['in', '100', '92'], ['out', '100', '92'], ['out', '100', '92']], [[0, 90, 2], [100, 90, -2], [0, 90, -2]], [2 => FxFindings::OVERSETTLED]],
    'refunded twice, payment unknown' => [[['out', '100', '92'], ['out', '100', '92']], [[0, 90, -2], [-100, 0, -92]], [1 => FxFindings::OVERSETTLED]],
    'more refunded than paid' => [[['in', '50', '46'], ['out', '80', '74']], [[0, 45, 1], [50, 72, -2]], [1 => FxFindings::OVERSETTLED]],
    'credit note paid out' => [[['out', '40', '37']], [[0, 36, -1]], [], true],
    'credit note paid out in parts' => [[['out', '15', '14'], ['out', '25', '23']], [[0, 13.5, -0.5], [15, 22.5, -0.5]], [], true],
    'credit note, the bank returned the refund' => [[['out', '40', '37'], ['in', '40', '35'], ['out', '40', '36']], [[0, 36, -1], [40, 36, -1], [0, 36, 0]], [], true],
    'credit note paid out twice' => [[['out', '40', '37'], ['out', '40', '37']], [[0, 36, -1], [40, 0, -37]], [1 => FxFindings::OVERSETTLED], true],
]);

it('takes back over partial refunds what partial payments released, to the cent', function () {
    $invoice = $this->fx->record(afinaFxInvoice(['original' => afinaFxMoney('0.03', 'USD'), 'value' => afinaFxMoney('100'), 'rate' => null]));
    $carrying = [];

    foreach ([['in', 1], ['in', 1], ['in', 1], ['out', 2], ['out', 1]] as $n => [$direction, $cents]) {
        $part = $this->fx->record(afinaFxSettlement($invoice->id, ['eventKey' => "txn:{$n}", 'direction' => $direction, 'original' => new Money($cents, 'USD'), 'value' => new Money(3340 * $cents, 'EUR')]));
        $carrying[] = $this->queries->difference($part->id)->carrying->amount_minor;
    }

    expect($carrying)->toBe([3333, 3334, 3333, 6667, 3333])->and(afinaFxCodes())->toBe([]);
});

it('adds the fee of a chargeback to what left', function (string $direction, string $net, ?string $code) {
    $invoice = $this->fx->record(afinaFxInvoice());
    $this->fx->record(afinaFxSettlement($invoice->id));
    $back = $this->fx->record(afinaFxSettlement($invoice->id, ['eventKey' => 'dispute:1', 'direction' => FxEntry::OUT,
        'fees' => [new PaymentFee(afinaFxMoney('15'), direction: $direction)], 'net' => afinaFxMoney($net)]));

    expect($back->reviewCode)->toBe($code)->and($this->queries->difference($back->id)->total->toDecimalString())->toBe('-2.00');
})->with([
    'charged' => [PaymentFee::CHARGED, '107', null],
    'given back' => [PaymentFee::RETURNED, '77', null],
    'charged, but told as less' => [PaymentFee::CHARGED, '77', FxFindings::NET_VARIANCE],
]);

it('settles a refund by the payout that left the provider', function () {
    $refund = $this->fx->record(afinaFxInvoice(['purpose' => FxEntry::PAYMENT, 'eventKey' => 'refund:1', 'direction' => FxEntry::OUT]));
    $payout = fn (int $n) => $this->fx->record(afinaFxSettlement($refund->id, ['eventKey' => "txn:{$n}", 'direction' => FxEntry::OUT]));

    expect($payout(1)->ready())->toBeTrue()->and($payout(2)->reviewCode)->toBe(FxFindings::OVERSETTLED)
        ->and($this->queries->difference($this->queries->settling($refund->id)[1]->id)->inputs()['settled_before']['amount_minor'])->toBe(10000);
});

it('counts later parts again when an operator accepts the other direction', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $this->fx->record(afinaFxSettlement($invoice->id));
    $second = $this->fx->record(afinaFxSettlement($invoice->id, ['eventKey' => 'txn:2']));
    expect($second->reviewCode)->toBe(FxFindings::OVERSETTLED);

    $this->fx->record(afinaFxSettlement($invoice->id, ['direction' => FxEntry::OUT]));
    $change = array_values(array_filter($this->reviews->open(1), fn ($i) => $i->code === FxFindings::RATE_CHANGED))[0];
    $this->reviews->resolveWith($change->id, FxReviews::ACCEPT_CHANGE, 'manager:7', 'it was a refund');

    expect(afinaFxCodes())->toBe([])->and($this->queries->difference($second->id)->carrying->toDecimalString())->toBe('90.00');
});

it('works with JPY, KWD and an inverse quote', function () {
    $jpy = $this->fx->record(afinaFxInvoice(['eventKey' => 'jpy', 'original' => new Money(10000, 'JPY'), 'value' => null, 'rate' => afinaFxRate('160', 'EUR', 'JPY')]));
    $kwd = $this->fx->record(afinaFxInvoice(['eventKey' => 'kwd', 'original' => afinaFxMoney('10.005', 'KWD'), 'value' => afinaFxMoney('29.51'), 'rate' => afinaFxRate('2.95', 'KWD', 'EUR')]));

    expect($jpy->valued()->toDecimalString())->toBe('62.50')->and($jpy->computed())->toBeTrue()->and($jpy->ready())->toBeTrue()
        ->and($kwd->valued()->toDecimalString())->toBe('29.51')->and($kwd->computed())->toBeFalse()->and($kwd->ready())->toBeTrue();
});

it('settles an invoice paid in a third currency by the amount applied', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $paid = fn (?Money $applied) => afinaFxSettlement($invoice->id, ['purpose' => FxEntry::PAYMENT, 'original' => afinaFxMoney('92'), 'applied' => $applied]);

    expect(afinaFxReasonOf(fn () => $this->fx->record($paid(null))))->toBe(FxException::CURRENCY)
        ->and(DB::table('afina_fx_entries')->count())->toBe(1);

    $payment = $this->fx->record($paid(afinaFxMoney('100', 'USD')));

    expect($this->queries->difference($payment->id)->total->toDecimalString())->toBe('2.00')
        // A retry that leaves out what it said before still fits.
        ->and($this->fx->record(new FxEntry('stripe', 'live', FxEntry::PAYMENT, 'txn:1', afinaFxMoney('92'), 'EUR'))->settles)->toBe($invoice->id);
});

it('refuses a value that fits the inverse of its rate', function () {
    expect(afinaFxReasonOf(fn () => $this->fx->record(afinaFxInvoice(['rate' => afinaFxRate('0.9', 'EUR', 'USD')]))))->toBe(FxException::INVERTED)
        ->and(DB::table('afina_fx_entries')->count())->toBe(0);
});

it('refuses shapes that mix currencies or purposes', function (array $with) {
    afinaFxInvoice($with);
})->throws(InvalidArgumentException::class)->with([
    'value in another currency' => [['value' => Money::fromDecimalString('90', 'CZK')]],
    'rate of another pair' => [['rate' => new ExchangeRate('GBP', 'EUR', '1.1', 'ECB', '2027-01-15')]],
    'zero amount' => [['original' => Money::fromDecimalString('0', 'USD')]],
    'fees on a document' => [['fees' => []]],
    'correction of nothing' => [['purpose' => FxEntry::CORRECTION]],
    'a value for its own currency' => [['original' => Money::fromDecimalString('100', 'EUR'), 'rate' => null]],
]);

it('changes nothing on a retry', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $entry = afinaFxSettlement($invoice->id, ['fees' => [new PaymentFee(afinaFxMoney('1')), new PaymentFee(afinaFxMoney('2'), PaymentFee::PLATFORM)]]);
    $first = $this->fx->record($entry);
    $again = $this->fx->record(afinaFxSettlement($invoice->id, ['fees' => [new PaymentFee(afinaFxMoney('2'), PaymentFee::PLATFORM), new PaymentFee(afinaFxMoney('1'))]]));

    expect($again)->toEqual($first)->and($again->revision)->toBe(1)->and(DB::table('afina_fx_revisions')->count())->toBe(2);
});

it('asks for a missing rate and keeps the evidence when one is approved', function () {
    $entry = afinaFxInvoice(['value' => null, 'rate' => null, 'date' => '2027-01-15']);
    $missing = $this->fx->record($entry);

    expect($missing->valued())->toBeNull()->and($missing->ready())->toBeFalse()->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING]);

    $item = $this->reviews->open(1)[0];
    $inputs = ['base' => 'EUR', 'rate' => '1.25', 'date' => '2027-01-15', 'source' => 'ECB'];
    $this->reviews->resolveWithInputs($item->id, FxReviews::APPROVE_RATE, 'manager:7', 'ECB reference rate', $inputs);
    $approved = $this->queries->find($missing->id);

    expect($approved->valued()->toDecimalString())->toBe('80.00')->and($approved->ready())->toBeTrue()->and($approved->rateOrigin)->toBe(FxRecord::OPERATOR)
        ->and($approved->actor)->toBe('manager:7')->and($approved->reason)->toBe('ECB reference rate')
        ->and(array_map(fn ($r) => [$r->status, $r->rate?->rate], $this->queries->history($missing->id)))->toBe([[FxRecord::SUPERSEDED, null], [FxRecord::CURRENT, '1.25']])
        // The connector retries what it knew: the approved rate stays.
        ->and($this->fx->record($entry)->rate->rate)->toBe('1.25')
        // It learns something else: the approved rate still stays.
        ->and($this->fx->record(afinaFxInvoice(['value' => null, 'rate' => null, 'date' => '2027-01-16']))->rateOrigin)->toBe(FxRecord::OPERATOR)
        ->and(fn () => $this->reviews->resolveWithInputs($item->id, FxReviews::APPROVE_RATE, 'manager:8', '', $inputs))->toThrow(ReviewException::class);
});

it('refuses an approved rate that cannot be right', function (array $inputs) {
    $this->fx->record(afinaFxInvoice(['rate' => null, 'rateRequired' => true]));
    $id = $this->reviews->open(1)[0]->id;

    expect(fn () => $this->reviews->resolveWithInputs($id, FxReviews::APPROVE_RATE, 'manager:7', 'x', $inputs + ['base' => 'USD', 'rate' => '0.9', 'date' => '2027-01-15', 'source' => 'ECB']))
        ->toThrow(ReviewException::class)->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING]);
})->with([
    'the wrong way round' => [['base' => 'EUR']],
    'a comma' => [['rate' => '0,9']],
    'zero' => [['rate' => '0']],
    'another currency' => [['base' => 'GBP']],
    'no units' => [['per' => '0']],
]);

it('keeps the recorded value while a contradicting report waits', function (string $decision, string $value, array $statuses) {
    $invoice = $this->fx->record(afinaFxInvoice());
    $changed = afinaFxInvoice(['value' => afinaFxMoney('91'), 'rate' => afinaFxRate('0.91')]);
    $answer = $this->fx->record($changed);

    expect($answer->value->toDecimalString())->toBe('90.00')->and($answer->ready())->toBeFalse()->and(afinaFxCodes())->toBe([FxFindings::RATE_CHANGED]);

    $item = $this->reviews->open(1)[0];
    expect($item->details['recorded_value'])->toBe('90.00 EUR')->and($item->details['reported_value'])->toBe('91.00 EUR');
    $this->reviews->resolveWith($item->id, $decision, 'manager:7', 'checked');
    $this->fx->record($changed);

    expect($this->queries->find($invoice->id)->value->toDecimalString())->toBe($value)->and($this->queries->find($invoice->id)->ready())->toBeTrue()
        ->and(array_map(fn ($r) => $r->status, $this->queries->history($invoice->id)))->toBe($statuses)->and(afinaFxCodes())->toBe([]);
})->with([
    'accepted' => [FxReviews::ACCEPT_CHANGE, '91.00', [FxRecord::SUPERSEDED, FxRecord::CURRENT]],
    'refused' => [FxReviews::KEEP_RECORDED, '90.00', [FxRecord::CURRENT, FxRecord::REJECTED]],
]);

it('keeps asking for a required rate when a later report leaves the requirement out', function () {
    $vat = fn (array $with) => afinaFxInvoice($with + ['purpose' => FxEntry::TAX, 'rate' => null]);
    $this->fx->record($vat(['rateRequired' => true]));
    $later = $this->fx->record($vat(['date' => '2027-01-15']));

    expect($later->rateRequired)->toBeTrue()->and($later->date)->toBe('2027-01-15')->and($later->ready())->toBeFalse()
        ->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING]);

    // Neither does a changed amount lift it.
    $this->fx->record($vat(['original' => afinaFxMoney('110', 'USD'), 'value' => afinaFxMoney('99')]));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');
    $changed = $this->queries->find($later->id);

    expect($changed->value->toDecimalString())->toBe('99.00')->and($changed->rateRequired)->toBeTrue()->and($changed->ready())->toBeFalse()
        ->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING])
        ->and($this->fx->record($vat(['original' => afinaFxMoney('110', 'USD'), 'value' => afinaFxMoney('99'), 'rate' => afinaFxRate()]))->ready())->toBeTrue();
});

it('keeps what a changed amount does not concern', function (string $original, ?string $applied, string $counted) {
    $invoice = $this->fx->record(afinaFxInvoice(['original' => afinaFxMoney('200', 'USD'), 'value' => afinaFxMoney('180')]));
    $with = ['original' => afinaFxMoney('100', $original), 'value' => $original === 'EUR' ? null : afinaFxMoney('90')];
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, $with + ['applied' => $applied === null ? null : afinaFxMoney($applied, 'USD'),
        'date' => '2027-01-31', 'differenceBy' => FxEntry::BY_CONNECTOR]));
    $this->fx->record(afinaFxSettlement($invoice->id, ['original' => afinaFxMoney('101', $original)] + $with));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');
    $changed = $this->queries->find($settled->id);

    expect($changed->original->toDecimalString())->toBe('101.00')->and(FxFindings::text($changed->applied))->toBe($counted)
        ->and($changed->date)->toBe('2027-01-31')->and($changed->differenceBy)->toBe(FxEntry::BY_CONNECTOR);
})->with([
    'applied in another currency' => ['EUR', '111', '111.00 USD'],
    'a part of the amount' => ['USD', '98', '98.00 USD'],
    'all of it' => ['USD', '100', '101.00 USD'],
    'all of it, not told' => ['USD', null, '101.00 USD'],
]);

it('refuses an amount changed to another currency without what it covers of the invoice', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id));
    $euros = ['original' => afinaFxMoney('92'), 'value' => null];

    expect(afinaFxReasonOf(fn () => $this->fx->record(afinaFxSettlement($invoice->id, $euros))))->toBe(FxException::CURRENCY)
        ->and(count($this->queries->history($settled->id)))->toBe(1);

    // Once told, it stays known while the change waits.
    $this->fx->record(afinaFxSettlement($invoice->id, $euros + ['applied' => afinaFxMoney('100', 'USD')]));
    $this->fx->record(afinaFxSettlement($invoice->id, $euros + ['date' => '2027-01-31']));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');

    expect(FxFindings::text($this->queries->find($settled->id)->applied))->toBe('100.00 USD')->and($this->queries->find($settled->id)->ready())->toBeTrue();
});

it('holds the settlements of an entry that was changed to another currency until they say what they cover', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $first = $this->fx->record(afinaFxSettlement($invoice->id, ['applied' => afinaFxMoney('100', 'USD')]));
    $change = ['original' => afinaFxMoney('120', 'CAD'), 'rate' => afinaFxRate('0.75', 'CAD')];
    $this->fx->record(afinaFxInvoice($change));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');

    expect(afinaFxCodes())->toBe([FxFindings::SETTLED_CURRENCY])
        ->and($this->queries->find($first->id)->ready())->toBeFalse()
        ->and($this->queries->difference($first->id))->toBeNull()
        ->and(array_map(static fn ($action) => $action->key, $this->reviews->open(1)[0]->actions))->toBe([FxReviews::EXTERNAL]);

    // The old currency's cents do not count for the next part.
    $second = $this->fx->record(afinaFxSettlement($invoice->id, ['eventKey' => 'second', 'original' => afinaFxMoney('60', 'CAD'), 'value' => afinaFxMoney('46'), 'applied' => afinaFxMoney('60', 'CAD')]));
    expect($second->ready())->toBeTrue()->and(FxFindings::text($this->queries->difference($second->id)->total))->toBe('1.00 EUR');

    $this->fx->record(afinaFxSettlement($invoice->id, ['applied' => afinaFxMoney('60', 'CAD'), 'value' => afinaFxMoney('46')]));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');

    expect(afinaFxCodes())->toBe([])->and($this->queries->find($first->id)->ready())->toBeTrue()
        ->and(FxFindings::text($this->queries->difference($first->id)->total))->toBe('1.00 EUR');
});

it('keeps a rate required that only a refused or replaced report asked for', function (bool $refused) {
    $this->fx->record(afinaFxInvoice(['rate' => null]));
    $this->fx->record(afinaFxInvoice(['value' => afinaFxMoney('91'), 'rate' => null, 'rateRequired' => true]));

    if ($refused) {
        $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::KEEP_RECORDED, 'manager:7', '');
    }

    $this->fx->record(afinaFxInvoice(['value' => afinaFxMoney('92'), 'rate' => null]));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');

    expect(afinaFxCodes())->toBe([FxFindings::RATE_MISSING]);
})->with(['refused' => [true], 'replaced' => [false]]);

it('asks for the rate at once when the report that requires it is refused', function () {
    $invoice = $this->fx->record(afinaFxInvoice(['rate' => null]));
    $this->fx->record(afinaFxInvoice(['value' => afinaFxMoney('91'), 'rate' => null, 'rateRequired' => true]));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::KEEP_RECORDED, 'manager:7', 'checked');
    $kept = $this->queries->find($invoice->id);

    expect($kept->value->toDecimalString())->toBe('90.00')->and($kept->rateRequired)->toBeTrue()->and($kept->ready())->toBeFalse()
        ->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING])
        ->and(array_map(fn ($r) => $r->status, $this->queries->history($invoice->id)))->toBe([FxRecord::SUPERSEDED, FxRecord::REJECTED, FxRecord::CURRENT]);
});

it('keeps a contradicting report waiting when the next one only adds to it', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $this->fx->record(afinaFxInvoice(['value' => afinaFxMoney('91'), 'rate' => afinaFxRate('0.91'), 'rateRequired' => true]));
    $next = $this->fx->record(afinaFxInvoice(['value' => null, 'rate' => null, 'date' => '2027-01-15']));

    expect($next->ready())->toBeFalse()->and($next->value->toDecimalString())->toBe('90.00')->and(afinaFxCodes())->toBe([FxFindings::RATE_CHANGED]);

    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');
    $accepted = $this->queries->find($invoice->id);

    expect($accepted->value->toDecimalString())->toBe('91.00')->and($accepted->rate->rate)->toBe('0.91')->and($accepted->rateRequired)->toBeTrue()
        ->and($accepted->date)->toBe('2027-01-15')->and($accepted->ready())->toBeTrue();
});

it('reviews a net amount until the fees are known, also when it equals the value', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, ['net' => afinaFxMoney('92')]));
    $item = $this->reviews->open(1)[0];

    expect($settled->ready())->toBeFalse()->and(afinaFxCodes())->toBe([FxFindings::NET_VARIANCE])->and($item->details['fees'])->toBe('unknown')
        ->and($this->fx->record(afinaFxSettlement($invoice->id, ['fees' => []]))->ready())->toBeTrue()->and(afinaFxCodes())->toBe([]);
});

it('orders reports by the time of the source', function () {
    $at = fn (string $time, string $value) => afinaFxInvoice(['value' => afinaFxMoney($value), 'rate' => null, 'asOf' => "2027-01-15T{$time}:00.000Z"]);
    $this->fx->record($at('10:00', '90'));
    $late = $this->fx->record($at('09:00', '89'));

    expect($late->value->toDecimalString())->toBe('90.00')->and(afinaFxCodes())->toBe([])->and(count($this->queries->history($late->id)))->toBe(2);

    $this->fx->record($at('11:00', '91'));
    expect(afinaFxCodes())->toBe([FxFindings::RATE_CHANGED]);

    // Back to the first value, and later than the proposal: nothing contradicts any more.
    $back = $this->fx->record($at('12:00', '90'));
    expect($back->value->toDecimalString())->toBe('90.00')->and($back->ready())->toBeTrue()->and(afinaFxCodes())->toBe([]);
});

it('takes nothing but the required rate from a late report', function () {
    $at = fn (string $time, array $with = []) => afinaFxInvoice($with + ['rate' => null, 'asOf' => "2027-01-15T{$time}:00.000Z"]);
    $first = $this->fx->record($at('10:00'));
    $late = $at('09:00', ['value' => afinaFxMoney('89'), 'date' => '2027-01-14', 'rateRequired' => true]);
    $record = $this->fx->record($late);

    expect($first->ready())->toBeTrue()->and($record->ready())->toBeFalse()->and($record->rateRequired)->toBeTrue()
        ->and($record->value->toDecimalString())->toBe('90.00')->and($record->date)->toBeNull()
        ->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING]);

    $count = count($this->queries->history($record->id));
    $this->fx->record($late);
    $this->fx->record($at('08:00', ['rateRequired' => true]));

    // The retry adds nothing, another late report only itself.
    expect(count($this->queries->history($record->id)))->toBe($count + 1)->and($this->queries->find($record->id)->revision)->toBe($record->revision)
        ->and($this->fx->record($at('11:00', ['rate' => afinaFxRate()]))->ready())->toBeTrue()->and(afinaFxCodes())->toBe([]);
});

it('leaves a waiting proposal open when a late report requires the rate, and keeps that when it is accepted', function () {
    $at = fn (string $time, array $with = []) => afinaFxInvoice($with + ['rate' => null, 'asOf' => "2027-01-15T{$time}:00.000Z"]);
    $this->fx->record($at('10:00'));
    $this->fx->record($at('11:00', ['value' => afinaFxMoney('91')]));
    $review = $this->reviews->open(1)[0]->id;
    $this->fx->record($at('09:00', ['rateRequired' => true]));

    expect(afinaFxCodes())->toBe([FxFindings::RATE_CHANGED])->and($this->reviews->open(1)[0]->id)->toBe($review);

    $this->reviews->resolveWith($review, FxReviews::ACCEPT_CHANGE, 'manager:7', 'checked');
    $accepted = $this->queries->find(DB::table('afina_fx_entries')->value('uuid'));

    expect($accepted->value->toDecimalString())->toBe('91.00')->and($accepted->rateRequired)->toBeTrue()->and($accepted->actor)->toBe('manager:7')
        ->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING]);
});

it('opens a review for every variance nothing explains', function (array $with, string $code) {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, $with));

    expect(afinaFxCodes())->toBe([$code])->and($settled->reviewCode)->toBe($code)->and($settled->ready())->toBeFalse();
})->with([
    'value against rate' => [['rate' => afinaFxRate('0.95')], FxFindings::VALUE_VARIANCE],
    'one cent missing from the net' => [['fees' => [new PaymentFee(Money::fromDecimalString('3', 'EUR'))], 'net' => Money::fromDecimalString('88.99', 'EUR')], FxFindings::NET_VARIANCE],
    'fees nobody told' => [['net' => Money::fromDecimalString('89', 'EUR')], FxFindings::NET_VARIANCE],
    'difference of the ERP' => [['difference' => Money::fromDecimalString('5', 'EUR')], FxFindings::DIFFERENCE_VARIANCE],
    'more than the invoice' => [['original' => Money::fromDecimalString('100.01', 'USD')], FxFindings::OVERSETTLED],
    'inverse rate without a value' => [['value' => null, 'rate' => afinaFxRate('0.9', 'EUR', 'USD')], FxFindings::RATE_SUSPECT],
]);

it('shows a cent of conversion as rounding and not as exchange difference', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, ['value' => afinaFxMoney('92.01'), 'rate' => afinaFxRate('0.92'), 'differenceBy' => FxEntry::BY_CONNECTOR]));
    $post = $this->queries->difference($settled->id)->postable();

    expect($post['exchange']->toDecimalString())->toBe('2.00')->and($post['rounding']->toDecimalString())->toBe('0.01')->and($settled->ready())->toBeTrue();
});

it('remembers an explained variance until its numbers change', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $with = ['fees' => [new PaymentFee(afinaFxMoney('3'))], 'net' => afinaFxMoney('88.99'), 'differenceBy' => FxEntry::BY_CONNECTOR];
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, $with));

    expect($this->queries->difference($settled->id)->postable())->toBeNull();

    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::EXPLAIN, 'manager:7', 'bank charge');

    expect($this->queries->find($settled->id)->decision)->toBe(FxReviews::EXPLAIN)->and($this->queries->difference($settled->id)->postable())->not->toBeNull()
        ->and($this->fx->record(afinaFxSettlement($invoice->id, $with + ['date' => '2027-01-31']))->ready())->toBeTrue();

    $this->fx->record(afinaFxSettlement($invoice->id, ['net' => afinaFxMoney('88.90')] + $with));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::ACCEPT_CHANGE, 'manager:7', '');

    expect(afinaFxCodes())->toBe([FxFindings::NET_VARIANCE])->and(DB::table('afina_fx_reviews')->where('action', FxReviews::EXPLAIN)->value('reason'))->toBe('bank charge');
});

it('posts nothing the accountant handles elsewhere', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $settled = $this->fx->record(afinaFxSettlement($invoice->id, ['rateRequired' => true, 'differenceBy' => FxEntry::BY_CONNECTOR]));
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, FxReviews::EXTERNAL, 'manager:7', 'booked by hand');

    expect($this->queries->find($settled->id)->decision)->toBe(FxRecord::EXTERNAL)->and($this->queries->find($settled->id)->ready())->toBeFalse()
        ->and($this->queries->difference($settled->id)->postable())->toBeNull()->and(afinaFxCodes())->toBe([]);

    // The rate arrives after all: posting now would book it twice.
    $late = $this->fx->record(afinaFxSettlement($invoice->id, ['rate' => afinaFxRate('0.92'), 'rateRequired' => true, 'differenceBy' => FxEntry::BY_CONNECTOR]));
    expect($late->rate->rate)->toBe('0.92')->and($late->ready())->toBeFalse()->and($this->queries->difference($settled->id)->postable())->toBeNull();
});

it('names every contradicting fact and keeps the age of an unchanged question', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $this->fx->record(afinaFxSettlement($invoice->id, ['fees' => [new PaymentFee(afinaFxMoney('3'))]]));
    $this->fx->record(afinaFxSettlement($invoice->id, ['fees' => [new PaymentFee(afinaFxMoney('4'))]]));
    $details = $this->reviews->open(1)[0]->details;
    expect($details['recorded_fees'])->toBe('processing charged 3.00 EUR')->and($details['reported_fees'])->toBe('processing charged 4.00 EUR')
        ->and($details)->not->toHaveKey('recorded_net');

    $this->fx->record(afinaFxInvoice(['eventKey' => 'invoice:2', 'value' => null, 'rate' => null]));
    $opened = $this->reviews->open(1, ['code' => FxFindings::RATE_MISSING])[0];
    Carbon::setTestNow('2027-02-05 10:00:00');
    $this->fx->record(afinaFxInvoice(['eventKey' => 'invoice:2', 'value' => null, 'rate' => null, 'date' => '2027-01-15']));
    $later = $this->reviews->open(1, ['code' => FxFindings::RATE_MISSING])[0];
    expect($later->id)->toBe($opened->id)->and($later->createdAt->format('Y-m-d'))->toBe('2027-02-01');
});

it('keeps the historic rate on a correction and questions another one', function () {
    $invoice = $this->fx->record(afinaFxInvoice(['value' => null, 'rate' => null]));
    $credit = fn (array $with = []) => afinaFxInvoice($with + ['purpose' => FxEntry::CORRECTION, 'eventKey' => 'credit:1', 'original' => afinaFxMoney('40', 'USD'),
        'value' => null, 'rate' => null, 'corrects' => $invoice->id]);
    $waiting = $this->fx->record($credit());
    expect($waiting->ready())->toBeFalse()->and(afinaFxCodes())->toBe([FxFindings::RATE_MISSING, FxFindings::RATE_MISSING]);

    // The rate of the invoice settles both questions.
    $this->fx->record(afinaFxInvoice());
    expect($this->queries->find($waiting->id)->valued()->toDecimalString())->toBe('36.00')->and(afinaFxCodes())->toBe([]);

    $this->fx->record($credit(['eventKey' => 'credit:2', 'rate' => afinaFxRate('0.95')]));
    expect(afinaFxCodes())->toBe([FxFindings::CORRECTION_RATE]);
});

it('counts later parts again when an earlier one changes', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $part = fn (int $n, string $usd, string $eur) => afinaFxSettlement($invoice->id, ['eventKey' => "txn:{$n}", 'original' => afinaFxMoney($usd, 'USD'), 'value' => afinaFxMoney($eur)]);
    $this->fx->record($part(1, '60', '55.20'));
    $second = $this->fx->record($part(2, '50', '46'));
    expect($second->reviewCode)->toBe(FxFindings::OVERSETTLED);

    $this->fx->record($part(1, '50', '46'));
    $change = array_values(array_filter($this->reviews->open(1), fn ($i) => $i->code === FxFindings::RATE_CHANGED))[0];
    $this->reviews->resolveWith($change->id, FxReviews::ACCEPT_CHANGE, 'manager:7', 'amount corrected at the bank');

    expect(afinaFxCodes())->toBe([])->and($this->queries->find($second->id)->ready())->toBeTrue();
});

it('links a payment that came before its invoice, once', function () {
    $before = fn (?string $invoice) => new FxEntry('stripe', 'live', FxEntry::PAYMENT, 'pay:1', afinaFxMoney('100', 'USD'), 'EUR', afinaFxMoney('92'), settles: $invoice, paymentId: 'p-1');
    $payment = $this->fx->record($before(null));
    expect($this->queries->difference($payment->id))->toBeNull();

    $invoice = $this->fx->record(afinaFxInvoice());
    $this->fx->record($before($invoice->id));
    $other = $this->fx->record(afinaFxInvoice(['eventKey' => 'invoice:2']));

    expect($this->queries->difference($payment->id)->total->toDecimalString())->toBe('2.00')
        ->and($this->queries->forPayment('p-1', 'live')[0]->settles)->toBe($invoice->id)->and($this->queries->forPayment('p-1', 'test'))->toBe([])
        ->and(afinaFxReasonOf(fn () => $this->fx->record($before($other->id))))->toBe(FxException::CONFLICT)
        ->and(afinaFxReasonOf(fn () => $this->fx->record($before('none'))))->toBe(FxException::UNKNOWN)
        ->and(afinaFxReasonOf(fn () => $this->fx->record(afinaFxSettlement($invoice->id, ['environment' => 'test']))))->toBe(FxException::CONFLICT)
        ->and(afinaFxReasonOf(fn () => $this->fx->record(afinaFxSettlement($invoice->id, ['currency' => 'CZK', 'value' => afinaFxMoney('2300', 'CZK')]))))->toBe(FxException::CURRENCY);
});

it('keeps connections and environments apart', function () {
    $a = $this->fx->record(afinaFxInvoice(['connectionId' => 'a']));
    $b = $this->fx->record(afinaFxInvoice(['connectionId' => 'b', 'value' => afinaFxMoney('91'), 'rate' => afinaFxRate('0.91')]));
    $test = $this->fx->record(afinaFxInvoice(['connectionId' => 'a', 'environment' => 'test', 'value' => afinaFxMoney('80'), 'rate' => afinaFxRate('0.8')]));

    expect(count(array_unique([$a->id, $b->id, $test->id])))->toBe(3)->and(afinaFxCodes())->toBe([])
        ->and($this->queries->findByEvent('zoho', 'b', 'live', FxEntry::DOCUMENT, 'invoice:1')->value->toDecimalString())->toBe('91.00');
});

it('wakes the parked deliveries of the orders a decision concerns', function () {
    $order = Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '42']);
    $this->fx->record(afinaFxInvoice(['value' => null, 'rate' => null, 'orders' => [$order]]));
    $signals = DB::table('afina_wake_signals')->count();
    $item = $this->reviews->open(1)[0];
    $this->reviews->resolveWithInputs($item->id, FxReviews::APPROVE_RATE, 'manager:7', '', ['base' => 'USD', 'rate' => '0.9', 'date' => '2027-01-15', 'source' => 'ECB']);

    expect($item->subject)->toBe('order:42')->and($signals)->toBe(0)
        ->and(DB::table('afina_wake_signals')->pluck('subject_key')->all())->toBe([$order->key()])
        ->and(DB::table('afina_fx_reviews')->value('reason'))->toBeNull();
});

it('closes only through a decision that fits', function () {
    $this->fx->record(afinaFxInvoice(['value' => null, 'rate' => null]));
    $item = $this->reviews->open(1)[0];

    expect($item->closableBy)->toBe('actions_only')
        ->and(fn () => $this->reviews->resolve($item->id, 'manager:7', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->dismiss($item->id, 'manager:7', 'x'))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolveWith($item->id, FxReviews::EXPLAIN, 'manager:7', 'x'))->toThrow(ReviewException::class)
        ->and($this->reviews->openCount())->toBe(1)->and($this->reviews->openCount(Carbon::now()->addDay()))->toBe(0)
        ->and($this->reviews->open(1, ['code' => 'OTHER']))->toBe([])->and($this->reviews->open(2))->toBe([]);
});

it('stays quiet on a site that has not run the migration and runs it twice', function () {
    foreach (['afina_fx_entries', 'afina_fx_revisions', 'afina_fx_reviews'] as $table) {
        Schema::drop($table);
    }

    expect($this->reviews->openCount())->toBe(0)->and($this->reviews->open(1))->toBe([])->and($this->reviews->find('1'))->toBeNull();

    $migration = require afinaPath('database/migrations/2026_12_30_000001_create_afina_fx_tables.php');
    $migration->up();
    $this->fx->record(afinaFxInvoice());
    $migration->up();
    $migration->down();

    expect(DB::table('afina_fx_entries')->count())->toBe(1);
});

it('is wired into the review inbox with a text for every code, decision and field', function () {
    $lang = require afinaPath('lang/en/global.php');
    afinaManagerBoot();
    $this->app = Illuminate\Container\Container::getInstance();
    $provider = new Elcreator\aFina\aFinaServiceProvider($this->app);
    $provider->register();
    $source = $this->app->make(Elcreator\aFina\Review\ReviewSources::class)->get(FxReviews::KEY);

    expect($source)->toBeInstanceOf(FxReviews::class);

    foreach (FxFindings::CODES as $code) {
        expect($lang)->toHaveKeys(['review_' . strtolower($code), 'review_' . strtolower($code) . '_remedy']);
    }

    $this->app->make(FxRegistry::class)->record(afinaFxInvoice(['value' => null, 'rate' => null]));
    $item = $source->open(1)[0];
    expect($item->title)->toBe('No exchange rate to EUR for 100.00 USD');

    $this->app->make(FxRegistry::class)->record(afinaFxInvoice(['eventKey' => 'invoice:2']));
    $this->app->make(FxRegistry::class)->record(afinaFxInvoice(['eventKey' => 'invoice:2', 'value' => afinaFxMoney('80'), 'rate' => null]));
    $this->app->make(FxRegistry::class)->record(afinaFxInvoice(['eventKey' => 'invoice:3', 'value' => afinaFxMoney('80'), 'rate' => afinaFxRate()]));

    foreach ($source->open(1) as $review) {
        foreach ($review->actions as $action) {
            $labels = [$action->label, $action->confirm, ...array_merge(...array_map(fn ($i) => [$i->label, $i->help], $action->inputs))];

            foreach (array_filter($labels) as $label) {
                expect($lang)->toHaveKey(substr($label, strlen('aFina::global.')));
            }
        }
    }
});

it('reads under its locks with locking reads only', function () {
    $invoice = $this->fx->record(afinaFxInvoice());
    $this->fx->record(afinaFxSettlement($invoice->id));
    $db = DB::connection();
    // The grammar of a server database shows the locks SQLite leaves out.
    $grammar = new class($db) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        public array $unlocked = [];

        public function compileSelect(Illuminate\Database\Query\Builder $query): string
        {
            $sql = parent::compileSelect($query);

            if ($query->lock === null) {
                $this->unlocked[] = $sql;
            }

            return $sql;
        }
    };
    $db->setQueryGrammar($grammar);
    $this->fx->record(afinaFxSettlement($invoice->id, ['eventKey' => 'txn:2']));

    // Only the first look, which finds out what to lock, and the walk against circles may use the snapshot.
    expect(array_values(array_filter($grammar->unlocked, static fn (string $sql) => !str_contains($sql, '"event_key" = ?'))))->toBe([]);
});

it('lets the accounting package split a payout only the provider knows over two invoices', function () {
    // The provider: USD 200 paid out as EUR 184.01, fee EUR 6, and no idea of invoices.
    $this->fx->record(new FxEntry('stripe', 'live', FxEntry::SETTLEMENT, 'txn:9', afinaFxMoney('200', 'USD'), 'EUR', afinaFxMoney('184.01'),
        fees: [new PaymentFee(afinaFxMoney('6'))], net: afinaFxMoney('178.01'), paymentId: 'p-9'));
    $payout = $this->queries->forPayment('p-9', 'live')[0];
    expect($payout->ready())->toBeTrue()->and($this->queries->difference($payout->id))->toBeNull();

    $totals = [];

    foreach ([1 => '92.00', 2 => '92.01'] as $n => $value) {
        $invoice = $this->fx->record(afinaFxInvoice(['eventKey' => "invoice:{$n}"]));
        $part = $this->fx->record(new FxEntry('zoho', 'live', FxEntry::PAYMENT, "payment:p-9:invoice:{$n}", afinaFxMoney('100', 'USD'), 'EUR', afinaFxMoney($value),
            settles: $invoice->id, differenceBy: FxEntry::BY_CONNECTOR, paymentId: 'p-9'));
        $totals[] = $this->queries->difference($part->id)->total->amount_minor;
    }

    // 184.01 received for 180.00 booked.
    expect(array_sum($totals))->toBe(401)->and(afinaFxCodes())->toBe([])->and(count($this->queries->forPayment('p-9', 'live')))->toBe(3);
});

it('corrects an invoice issued before exchange rates were recorded', function () {
    $totals = new Elcreator\aFina\Documents\DocumentTotals(afinaFxMoney('100', 'USD'), exchangeRate: ['rate' => '0.9', 'source' => 'zoho_invoice', 'date' => '2026-11-02']);
    $invoice = $this->fx->record(afinaFxInvoice(['value' => null, 'rate' => ExchangeRate::ofDocument($totals, 'EUR')]));
    $credit = $this->fx->record(afinaFxInvoice(['purpose' => FxEntry::CORRECTION, 'eventKey' => 'credit:1', 'original' => afinaFxMoney('40', 'USD'),
        'value' => null, 'rate' => null, 'corrects' => $invoice->id]));

    expect($credit->valued()->toDecimalString())->toBe('36.00')->and($credit->rate->date)->toBe('2026-11-02')->and($credit->ready())->toBeTrue();
});

it('takes the decision from the manager form: rate, reason and the next report', function () {
    $this->app = afinaManagerBoot();
    (new Elcreator\aFina\aFinaServiceProvider($this->app))->register();
    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE]);
    $entry = afinaFxInvoice(['value' => null, 'rate' => null]);
    $fx = $this->app->make(FxRegistry::class);
    $id = $fx->record($entry)->id;
    $operations = new Elcreator\aFina\Admin\Operations($this->app, Elcreator\aFina\Admin\Access::current(Elcreator\aFina\Admin\Access::MANAGER));
    $item = $operations->reviews(['source' => 'fx'])['sources'][0]['items'][0];
    $form = ['source' => 'fx', 'id' => $item['id'], 'action' => FxReviews::APPROVE_RATE, 'reason' => 'ECB rate of the day', 'confirm' => '1'];
    $fields = ['base' => 'USD', 'rate' => '0.9', 'date' => '2027-01-15', 'source' => 'ECB'];

    expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain('No exchange rate to EUR for 100.00 USD')->toContain('inputs[rate]')
        ->and(fn () => $operations->reviewDismiss(['source' => 'fx', 'id' => $item['id'], 'reason' => 'no', 'confirm' => '1']))->toThrow(Elcreator\aFina\Admin\AdminFailure::class)
        ->and(fn () => $operations->reviewAct($form + ['inputs' => ['rate' => '0,9'] + $fields]))->toThrow(Elcreator\aFina\Admin\AdminFailure::class);

    afinaManagerPost('reviewAct', $form + ['inputs' => $fields]);
    $record = $fx->record($entry); // the connector's next report

    expect($record->id)->toBe($id)->and($record->ready())->toBeTrue()->and($record->valued()->toDecimalString())->toBe('90.00')
        ->and($record->reason)->toBe('ECB rate of the day')->and($record->actor)->toStartWith('manager:')
        ->and($operations->reviews(['source' => 'fx'])['open_total'])->toBe(0);
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});
