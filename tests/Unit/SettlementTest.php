<?php

require_once __DIR__ . '/../settlement.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Fx\ExchangeRate;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Settlement\SettlementBalance;
use Elcreator\aFina\Settlement\SettlementEntry;
use Elcreator\aFina\Settlement\SettlementException;
use Elcreator\aFina\Settlement\SettlementImporter;
use Elcreator\aFina\Settlement\SettlementLine;
use Elcreator\aFina\Settlement\SettlementPage;
use Elcreator\aFina\Settlement\SettlementReconciler;
use Elcreator\aFina\Settlement\SettlementRecord;
use Elcreator\aFina\Settlement\SettlementRequest;
use Elcreator\aFina\Settlement\SettlementReviews;
use Elcreator\aFina\Settlement\SettlementScope;
use Elcreator\aFina\Settlement\SettlementSource;
use Elcreator\aFina\Settlement\SettlementSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = afinaManagerBoot();
    Carbon::setTestNow('2027-03-10 08:00:00');
    [$this->source, $this->importer, $this->queries, $this->reviews, $this->ledger] = afinaSettlements();
    $this->read = fn (string $month) => afinaReadMonth($this->importer, $month);
    $this->codes = fn (): array => DB::table('afina_settlement_reviews')->whereNull('closed_at')->orderBy('id')->pluck('code')->all();
    $this->revisions = fn (): int => DB::table('afina_settlement_revisions')->count();
});

afterEach(fn () => Carbon::setTestNow());

it('makes EUR 116.22 of EUR 120 less a fee of EUR 3.78', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78', 'references' => ['charge' => 'ch_1']]))->balance('2027-01', '0', '116.22');
    $line = ($this->read)('2027-01')->line('EUR');
    $record = $this->queries->find(afinaSettleScope(), 'txn_1');

    expect($line->state)->toBe(SettlementLine::BALANCED)->and($line->movements->toDecimalString())->toBe('116.22')->and($line->fees->toDecimalString())->toBe('3.78')
        ->and($line->difference->amount_minor)->toBe(0)->and($line->totals['charge']->toDecimalString())->toBe('120.00')->and($line->findings)->toBe([])
        ->and($record->entry->movement()->toDecimalString())->toBe('116.22')->and($record->entry->references)->toBe(['charge' => 'ch_1'])
        ->and(($this->codes)())->toBe([]);
});

it('reports an unexplained cent, keeps it a difference after it was explained, and asks again when it changes', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78']))->balance('2027-01', '0', '116.23');
    $line = ($this->read)('2027-01')->line('EUR');
    $item = $this->reviews->open(1)[0];

    expect($line->state)->toBe(SettlementLine::DIFFERENCE)->and($line->difference->toDecimalString())->toBe('0.01')
        ->and($item->code)->toBe(SettlementReconciler::DIFFERENCE)->and($item->details['difference'])->toBe('0.01 EUR')->and($item->details['calculated'])->toBe('116.22 EUR')
        ->and(array_column($item->toArray()['actions'], 'key'))->toBe([SettlementReviews::EXPLAIN, SettlementReviews::EXTERNAL])
        ->and(fn () => $this->reviews->resolve($item->id, 'm', 'ok'))->toThrow(ReviewException::class)
        ->and(fn () => $this->reviews->resolveWith($item->id, SettlementReviews::WITHDRAWN, 'm', 'x'))->toThrow(ReviewException::class);

    $this->reviews->resolveWith($item->id, SettlementReviews::EXPLAIN, 'manager:1', 'Rounding, confirmed by the provider');
    expect(($this->codes)())->toBe([])->and(($this->read)('2027-01')->line('EUR')->state)->toBe(SettlementLine::DIFFERENCE)->and(($this->codes)())->toBe([])
        ->and(fn () => $this->reviews->resolveWith($item->id, SettlementReviews::EXPLAIN, 'm', 'again'))->toThrow(ReviewException::class);

    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->balance('2027-01', '0', '116.24');
    ($this->read)('2027-01');
    expect(($this->codes)())->toBe([SettlementReconciler::DIFFERENCE])->and($this->reviews->open(1)[0]->details['difference'])->toBe('0.02 EUR')
        ->and(DB::table('afina_settlement_reviews')->where('action', 'explain')->value('reason'))->toContain('Rounding');
});

it('matches a payout with the movements it carried over two periods', function () {
    $payout = ['payout' => 'po_1'];
    $this->source->add(
        afinaMovement('txn_1', 'charge', '120', '2027-01-30', ['fee' => '3.78'] + $payout),
        afinaMovement('txn_2', 'charge', '50', '2027-02-01', ['fee' => '1.00'] + $payout),
        afinaMovement('txn_3', 'refund', '-20', '2027-02-02', $payout),
        afinaMovement('txn_4', 'payout', '-145.22', '2027-02-03', ['itemized' => true, 'references' => ['payout' => 'po_1']] + $payout),
        afinaMovement('txn_5', 'charge', '10', '2027-02-04', ['payout' => null]),
    )->balance('2027-01', '0', '116.22')->balance('2027-02', '116.22', '10');
    ($this->read)('2027-01');
    $february = ($this->read)('2027-02')->line('EUR');

    expect($february->state)->toBe(SettlementLine::BALANCED)->and($february->findings)->toBe([])->and(($this->codes)())->toBe([])
        ->and(array_map(static fn (SettlementRecord $r) => $r->entry->sourceId, $this->queries->payout(afinaSettleScope(), 'po_1')))->toBe(['txn_1', 'txn_2', 'txn_3', 'txn_4'])
        ->and($this->queries->find(afinaSettleScope(), 'txn_5')->entry->payout)->toBeNull();

    // A movement of the earlier month gets another fee: the payout of the later one does not fit any more.
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-30', ['fee' => '3.79'] + $payout));
    ($this->read)('2027-01');
    $finding = $this->queries->statement(afinaMonth('2027-02'))->line('EUR')->findings[SettlementReconciler::PAYOUT_VARIANCE];
    expect($finding['which'])->toBe('po_1: -0.01 EUR')->and(($this->codes)())->toBe([SettlementReconciler::DIFFERENCE, SettlementReconciler::PAYOUT_VARIANCE]);
});

it('keeps the kind and the itemized payout known when a later report cannot classify the movement', function () {
    $this->source->add(
        afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78', 'payout' => 'po_1']),
        afinaMovement('txn_2', 'payout', '-116.22', '2027-01-06', ['payout' => 'po_1', 'itemized' => true]),
    )->balance('2027-01', '0', '0');
    ($this->read)('2027-01');
    $revisions = ($this->revisions)();

    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->add(
        afinaMovement('txn_1', 'other', '120', '2027-01-05', ['fee' => '3.78']),
        afinaMovement('txn_2', 'other', '-116.22', '2027-01-06'),
    );
    ($this->read)('2027-01');
    $charge = $this->queries->find(afinaSettleScope(), 'txn_1');
    $payout = $this->queries->find(afinaSettleScope(), 'txn_2');

    expect($charge->entry->kind)->toBe('charge')->and($payout->entry->kind)->toBe('payout')->and($payout->entry->itemized)->toBeTrue()->and($payout->entry->payout)->toBe('po_1')
        ->and($payout->origin)->toBe(SettlementRecord::REPORTED)->and(($this->revisions)())->toBe($revisions)->and(($this->codes)())->toBe([]);

    // A sign the known kind cannot have is a correction, and so is another known kind.
    $this->source->asOf = '2027-03-12T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_1', 'other', '-120', '2027-01-05', ['fee' => '3.78']), afinaMovement('txn_2', 'fee', '-116.22', '2027-01-06'));
    ($this->read)('2027-01');

    expect($this->queries->find(afinaSettleScope(), 'txn_1')->entry->kind)->toBe('other')->and($this->queries->find(afinaSettleScope(), 'txn_1')->origin)->toBe(SettlementRecord::CORRECTED)
        ->and($this->queries->find(afinaSettleScope(), 'txn_2')->entry->kind)->toBe('fee')->and($this->queries->find(afinaSettleScope(), 'txn_2')->entry->itemized)->toBeNull()
        ->and($this->queries->find(afinaSettleScope(), 'txn_2')->origin)->toBe(SettlementRecord::CORRECTED);
});

it('takes the kind of a movement first reported as other, without a correction', function () {
    $this->source->add(afinaMovement('txn_1', 'other', '50', '2027-01-05'))->balance('2027-01', '0', '50');
    ($this->read)('2027-01');
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_1', 'charge', '50', '2027-01-05'));
    ($this->read)('2027-01');
    $found = $this->queries->find(afinaSettleScope(), 'txn_1');

    expect($found->entry->kind)->toBe('charge')->and($found->origin)->toBe(SettlementRecord::REPORTED);
});

it('asks about a transfer of more than two sides, in one currency or across currencies', function () {
    $this->source->add(
        afinaMovement('txn_1', 'conversion', '-100', '2027-01-06', ['currency' => 'USD', 'transfer' => 'fx_1']),
        afinaMovement('txn_2', 'conversion', '92', '2027-01-06', ['transfer' => 'fx_1']),
        afinaMovement('txn_3', 'conversion', '5', '2027-01-07', ['transfer' => 'fx_1']),
        afinaMovement('txn_4', 'reserve_hold', '-10', '2027-01-08', ['transfer' => 'rs_1']),
        afinaMovement('txn_5', 'reserve_hold', '4', '2027-01-08', ['transfer' => 'rs_1', 'balance' => 'reserve']),
        afinaMovement('txn_6', 'reserve_hold', '6', '2027-01-08', ['transfer' => 'rs_1', 'balance' => 'reserve']),
    )->balance('2027-01', '100', '0', 'USD')->balance('2027-01', '0', '87')->balance('2027-01', '0', '10', 'EUR', 'reserve');
    $statement = ($this->read)('2027-01');

    expect($statement->line('USD')->findings[SettlementReconciler::TRANSFER_OPEN]['which'])->toBe('fx_1: 3 sides instead of two')
        ->and($statement->line('EUR')->findings)->toHaveKey(SettlementReconciler::TRANSFER_OPEN)
        ->and($statement->line('EUR')->findings[SettlementReconciler::TRANSFER_OPEN]['which'])->toBe('rs_1: 3 sides instead of two');
});

it('does not guess what a payout carried that the provider does not itemize', function () {
    $this->source->add(
        afinaMovement('txn_1', 'charge', '120', '2027-01-05'),
        afinaMovement('txn_2', 'payout', '-100', '2027-01-06', ['payout' => 'po_m', 'itemized' => false]),
    )->balance('2027-01', '0', '20');

    expect(($this->read)('2027-01')->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and(($this->codes)())->toBe([])
        ->and($this->queries->find(afinaSettleScope(), 'txn_1')->entry->payout)->toBeInstanceOf(Unavailable::class);
});

it('counts a fee given back inside a refund and one booked by itself', function () {
    $back = new PaymentFee(afinaSettleMoney('0.50'), direction: PaymentFee::RETURNED);
    $this->source->add(
        afinaMovement('txn_1', 'charge', '100', '2027-01-05', ['fee' => '3.00']),
        afinaMovement('txn_2', 'refund', '-100', '2027-01-06', ['reverses' => 'txn_1', 'net' => afinaSettleMoney('-99.50'), 'fees' => [$back]]),
        afinaMovement('txn_3', 'fee', '1.20', '2027-01-07', ['reverses' => 'txn_1']),
        afinaMovement('txn_4', 'fee', '-2.00', '2027-01-08'),
    )->balance('2027-01', '10', '6.70');
    $line = ($this->read)('2027-01')->line('EUR');

    // 3.00 charged and 2.00 by itself, less 0.50 and 1.20 given back.
    expect($line->state)->toBe(SettlementLine::BALANCED)->and($line->movements->toDecimalString())->toBe('-3.30')->and($line->fees->toDecimalString())->toBe('3.30')
        ->and($line->findings)->toBe([]);
});

it('takes a chargeback and its reversal in a later period, also when the reversal is read first', function () {
    $this->source->add(
        afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78']),
        afinaMovement('txn_2', 'dispute', '-120', '2027-01-20', ['fee' => '15.00', 'references' => ['dispute' => 'dp_1']]),
        afinaMovement('txn_3', 'dispute_reversal', '120', '2027-02-20', ['reverses' => 'txn_2', 'references' => ['dispute' => 'dp_1'],
            'fees' => [new PaymentFee(afinaSettleMoney('15.00'), direction: PaymentFee::RETURNED)]]),
    )->balance('2027-01', '0', '-18.78')->balance('2027-02', '-18.78', '116.22');
    $february = ($this->read)('2027-02')->line('EUR');
    $january = ($this->read)('2027-01')->line('EUR');

    expect($january->state)->toBe(SettlementLine::BALANCED)->and($january->totals['dispute']->toDecimalString())->toBe('-120.00')->and($january->fees->toDecimalString())->toBe('18.78')
        ->and($february->state)->toBe(SettlementLine::BALANCED)->and($february->fees->toDecimalString())->toBe('-15.00')->and(($this->codes)())->toBe([])
        ->and($this->queries->reversals(afinaSettleScope(), 'txn_2')[0]->entry->sourceId)->toBe('txn_3');
});

it('moves a rolling reserve between two balances and releases it in parts', function () {
    $hold = ['transfer' => 'rs_1'];
    $this->source->add(
        afinaMovement('txn_1', 'charge', '100', '2027-01-05'),
        afinaMovement('txn_2', 'reserve_hold', '-10', '2027-01-05', $hold),
        afinaMovement('txn_3', 'reserve_hold', '10', '2027-01-05', $hold + ['balance' => 'reserve']),
        afinaMovement('txn_4', 'reserve_release', '-4', '2027-02-05', ['transfer' => 'rs_2', 'balance' => 'reserve', 'reverses' => 'txn_3']),
        afinaMovement('txn_5', 'reserve_release', '4', '2027-02-05', ['transfer' => 'rs_2', 'reverses' => 'txn_2']),
    )->balance('2027-01', '0', '90')->balance('2027-01', '0', '10', 'EUR', 'reserve')->balance('2027-02', '90', '94')->balance('2027-02', '10', '6', 'EUR', 'reserve');
    $january = ($this->read)('2027-01');
    $february = ($this->read)('2027-02');

    expect($january->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and($january->line('EUR', 'reserve')->closing->toDecimalString())->toBe('10.00')
        ->and($february->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and($february->line('EUR', 'reserve')->state)->toBe(SettlementLine::BALANCED)
        ->and(($this->codes)())->toBe([]);

    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_3', 'reserve_hold', '9', '2027-01-05', $hold + ['balance' => 'reserve']));
    expect(($this->read)('2027-01')->line('EUR')->findings[SettlementReconciler::TRANSFER_OPEN]['which'])->toBe('rs_1: -1.00 EUR');
});

it('takes a reserve of a provider that shows one balance only', function () {
    $this->source->add(afinaMovement('T1', 'charge', '100', '2027-01-05'), afinaMovement('T2', 'reserve_hold', '-10', '2027-01-05', ['providerType' => 'T2103']))->balance('2027-01', '0', '90');

    expect(($this->read)('2027-01')->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and(($this->codes)())->toBe([]);
});

it('keeps the original amount and rate of a converted charge', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '92', '2027-01-05', ['fee' => '3.00', 'original' => afinaSettleMoney('100', 'USD'),
        'rate' => new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05'), 'date' => '2027-01-04', 'availableOn' => '2027-01-12']))->balance('2027-01', '0', '89');
    ($this->read)('2027-01');
    $entry = $this->queries->find(afinaSettleScope(), 'txn_1')->entry;

    expect($entry->original->toArray())->toBe(['amount_minor' => 10000, 'currency' => 'USD'])->and($entry->rate->text())->toContain('0.92')->and($entry->date)->toBe('2027-01-04')
        ->and($entry->availableOn)->toBe('2027-01-12')->and(($this->codes)())->toBe([]);
});

it('adds up each currency by itself and joins them with the two sides of a conversion', function () {
    $this->source->add(
        afinaMovement('txn_1', 'charge', '100', '2027-01-05', ['currency' => 'USD']),
        afinaMovement('txn_2', 'conversion', '-100', '2027-01-06', ['currency' => 'USD', 'transfer' => 'fx_1']),
        afinaMovement('txn_3', 'conversion', '92', '2027-01-06', ['transfer' => 'fx_1', 'fee' => '0.92']),
        afinaMovement('txn_4', 'charge', '1000', '2027-01-07', ['currency' => 'JPY']),
    )->balance('2027-01', '0', '0', 'USD')->balance('2027-01', '0', '91.08')->balance('2027-01', '0', '1000', 'JPY');
    $statement = ($this->read)('2027-01');

    expect(array_map(static fn (SettlementLine $l) => "{$l->currency} {$l->state}", $statement->lines))->toBe(['EUR balanced', 'JPY balanced', 'USD balanced'])
        ->and($statement->line('JPY')->movements->amount_minor)->toBe(1000)->and(($this->codes)())->toBe([]);
});

it('asks for the missing side of a conversion once, at the currency that gave the money', function () {
    $this->source->add(
        afinaMovement('txn_1', 'conversion', '-100', '2027-01-06', ['currency' => 'USD', 'transfer' => 'fx_1']),
        afinaMovement('txn_2', 'conversion', '92', '2027-01-06'),
    )->balance('2027-01', '100', '0', 'USD')->balance('2027-01', '0', '92');
    $statement = ($this->read)('2027-01');

    expect($statement->line('USD')->findings[SettlementReconciler::TRANSFER_OPEN]['which'])->toBe('fx_1: one side only')
        ->and($statement->line('EUR')->findings[SettlementReconciler::TRANSFER_OPEN]['which'])->toBe('txn_2: names no other side');

    $this->source->add(afinaMovement('txn_2', 'conversion', '92', '2027-01-06', ['transfer' => 'fx_1']));
    $statement = ($this->read)('2027-01');
    expect($statement->line('USD')->findings)->toBe([])->and($statement->line('EUR')->findings)->toBe([])->and(($this->codes)())->toBe([]);
});

it('records repeated pages and overlapping periods once', function () {
    foreach (range(1, 7) as $i) {
        $this->source->add(afinaMovement("txn_{$i}", 'charge', '10', "2027-01-0{$i}", ['fee' => '0.10']));
    }

    $this->source->balance('2027-01', '0', '69.30');
    $this->source->perPage = 3;
    $this->source->repeatPage = 2;
    $line = ($this->read)('2027-01')->line('EUR');
    expect($this->source->calls)->toBe(4)->and($line->state)->toBe(SettlementLine::BALANCED)->and(($this->revisions)())->toBe(7);

    ($this->read)('2027-01');
    $this->importer->import(afinaSettleScope(), '2027-01-03T00:00:00.000Z', '2027-02-10T00:00:00.000Z');
    expect(($this->revisions)())->toBe(7)->and(DB::table('afina_settlement_entries')->count())->toBe(7)
        ->and(DB::table('afina_settlement_imports')->where('status', 'complete')->count())->toBe(3)
        ->and($this->queries->statement(afinaMonth('2027-01'))->line('EUR')->state)->toBe(SettlementLine::BALANCED);
});

it('tells an unknown fee from no fee', function () {
    $this->source->add(
        afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '', 'net' => afinaSettleMoney('116.22')]),
        afinaMovement('txn_2', 'charge', '10', '2027-01-06'),
    )->balance('2027-01', '0', '126.22');
    $line = ($this->read)('2027-01')->line('EUR');
    $item = $this->reviews->open(1)[0];

    expect($line->state)->toBe(SettlementLine::BALANCED)->and($line->fees)->toBeNull()->and($line->unknownFees)->toBe(1)
        ->and($item->code)->toBe(SettlementReconciler::FEE_UNKNOWN)->and($item->details['which'])->toBe('txn_1')->and($item->details['sum'])->toBe('3.78 EUR')
        // No explanation makes a fee known.
        ->and(array_column($item->toArray()['actions'], 'key'))->toBe([SettlementReviews::EXTERNAL]);

    // The fee becomes known: news, not a correction.
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78']));
    expect(($this->read)('2027-01')->line('EUR')->fees->toDecimalString())->toBe('3.78')->and(($this->codes)())->toBe([])
        ->and($this->queries->find(afinaSettleScope(), 'txn_1')->entry->net->toDecimalString())->toBe('116.22')
        ->and($this->queries->find(afinaSettleScope(), 'txn_1')->origin)->toBe(SettlementRecord::REPORTED);
});

it('calls a balance unknown while the effect of a movement or a balance is unknown', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '']))->balance('2027-01', '0', '120')->balance('2027-02', '120', null);
    $january = ($this->read)('2027-01')->line('EUR');
    $february = ($this->read)('2027-02')->line('EUR');

    expect($january->state)->toBe(SettlementLine::UNKNOWN)->and($january->difference)->toBeNull()->and($january->movements)->toBeNull()->and($january->unknownMovements)->toBe(1)
        ->and($february->state)->toBe(SettlementLine::UNKNOWN)->and($february->closing)->toBeNull()->and($february->movements->amount_minor)->toBe(0)
        ->and(($this->codes)())->toBe([SettlementReconciler::MOVEMENT_UNKNOWN, SettlementReconciler::BALANCE_UNKNOWN])
        ->and($this->reviews->open(1)[1]->details)->toHaveKey('opening')->not->toHaveKey('closing');
});

it('shows a net amount that gross and fees do not make', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78', 'net' => afinaSettleMoney('116.20')]))->balance('2027-01', '0', '116.20');
    $line = ($this->read)('2027-01')->line('EUR');

    expect($line->state)->toBe(SettlementLine::BALANCED)->and($line->findings[SettlementReconciler::NET_VARIANCE])->toBe(['count' => '1', 'sum' => '-0.02 EUR', 'which' => 'txn_1']);
});

it('puts a correction in effect, keeps the replaced values and tells a person', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05', ['fee' => '3.78', 'references' => ['charge' => 'ch_1']]))->balance('2027-01', '0', '116.22');
    ($this->read)('2027-01');
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_1', 'charge', '100', '2027-01-05', ['fee' => '']))->balance('2027-01', '0', '96.90');
    $line = ($this->read)('2027-01')->line('EUR');
    $history = $this->queries->history(afinaSettleScope(), 'txn_1');

    // The fee of the old amount does not go with the new one.
    expect($line->unknownFees)->toBe(1)->and($line->state)->toBe(SettlementLine::UNKNOWN)->and($line->findings)->toHaveKey(SettlementReconciler::CORRECTED)
        ->and(array_map(static fn (SettlementRecord $r) => "{$r->origin} {$r->entry->amount->toDecimalString()}", $history))->toBe(['reported 120.00', 'corrected 100.00'])
        ->and($history[1]->entry->references)->toBe(['charge' => 'ch_1']);

    // An older report arrives late: evidence only.
    $this->source->asOf = '2027-03-09T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_1', 'charge', '110', '2027-01-05', ['fee' => '3.50']));
    ($this->read)('2027-01');
    ($this->read)('2027-01');
    expect($this->queries->find(afinaSettleScope(), 'txn_1')->entry->amount->toDecimalString())->toBe('100.00')
        ->and(array_column($this->queries->history(afinaSettleScope(), 'txn_1'), 'origin'))->toBe(['reported', 'corrected', 'late']);
});

it('opens an explained month again when a later report corrects it', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-30'))->balance('2027-01', '0', '120')->balance('2027-02', '120', '120');
    ($this->read)('2027-01');
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $this->source->add(afinaMovement('txn_1', 'charge', '119', '2027-01-30'));
    $this->importer->import(afinaSettleScope(), '2027-01-25T00:00:00.000Z', '2027-02-05T00:00:00.000Z');
    $items = $this->reviews->open(1);

    expect($this->queries->statement(afinaMonth('2027-01'))->line('EUR')->difference->toDecimalString())->toBe('1.00')
        ->and($items[0]->code)->toBe(SettlementReconciler::DIFFERENCE)->and($items[0]->details['from'])->toBe('2027-01-01T00:00:00.000Z')->and($items[0]->details['also'])->toBe(SettlementReconciler::CORRECTED);
});

it('keeps the moment a review was opened and titles it with the day of the zone the period was read in', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05'))->balance('2027-01', '0', '100');
    $zone = new DateTimeZone('Europe/Bratislava');
    $this->importer->import(afinaSettleScope(), new DateTimeImmutable('2027-01-01 00:00', $zone), new DateTimeImmutable('2027-02-01 00:00', $zone));
    $item = $this->reviews->open(1)[0];
    $row = DB::table('afina_settlement_reviews')->sole();

    expect($item->title)->toContain('2027-01-01')->not->toContain('2026-12-31')
        ->and(DB::table('afina_settlement_periods')->first(['day_zone', 'day_zone_from']))->toMatchObject(['day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'recorded'])
        ->and((int) $row->opened_ts)->toBe(Carbon::now()->getTimestamp())
        ->and($this->reviews->openCount(Carbon::now()))->toBe(1)->and($this->reviews->openCount(Carbon::now()->addSecond()))->toBe(0);
});

it('marks the zone of a period read without one as assumed', function () {
    ($this->read)('2027-01');

    expect(DB::table('afina_settlement_periods')->first(['day_zone', 'day_zone_from']))->toMatchObject(['day_zone' => 'UTC', 'day_zone_from' => 'assumed']);
});

it('finds a movement the newest complete reading left out although a newer partial reading has it again', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05'), afinaMovement('txn_2', 'charge', '5', '2027-01-06'))->balance('2027-01', '0', '125');
    ($this->read)('2027-01');
    $gone = $this->source->entries['txn_2'];
    unset($this->source->entries['txn_2']);
    $this->source->balance('2027-01', '0', '120');
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    ($this->read)('2027-01');

    $this->source->add($gone)->balance('2027-01', '0', '125');
    $this->source->asOf = '2027-03-12T08:00:00.000Z';
    $this->source->cutAt = 1;
    $statement = ($this->read)('2027-01');
    $item = $this->reviews->open(1)[0];

    expect($statement->complete)->toBeTrue()->and($statement->problem)->toBe(SettlementImporter::CUT_SHORT)
        ->and($statement->line('EUR')->findings)->toHaveKey(SettlementReconciler::NOT_LISTED)
        ->and(array_column($item->toArray()['actions'], 'key'))->toContain(SettlementReviews::WITHDRAWN);

    $this->reviews->resolveWith($item->id, SettlementReviews::WITHDRAWN, 'manager:1', 'Canceled before capture');
    expect($this->queries->find(afinaSettleScope(), 'txn_2')->origin)->toBe(SettlementRecord::WITHDRAWN)->and(($this->codes)())->toBe([]);
});

it('opens the review of a period when a reading of another period lists its movement as of an earlier time', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05'))->balance('2027-01', '0', '120');
    $this->source->asOf = '2027-03-10T08:00:00.000Z';
    ($this->read)('2027-01');

    // Seen first by a reading of February, later than the complete one of January: nothing says that January left it out.
    $this->source->stray = [afinaMovement('txn_2', 'charge', '5', '2027-01-06')];
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    ($this->read)('2027-02');
    expect(($this->codes)())->not->toContain(SettlementReconciler::NOT_LISTED);

    // A reading at an earlier time says that it was there before January was read.
    $this->source->asOf = '2027-03-09T08:00:00.000Z';
    ($this->read)('2027-03');
    $open = DB::table('afina_settlement_reviews')->whereNull('closed_at')->pluck('findings')->implode(' ');

    expect($open)->toContain(SettlementReconciler::NOT_LISTED)
        ->and($this->queries->statement(afinaMonth('2027-01'))->line('EUR')->findings)->toHaveKey(SettlementReconciler::NOT_LISTED);
});

it('calls a period partial that was cut short, read too early, or never ended', function (Closure $break, string $problem) {
    foreach (range(1, 4) as $i) {
        $this->source->add(afinaMovement("txn_{$i}", 'charge', '10', "2027-01-0{$i}"));
    }

    $this->source->perPage = 2;
    $this->source->balance('2027-01', '0', '40');
    $break($this->source);
    $statement = ($this->read)('2027-01');

    expect($statement->complete)->toBeFalse()->and($statement->problem)->toBe($problem)->and($statement->line('EUR')->state)->toBe(SettlementLine::UNKNOWN)
        ->and($statement->line('EUR')->difference)->toBeNull()->and(($this->codes)())->toBe([SettlementReconciler::PARTIAL]);

    $this->source->cutAt = null;
    $this->source->loop = false;
    $this->source->asOf = '2027-03-10T08:00:00.000Z';
    expect(($this->read)('2027-01')->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and(($this->codes)())->toBe([]);

    // A complete reading is not undone by a partial one after it.
    $this->source->cutAt = 1;
    $statement = ($this->read)('2027-01');
    expect($statement->complete)->toBeTrue()->and($statement->problem)->toBe(SettlementImporter::CUT_SHORT)->and($statement->line('EUR')->state)->toBe(SettlementLine::BALANCED);
})->with([
    'cut short' => [static fn (AfinaFakeSettlements $s) => $s->cutAt = 2, SettlementImporter::CUT_SHORT],
    'before the end of the data' => [static fn (AfinaFakeSettlements $s) => $s->asOf = '2027-01-31T22:00:00.000Z', SettlementImporter::NOT_FINAL],
    'endless' => [static fn (AfinaFakeSettlements $s) => $s->loop = true, SettlementImporter::ENDLESS],
]);

it('keeps the pages read before a failure and shows the period for review', function () {
    foreach (range(1, 4) as $i) {
        $this->source->add(afinaMovement("txn_{$i}", 'charge', '10', "2027-01-0{$i}"));
    }

    $this->source->perPage = 2;
    $this->source->failAt = 2;

    expect(fn () => ($this->read)('2027-01'))->toThrow(RuntimeException::class, '503');
    expect(($this->revisions)())->toBe(2)->and($this->queries->statement(afinaMonth('2027-01'))->problem)->toBe(SettlementImporter::FAILED)
        ->and(($this->codes)())->toBe([SettlementReconciler::PARTIAL]);

    // A process that is killed finishes nothing; the next reading of the account reports the period it left.
    $this->ledger->begin(afinaMonth('2026-12'));
    $this->source->failAt = null;
    $this->source->balance('2027-01', '0', '40');
    ($this->read)('2027-01');
    expect(($this->codes)())->toBe([SettlementReconciler::PARTIAL])->and($this->reviews->open(1)[0]->details['from'])->toBe('2026-12-01T00:00:00.000Z')
        ->and($this->queries->statement(afinaMonth('2026-12'))->problem)->toBe(SettlementImporter::UNFINISHED);
});

it('keeps counting a movement a newer report lacks until a person says it was taken back', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05'), afinaMovement('txn_2', 'charge', '5', '2027-01-06'))->balance('2027-01', '0', '125');
    ($this->read)('2027-01');
    $gone = $this->source->entries['txn_2'];
    unset($this->source->entries['txn_2']);
    $this->source->balance('2027-01', '0', '120');
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    $line = ($this->read)('2027-01')->line('EUR');
    $item = $this->reviews->open(1)[0];

    expect($line->difference->toDecimalString())->toBe('-5.00')->and($line->findings[SettlementReconciler::NOT_LISTED]['which'])->toBe('txn_2')
        ->and(array_column($item->toArray()['actions'], 'key'))->toBe(['explain', 'withdrawn', 'external']);

    $this->reviews->resolveWith($item->id, SettlementReviews::WITHDRAWN, 'manager:1', 'Canceled before capture');
    $record = $this->queries->find(afinaSettleScope(), 'txn_2');
    expect($record->origin)->toBe(SettlementRecord::WITHDRAWN)->and($record->actor)->toBe('manager:1')->and(($this->codes)())->toBe([])
        ->and($this->queries->statement(afinaMonth('2027-01'))->line('EUR')->state)->toBe(SettlementLine::BALANCED)
        ->and($this->queries->history(afinaSettleScope(), 'txn_2'))->toHaveCount(2);

    $this->source->asOf = '2027-03-12T08:00:00.000Z';
    $this->source->add($gone)->balance('2027-01', '0', '125');
    expect(($this->read)('2027-01')->line('EUR')->state)->toBe(SettlementLine::BALANCED)->and($this->queries->find(afinaSettleScope(), 'txn_2')->origin)->toBe(SettlementRecord::CORRECTED)
        ->and(($this->codes)())->toBe([SettlementReconciler::CORRECTED]);
});

it('checks the other periods a withdrawal changes as well', function () {
    $payout = ['payout' => 'po_1'];
    $this->source->add(
        afinaMovement('txn_1', 'charge', '100', '2027-01-10', $payout),
        afinaMovement('txn_2', 'charge', '20', '2027-01-11', $payout),
        afinaMovement('txn_3', 'payout', '-120', '2027-02-03', ['itemized' => true, 'references' => ['payout' => 'po_1']] + $payout),
    )->balance('2027-01', '0', '120')->balance('2027-02', '120', '0');
    ($this->read)('2027-01');
    ($this->read)('2027-02');
    expect(($this->codes)())->toBe([]);

    $gone = $this->source->entries['txn_2'];
    unset($this->source->entries['txn_2']);
    $this->source->balance('2027-01', '0', '100');
    $this->source->asOf = '2027-03-11T08:00:00.000Z';
    ($this->read)('2027-01');
    $item = $this->reviews->open(1)[0];
    $this->reviews->resolveWith($item->id, SettlementReviews::WITHDRAWN, 'manager:1', 'Canceled before capture');

    // February was not read again: the review of its payout comes with the decision.
    expect(DB::table('afina_settlement_reviews')->whereNull('closed_at')->pluck('findings')->implode(' '))->toContain(SettlementReconciler::PAYOUT_VARIANCE)
        ->and(DB::table('afina_settlement_periods')->where('dirty', true)->count())->toBe(0);
});

it('compares the opening balance with what the period before ended with', function () {
    $this->source->balance('2027-01', '0', '100')->balance('2027-02', '99.99', '99.99')->add(afinaMovement('txn_1', 'charge', '100', '2027-01-05'));
    ($this->read)('2027-02');
    expect(($this->codes)())->toBe([]);
    ($this->read)('2027-01');

    expect($this->queries->statement(afinaMonth('2027-02'))->line('EUR')->findings[SettlementReconciler::OPENING_GAP])->toBe(['opening' => '99.99 EUR', 'closing_before' => '100.00 EUR'])
        ->and(($this->codes)())->toBe([SettlementReconciler::OPENING_GAP]);
});

it('keeps accounts, connections and environments apart', function () {
    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05'))->balance('2027-01', '0', '120');
    ($this->read)('2027-01');
    $this->source->add(afinaMovement('txn_1', 'charge', '7', '2027-01-05'))->balance('2027-01', '0', '7');

    foreach ([afinaSettleScope('test'), afinaSettleScope(account: 'acct_2'), afinaSettleScope(account: 'ACCT_1'), afinaSettleScope(connection: 'c2')] as $other) {
        expect(afinaReadMonth($this->importer, '2027-01', $other)->line('EUR')->movements->toDecimalString())->toBe('7.00');
    }

    expect($this->queries->statement(afinaMonth('2027-01'))->line('EUR')->movements->toDecimalString())->toBe('120.00')->and(($this->codes)())->toBe([])
        ->and($this->queries->statements(afinaSettleScope()))->toHaveCount(1);
});

it('creates the scope columns of a connection with a binary collation on mysql and mariadb', function (string $class, string $driver, bool $binary) {
    $connection = new $class(fn () => null, '', '', ['driver' => $driver]);
    $connection->useDefaultSchemaGrammar();
    Schema::swap(new Illuminate\Database\Schema\Builder($connection));
    $sql = implode(' | ', array_column($connection->pretend(fn () => (require afinaPath('database/migrations/2027_01_02_000001_create_afina_settlement_tables.php'))->up()), 'query'));

    expect($sql)->toContain('connection_id')
        ->and(substr_count($sql, "`connection_id` varchar(64) collate 'utf8mb4_bin' not null default ''"))->toBe($binary ? 2 : 0)
        ->and(substr_count($sql, "`account` varchar(64) collate 'utf8mb4_bin'"))->toBe($binary ? 2 : 0);
})->with([
    'mysql' => [Illuminate\Database\MySqlConnection::class, 'mysql', true],
    'mariadb' => [Illuminate\Database\MariaDbConnection::class, 'mariadb', true],
    'sqlite' => [Illuminate\Database\SQLiteConnection::class, 'sqlite', false],
]);

it('makes no sale, payment or event of a payout', function () {
    // The booted fixtures have events of their own.
    $tables = [];

    foreach (['afina_events', 'afina_deliveries', 'afina_facts', 'afina_source_journal', 'afina_external_refs', 'afina_payments', 'afina_transactions', 'afina_fx_entries'] as $table) {
        $tables[$table] = DB::table($table)->count();
    }

    $this->source->add(afinaMovement('txn_1', 'payout', '-100', '2027-01-05', ['payout' => 'po_1']))->balance('2027-01', '100', '0');
    ($this->read)('2027-01');

    expect(($this->revisions)())->toBe(1);

    foreach ($tables as $table => $rows) {
        expect([$table => DB::table($table)->count()])->toBe([$table => $rows]);
    }
});

it('refuses two balances for one and a provider nobody reports for', function () {
    $twice = new class implements SettlementSource {
        public function provider(): string
        {
            return 'twice';
        }

        public function movements(SettlementRequest $request): SettlementPage
        {
            $balance = static fn (string $closing) => new SettlementBalance(new Unavailable(), afinaSettleMoney($closing), 'EUR');

            return new SettlementPage([], '2027-03-10T08:00:00.000Z', [$balance('1'), $balance('2')]);
        }
    };
    $sources = new SettlementSources();
    $sources->add($twice);
    $importer = new SettlementImporter($sources, $this->ledger, $this->queries);

    expect(fn () => $importer->import(new SettlementScope('twice', 'live'), '2027-01-01T00:00:00.000Z', '2027-02-01T00:00:00.000Z'))->toThrow(SettlementException::class, 'closing')
        ->and(fn () => $importer->import(new SettlementScope('other', 'live'), '2027-01-01T00:00:00.000Z', '2027-02-01T00:00:00.000Z'))->toThrow(SettlementException::class, 'other')
        ->and(fn () => $sources->add($twice))->toThrow(InvalidArgumentException::class);
});

it('refuses a movement that contradicts itself', function (array $with) {
    expect(fn () => new SettlementEntry(...$with + ['sourceId' => 'txn_1', 'kind' => 'charge', 'amount' => afinaSettleMoney('10'), 'postedAt' => '2027-01-05T12:00:00.000Z']))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'a negative charge' => fn () => ['amount' => afinaSettleMoney('-10')],
    'a positive refund' => fn () => ['kind' => 'refund'],
    'an unknown kind' => fn () => ['kind' => 'gift'],
    'a fee of another currency' => fn () => ['fees' => [new PaymentFee(afinaSettleMoney('1', 'USD'))]],
    'a net of another currency' => fn () => ['net' => afinaSettleMoney('9', 'USD')],
    'a rate without the original amount and the currency of the balance' => fn () => ['rate' => new ExchangeRate('USD', 'GBP', '0.9', 'x', '2027-01-05')],
    'a positive failed charge' => fn () => ['kind' => 'charge_failure'],
    'a payout without its id' => fn () => ['kind' => 'payout', 'amount' => afinaSettleMoney('-10')],
    'a local time' => fn () => ['postedAt' => '2027-01-05 12:00:00'],
    'a name as a reference' => fn () => ['references' => ['customer' => 'Jana Nováková']],
    'itself as what it reverses' => fn () => ['reverses' => 'txn_1'],
]);

it('is wired: the review source, its texts for every finding, and a migration that can run again', function () {
    (new aFinaServiceProvider($this->app))->register();
    $source = $this->app->make(ReviewSources::class)->get(SettlementReviews::KEY);
    $lang = require afinaPath('lang/en/global.php');
    (require afinaPath('database/migrations/2027_01_02_000001_create_afina_settlement_tables.php'))->up();

    expect($source)->toBeInstanceOf(SettlementReviews::class)->and($this->app->make(SettlementImporter::class))->toBeInstanceOf(SettlementImporter::class)
        ->and($lang)->toHaveKey('review_settlement');

    foreach ((new ReflectionClass(SettlementReconciler::class))->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
        $key = 'review_' . strtolower($constant->getValue());
        expect($lang)->toHaveKey($key)->toHaveKey("{$key}_remedy");
    }

    $this->source->add(afinaMovement('txn_1', 'charge', '120', '2027-01-05'))->balance('2027-01', '0', '120.01');
    ($this->read)('2027-01');
    $item = $source->open(1)[0];
    expect($item->title)->toBe('fakepay: 0.01 EUR not explained in the period from 2027-01-01')->and($item->actions[0]->label)->not->toBe('');
});

it('keeps a rate only as a pair of currencies, and a movement without one as well', function () {
    expect(fn () => new ExchangeRate('', 'EUR', '0.92', 'fakepay', '2027-01-05'))->toThrow(\InvalidArgumentException::class);

    $without = afinaMovement('txn_1', 'charge', '92', '2027-01-05');
    $pair = afinaMovement('txn_2', 'charge', '92', '2027-01-05', ['rate' => new ExchangeRate('USD', 'EUR', '0.92', 'fakepay', '2027-01-05')]);

    expect($without->rate)->toBeNull()
        ->and($without->content())->not->toHaveKey('rate')
        ->and(SettlementEntry::fromContent('txn_2', $pair->content())->rate?->toArray())->toBe($pair->rate->toArray());
});
