<?php

require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\Corrections\SettlementRecord;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    afinaDocumentsBoot();
    $this->invoice = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $this->ledger = new CorrectionLedger();
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position($this->invoice);
    $this->duties = fn (): array => array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor], ($this->position)()->duties);
    $this->credit = fn (string $key, int $base, int $vat, mixed ...$more): Correction => new Correction($this->invoice, 'efaktura', $key, 'EUR',
        [new CorrectionLine('23', -$base, -$vat, 'S')], ...$more);
    $this->payment = afinaCorrectionPayment();
    // Money only moves through Finance: the ledger never writes there.
    $this->money = static fn (): array => array_map(static fn (string $t) => DB::table($t)->count(), ['afina_refunds', 'afina_refund_requests', 'afina_operations']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A captured payment of order 42 (the invoice's order), recorded the way Finance keeps it. */
function afinaCorrectionPayment(string $order = '42'): int
{
    $uuid = (string) Str::uuid();

    return DB::table('afina_payments')->insertGetId([
        'uuid' => $uuid, 'connection_id' => (string) Str::uuid(), 'provider' => 'mock', 'environment' => 'test',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => $order, 'context' => '{}',
        'amount_minor' => 12300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300,
        'create_operation_key' => 'checkout:' . $uuid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
}

/** A refund of the payment as Finance records it; returns its uuid. */
function afinaCorrectionRefund(int $paymentId, int $amount, string $status = 'confirmed'): string
{
    $uuid = (string) Str::uuid();
    DB::table('afina_refunds')->insert([
        'uuid' => $uuid, 'payment_id' => $paymentId, 'parent_fact_id' => (string) Str::uuid(), 'amount_minor' => $amount, 'currency' => 'EUR',
        'status' => $status, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);

    if ($status === 'confirmed') {
        DB::table('afina_payments')->where('id', $paymentId)->increment('refunded_minor', $amount);
    }

    return $uuid;
}

/** A credit note of the invoice as the issuing package records it. */
function afinaCreditNote(string $invoiceId, string $externalId, int $base, int $vat, string $relation = 'corrects', mixed ...$override): string
{
    return afinaDocRegistry()->record(afinaDocInvoice(...$override + [
        'kind' => LegalDocument::CREDIT_NOTE, 'externalId' => $externalId, 'series' => 'DB', 'number' => 'DB-' . $externalId,
        'totals' => new DocumentTotals(new Money($base + $vat, 'EUR'), new Money($base, 'EUR'), new Money($vat, 'EUR'),
            [['rate' => '23', 'base_minor' => $base, 'vat_minor' => $vat, 'category' => 'S']]),
        'links' => [DocumentLink::order('scommerce', '42'), DocumentLink::document($invoiceId, $relation)],
    ]))->document->id;
}

function afinaCorrectionRefused(Closure $call): string
{
    try {
        $call();
    } catch (CorrectionException $e) {
        return $e->reason;
    }

    return 'accepted';
}

it('takes money returned first, then the credit note that accounts for it', function () {
    $money = ($this->money)();
    $refund = afinaCorrectionRefund($this->payment, 4920);
    $money[0]++;

    expect(($this->duties)())->toBe([[CorrectionDuty::CORRECT, 4920]])
        ->and(($this->position)()->duties[0]->refundId)->toBe($refund);

    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 4000, 920);
    // Its lines come from the credit note's own VAT breakdown.
    $credit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $note, issuedOn: '2027-01-20'));

    expect([$credit->direction, $credit->netMinor, $credit->status, $credit->documentId])->toBe([CorrectionRecord::CREDIT, -4920, CorrectionRecord::ISSUED, $note])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 4920], [CorrectionDuty::CORRECT, 4920]]);

    $settled = $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 4920, 'EUR', '2027-01-19'));
    $position = ($this->position)();

    expect($settled->status)->toBe(SettlementRecord::SETTLED)
        ->and($position->duties)->toBe([])
        ->and([$position->originalMinor, $position->remainingMinor, $position->remaining['23|S']['base_minor'], $position->remaining['23|S']['vat_minor']])
        ->toBe([12300, 7380, 6000, 1380])
        ->and($position->documents)->toBe([])
        ->and(($this->money)())->toBe($money);
});

it('never returns money for a credit note, and tracks the refund made for it later', function () {
    $money = ($this->money)();
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));

    expect(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460]])
        ->and(($this->money)())->toBe($money)
        ->and(DB::table('afina_events')->where('event_type', 'like', 'Refund%')->count())->toBe(0);

    // The manager refunds through Finance; the refund is pending at the provider.
    $refund = afinaCorrectionRefund($this->payment, 2460, 'pending');
    $settled = $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 2460, 'EUR'));

    expect($settled->status)->toBe(SettlementRecord::PENDING)
        ->and(($this->duties)())->toBe([]);

    // It failed: nothing went back, the credit is owed again, and the refund cannot settle anything else.
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);

    expect(($this->position)()->corrections[0]->settlements[0]->status)->toBe(SettlementRecord::VOID)
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, afinaCorrectionRefund($this->payment, 2460, 'failed'), 2460, 'EUR'))))
        ->toBe('refund_failed');

    $again = afinaCorrectionRefund($this->payment, 2460);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $again, 2460, 'EUR'));

    expect(($this->duties)())->toBe([]);
});

it('settles a credit without money: kept for the customer or applied to another invoice', function () {
    $money = ($this->money)();
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id;

    // Not the credited invoice itself.
    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::OFFSET, $this->invoice, 1, 'EUR'))))->toBe('offset_unknown');

    $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-42', 1000, 'EUR', actor: 'manager:7'));
    $this->ledger->settle($credit->id, new Settlement(Settlement::OFFSET, $other, 1460, 'EUR'));

    expect(($this->duties)())->toBe([])
        ->and(array_map(static fn (SettlementRecord $s) => [$s->kind, $s->status], ($this->position)()->corrections[0]->settlements))
        ->toBe([[Settlement::RETAINED, SettlementRecord::SETTLED], [Settlement::OFFSET, SettlementRecord::SETTLED]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-43', 1, 'EUR'))))->toBe('exceeds_settleable')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::PAYMENT, 'p-1', 1, 'EUR'))))->toBe('wrong_settlement')
        ->and(($this->money)())->toBe($money);
});

it('keeps two equal partial refunds and two equal credit notes apart, and never credits more than was issued', function () {
    [$a, $b] = [afinaCorrectionRefund($this->payment, 2460), afinaCorrectionRefund($this->payment, 2460)];
    $first = $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));
    $second = $this->ledger->record(($this->credit)('ef-cn-2', 2000, 460));

    $one = $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $a, 2460, 'EUR'));

    expect($this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $a, 2460, 'EUR'))->id)->toBe($one->id)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $a, 2000, 'EUR'))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $a, 2460, 'EUR'))))->toBe('refund_exhausted')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $b, 2460, 'EUR'))))->toBe('exceeds_settleable');

    $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $b, 2460, 'EUR'));

    // Reporting a credit note again changes nothing; other content under its key is refused.
    expect($this->ledger->record(($this->credit)('ef-cn-1', 2000, 460))->id)->toBe($first->id)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-1', 2000, 400))))->toBe('conflict');

    foreach (['ef-cn-3', 'ef-cn-4', 'ef-cn-5'] as $key) {
        $this->ledger->record(($this->credit)($key, 2000, 460));
    }

    $position = ($this->position)();

    expect([$position->remainingMinor, $position->remaining['23|S']['base_minor'], $position->remaining['23|S']['vat_minor']])->toBe([0, 0, 0])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-6', 1, 0))))->toBe('exceeds_correctable')
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460], [CorrectionDuty::SETTLE, 2460], [CorrectionDuty::SETTLE, 2460]]);
});

it('checks a tax-only correction per tax treatment and settles nothing for it', function () {
    // Half the invoice moves from 23 % to an exempt treatment; what is owed stays the same.
    $moved = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR',
        [new CorrectionLine('23', -5000, -1150, 'S'), new CorrectionLine('0', 6150, 0, 'E')], reasonCode: 'tax_treatment'));
    $position = ($this->position)();

    expect([$moved->direction, $moved->netMinor])->toBe([CorrectionRecord::RECLASSIFICATION, 0])
        ->and($position->remainingMinor)->toBe(12300)
        ->and([$position->remaining['23|S']['base_minor'], $position->remaining['0|E']['base_minor']])->toBe([5000, 6150])
        ->and(($this->duties)())->toBe([])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($moved->id, new Settlement(Settlement::RETAINED, 'x', 1, 'EUR'))))->toBe('nothing_to_settle')
        // Less is left at 23 % than the total suggests.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-2', 6000, 1380))))->toBe('exceeds_correctable')
        // A reclassification cannot move more than a treatment has.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-3', 'EUR',
            [new CorrectionLine('23', -5001, 0, 'S'), new CorrectionLine('0', 5001, 0, 'E')]))))->toBe('exceeds_correctable');

    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-4', 'EUR', [new CorrectionLine('0', -6150, 0, 'E')]));

    expect(($this->position)()->remainingMinor)->toBe(6150);
});

it('refuses a tax-only correction it cannot check, and takes one on a document with only a total', function () {
    $bare = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7790', number: 'FA-2027-0090',
        totals: new DocumentTotals(new Money(12300, 'EUR'))))->document->id;
    $move = new Correction($bare, 'efaktura', 'ef-cn-1', 'EUR', [new CorrectionLine('23', -5000, -1150, 'S'), new CorrectionLine('0', 6150, 0, 'E')]);

    expect(afinaCorrectionRefused(fn () => $this->ledger->record($move)))->toBe('remaining_unknown');

    $this->ledger->record(new Correction($bare, 'efaktura', 'ef-cn-2', 'EUR', [new CorrectionLine('23', -10000, -2300, 'S')]));

    expect((new CorrectionQueries())->position($bare)->remainingMinor)->toBe(0)
        ->and((new CorrectionQueries())->position($bare)->remaining)->toBeNull()
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($bare, 'efaktura', 'ef-cn-3', 'EUR', [new CorrectionLine('23', -1, 0, 'S')]))))
        ->toBe('exceeds_correctable');
});

it('raises what is owed with a debit adjustment, settled by a payment', function () {
    $debit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-dn-1', 'EUR', [new CorrectionLine('23', 1000, 230, 'S')], reasonCode: 'price'));

    expect([$debit->direction, $debit->netMinor])->toBe([CorrectionRecord::DEBIT, 1230])
        ->and(($this->duties)())->toBe([[CorrectionDuty::PAY, 1230]])
        ->and(($this->position)()->remainingMinor)->toBe(13530)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($debit->id, new Settlement(Settlement::REFUND, afinaCorrectionRefund($this->payment, 1230), 1230, 'EUR'))))
        ->toBe('wrong_settlement');

    $this->ledger->settle($debit->id, new Settlement(Settlement::PAYMENT, 'bank-2027-0007', 1230, 'EUR', '2027-01-25'));
    $this->ledger->record(($this->credit)('ef-cn-1', 11000, 2530));

    expect(($this->position)()->remainingMinor)->toBe(0)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-2', 1, 0))))->toBe('exceeds_correctable');
});

it('lets only one of two workers credit what is left', function () {
    $first = ($this->credit)('ef-cn-1', 8000, 1840);
    $second = ($this->credit)('ef-cn-2', 8000, 1840);
    $raced = false;
    $results = [];

    // The second worker runs completely between the first one's start and its lock of the original.
    // On SQLite it runs inside the first one's transaction, which the refusal rolls back: what it saw is counted in the listener.
    DB::listen(function ($query) use (&$raced, &$results, $second) {
        if (!$raced && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select * from afina_documents where uuid')) {
            $raced = true;
            $results['second'] = $this->ledger->reserve($second);
            $results['rows'] = DB::table('afina_document_corrections')->count();
        }
    });

    expect(afinaCorrectionRefused(fn () => $this->ledger->reserve($first)))->toBe('exceeds_correctable')
        ->and($raced)->toBeTrue()
        ->and($results['second']->status)->toBe(CorrectionRecord::PENDING)
        ->and($results['rows'])->toBe(1);
});

it('reports the same correction from two workers once', function () {
    $credit = ($this->credit)('ef-cn-1', 2000, 460);
    $raced = false;
    $results = [];

    DB::listen(function ($query) use (&$raced, &$results, $credit) {
        if (!$raced && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select * from afina_documents where uuid')) {
            $raced = true;
            $results['second'] = $this->ledger->record($credit);
        }
    });

    expect($this->ledger->record($credit)->id)->toBe($results['second']->id)
        ->and(DB::table('afina_document_corrections')->count())->toBe(1)
        ->and(DB::table('afina_document_correction_lines')->count())->toBe(1);
});

it('reserves before issuing, and takes the external route when the issuer API cannot issue it', function () {
    $reserved = $this->ledger->reserve(($this->credit)('ef-cn-1', 2000, 460));

    expect(($this->duties)())->toBe([[CorrectionDuty::ISSUE, 2460]])
        ->and(($this->position)()->remainingMinor)->toBe(9840);

    $blocked = $this->ledger->block($reserved->id, 'second_correction_unsupported');

    expect([$blocked->status, ($this->position)()->duties[0]->code])->toBe([CorrectionRecord::PENDING, 'second_correction_unsupported'])
        // The outside route needs its proof and who took it.
        ->and(fn () => ($this->credit)('ef-cn-1', 2000, 460, route: Correction::EXTERNAL))->toThrow(InvalidArgumentException::class);

    $issued = $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460, route: Correction::EXTERNAL, evidence: 'DB-2027-0007', actor: 'manager:7', issuedOn: '2027-01-21'));

    expect([$issued->id, $issued->status, $issued->route, $issued->blockedCode, $issued->evidence, $issued->actor, $issued->issuedOn])
        ->toBe([$reserved->id, CorrectionRecord::ISSUED, Correction::EXTERNAL, null, 'DB-2027-0007', 'manager:7', '2027-01-21'])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->abandon($issued->id, 'withdrawn')))->toBe('not_pending')
        // Issued stays issued when a late reservation of the same key comes in.
        ->and($this->ledger->reserve(($this->credit)('ef-cn-1', 2000, 460))->status)->toBe(CorrectionRecord::ISSUED);

    $dropped = $this->ledger->reserve(($this->credit)('ef-cn-2', 8000, 1840));
    $this->ledger->abandon($dropped->id, 'issuer_refused');

    expect(($this->position)()->remainingMinor)->toBe(9840)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-2', 8000, 1840))))->toBe('not_pending');
});

it('counts a credit note an older package recorded without a correction, and looks at one it cannot read', function () {
    afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460);
    $position = ($this->position)();

    expect([$position->remainingMinor, $position->remaining['23|S']['base_minor']])->toBe([9840, 8000])
        ->and(($this->duties)())->toBe([[CorrectionDuty::RECORD, 2460]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-2', 8001, 0))))->toBe('exceeds_correctable');

    // Recorded later under the document's own id: counted once.
    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR'));

    expect(($this->position)()->remainingMinor)->toBe(9840)
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460]]);

    // A correcting invoice says nothing of its direction.
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7799', number: 'FA-2027-0099',
        links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($this->invoice, 'corrects')]));
    $position = ($this->position)();

    expect([$position->remainingMinor, $position->remaining])->toBe([null, null])
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->code], $position->duties(CorrectionDuty::REVIEW)))->toBe([[CorrectionDuty::REVIEW, 'effect_unknown']])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-3', 1, 0))))->toBe('remaining_unknown')
        ->and($this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-dn-1', 'EUR', [new CorrectionLine('23', 100, 23, 'S')]))->direction)
        ->toBe(CorrectionRecord::DEBIT);
});

it('cancels everything left, and nothing more', function () {
    $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));
    $storno = afinaCreditNote($this->invoice, 'ef-st-1', 8000, 1840, 'cancels');
    $cancel = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-1', 'EUR', relation: Correction::CANCELS, documentId: $storno));
    $position = ($this->position)();

    expect([$cancel->netMinor, count($cancel->lines), $cancel->lines[0]->baseDeltaMinor])->toBe([-9840, 1, -8000])
        ->and([$position->closed, $position->remainingMinor])->toBe([true, 0])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-2', 'EUR', relation: Correction::CANCELS))))
        ->toBe('exceeds_correctable');
});

it('keeps what is left unknown when a document of unknown effect stands beside a cancellation', function () {
    // A correcting invoice says nothing of its direction.
    $unknown = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7799', number: 'FA-2027-0099',
        links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($this->invoice, 'corrects')]))->document->id;
    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-1', 'EUR', [new CorrectionLine('23', -10000, -2300, 'S')], relation: Correction::CANCELS));
    $position = ($this->position)();

    expect([$position->closed, $position->remainingMinor, $position->remaining])->toBe([true, null, null])
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->code, $d->documentId], $position->duties(CorrectionDuty::REVIEW)))->toBe([['effect_unknown', $unknown]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-1', 1, 0))))->toBe('remaining_unknown')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-2', 'EUR', relation: Correction::CANCELS))))
        ->toBe('exceeds_correctable');

    // Once the unknown document is out of force, nothing is left.
    afinaDocRegistry()->transition($unknown, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $position = ($this->position)();

    expect([$position->closed, $position->remainingMinor, $position->duties(CorrectionDuty::REVIEW)])->toBe([true, 0, []]);
});

it('checks the lines given for a cancellation against what is left, and closes a document once', function () {
    $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));
    $cancel = fn (string $key, int $base, int $vat, string $relation = Correction::CANCELS): Correction => new Correction($this->invoice, 'efaktura', $key, 'EUR', [new CorrectionLine('23', -$base, -$vat, 'S')], relation: $relation);

    expect(afinaCorrectionRefused(fn () => $this->ledger->record($cancel('ef-st-1', 8001, 1840))))->toBe('exceeds_correctable')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record($cancel('ef-rp-1', 8000, 1841, Correction::REPLACES))))->toBe('exceeds_correctable')
        ->and($this->ledger->record($cancel('ef-st-2', 8000, 1840))->netMinor)->toBe(-9840)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record($cancel('ef-st-3', 1, 0))))->toBe('exceeds_correctable')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record($cancel('ef-rp-2', 1, 0, Correction::REPLACES))))->toBe('exceeds_correctable')
        ->and($this->ledger->record($cancel('ef-st-2', 8000, 1840))->netMinor)->toBe(-9840)
        ->and(($this->position)()->remainingMinor)->toBe(0);
});

it('refuses lines given for a cancellation that leave part of the document open', function () {
    $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));
    $lines = fn (int $base, int $vat): array => [new CorrectionLine('23', -$base, -$vat, 'S')];
    $partial = fn (string $key, string $relation = Correction::CANCELS): Correction => new Correction($this->invoice, 'efaktura', $key, 'EUR', $lines(4000, 920), relation: $relation);

    expect(afinaCorrectionRefused(fn () => $this->ledger->record($partial('ef-st-1'))))->toBe('remaining_not_covered')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reserve($partial('ef-st-2'))))->toBe('remaining_not_covered')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record($partial('ef-rp-1', Correction::REPLACES))))->toBe('remaining_not_covered')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-3', 'EUR', $lines(8000, 1839), relation: Correction::CANCELS))))
        ->toBe('remaining_not_covered')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-4', 'EUR', [new CorrectionLine('23', 100, 23, 'S')], relation: Correction::CANCELS))))
        ->toBe('remaining_not_covered')
        ->and([($this->position)()->closed, ($this->position)()->remainingMinor])->toBe([false, 9840])
        ->and($this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'ef-st-5', 'EUR', $lines(8000, 1840), relation: Correction::CANCELS))->netMinor)->toBe(-9840)
        ->and(($this->position)()->remainingMinor)->toBe(0);
});

it('checks each line whose original amounts the issuer told', function () {
    $line = static fn (int $base, int $vat, ?int $original = 4000): CorrectionLine => new CorrectionLine('23', -$base, -$vat, 'S', 'line-2', $original, $original === null ? null : $original * 23 / 100);
    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', [$line(3000, 690)]));

    expect(($this->position)()->lines['line-2|23|S'])->toMatchArray(['base_minor' => 1000, 'vat_minor' => 230])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', [$line(1001, 0)]))))->toBe('exceeds_correctable')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-3', 'EUR', [$line(10, 2, 5000)]))))->toBe('line_mismatch');

    // A line named without its original amounts is checked once they are known.
    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-4', 'EUR', [$line(1000, 230, null)]));

    expect(($this->position)()->lines['line-2|23|S'])->toMatchArray(['base_minor' => 0, 'vat_minor' => 0]);
});

it('refuses what does not belong to the original', function () {
    $draft = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7791', number: null, lifecycle: DocumentStatus::DRAFT))->document->id;
    $unlinked = afinaDocRegistry()->record(afinaDocInvoice(kind: LegalDocument::CREDIT_NOTE, externalId: 'ef-cn-9', number: 'DB-9', series: 'DB'))->document->id;
    $foreign = afinaCreditNote($this->invoice, 'ef-cn-8', 100, 23, issuerId: '2020999999');
    $other = afinaCorrectionRefund(afinaCorrectionPayment('77'), 100);
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 100, 23));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($draft, 'efaktura', 'x', 'EUR', [new CorrectionLine('23', -1, 0)]))))->toBe('original_not_issued')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction('nope', 'efaktura', 'x', 'EUR'))))->toBe('original_unknown')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'x', 'CZK', [new CorrectionLine('21', -1, 0)]))))->toBe('currency_mismatch')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-9', 'EUR', documentId: $unlinked))))->toBe('not_linked')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-8', 'EUR', documentId: $foreign))))->toBe('issuer_mismatch')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'y', 'EUR'))))->toBe('lines_required')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $other, 100, 'EUR'))))->toBe('refund_not_related')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, (string) Str::uuid(), 100, 'EUR'))))->toBe('refund_unknown')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle((string) Str::uuid(), new Settlement(Settlement::RETAINED, 'x', 1, 'EUR'))))->toBe('correction_unknown');
});

it('leaves the issued documents and their events as they were', function () {
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460);
    // afina_events is keyed by event_id; the others by id.
    $frozen = static fn (): array => array_map(static fn (string $t, string $key) => DB::table($t)->orderBy($key)->get()->map(static fn ($r) => (array) $r)->all(),
        ['afina_documents', 'afina_document_links', 'afina_document_statuses', 'afina_events'], ['id', 'id', 'id', 'event_id']);
    $before = $frozen();

    $credit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $note));
    $this->ledger->settle($credit->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-2027-0001', 2460, 'EUR', evidence: 'statement 2027-01'));
    ($this->position)();

    expect($frozen())->toBe($before);
});

it('gives packages one ledger from the service provider', function () {
    $app = Illuminate\Container\Container::getInstance();
    (new Elcreator\aFina\aFinaServiceProvider($app))->register();

    expect($app->make(CorrectionLedger::class))->toBe($app->make(CorrectionLedger::class))
        ->and($app->make(CorrectionQueries::class)->position($this->invoice)->remainingMinor)->toBe(12300);
});

it('refuses lines that differ from what the credit note says', function () {
    $reserved = $this->ledger->reserve(($this->credit)('ef-cn-1', 2000, 460));
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 4000, 920);

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460, documentId: $note))))->toBe('document_mismatch')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-2', 2000, 460, documentId: $note))))->toBe('document_mismatch')
        ->and($this->ledger->record(($this->credit)('ef-cn-2', 4000, 920, documentId: $note))->netMinor)->toBe(-4920)
        ->and((new CorrectionQueries())->find($reserved->id)->status)->toBe(CorrectionRecord::PENDING);
});

it('cannot tell what is left while the service shows a correction aFina does not hold', function () {
    afinaDocRegistry()->observe($this->invoice, DocumentObservation::followedBy(new ObservedBy('efaktura.poll', '2027-01-20T10:00:00.000Z'), 'corrects', 'ef-cn-77', 'DB-77'));
    $position = ($this->position)();

    expect($position->remainingMinor)->toBeNull()
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->code, $d->externalId], $position->duties))->toBe([['followed_unrecorded', 'ef-cn-77']])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-1', 1, 0))))->toBe('remaining_unknown');

    // A manager records it from the service, by the external route.
    $this->ledger->record(new Correction($this->invoice, 'manager', 'ef-cn-77', 'EUR', [new CorrectionLine('23', -1000, -230, 'S')],
        route: Correction::EXTERNAL, evidence: 'DB-77', actor: 'manager:7'));

    expect(($this->position)()->remainingMinor)->toBe(11070)
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1230]]);
});

it('keeps counting a correction whose credit note was cancelled later, for a person to look at', function () {
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460);
    $credit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $note));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $position = ($this->position)();

    expect($position->remainingMinor)->toBe(9840)
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->code, $d->correctionId], $position->duties))
        ->toBe([[CorrectionDuty::REVIEW, 'correcting_document_cancelled', $credit->id], [CorrectionDuty::SETTLE, null, $credit->id]]);
});

it('issues a correction only with its correcting document issued, never a draft or a cancelled one', function () {
    $draft = afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460, number: null, lifecycle: DocumentStatus::DRAFT);
    $cancelled = afinaCreditNote($this->invoice, 'ef-cn-2', 2000, 460);
    afinaDocRegistry()->transition($cancelled, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $draft))))->toBe('document_not_issued')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460))))->toBe('document_not_issued')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', documentId: $cancelled))))->toBe('document_not_issued')
        ->and(DB::table('afina_document_corrections')->count())->toBe(0)
        ->and(($this->position)()->remainingMinor)->toBe(12300);

    // Reserved with the draft: held, but issued only once the draft is.
    $reserved = $this->ledger->reserve(($this->credit)('ef-cn-1', 2000, 460, documentId: $draft));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460))))->toBe('document_not_issued')
        ->and(($this->duties)())->toBe([[CorrectionDuty::ISSUE, 2460]]);

    afinaDocRegistry()->transition($draft, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::ISSUED, '2027-01-22T08:00:00.000Z'));

    expect($this->ledger->record(($this->credit)('ef-cn-1', 2000, 460))->status)->toBe(CorrectionRecord::ISSUED)
        ->and($this->ledger->record(($this->credit)('ef-cn-1', 2000, 460))->id)->toBe($reserved->id)
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460]]);

    // An issued correction is given a document later only when that one is issued.
    $credit = $this->ledger->record(($this->credit)('ef-cn-3', 100, 23));
    $late = afinaCreditNote($this->invoice, 'ef-cn-3', 100, 23, number: null, lifecycle: DocumentStatus::DRAFT);

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-3', 100, 23, documentId: $late))))->toBe('document_not_issued')
        // Found by its key too: a person tells whether the draft is this correction.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-3', 100, 23))))->toBe('document_not_issued')
        ->and((new CorrectionQueries())->find($credit->id)->documentId)->toBeNull();
});

it('issues a correction reserved with a draft only at what the issued document says', function () {
    $draft = afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460, number: null, lifecycle: DocumentStatus::DRAFT);
    $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $draft));
    // The draft changes before it is issued.
    afinaCreditNote($this->invoice, 'ef-cn-1', 3000, 690, number: null, lifecycle: DocumentStatus::DRAFT);
    afinaDocRegistry()->transition($draft, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::ISSUED, '2027-01-22T08:00:00.000Z'));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR'))))->toBe('document_mismatch')
        ->and(($this->duties)())->toBe([[CorrectionDuty::ISSUE, 2460]]);
});

it('keeps two credit notes of an older package that together exceed the invoice, and asks a person', function () {
    afinaCreditNote($this->invoice, 'ef-cn-1', 8000, 1840);
    afinaCreditNote($this->invoice, 'ef-cn-2', 4000, 920);
    $position = ($this->position)();

    expect([$position->remainingMinor, count($position->documents)])->toBe([-2460, 2])
        ->and(($this->duties)())->toBe([[CorrectionDuty::RECORD, 9840], [CorrectionDuty::RECORD, 4920], [CorrectionDuty::REVIEW, 2460]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-3', 1, 0))))->toBe('exceeds_correctable');
});

it('replaces an invoice: everything left of it goes, the replacement is corrected on its own', function () {
    $this->ledger->record(($this->credit)('ef-cn-1', 2000, 460));
    $new = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7800', number: 'FA-2027-0100',
        links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($this->invoice, 'replaces')]))->document->id;
    $replaced = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-7800', 'EUR', relation: Correction::REPLACES, documentId: $new));

    expect([$replaced->relation, $replaced->netMinor, $replaced->documentId])->toBe([Correction::REPLACES, -9840, $new])
        ->and([($this->position)()->closed, ($this->position)()->remainingMinor])->toBe([true, 0])
        ->and((new CorrectionQueries())->position($new)->remainingMinor)->toBe(12300)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(($this->credit)('ef-cn-2', 1, 0))))->toBe('exceeds_correctable');
});

it('keeps one correcting document to one correction, and environments and currencies apart', function () {
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460);
    $credit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $note));
    $live = afinaDocRegistry()->record(afinaDocInvoice(environment: 'live', externalId: 'ef-9001', number: 'FA-2027-9001'))->document->id;
    $czk = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-9002', number: 'FA-2027-9002', totals: new DocumentTotals(new Money(10000, 'CZK')),
        links: [DocumentLink::order('scommerce', '43')]))->document->id;
    $liveRefund = afinaCorrectionRefund(DB::table('afina_payments')->insertGetId(['environment' => 'live', 'uuid' => (string) Str::uuid(),
        'create_operation_key' => 'checkout:live'] + (array) DB::table('afina_payments')->where('id', $this->payment)->first(['connection_id', 'provider', 'commerce_source',
        'order_local_type', 'order_local_id', 'context', 'amount_minor', 'currency', 'ledger_kind', 'status', 'captured_minor', 'created_at', 'updated_at'])), 2460);

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'other-key', 'EUR', documentId: $note))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::OFFSET, $live, 100, 'EUR'))))->toBe('offset_unknown')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::OFFSET, $czk, 100, 'EUR'))))->toBe('offset_unknown')
        // A refund of the same order number in the live environment belongs to another order.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $liveRefund, 2460, 'EUR'))))->toBe('refund_not_related')
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2460]]);
});

it('cannot tell what a credit note of several invoices took from each', function () {
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id;
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 2000, 460, links: [DocumentLink::order('scommerce', '42'),
        DocumentLink::document($this->invoice, 'corrects'), DocumentLink::document($other, 'corrects')]);

    expect(($this->position)()->remainingMinor)->toBeNull()
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $note))))->toBe('lines_required');

    // Each original's share, as the issuer split it.
    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', [new CorrectionLine('23', -1500, -345, 'S')], documentId: $note));
    $this->ledger->record(new Correction($other, 'efaktura', 'ef-cn-1', 'EUR', [new CorrectionLine('23', -500, -115, 'S')], documentId: $note));

    expect([($this->position)()->remainingMinor, (new CorrectionQueries())->position($other)->remainingMinor])->toBe([10455, 11685]);
});

/** An issued credit note correction of the invoice whose credit note the issuer voided afterwards. */
function afinaVoidedCredit(object $test, string $key, int $base, int $vat): CorrectionRecord
{
    $note = afinaCreditNote($test->invoice, $key, $base, $vat);
    $credit = $test->ledger->record(new Correction($test->invoice, 'efaktura', $key, 'EUR', documentId: $note, issuedOn: '2027-01-20', reasonCode: 'return'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));

    return $credit;
}

it('withdraws a correction whose credit note was voided, and counts its replacement only', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2000, 460);
    Carbon::setTestNow('2027-01-23 10:00:00');
    $withdrawn = $this->ledger->withdraw($credit->id, 'issuer_voided', 'manager:7');
    $position = ($this->position)();

    // Nothing is deleted: its lines, document, issue reason and actor stay; only its status says it no longer counts.
    expect([$withdrawn->status, $withdrawn->withdrawnReason, $withdrawn->withdrawnBy, $withdrawn->reasonCode, $withdrawn->documentId, $withdrawn->statusAt])
        ->toBe([CorrectionRecord::WITHDRAWN, 'issuer_voided', 'manager:7', 'return', $credit->documentId, '2027-01-23T10:00:00.000Z'])
        ->and($withdrawn->lines)->toEqual($credit->lines)
        ->and([$position->remainingMinor, $position->duties, count($position->corrections)])->toBe([12300, [], 1]);

    $note = afinaCreditNote($this->invoice, 'ef-cn-2', 2000, 460);
    $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', $credit->lines));
    $replacement = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', $credit->lines, documentId: $note));
    $position = ($this->position)();

    expect($position->remainingMinor)->toBe(9840)
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->correctionId], $position->duties))
        ->toBe([[CorrectionDuty::SETTLE, 2460, null, $replacement->id]]);

    Carbon::setTestNow('2027-01-24 10:00:00');
    $again = $this->ledger->withdraw($credit->id, 'issuer_voided', 'manager:8');

    expect($again)->toEqual($withdrawn)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->withdraw($credit->id, 'duplicate')))->toBe('conflict')
        // A withdrawn correction is not settled, and its key is not reported again.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-42', 1, 'EUR'))))->toBe('not_issued')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', $credit->lines))))->toBe('not_pending')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', $credit->lines))))->toBe('not_pending')
        ->and(($this->position)()->remainingMinor)->toBe(9840);
});

it('withdraws only an issued correction whose correcting document was cancelled', function () {
    $standing = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: afinaCreditNote($this->invoice, 'ef-cn-1', 1000, 230)));
    $external = $this->ledger->record(($this->credit)('ef-cn-2', 1000, 230, route: Correction::EXTERNAL, evidence: 'DB-2027-0007', actor: 'manager:7'));
    $pending = $this->ledger->reserve(($this->credit)('ef-cn-3', 1000, 230));
    $abandoned = $this->ledger->abandon($this->ledger->reserve(($this->credit)('ef-cn-4', 1000, 230))->id, 'issuer_refused');

    expect(afinaCorrectionRefused(fn () => $this->ledger->withdraw($standing->id, 'issuer_voided')))->toBe('document_not_cancelled')
        // Issued by hand without a correcting document in aFina: nothing tells that it was voided.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->withdraw($external->id, 'issuer_voided')))->toBe('document_not_cancelled')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->withdraw($pending->id, 'issuer_voided')))->toBe('not_issued')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->withdraw($abandoned->id, 'issuer_voided')))->toBe('not_issued')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->withdraw((string) Str::uuid(), 'issuer_voided')))->toBe('correction_unknown')
        ->and(fn () => $this->ledger->withdraw($standing->id, 'Issuer voided'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->ledger->withdraw($standing->id, 'issuer_voided', str_repeat('m', 65)))->toThrow(InvalidArgumentException::class)
        ->and(array_map(static fn (CorrectionRecord $r) => $r->status, ($this->position)()->corrections))
        ->toBe([CorrectionRecord::ISSUED, CorrectionRecord::ISSUED, CorrectionRecord::PENDING, CorrectionRecord::ABANDONED]);
});

it('keeps the settlements of a withdrawn correction, moves no money and asks a person where it belongs', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2000, 460);
    $refund = afinaCorrectionRefund($this->payment, 2000);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 2000, 'EUR'));
    $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-42', 460, 'EUR', actor: 'manager:7'));
    $money = ($this->money)();
    $events = DB::table('afina_events')->count();

    $withdrawn = $this->ledger->withdraw($credit->id, 'issuer_voided');
    $position = ($this->position)();

    expect(array_map(static fn (SettlementRecord $s) => [$s->kind, $s->amountMinor, $s->status], $withdrawn->settlements))
        ->toBe([[Settlement::REFUND, 2000, SettlementRecord::SETTLED], [Settlement::RETAINED, 460, SettlementRecord::SETTLED]])
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->correctionId, $d->documentId], $position->duties))
        ->toBe([[CorrectionDuty::REVIEW, 2460, 'withdrawn_settled', $credit->id, $credit->documentId]])
        ->and($position->remainingMinor)->toBe(12300)
        ->and(($this->money)())->toBe($money)
        ->and(DB::table('afina_events')->count())->toBe($events);
});

it('stores a withdrawal reason and actor of the widest size', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2000, 460);
    [$reason, $actor] = ['w' . str_repeat('x', 63), str_repeat('m', 64)];
    $this->ledger->withdraw($credit->id, $reason, $actor);
    $stored = (new CorrectionQueries())->find($credit->id);

    expect([$stored->withdrawnReason, $stored->withdrawnBy])->toBe([$reason, $actor]);
});

it('reopens a cancelled invoice when the cancelling document is voided and its correction withdrawn', function () {
    $storno = afinaCreditNote($this->invoice, 'ef-st-1', 10000, 2300, 'cancels');
    $cancel = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-1', 'EUR', relation: Correction::CANCELS, documentId: $storno));
    expect([($this->position)()->closed, ($this->position)()->remainingMinor])->toBe([true, 0]);

    afinaDocRegistry()->transition($storno, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $this->ledger->withdraw($cancel->id, 'issuer_voided');

    expect([($this->position)()->closed, ($this->position)()->remainingMinor])->toBe([false, 12300]);
});

it('marks a correction withdrawn with nothing settled, or only a failed refund, without a duty', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2000, 460);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, afinaCorrectionRefund($this->payment, 2460, 'pending'), 2460, 'EUR'));
    DB::table('afina_refunds')->update(['status' => 'failed']);
    $this->ledger->withdraw($credit->id, 'issuer_voided');

    expect(($this->position)()->duties)->toBe([]);
});

it('keeps the original amounts a withdrawn correction told, so a replacement cannot tell other ones', function () {
    $line = static fn (int $base, int $vat, int $original): CorrectionLine => new CorrectionLine('23', -$base, -$vat, 'S', 'line-2', $original, $original * 23 / 100);
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 3000, 690);
    $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', [$line(3000, 690, 4000)], documentId: $note, issuedOn: '2027-01-20'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $this->ledger->withdraw(($this->position)()->corrections[0]->id, 'issuer_voided');

    // The line was told as 4000: a replacement telling 8000 would credit more than the line ever held.
    expect(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', [$line(5000, 1150, 8000)]))))->toBe('line_mismatch')
        ->and(($this->position)()->lines['line-2|23|S'])->toMatchArray(['base_minor' => 4000, 'vat_minor' => 920])
        ->and($this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-3', 'EUR', [$line(4000, 920, 4000)]))->status)->toBe(CorrectionRecord::ISSUED);
});

it('counts a withdrawn debit as gone, and asks a person when what was credited on top of it is now too much', function () {
    $debitNote = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-dn-1', number: 'FA-2027-0002',
        links: [DocumentLink::order('scommerce', '42'), DocumentLink::document($this->invoice, 'corrects')]))->document->id;
    $debit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-dn-1', 'EUR', [new CorrectionLine('23', 1000, 230, 'S')], documentId: $debitNote));
    $this->ledger->record(($this->credit)('ef-cn-1', 11000, 2530));
    afinaDocRegistry()->transition($debitNote, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $this->ledger->withdraw($debit->id, 'issuer_voided');
    $position = ($this->position)();

    // The issuer voided it already: aFina records that and shows what it leaves, it does not refuse the fact.
    expect($position->remainingMinor)->toBe(-1230)
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], $position->duties))
        ->toBe([[CorrectionDuty::SETTLE, 13530, null], [CorrectionDuty::REVIEW, 1230, 'over_corrected']]);
});

it('swaps a voided credit note for its replacement in one call, or does neither', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 8000, 1840);
    $reserved = fn () => array_map(static fn (CorrectionRecord $r) => [$r->key, $r->status], ($this->position)()->corrections);

    // A replacement that does not fit leaves the voided correction issued.
    expect(afinaCorrectionRefused(fn () => $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 10000, 2301))))->toBe('exceeds_correctable')
        ->and(fn () => $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided',
            new Correction(afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id, 'efaktura', 'ef-cn-2', 'EUR', $credit->lines)))
        ->toThrow(InvalidArgumentException::class)
        ->and($reserved())->toBe([['ef-cn-1', CorrectionRecord::ISSUED]]);

    [$withdrawn, $replacement] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 8000, 1840), 'aZoho');
    [$withdrawnAgain, $replacementAgain] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 8000, 1840), 'aZoho');

    expect([$withdrawn->status, $withdrawn->withdrawnBy, $replacement->status])->toBe([CorrectionRecord::WITHDRAWN, 'aZoho', CorrectionRecord::PENDING])
        ->and([$withdrawnAgain->id, $replacementAgain->id])->toBe([$withdrawn->id, $replacement->id])
        ->and($reserved())->toBe([['ef-cn-1', CorrectionRecord::WITHDRAWN], ['ef-cn-2', CorrectionRecord::PENDING]])
        ->and(($this->position)()->remainingMinor)->toBe(2460)
        ->and(($this->duties)())->toBe([[CorrectionDuty::ISSUE, 9840]]);
});

it('lets a reserve that took the room first refuse the swap, and keeps the withdrawal already made', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 8000, 1840);
    $this->ledger->withdraw($credit->id, 'issuer_voided');
    // Another source reserves the room the voided credit note gave back.
    $this->ledger->reserve(new Correction($this->invoice, 'manager', 'refund-42', 'EUR', $credit->lines));

    expect(afinaCorrectionRefused(fn () => $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 8000, 1840))))->toBe('exceeds_correctable')
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->key, $r->status], ($this->position)()->corrections))
        ->toBe([['ef-cn-1', CorrectionRecord::WITHDRAWN], ['refund-42', CorrectionRecord::PENDING]]);
});

it('lets only one of a swap and a reserve in another database session take the room', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-corrections');
    afinaDocumentsWire(afinaBoot($file));

    try {
        $this->invoice = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
        $credit = afinaVoidedCredit($this, 'ef-cn-1', 8000, 1840);
        $competing = new Correction($this->invoice, 'manager', 'refund-42', 'EUR', $credit->lines);
        $peer = new CorrectionLedger(new CorrectionQueries('peer'), 'peer');
        $raced = null;

        // The peer tries while the swap holds the original's lock.
        DB::listen(function ($query) use (&$raced, $peer, $competing) {
            if ($raced === null && $query->connectionName === 'default' && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select * from afina_documents where id')) {
                try {
                    $raced = $peer->reserve($competing)->status;
                } catch (Throwable $e) {
                    // SQLite: the peer still sees the voided correction counted. A server: the peer waits on the lock and gives up.
                    $raced = $e instanceof CorrectionException ? $e->reason : (afinaIsLockTimeout($e) ? 'lock_timeout' : get_class($e) . ': ' . $e->getMessage());
                }
            }
        });

        [$withdrawn, $replacement] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 8000, 1840));
        $counted = DB::connection('peer')->table('afina_document_corrections')->whereIn('status', [CorrectionRecord::PENDING, CorrectionRecord::ISSUED])->pluck('correction_key')->all();

        // SQLite takes no row lock: the peer reads the voided correction still counted. A server makes it wait on the original.
        expect($raced)->toBe(DB::connection()->getDriverName() === 'sqlite' ? 'exceeds_correctable' : 'lock_timeout')
            ->and([$withdrawn->status, $replacement->status])->toBe([CorrectionRecord::WITHDRAWN, CorrectionRecord::PENDING])
            ->and($counted)->toBe(['ef-cn-2'])
            // Once the swap committed, the room is taken.
            ->and(afinaCorrectionRefused(fn () => $peer->reserve($competing)))->toBe('exceeds_correctable');
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

/** The invoice's order paid this much so far (0: not paid). */
function afinaCorrectionPaid(object $test, int $captured, string $status = 'captured'): void
{
    DB::table('afina_payments')->where('id', $test->payment)->update(['captured_minor' => $captured, 'status' => $status]);
}

it('applies a credit to the unpaid invoice it corrects, with no money moved and nothing left to settle', function () {
    afinaCorrectionPaid($this, 0, 'failed');
    $money = ($this->money)();
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 10000, 2300);
    $credit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', documentId: $note, reasonCode: 'order_cancelled'));
    $events = DB::table('afina_events')->count();

    expect(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 12300]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $note, 12300, 'EUR'))))->toBe('applied_not_original')
        // OFFSET still names another document only.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::OFFSET, $this->invoice, 12300, 'EUR'))))->toBe('offset_unknown');

    $applied = $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 12300, 'EUR', '2027-01-20', actor: 'efaktura'));

    expect([$applied->kind, $applied->ref, $applied->amountMinor, $applied->status])->toBe([Settlement::APPLIED, $this->invoice, 12300, SettlementRecord::SETTLED])
        ->and(($this->duties)())->toBe([])
        ->and(($this->position)()->remainingMinor)->toBe(0)
        // The same settlement again is the stored one; another amount is a conflict.
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 12300, 'EUR')))->toEqual($applied)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 12000, 'EUR'))))->toBe('conflict')
        ->and(($this->money)())->toBe($money)
        ->and(DB::table('afina_events')->count())->toBe($events)
        ->and(DB::table('afina_document_correction_settlements')->where('kind', Settlement::APPLIED)->count())->toBe(1);
});

it('applies a credit only up to what the invoice still had open, and settles the rest by refund', function () {
    afinaCorrectionPaid($this, 5000);
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 8000, 1840));

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 7301, 'EUR'))))->toBe('exceeds_open');

    $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 7300, 'EUR'));
    $refund = afinaCorrectionRefund($this->payment, 2540);

    // APPLIED is no money: the refund made for the rest is still unaccounted for until it settles the credit.
    expect(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2540], [CorrectionDuty::CORRECT, 2540]]);

    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 2540, 'EUR'));
    $second = $this->ledger->record(($this->credit)('ef-cn-2', 1000, 230));

    expect(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1230]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 1, 'EUR'))))->toBe('exceeds_open')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund, 1, 'EUR'))))->toBe('refund_exhausted');
});

it('counts what an earlier credit refunded, and two applied credits together never exceed what was open', function () {
    // Paid in full, then 1230 credited and refunded: nothing is open, though the payment is now 11070 net.
    $first = $this->ledger->record(($this->credit)('ef-cn-1', 1000, 230));
    $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, afinaCorrectionRefund($this->payment, 1230), 1230, 'EUR'));
    $second = $this->ledger->record(($this->credit)('ef-cn-2', 1000, 230));

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 1, 'EUR'))))->toBe('exceeds_open');

    afinaCorrectionPaid($this, 9000);
    $third = $this->ledger->record(($this->credit)('ef-cn-3', 3000, 690));
    $this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 1230, 'EUR'));

    // 12300, less 7770 paid net of the 1230 refunded, less the 1230 refunded for a credit, less 1230 applied: 2070.
    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($third->id, new Settlement(Settlement::APPLIED, $this->invoice, 2071, 'EUR'))))->toBe('exceeds_open')
        ->and($this->ledger->settle($third->id, new Settlement(Settlement::APPLIED, $this->invoice, 2070, 'EUR'))->amountMinor)->toBe(2070)
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1620]]);
});

it('counts an earlier credit kept for the customer or offset elsewhere, but not an offset debit, against what is open', function () {
    afinaCorrectionPaid($this, 5000);
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id;
    $first = $this->ledger->record(($this->credit)('ef-cn-1', 4000, 920));
    $this->ledger->settle($first->id, new Settlement(Settlement::RETAINED, 'balance-42', 2000, 'EUR'));
    $this->ledger->settle($first->id, new Settlement(Settlement::OFFSET, $other, 2920, 'EUR'));
    // A debit offset elsewhere raised what is owed, it lowers nothing here.
    $debit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-dn-1', 'EUR', [new CorrectionLine('23', 1000, 230, 'S')]));
    $this->ledger->settle($debit->id, new Settlement(Settlement::OFFSET, $other, 1230, 'EUR'));
    $second = $this->ledger->record(($this->credit)('ef-cn-2', 6000, 1380));

    // 12300, less 5000 paid, less the 4920 credit settled without money: 2380.
    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 2381, 'EUR'))))->toBe('exceeds_open')
        ->and($this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 2380, 'EUR'))->amountMinor)->toBe(2380);
});

it('does not tell the open amount when an external refund and another payment refund cannot be told apart', function () {
    $first = $this->ledger->record(($this->credit)('ef-cn-1', 1000, 230));
    $this->ledger->settle($first->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 1230, 'EUR', evidence: 'statement 2027-01'));
    $second = $this->ledger->record(($this->credit)('ef-cn-2', 3000, 690));
    afinaCorrectionPaid($this, 11000);
    $original = DB::table('afina_documents')->where('uuid', $this->invoice)->first();

    // 12300 less 11000 paid: 1300 open while no payment refund is shown.
    expect((new CorrectionQueries())->openMinor(DB::connection(), $original))->toBe(1300);

    // A refund of 500 shown by the payment may be the transfer or another one: the totals cannot say.
    afinaCorrectionRefund($this->payment, 500);

    expect((new CorrectionQueries())->openMinor(DB::connection(), $original))->toBeNull()
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 1, 'EUR'))))->toBe('open_unknown');
});

it('leaves an external refund the payment does not show out of the open amount twice', function () {
    $first = $this->ledger->record(($this->credit)('ef-cn-1', 1000, 230));
    $this->ledger->settle($first->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 1230, 'EUR', evidence: 'statement 2027-01'));
    $second = $this->ledger->record(($this->credit)('ef-cn-2', 3000, 690));
    afinaCorrectionPaid($this, 11000);

    // 12300, less 11000 paid: 1300 open; the transfer is not in the payment, so it lowers nothing again.
    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 1301, 'EUR'))))->toBe('exceeds_open')
        ->and($this->ledger->settle($second->id, new Settlement(Settlement::APPLIED, $this->invoice, 1300, 'EUR'))->amountMinor)->toBe(1300);
});

it('applies the rest of a credit later when more of the invoice is open, under its own ref', function () {
    afinaCorrectionPaid($this, 5000);
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 8000, 1840));
    $part = $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 4000, 'EUR'));
    // Refunded and not settled to any correction: that money reopens the invoice.
    afinaCorrectionRefund($this->payment, 1000);

    // 12300, less 4000 paid net, less 4000 applied: 4300.
    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 3000, 'EUR'))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice . '#2', 4301, 'EUR'))))->toBe('exceeds_open')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice . '#', 1, 'EUR'))))->toBe('applied_not_original')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice . ' #2', 1, 'EUR'))))->toBe('applied_not_original');

    $rest = $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice . '#2', 1840, 'EUR'));

    expect($rest->ref)->toBe($this->invoice . '#2')
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice . '#2', 1840, 'EUR')))->toEqual($rest)
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 4000, 'EUR')))->toEqual($part)
        // 5840 of 9840 so far; what the credit still holds is capped as for any settlement.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice . '#3', 2461, 'EUR'))))->toBe('exceeds_open');
});

it('asks a person when the invoice is paid after a credit was applied, and changes no amount', function () {
    afinaCorrectionPaid($this, 0, 'pending');
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 10000, 2300));
    $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 12300, 'EUR'));
    $money = ($this->money)();

    // The customer paid anyway.
    afinaCorrectionPaid($this, 12300);
    $position = ($this->position)();

    expect(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->correctionId], $position->duties))
        ->toBe([[CorrectionDuty::REVIEW, 12300, 'applied_then_paid', $credit->id]])
        ->and(array_map(static fn (SettlementRecord $s) => [$s->kind, $s->amountMinor], $position->corrections[0]->settlements))->toBe([[Settlement::APPLIED, 12300]])
        ->and($position->remainingMinor)->toBe(0)
        ->and(($this->money)())->toBe($money);

    // Once the manager refunded that payment, the review is gone; the refund itself still waits for a person.
    afinaCorrectionRefund($this->payment, 12300);

    expect(($this->duties)())->toBe([[CorrectionDuty::CORRECT, 12300]]);
});

it('refuses to apply a credit while what is open cannot be told, and never to a debit', function () {
    $credit = $this->ledger->record(($this->credit)('ef-cn-1', 1000, 230));
    afinaCorrectionPaid($this, 0, 'unknown');

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 1230, 'EUR'))))->toBe('open_unknown');

    afinaCorrectionPaid($this, 0, 'failed');
    DB::table('afina_payments')->where('id', $this->payment)->update(['currency' => 'CZK']);

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 1230, 'EUR'))))->toBe('open_unknown');

    DB::table('afina_payments')->where('id', $this->payment)->update(['currency' => 'EUR']);
    $debit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-dn-1', 'EUR', [new CorrectionLine('23', 1000, 230, 'S')]));

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($debit->id, new Settlement(Settlement::APPLIED, $this->invoice, 1230, 'EUR'))))->toBe('wrong_settlement')
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 1230, 'EUR'))->status)->toBe(SettlementRecord::SETTLED);

    // An original without totals or currency: nothing tells what is open.
    $row = DB::table('afina_documents')->where('uuid', $this->invoice)->first();

    expect((new CorrectionQueries())->openMinor(DB::connection(), (object) (['totals' => null] + (array) $row)))->toBeNull()
        ->and((new CorrectionQueries())->openMinor(DB::connection(), (object) (['currency' => null] + (array) $row)))->toBeNull()
        ->and((new CorrectionQueries())->openMinor(DB::connection(), $row))->toBe(11070);
});

it('no longer counts a credit applied by a withdrawn correction, so its replacement can be applied', function () {
    afinaCorrectionPaid($this, 0, 'failed');
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 10000, 2300);
    $this->ledger->settle($credit->id, new Settlement(Settlement::APPLIED, $this->invoice, 12300, 'EUR'));
    $this->ledger->withdraw($credit->id, 'issuer_voided');
    $note = afinaCreditNote($this->invoice, 'ef-cn-2', 10000, 2300);
    $replacement = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', documentId: $note));
    $this->ledger->settle($replacement->id, new Settlement(Settlement::APPLIED, $this->invoice, 12300, 'EUR'));

    expect(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], ($this->position)()->duties))
        ->toBe([[CorrectionDuty::REVIEW, 12300, 'withdrawn_settled']]);
});

it('no longer counts a refund held by a withdrawn correction, so its replacement can be applied', function () {
    // Paid in full, 3075 credited and refunded, then that credit note was voided: 3075 is owed on the invoice again.
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2500, 575);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, afinaCorrectionRefund($this->payment, 3075), 3075, 'EUR'));
    $this->ledger->withdraw($credit->id, 'issuer_voided');
    $note = afinaCreditNote($this->invoice, 'ef-cn-2', 2500, 575);
    $replacement = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', documentId: $note));

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($replacement->id, new Settlement(Settlement::APPLIED, $this->invoice, 3076, 'EUR'))))->toBe('exceeds_settleable')
        ->and($this->ledger->settle($replacement->id, new Settlement(Settlement::APPLIED, $this->invoice, 3075, 'EUR'))->status)->toBe(SettlementRecord::SETTLED)
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], ($this->position)()->duties))
        ->toBe([[CorrectionDuty::REVIEW, 3075, 'withdrawn_settled']]);
});

it('applies a cancellation of an invoice whose order has no payment at all', function () {
    DB::table('afina_payments')->where('id', $this->payment)->delete();
    $storno = afinaCreditNote($this->invoice, 'ef-st-1', 10000, 2300, 'cancels');
    $cancel = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-st-1', 'EUR', relation: Correction::CANCELS, documentId: $storno));

    expect(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 12300]])
        ->and($this->ledger->settle($cancel->id, new Settlement(Settlement::APPLIED, $this->invoice, 12300, 'EUR'))->amountMinor)->toBe(12300)
        ->and(($this->duties)())->toBe([])
        ->and([($this->position)()->closed, ($this->position)()->remainingMinor])->toBe([true, 0]);
});

it('counts a reserved credit note once while its document is recorded before the ledger hears of it', function () {
    $lines = [new CorrectionLine('23', -8130, -1870, 'S')];
    // The source's key is its refund; the credit note will get the issuer's own id.
    $reserved = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentExternalId: 'ef-cn-1'));
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 8130, 1870);
    $position = ($this->position)();

    expect($reserved->documentExternalId)->toBe('ef-cn-1')
        ->and([$position->remainingMinor, $position->documents, ($this->duties)()])->toBe([2300, [], [[CorrectionDuty::ISSUE, 10000]]]);

    // Another worker reserves the rest in that window: it fits.
    $rest = $this->ledger->reserve(new Correction($this->invoice, 'manager', 'refund-8', 'EUR', [new CorrectionLine('23', -1870, -430, 'S')]));
    // Recorded without documentId: the document of the stored external id is its own.
    $issued = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, issuedOn: '2027-01-20'));

    expect([$rest->status, $issued->id, $issued->status, $issued->documentId])->toBe([CorrectionRecord::PENDING, $reserved->id, CorrectionRecord::ISSUED, $note])
        ->and(($this->position)()->remainingMinor)->toBe(0)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reserve(new Correction($this->invoice, 'manager', 'refund-9', 'EUR', [new CorrectionLine('23', -1, 0, 'S')]))))->toBe('exceeds_correctable')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentExternalId: 'ef-cn-2'))))->toBe('conflict');
});

it('does not hide an expected document that changes other amounts than its reservation', function () {
    $reserved = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', [new CorrectionLine('23', -1000, -230, 'S')], documentExternalId: 'ef-cn-1'));
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 8130, 1870);
    $position = ($this->position)();

    expect($position->remainingMinor)->toBeNull()
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->code, $d->correctionId, $d->documentId], $position->duties(CorrectionDuty::REVIEW)))
        ->toBe([['expected_document_differs', $reserved->id, $note]])
        // Room the issued document took is not free for another worker.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reserve(new Correction($this->invoice, 'manager', 'refund-8', 'EUR', [new CorrectionLine('23', -1000, -230, 'S')]))))->toBe('remaining_unknown');

    [, $issued] = $this->ledger->reissue($reserved->id, 'issuer_amount', new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', [new CorrectionLine('23', -8130, -1870, 'S')], documentId: $note));

    expect([$issued->documentId, ($this->position)()->remainingMinor, ($this->position)()->duties(CorrectionDuty::REVIEW)])->toBe([$note, 2300, []]);
});

it('does not hide a document of another relation under the expected id, nor one under the key of other amounts', function () {
    $lines = [new CorrectionLine('23', -1000, -230, 'S')];
    $byRelation = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentExternalId: 'ef-cn-1'));
    // record() attaches the document under the key too, when no external id is expected.
    $byKey = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', $lines));
    $cancels = afinaCreditNote($this->invoice, 'ef-cn-1', 1000, 230, 'cancels');
    $other = afinaCreditNote($this->invoice, 'ef-cn-2', 2000, 460);

    expect(($this->position)()->remainingMinor)->toBeNull()
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->code, $d->correctionId, $d->documentId], ($this->position)()->duties(CorrectionDuty::REVIEW)))
        ->toBe([['expected_document_differs', $byRelation->id, $cancels], ['expected_document_differs', $byKey->id, $other]]);
});

it('still counts a document apart from a reservation that did not name its external id', function () {
    $lines = [new CorrectionLine('23', -8130, -1870, 'S')];
    $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines));
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 8130, 1870);

    expect(($this->position)()->documents)->toBe([$note])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reserve(new Correction($this->invoice, 'manager', 'refund-8', 'EUR', [new CorrectionLine('23', -1870, -430, 'S')]))))->toBe('exceeds_correctable');
});

it('skips a document of another source, and a followed one, under the expected external id', function () {
    $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', [new CorrectionLine('23', -1000, -230, 'S')], documentExternalId: 'ef-cn-1'));
    afinaDocRegistry()->observe($this->invoice, DocumentObservation::followedBy(new ObservedBy('efaktura.poll', '2027-01-20T10:00:00.000Z'), 'corrects', 'ef-cn-1', 'DB-1'));

    expect(($this->position)()->remainingMinor)->toBe(11070);

    $other = afinaCreditNote($this->invoice, 'ef-cn-1', 1000, 230, provider: 'fakturoid');

    expect(($this->position)()->documents)->toBe([$other]);
});

it('stores an expected external id of the widest size', function () {
    $id = str_repeat('e', 191);
    $reserved = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', [new CorrectionLine('23', -1000, -230, 'S')], documentExternalId: $id));

    expect((new CorrectionQueries())->find($reserved->id)->documentExternalId)->toBe($id)
        ->and(fn () => new Correction($this->invoice, 'efaktura', 'refund-8', 'EUR', documentExternalId: $id . 'e'))->toThrow(InvalidArgumentException::class);
});

/** The invoice cancelled by its issuer in place, as a non-payer's storno does, recorded the way the package records it. */
function afinaStornoInPlace(object $test, string $key = 'fk-storno-1', ?string $original = null): Correction
{
    return new Correction($original ?? $test->invoice, 'fakturoid', $key, 'EUR', relation: Correction::CANCELS, documentId: $original ?? $test->invoice,
        route: Correction::EXTERNAL, evidence: 'FA-2027-0001', actor: 'fakturoid', issuedOn: '2027-01-22');
}

it('records a storno that cancelled the invoice in place, and settles the refund it took back', function () {
    $refund = afinaCorrectionRefund($this->payment, 12300);
    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));

    expect(($this->duties)())->toBe([[CorrectionDuty::CORRECT, 12300]]);

    $storno = $this->ledger->record(afinaStornoInPlace($this));
    $position = ($this->position)();

    expect([$storno->status, $storno->documentId, $storno->inPlace(), $storno->netMinor, $storno->route])
        ->toBe([CorrectionRecord::ISSUED, $this->invoice, true, -12300, Correction::EXTERNAL])
        ->and([$position->closed, $position->remainingMinor])->toBe([true, 0])
        // The cancelled original is what it records: no review of a cancelled correcting document.
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 12300], [CorrectionDuty::CORRECT, 12300]]);

    $this->ledger->settle($storno->id, new Settlement(Settlement::REFUND, $refund, 12300, 'EUR', '2027-01-22'));

    expect(($this->position)()->duties)->toBe([])
        // Reported again it changes nothing; another storno of the same original is refused.
        ->and($this->ledger->record(afinaStornoInPlace($this))->id)->toBe($storno->id)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(afinaStornoInPlace($this, 'fk-storno-2'))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->withdraw($storno->id, 'issuer_voided')))->toBe('cancelled_in_place');
});

it('refuses a storno in place of an invoice still issued, of a draft, or reserved', function () {
    $draft = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: null, lifecycle: DocumentStatus::DRAFT))->document->id;

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(afinaStornoInPlace($this))))->toBe('original_not_cancelled')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(afinaStornoInPlace($this, original: $draft))))->toBe('original_not_issued');

    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));

    expect(afinaCorrectionRefused(fn () => $this->ledger->reserve(afinaStornoInPlace($this))))->toBe('in_place_not_reserved')
        ->and(DB::table('afina_document_corrections')->count())->toBe(0)
        // Only a cancellation by the external route, with its evidence, names the original as its own document.
        ->and(fn () => new Correction($this->invoice, 'fakturoid', 'k', 'EUR', documentId: $this->invoice, route: Correction::EXTERNAL, evidence: 'e', actor: 'a'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Correction($this->invoice, 'fakturoid', 'k', 'EUR', relation: Correction::CANCELS, documentId: $this->invoice))->toThrow(InvalidArgumentException::class);
});

it('issues a cancellation reserved before the issuer cancelled the invoice in place', function () {
    $reserved = $this->ledger->reserve(new Correction($this->invoice, 'fakturoid', 'fk-storno-1', 'EUR', relation: Correction::CANCELS));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(afinaStornoInPlace($this))))->toBe('original_not_cancelled');

    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $issued = $this->ledger->record(afinaStornoInPlace($this));

    expect([$issued->id, $issued->status, $issued->documentId, $issued->evidence])->toBe([$reserved->id, CorrectionRecord::ISSUED, $this->invoice, 'FA-2027-0001'])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 12300]]);
});

it('reissues a reservation at what the issuer issued, in one call', function () {
    $pending = $this->ledger->reserve(($this->credit)('fk-cn-1', 2000, 460));
    $note = afinaCreditNote($this->invoice, 'fk-cn-2', 1500, 345);
    $issued = new Correction($this->invoice, 'efaktura', 'fk-cn-2', 'EUR', documentId: $note, issuedOn: '2027-01-20');
    [$abandoned, $recorded] = $this->ledger->reissue($pending->id, 'issuer_amount', $issued);

    expect([$abandoned->id, $abandoned->status, $abandoned->reasonCode, $recorded->status, $recorded->netMinor, $recorded->documentId])
        ->toBe([$pending->id, CorrectionRecord::ABANDONED, 'issuer_amount', CorrectionRecord::ISSUED, -1845, $note])
        ->and(($this->position)()->remainingMinor)->toBe(10455)
        // A lost response: the same call again returns both as stored.
        ->and(array_map(static fn (CorrectionRecord $r) => [$r->id, $r->status], $this->ledger->reissue($pending->id, 'issuer_amount', $issued)))
        ->toBe([[$pending->id, CorrectionRecord::ABANDONED], [$recorded->id, CorrectionRecord::ISSUED]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reissue($pending->id, 'other_reason', $issued)))->toBe('not_pending')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->reissue($recorded->id, 'issuer_amount', ($this->credit)('fk-cn-3', 1, 0))))->toBe('not_pending')
        ->and(fn () => $this->ledger->reissue($pending->id, 'issuer_amount', ($this->credit)('fk-cn-1', 2000, 460)))->toThrow(InvalidArgumentException::class);
});

it('leaves the reservation pending when the reissued correction is refused or cannot be stored', function () {
    $pending = $this->ledger->reserve(($this->credit)('fk-cn-1', 2000, 460));
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id;

    expect(afinaCorrectionRefused(fn () => $this->ledger->reissue($pending->id, 'issuer_amount', ($this->credit)('fk-cn-2', 20000, 4600))))->toBe('exceeds_correctable')
        ->and(fn () => $this->ledger->reissue($pending->id, 'issuer_amount', new Correction($other, 'efaktura', 'fk-cn-2', 'EUR', [new CorrectionLine('23', -1, 0, 'S')])))
        ->toThrow(InvalidArgumentException::class);

    // The database fails after the abandon, on the insert of the new correction.
    $stop = afinaRefuseInserts('afina_document_corrections', 'correction_key', 'fk-cn-2');

    try {
        expect(fn () => $this->ledger->reissue($pending->id, 'issuer_amount', ($this->credit)('fk-cn-2', 1500, 345)))->toThrow(Illuminate\Database\QueryException::class);
    } finally {
        $stop();
    }

    $stored = (new CorrectionQueries())->find($pending->id);

    expect([$stored->status, $stored->reasonCode, DB::table('afina_document_corrections')->count()])->toBe([CorrectionRecord::PENDING, null, 1])
        ->and(($this->duties)())->toBe([[CorrectionDuty::ISSUE, 2460]]);
});

it('never takes an unrelated correction under the key as the reservation reissued', function () {
    $pending = $this->ledger->reserve(($this->credit)('fk-cn-1', 2000, 460));
    $unrelated = ($this->credit)('fk-cn-2', 1500, 345);
    $recorded = $this->ledger->record($unrelated);
    $remaining = ($this->position)()->remainingMinor;

    // A pending reservation is not abandoned for a correction recorded on its own.
    expect(afinaCorrectionRefused(fn () => $this->ledger->reissue($pending->id, 'issuer_amount', $unrelated)))->toBe('conflict')
        ->and((new CorrectionQueries())->find($pending->id)->status)->toBe(CorrectionRecord::PENDING)
        ->and(($this->position)()->remainingMinor)->toBe($remaining);

    // Nor does an abandoned one with the same reason count as reissued by it.
    $this->ledger->abandon($pending->id, 'issuer_amount');

    expect(afinaCorrectionRefused(fn () => $this->ledger->reissue($pending->id, 'issuer_amount', $unrelated)))->toBe('not_pending')
        ->and((new CorrectionQueries())->find($pending->id)->reissuedAs)->toBeNull();

    $next = $this->ledger->reserve(($this->credit)('fk-cn-3', 2000, 460));
    [$abandoned, $issued] = $this->ledger->reissue($next->id, 'issuer_amount', ($this->credit)('fk-cn-4', 1000, 230));

    expect([$abandoned->reissuedAs, $recorded->reissuedAs])->toBe([$issued->id, null]);
});

it('refuses a named document that is not the reservation\'s expected one', function () {
    $lines = [new CorrectionLine('23', -1000, -230, 'S')];
    $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentExternalId: 'ef-cn-1'));
    $expected = afinaCreditNote($this->invoice, 'ef-cn-1', 1000, 230);
    $wrong = afinaCreditNote($this->invoice, 'ef-cn-2', 1000, 230);
    $foreign = afinaCreditNote($this->invoice, 'ef-cn-1', 1000, 230, provider: 'fakturoid', number: 'FK-1');
    $remaining = ($this->position)()->remainingMinor;
    $record = fn (string $documentId, ?string $externalId = null) => afinaCorrectionRefused(fn () => $this->ledger->record(
        new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentId: $documentId, documentExternalId: $externalId)));

    expect([$record($wrong), $record($foreign), ($this->position)()->remainingMinor])->toBe(['conflict', 'conflict', $remaining])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'manager', 'refund-8', 'EUR', $lines,
            documentId: $wrong, documentExternalId: 'ef-cn-9'))))->toBe('conflict')
        ->and($record($expected))->toBe('accepted')
        ->and((new CorrectionQueries())->find($this->ledger->record(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines))->id)->documentId)->toBe($expected);
});

it('refuses an expected external id that contradicts the document already attached', function () {
    $lines = [new CorrectionLine('23', -1000, -230, 'S')];
    $note = afinaCreditNote($this->invoice, 'ef-cn-1', 1000, 230);
    $record = fn (?string $externalId) => new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentId: $note, documentExternalId: $externalId);
    $this->ledger->record($record(null));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentExternalId: 'ef-cn-9'))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record($record('ef-cn-9'))))->toBe('conflict')
        ->and($this->ledger->record(new Correction($this->invoice, 'efaktura', 'refund-7', 'EUR', $lines, documentExternalId: 'ef-cn-1'))->documentExternalId)->toBe('ef-cn-1');
});

it('refuses to issue a cancellation in place that expected a correcting document', function () {
    $this->ledger->reserve(new Correction($this->invoice, 'fakturoid', 'fk-storno-1', 'EUR', relation: Correction::CANCELS, documentExternalId: 'fk-st-1'));
    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));

    expect(afinaCorrectionRefused(fn () => $this->ledger->record(afinaStornoInPlace($this))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->record(new Correction($this->invoice, 'fakturoid', 'fk-storno-2', 'EUR', relation: Correction::CANCELS,
            documentId: $this->invoice, documentExternalId: 'fk-st-2', route: Correction::EXTERNAL, evidence: 'e', actor: 'a'))))->toBe('conflict');
});

it('tells whether the ledger is installed, and never throws', function () {
    $queries = new CorrectionQueries();

    expect($queries->installed())->toBeTrue()
        ->and((new CorrectionQueries('no_such_connection'))->installed())->toBeFalse();

    $schema = DB::connection()->getSchemaBuilder();
    // A column of a later migration not run yet: only a call that writes it fails.
    $schema->dropColumns('afina_document_corrections', ['document_external_id']);
    $reserved = $this->ledger->reserve(($this->credit)('ef-cn-1', 1000, 230));

    expect($queries->installed())->toBeTrue()
        ->and($queries->find($reserved->id)->documentExternalId)->toBeNull()
        ->and(fn () => $this->ledger->reserve(($this->credit)('ef-cn-2', 1000, 230, documentExternalId: 'x')))->toThrow(Illuminate\Database\QueryException::class);

    foreach (['afina_document_correction_settlements', 'afina_document_correction_lines', 'afina_document_corrections'] as $table) {
        $schema->drop($table);
    }

    expect($queries->installed())->toBeFalse();

    foreach (glob(afinaPath('database/migrations/*_afina_document_correction*.php')) as $file) {
        (require $file)->up();
    }

    expect($queries->installed())->toBeTrue();
});

it('settles a top-up of the same refund under a tagged ref, each part kept on its own', function () {
    $refund = afinaCorrectionRefund($this->payment, 9840);
    $credit = $this->ledger->record(($this->credit)('zoho-cn-1', 8000, 1840));
    $first = $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 8000, 'EUR', '2027-01-20', actor: 'manager:7'));

    // An approved difference: 18.40 of the same refund is not accounted for yet.
    expect(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1840], [CorrectionDuty::CORRECT, 1840]]);

    $top = $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund . '#topup-1', 1840, 'EUR', '2027-01-25', actor: 'zoho'));
    $second = $this->ledger->record(($this->credit)('zoho-cn-2', 1000, 230));

    expect([$top->kind, $top->ref, $top->amountMinor, $top->status, $top->settledOn, $top->actor])
        ->toBe([Settlement::REFUND, $refund . '#topup-1', 1840, SettlementRecord::SETTLED, '2027-01-25', 'zoho'])
        ->and(array_map(static fn (SettlementRecord $s) => [$s->ref, $s->amountMinor, $s->settledOn], (new CorrectionQueries())->find($credit->id)->settlements))
        ->toBe([[$refund, 8000, '2027-01-20'], [$refund . '#topup-1', 1840, '2027-01-25']])
        // Each part again is the stored one; another amount under either ref is refused as before.
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 8000, 'EUR'))->id)->toBe($first->id)
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund . '#topup-1', 1840, 'EUR'))->id)->toBe($top->id)
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 9840, 'EUR'))))->toBe('conflict')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund . '#topup-1', 2000, 'EUR'))))->toBe('conflict')
        // The refund is used up across its parts, also for another correction; a malformed tag names no refund.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund . '#2', 1, 'EUR'))))->toBe('refund_exhausted')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund, 1, 'EUR'))))->toBe('refund_exhausted')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund . '#a b', 1, 'EUR'))))->toBe('refund_unknown')
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund . '#', 1, 'EUR'))))->toBe('refund_unknown')
        // Only the refund's exact id: another spelling would escape its cap where ids compare without case.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, strtoupper($refund) . '#2', 1, 'EUR'))))->toBe('refund_unknown')
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1230]]);
});

it('caps a tagged part at what the correction owes, and voids it with its failed refund', function () {
    $refund = afinaCorrectionRefund($this->payment, 20000, 'pending');
    $credit = $this->ledger->record(($this->credit)('zoho-cn-1', 10000, 2300));
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 10000, 'EUR'));

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund . '#2', 2301, 'EUR'))))->toBe('exceeds_settleable')
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund . '#2', 2300, 'EUR'))->status)->toBe(SettlementRecord::PENDING);

    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);

    expect(array_map(static fn (SettlementRecord $s) => $s->status, (new CorrectionQueries())->find($credit->id)->settlements))
        ->toBe([SettlementRecord::VOID, SettlementRecord::VOID])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 12300]]);
});

it('settles the replacement of a voided credit note by the refund its withdrawn correction held', function () {
    $refund = afinaCorrectionRefund($this->payment, 9840);
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 8000, 1840);
    $held = $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 9840, 'EUR'));
    $this->ledger->withdraw($credit->id, 'issuer_voided');
    $note = afinaCreditNote($this->invoice, 'ef-cn-2', 8000, 1840);
    $replacement = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', documentId: $note));
    $settled = $this->ledger->settle($replacement->id, new Settlement(Settlement::REFUND, $refund, 9840, 'EUR'));
    $third = $this->ledger->record(($this->credit)('ef-cn-3', 100, 23));

    expect($settled->status)->toBe(SettlementRecord::SETTLED)
        // The withdrawn correction still shows what it held.
        ->and((new CorrectionQueries())->find($credit->id)->settlements)->toEqual([$held])
        // The replacement holds the refund now: nothing more of it is left.
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($third->id, new Settlement(Settlement::REFUND, $refund . '#3', 1, 'EUR'))))->toBe('refund_exhausted')
        ->and(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], ($this->position)()->duties))
        // The corrections that stand use the whole refund: nothing of it is left on the withdrawn one, linked to them or not.
        ->toBe([[CorrectionDuty::SETTLE, 123, null]]);
});

/** Kind, amount, code and refund of the duties of the test's invoice. */
function afinaCorrectionDuties(object $test): array
{
    return array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->refundId], ($test->position)()->duties);
}

/** Issues the reservation of that key with its credit note. */
function afinaIssueReserved(object $test, string $key, int $base, int $vat): CorrectionRecord
{
    return $test->ledger->record(new Correction($test->invoice, 'efaktura', $key, 'EUR', documentId: afinaCreditNote($test->invoice, $key, $base, $vat)));
}

it('closes the review of a withdrawn correction as far as the replacement reserved with it is settled by the same refund', function () {
    // 500 of a refund of 1000 settled a credit of 500; its replacement credits 300 only.
    $refund = afinaCorrectionRefund($this->payment, 1000);
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 407, 93);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
    [$withdrawn, $reserved] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 244, 56));

    expect($withdrawn->replacedBy)->toBe($reserved->id)
        ->and(($this->duties)())->toBe([[CorrectionDuty::REVIEW, 500], [CorrectionDuty::ISSUE, 300], [CorrectionDuty::CORRECT, 500]]);

    $replacement = afinaIssueReserved($this, 'ef-cn-2', 244, 56);
    $settlement = new Settlement(Settlement::REFUND, $refund . '#2', 300, 'EUR');
    $settled = $this->ledger->settle($replacement->id, $settlement);
    $held = (new CorrectionQueries())->find($credit->id);

    // The same part, so 200 is still held by the withdrawn one and exactly 500 is open: nothing is unknown.
    expect(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::REVIEW, 200, 'withdrawn_settled', null], [CorrectionDuty::CORRECT, 500, null, $refund]])
        ->and([$held->settledMinor(), $held->settlements[0]->freedMinor, $held->settlements[0]->heldMinor()])->toBe([500, 300, 200])
        // A retry returns the stored settlement and takes nothing over again.
        ->and($this->ledger->settle($replacement->id, $settlement))->toEqual($settled)
        ->and((new CorrectionQueries())->find($credit->id)->settlements[0]->freedMinor)->toBe(300)
        ->and(DB::table('afina_document_correction_moves')->count())->toBe(1);
});

it('leaves the review open when the replacement is settled by other money', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2500, 575);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, afinaCorrectionRefund($this->payment, 3075), 3075, 'EUR'));
    $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 2500, 575));
    $this->ledger->settle(afinaIssueReserved($this, 'ef-cn-2', 2500, 575)->id, new Settlement(Settlement::APPLIED, $this->invoice, 3075, 'EUR'));

    expect(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::REVIEW, 3075, 'withdrawn_settled', null]]);
});

it('takes over balances, documents and applied credits of the replaced correction too', function () {
    afinaCorrectionPaid($this, 0, 'failed');
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id;
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 1000, 230);
    $settlements = [new Settlement(Settlement::RETAINED, 'balance-42', 400, 'EUR'), new Settlement(Settlement::OFFSET, $other, 330, 'EUR'), new Settlement(Settlement::APPLIED, $this->invoice, 500, 'EUR')];
    $settle = fn (string $id) => array_map(fn (Settlement $s) => $this->ledger->settle($id, $s), $settlements);
    $settle($credit->id);
    $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 1000, 230));
    $replacement = afinaIssueReserved($this, 'ef-cn-2', 1000, 230);
    expect(($this->duties)())->toBe([[CorrectionDuty::REVIEW, 1230], [CorrectionDuty::SETTLE, 1230]]);
    $settle($replacement->id);

    expect(($this->duties)())->toBe([]);
});

it('follows replacements that were reissued, abandoned or withdrawn themselves', function () {
    $refund = afinaCorrectionRefund($this->payment, 1000);
    $first = afinaVoidedCredit($this, 'ef-cn-1', 407, 93);
    $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));

    // The first replacement is given up and another one reserved; that one is issued under another key.
    [, $given] = $this->ledger->withdrawAndReserve($first->id, 'issuer_voided', ($this->credit)('ef-cn-2', 407, 93));
    $this->ledger->abandon($given->id, 'issuer_refused');
    [$withdrawn, $next] = $this->ledger->withdrawAndReserve($first->id, 'issuer_voided', ($this->credit)('ef-cn-3', 407, 93));
    [, $second] = $this->ledger->reissue($next->id, 'issued_otherwise', new Correction($this->invoice, 'efaktura', 'ef-cn-4', 'EUR', documentId: afinaCreditNote($this->invoice, 'ef-cn-4', 407, 93)));
    $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));

    expect($withdrawn->replacedBy)->toBe($next->id)
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 500, null, $refund]]);

    // Voided again: what it took over is its own now, the first one holds nothing.
    afinaDocRegistry()->transition($second->documentId, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-25T08:00:00.000Z'));
    $this->ledger->withdrawAndReserve($second->id, 'issuer_voided', ($this->credit)('ef-cn-5', 407, 93));
    $third = afinaIssueReserved($this, 'ef-cn-5', 407, 93);
    $review = array_values(array_filter(($this->position)()->duties, static fn (CorrectionDuty $d) => $d->code === 'withdrawn_settled'));

    expect(array_map(static fn (CorrectionDuty $d) => [$d->correctionId, $d->amountMinor], $review))->toBe([[$second->id, 500]]);

    $this->ledger->settle($third->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));

    expect(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 500, null, $refund]]);
});

it('keeps the replacement named first while it counts', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2000, 460);
    [, $first] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 1000, 230));
    [$withdrawn] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-3', 1000, 230));

    expect($withdrawn->replacedBy)->toBe($first->id);
});

it('works as before until the migration of moves has run', function () {
    Schema::drop('afina_document_correction_moves');
    Schema::table('afina_document_correction_settlements', static fn ($t) => $t->dropIndex('afina_document_correction_settlements_refund'));
    Schema::table('afina_document_correction_settlements', static fn ($t) => $t->dropColumn(['refund_uuid', 'refund_minor', 'refund_linked_by']));
    Schema::table('afina_document_corrections', static fn ($t) => $t->dropColumn('replaced_by_id'));
    $refund = afinaCorrectionRefund($this->payment, 1000);
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 407, 93);
    $held = $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
    [$withdrawn] = $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 407, 93));
    $this->ledger->settle(afinaIssueReserved($this, 'ef-cn-2', 407, 93)->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));

    expect($withdrawn->replacedBy)->toBeNull()
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::REVIEW, 500, 'withdrawn_settled', null], [CorrectionDuty::REVIEW, null, 'refund_overlap_unknown', $refund]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->identifySettlement($held->id, $refund)))->toBe('not_installed');

    (require afinaPath('database/migrations/2027_01_16_000001_create_afina_document_correction_moves.php'))->up();

    expect((new CorrectionQueries())->find($credit->id)->replacedBy)->toBeNull();
});

it('holds the refund an external settlement turned out to be, so no correction is due for it', function () {
    $credit = $this->ledger->record(($this->credit)('fk-1', 3000, 690));
    $external = $this->ledger->settle($credit->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 3690, 'EUR', '2027-01-20', 'statement 2027-01', 'fakturoid'));
    $open = fn (): ?int => (new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first());
    afinaCorrectionPaid($this, 12300);
    $refund = afinaCorrectionRefund($this->payment, 4000);
    $money = ($this->money)();

    expect(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 4000, null, $refund]])
        ->and($open())->toBeNull();

    $linked = $this->ledger->identifySettlement($external->id, $refund, 'fakturoid');

    // Kind, ref, evidence and actor stay, so a retry of settle() still finds it; the rest of the refund stays open.
    expect([$linked->kind, $linked->ref, $linked->evidence, $linked->actor, $linked->identifiedAs, $linked->refundId()])
        ->toBe([Settlement::EXTERNAL_REFUND, 'bank-1', 'statement 2027-01', 'fakturoid', $refund, $refund])
        ->and($this->ledger->settle($credit->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 3690, 'EUR', evidence: 'statement 2027-01'))->id)->toBe($external->id)
        ->and($this->ledger->identifySettlement($external->id, $refund, 'manager:7'))->toEqual($linked)
        ->and(DB::table('afina_document_correction_settlements')->value('refund_linked_by'))->toBe('fakturoid')
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 310, null, $refund]])
        // 12300, less 8300 paid net of the refund, less the 3690 of it that settled the credit.
        ->and($open())->toBe(310)
        ->and(($this->money)())->toBe($money);

    // What it holds of the refund settles nothing else.
    $second = $this->ledger->record(($this->credit)('fk-2', 1000, 230));

    expect(afinaCorrectionRefused(fn () => $this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund, 311, 'EUR'))))->toBe('refund_exhausted')
        ->and($this->ledger->settle($second->id, new Settlement(Settlement::REFUND, $refund, 310, 'EUR'))->status)->toBe(SettlementRecord::SETTLED);
});

it('refuses to identify a settlement as a refund it cannot be', function () {
    $credit = $this->ledger->record(($this->credit)('fk-1', 3000, 690));
    $external = $this->ledger->settle($credit->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 2000, 'EUR', evidence: 'statement 2027-01'));
    $kept = $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-42', 100, 'EUR'));
    $refund = afinaCorrectionRefund($this->payment, 2000);
    $identify = fn (string $settlement, string $as): string => afinaCorrectionRefused(fn () => $this->ledger->identifySettlement($settlement, $as));

    expect($identify((string) Str::uuid(), $refund))->toBe('settlement_unknown')
        ->and($identify($kept->id, $refund))->toBe('wrong_settlement')
        ->and($identify($external->id, (string) Str::uuid()))->toBe('refund_unknown')
        ->and($identify($external->id, afinaCorrectionRefund($this->payment, 1999)))->toBe('refund_exhausted')
        ->and($identify($external->id, afinaCorrectionRefund($this->payment, 2000, 'failed')))->toBe('refund_failed')
        ->and($identify($external->id, afinaCorrectionRefund(afinaCorrectionPayment('43'), 2000)))->toBe('refund_not_related')
        ->and(fn () => $this->ledger->identifySettlement($external->id, $refund, str_repeat('m', 65)))->toThrow(InvalidArgumentException::class)
        ->and($identify($external->id, $refund))->toBe('accepted')
        ->and($identify($external->id, afinaCorrectionRefund($this->payment, 2000)))->toBe('conflict');

    // The refund failed: the money still went back outside aFina, and may be another refund.
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);

    expect((new CorrectionQueries())->find($credit->id)->settlements[0]->status)->toBe(SettlementRecord::SETTLED)
        ->and($identify($external->id, afinaCorrectionRefund($this->payment, 2000)))->toBe('accepted');
});

it('keeps an identified external refund with the replacement that takes it over', function () {
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2000, 460);
    $settlement = new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 2460, 'EUR', evidence: 'statement 2027-01');
    $external = $this->ledger->settle($credit->id, $settlement);
    $refund = afinaCorrectionRefund($this->payment, 2460);
    $this->ledger->identifySettlement($external->id, $refund, str_repeat('m', 64));
    $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)('ef-cn-2', 2000, 460));
    $taken = $this->ledger->settle(afinaIssueReserved($this, 'ef-cn-2', 2000, 460)->id, $settlement);

    expect($taken->identifiedAs)->toBe($refund)
        ->and(afinaCorrectionDuties($this))->toBe([]);
});

/** 500 returned outside aFina for a voided credit, identified as a refund (of that size unless told), and the replacement reserved for it. */
function afinaIdentifiedAndReplaced(object $test, int $base, int $vat, int $refunded = 500): array
{
    $credit = afinaVoidedCredit($test, 'ef-cn-1', 407, 93);
    $external = $test->ledger->settle($credit->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));
    $refund = afinaCorrectionRefund($test->payment, $refunded);
    $test->ledger->identifySettlement($external->id, $refund, 'fakturoid');
    $test->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($test->credit)('ef-cn-2', $base, $vat));

    return [$credit, $refund, afinaIssueReserved($test, 'ef-cn-2', $base, $vat)];
}

it('keeps the refund of an identified part when the replacement is settled by more money outside aFina', function () {
    [$old, $refund, $replacement] = afinaIdentifiedAndReplaced($this, 569, 131);
    afinaCorrectionPaid($this, 12300);
    $settlement = new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 700, 'EUR', evidence: 'statement 2027-01');
    $taken = $this->ledger->settle($replacement->id, $settlement);
    $third = $this->ledger->record(($this->credit)('ef-cn-3', 1000, 230));

    // 500 of the 700 is the refund: neither open for a correction nor for another settlement.
    expect([$taken->amountMinor, $taken->identifiedAs, $taken->identifiedMinor])->toBe([700, $refund, 500])
        ->and($this->ledger->settle($replacement->id, $settlement))->toEqual($taken)
        ->and((new CorrectionQueries())->find($old->id)->settlements[0]->heldMinor())->toBe(0)
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::SETTLE, 1230, null, null]])
        ->and(afinaCorrectionRefused(fn () => $this->ledger->settle($third->id, new Settlement(Settlement::REFUND, $refund, 1, 'EUR'))))->toBe('refund_exhausted')
        ->and(DB::table('afina_document_correction_settlements')->where('uuid', $taken->id)->value('refund_linked_by'))->toBe('fakturoid');

    // Voided in turn: a smaller replacement takes the identified part first, and the rest is still told apart.
    afinaDocRegistry()->transition($replacement->documentId, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-25T08:00:00.000Z'));
    $this->ledger->withdrawAndReserve($replacement->id, 'issuer_voided', ($this->credit)('ef-cn-4', 244, 56));
    $last = $this->ledger->settle(afinaIssueReserved($this, 'ef-cn-4', 244, 56)->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 300, 'EUR', evidence: 'statement 2027-01'));
    $held = (new CorrectionQueries())->find($replacement->id)->settlements[0];

    expect([$last->identifiedAs, $last->identifiedMinor, $held->heldMinor(), $held->heldRefundMinor()])->toBe([$refund, 300, 400, 200])
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::REVIEW, 400, 'withdrawn_settled', null], [CorrectionDuty::SETTLE, 1230, null, null]]);
});

it('leaves with the withdrawn correction what the replacement cannot take as the identified refund', function () {
    // Another credit used 200 of the refund meanwhile, so 300 of it is left for a replacement of the same size.
    [$old, $refund, $replacement] = afinaIdentifiedAndReplaced($this, 407, 93);
    $other = $this->ledger->record(($this->credit)('ef-cn-3', 163, 37));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 200, 'EUR'));
    $taken = $this->ledger->settle($replacement->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));
    $held = (new CorrectionQueries())->find($old->id)->settlements[0];

    expect([$taken->identifiedAs, $taken->identifiedMinor])->toBe([$refund, 300])
        ->and([$held->identifiedAs, $held->heldMinor(), $held->heldRefundMinor()])->toBe([$refund, 200, 200])
        // The corrections that stand use the refund up, once.
        ->and(afinaCorrectionDuties($this))->toBe([]);
});

it('leaves an identified settlement standing when other corrections use the refund up', function () {
    [$old, $refund, $replacement] = afinaIdentifiedAndReplaced($this, 407, 93);
    $other = $this->ledger->record(($this->credit)('ef-cn-3', 407, 93));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
    $taken = $this->ledger->settle($replacement->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));

    expect($taken->identifiedAs)->toBeNull()
        ->and((new CorrectionQueries())->find($old->id)->settlements[0]->heldMinor())->toBe(500)
        ->and(DB::table('afina_document_correction_moves')->count())->toBe(0)
        ->and(afinaCorrectionDuties($this))->toBe([]);
});

it('identifies no more of a larger replacement than was identified, also when the refund has more', function () {
    [$old, $refund, $replacement] = afinaIdentifiedAndReplaced($this, 569, 131, 700);
    $taken = $this->ledger->settle($replacement->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 700, 'EUR', evidence: 'statement 2027-01'));

    // Only 500 was told to be the refund: the other 200 of each stay apart, and a correction is due for those of the refund.
    expect([$taken->amountMinor, $taken->identifiedAs, $taken->identifiedMinor])->toBe([700, $refund, 500])
        ->and((new CorrectionQueries())->find($old->id)->settlements[0]->heldMinor())->toBe(0)
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 200, null, $refund]]);
});

it('does not count a refund as held once its settlement was taken over while the refund was failed', function () {
    [$old, $refund, $replacement] = afinaIdentifiedAndReplaced($this, 407, 93);
    afinaCorrectionPaid($this, 12300);
    $open = fn (): ?int => (new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first());
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);
    $taken = $this->ledger->settle($replacement->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'confirmed']);

    // No settlement holds the refund, and it may be the same money: a correction is due, and what is open is not known.
    expect($taken->identifiedAs)->toBeNull()
        ->and((new CorrectionQueries())->find($old->id)->settlements[0]->heldMinor())->toBe(0)
        ->and(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 500, null, $refund]])
        ->and($open())->toBeNull();

    $this->ledger->identifySettlement($taken->id, $refund);

    expect(afinaCorrectionDuties($this))->toBe([])->and($open())->toBe(0);
});

/**
 * What must hold for the identity of a refund, whatever happened:
 * - a settlement is identified for no more than identifySettlement() told and it took over as that refund, and holds no more
 *   of it than it holds at all: taking over never creates identity;
 * - what corrections that stand identified or settled of a refund never exceeds the refund (a withdrawn one holds nothing back);
 * - a failed refund closes no `withdrawn_settled` review;
 * - what no correction holds of a confirmed refund is due for a correction, for no less than that or with no amount.
 * The fifth, that settle() is never refused because of identity, is what the cases below ask of the replacement.
 */
function afinaAssertRefundIdentity(object $test, string $refund, string $identified): void
{
    $row = DB::table('afina_refunds')->where('uuid', $refund)->first();
    [$standing, $held, $withdrawn] = [0, 0, 0];

    foreach (($test->position)()->corrections as $c) {
        foreach ($c->settlements as $s) {
            $id = DB::table('afina_document_correction_settlements')->where('uuid', $s->id)->value('id');
            $in = DB::table('afina_document_correction_moves')->where('to_settlement_id', $id);
            $out = DB::table('afina_document_correction_moves')->where('from_settlement_id', $id);

            if ($s->kind === Settlement::EXTERNAL_REFUND) {
                expect($s->identifiedMinor)->toBe($s->id === $identified ? $s->amountMinor : (int) $in->sum('refund_minor'));
            }

            expect((int) $out->sum('amount_minor'))->toBeLessThanOrEqual($s->amountMinor)
                ->and((int) $out->sum('refund_minor'))->toBeLessThanOrEqual($s->refundMinor())
                ->and($s->heldRefundMinor())->toBeLessThanOrEqual($s->heldMinor());

            $standing += $c->status !== CorrectionRecord::WITHDRAWN && $s->refundId() === $refund ? $s->refundMinor() : 0;
            $withdrawn += $c->status === CorrectionRecord::WITHDRAWN ? $s->heldMinor() : 0;
            $held += $s->refundId() === $refund ? $s->heldRefundMinor() : 0;
        }
    }

    $duties = ($test->position)()->duties;
    $due = array_values(array_filter($duties, static fn (CorrectionDuty $d) => $d->refundId === $refund && $d->kind === CorrectionDuty::CORRECT));
    $unheld = $row->status === 'confirmed' ? (int) $row->amount_minor - $held : 0;

    expect($standing)->toBeLessThanOrEqual((int) $row->amount_minor);

    if ($unheld > 0) {
        expect($due)->toHaveCount(1)->and($due[0]->amountMinor ?? $unheld)->toBeGreaterThanOrEqual($unheld);
    }

    if ($row->status === 'failed') {
        expect(array_sum(array_map(static fn (CorrectionDuty $d) => $d->code === 'withdrawn_settled' ? $d->amountMinor : 0, $duties)))->toBe($withdrawn);
    }
}

it('keeps the identity of a refund within what was identified and is held', function (int $old, int $identified, int $new, int $spare, int $used, array $expected, string $status) {
    $vat = static fn (int $gross): array => [$gross - (int) round($gross * 23 / 123), (int) round($gross * 23 / 123)];
    $bank = static fn (int $amount) => new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', $amount, 'EUR', evidence: 'statement 2027-01');
    $replace = function (CorrectionRecord $credit, string $key, int $gross) use ($vat): CorrectionRecord {
        $this->ledger->withdrawAndReserve($credit->id, 'issuer_voided', ($this->credit)($key, ...$vat($gross)));

        return afinaIssueReserved($this, $key, ...$vat($gross));
    };
    afinaCorrectionPaid($this, 12300);
    $refund = afinaCorrectionRefund($this->payment, $identified + $spare);
    $set = static fn (string $to) => DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => $to]);
    $credit = afinaVoidedCredit($this, 'ef-cn-1', ...$vat($identified));
    $first = $this->ledger->settle($credit->id, $bank($identified));
    $this->ledger->identifySettlement($first->id, $refund);

    if ($old > $identified) {
        $credit = $replace($credit, 'ef-cn-2', $old);
        $this->ledger->settle($credit->id, $bank($old));
        afinaDocRegistry()->transition($credit->documentId, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-25T08:00:00.000Z'));
    }

    $replacement = $replace($credit, 'ef-cn-3', $new);

    if ($used > 0) {
        $this->ledger->settle($this->ledger->record(($this->credit)('ef-cn-4', ...$vat($used)))->id, new Settlement(Settlement::REFUND, $refund, $used, 'EUR'));
    }

    afinaAssertRefundIdentity($this, $refund, $first->id);
    in_array($status, ['failed before', 'failed for a while'], true) && $set('failed');
    $taken = $this->ledger->settle($replacement->id, $bank($new));
    $status === 'failed after' && $set('failed');
    $status === 'failed for a while' && $set('confirmed');
    afinaAssertRefundIdentity($this, $refund, $first->id);

    // Settled while the refund was failed, it is money of no refund, taken from all the withdrawn one held.
    [$part, $left, $leftOfRefund] = in_array($status, ['confirmed', 'failed after'], true) ? $expected : [0, max(0, $old - $new), min($identified, max(0, $old - $new))];
    $held = (new CorrectionQueries())->find($credit->id)->settlements[0];
    $usedUp = $used + $part >= $identified + $spare && in_array($status, ['confirmed', 'failed for a while'], true);
    $review = $left - ($usedUp ? $leftOfRefund : 0);

    expect([$taken->amountMinor, $taken->identifiedMinor, $taken->identifiedAs])->toBe([$new, $part, $part > 0 ? $refund : null])
        ->and([$held->heldMinor(), $held->heldRefundMinor()])->toBe([$left, $leftOfRefund])
        ->and(array_values(array_filter(afinaCorrectionDuties($this), static fn (array $d) => $d[2] === 'withdrawn_settled')))
        ->toBe($review > 0 ? [[CorrectionDuty::REVIEW, $review, 'withdrawn_settled', null]] : []);
})->with([
    // withdrawn, of it identified, replacement, refund left beyond that, used by another correction => identified part taken over, still held, of it the refund
    'same amount' => [500, 500, 500, 0, 0, [500, 0, 0]],
    'more' => [500, 500, 700, 0, 0, [500, 0, 0]],
    'more, and the refund has more' => [500, 500, 700, 200, 0, [500, 0, 0]],
    'less' => [500, 500, 300, 0, 0, [300, 200, 200]],
    'less, and the refund has more' => [500, 500, 300, 200, 0, [300, 200, 200]],
    'part identified, same amount' => [700, 500, 700, 0, 0, [500, 0, 0]],
    'part identified, same amount, and the refund has more' => [700, 500, 700, 200, 0, [500, 0, 0]],
    'part identified, more, and the refund has more' => [700, 500, 900, 400, 0, [500, 0, 0]],
    'part identified, a little less' => [700, 500, 600, 0, 0, [500, 100, 0]],
    'part identified, less than the part' => [700, 500, 300, 0, 0, [300, 400, 200]],
    'used in part' => [500, 500, 500, 0, 200, [300, 200, 200]],
    'more, used in part' => [500, 500, 700, 0, 200, [300, 200, 200]],
    'more, only the rest used' => [500, 500, 700, 200, 200, [500, 0, 0]],
    'used up' => [500, 500, 500, 0, 500, [0, 500, 500]],
    'part identified, used up' => [700, 500, 700, 0, 500, [0, 500, 500]],
    'part identified, used but for a part' => [700, 500, 700, 200, 600, [100, 400, 400]],
    'part identified, less, used but for a part' => [700, 500, 300, 0, 400, [100, 400, 400]],
])->with(['confirmed', 'failed before', 'failed after', 'failed for a while']);

it('does not count a refund as held by a settlement identified as another refund since', function () {
    [$old, $refund, $replacement] = afinaIdentifiedAndReplaced($this, 407, 93);
    $taken = $this->ledger->settle($replacement->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);
    $this->ledger->identifySettlement($taken->id, afinaCorrectionRefund($this->payment, 500));
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'confirmed']);

    expect(afinaCorrectionDuties($this))->toBe([[CorrectionDuty::CORRECT, 500, null, $refund]]);
});

it('counts a refund named by a withdrawn correction and its replacement once against the payments', function () {
    // 3075 refunded through aFina and named twice; 1000 more refunded and told as an external refund too.
    $refund = afinaCorrectionRefund($this->payment, 3075);
    $credit = afinaVoidedCredit($this, 'ef-cn-1', 2500, 575);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 3075, 'EUR'));
    $this->ledger->withdraw($credit->id, 'issuer_voided');
    $note = afinaCreditNote($this->invoice, 'ef-cn-2', 2500, 575);
    $replacement = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-2', 'EUR', documentId: $note));
    $this->ledger->settle($replacement->id, new Settlement(Settlement::REFUND, $refund, 3075, 'EUR'));
    afinaCorrectionRefund($this->payment, 1000);
    $other = $this->ledger->record(($this->credit)('ef-cn-3', 813, 187));
    $this->ledger->settle($other->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 1000, 'EUR', evidence: 'statement 2027-01'));

    // 4075 refunded in the totals, 3075 of it through aFina: whether the other 1000 is the external refund cannot be told.
    expect((new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first()))->toBeNull();
});

/** A refund of 1000 whose first 500 a withdrawn correction and its replacement both settled. */
function afinaPartlyHeldTwice(object $test): string
{
    $refund = afinaCorrectionRefund($test->payment, 1000);
    $credit = afinaVoidedCredit($test, 'ef-cn-1', 407, 93);
    $test->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
    $test->ledger->withdraw($credit->id, 'issuer_voided');
    $note = afinaCreditNote($test->invoice, 'ef-cn-2', 407, 93);
    $replacement = $test->ledger->record(new Correction($test->invoice, 'efaktura', 'ef-cn-2', 'EUR', documentId: $note));
    $test->ledger->settle($replacement->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));

    return $refund;
}

it('asks a person when a withdrawn correction and a standing one name a refund that they may fully hold', function () {
    $refund = afinaPartlyHeldTwice($this);

    // The two 500 are one part (a replacement) or two parts: whether 500 of the 1000 is open cannot be told.
    expect(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->refundId], ($this->position)()->duties))
        ->toBe([[CorrectionDuty::REVIEW, 500, 'withdrawn_settled', null], [CorrectionDuty::REVIEW, null, 'refund_overlap_unknown', $refund]]);
});

it('reports a correction due with no amount when corrections name a refund and some of it is open either way', function () {
    $refund = afinaCorrectionRefund($this->payment, 1000);

    foreach (['ef-cn-1', 'ef-cn-2'] as $key) {
        $credit = afinaVoidedCredit($this, $key, 244, 56);
        $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 300, 'EUR'));
        $this->ledger->withdraw($credit->id, 'issuer_voided');
    }

    // 300 once or 600 twice: at least 400 of the 1000 is open.
    expect(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->refundId], array_values(array_filter(($this->position)()->duties, static fn (CorrectionDuty $d) => $d->refundId !== null))))
        ->toBe([[CorrectionDuty::CORRECT, null, null, $refund]]);
});

it('does not tell the open amount when a partly settled refund is named twice and an external refund may be the rest', function () {
    afinaPartlyHeldTwice($this);
    $other = $this->ledger->record(($this->credit)('ef-cn-3', 407, 93));
    $this->ledger->settle($other->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));

    // 1000 refunded in the totals, only 500 of it tied to corrections: the other 500 may be the external refund.
    expect((new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first()))->toBeNull();
});

/** A refund of 1000 whose first 500 two successively withdrawn corrections both settled, with no correction standing. */
function afinaPartlyHeldByTwoWithdrawn(object $test): string
{
    $refund = afinaCorrectionRefund($test->payment, 1000);

    foreach (['ef-cn-1', 'ef-cn-2'] as $key) {
        $credit = afinaVoidedCredit($test, $key, 407, 93);
        $test->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
        $test->ledger->withdraw($credit->id, 'issuer_voided');
    }

    return $refund;
}

it('does not take separate withdrawn settlements of a refund for one part', function () {
    $refund = afinaPartlyHeldByTwoWithdrawn($this);

    // Two 500 may be two parts of the 1000: no correction due for a part that may not be open.
    expect(array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code, $d->refundId], array_values(array_filter(($this->position)()->duties, static fn (CorrectionDuty $d) => $d->refundId !== null))))
        ->toBe([[CorrectionDuty::REVIEW, null, 'refund_overlap_unknown', $refund]]);
});

it('looks up the settlements of a large history of refunds', function () {
    $refund = afinaCorrectionRefund($this->payment, 1000);

    for ($i = 0; $i < 1200; $i++) {
        afinaCorrectionRefund($this->payment, 1);
    }

    $credit = afinaVoidedCredit($this, 'ef-cn-1', 407, 93);
    $this->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));

    // One OR per refund would exceed the expression depth of SQLite (1000).
    $due = array_filter(($this->position)()->duties, static fn (CorrectionDuty $d) => $d->refundId === $refund);

    expect($due)->toHaveCount(1)->and(array_values($due)[0]->amountMinor)->toBe(500);
});

it('does not tell the open amount when several withdrawn corrections name a refund and an external refund may be the rest', function () {
    afinaPartlyHeldByTwoWithdrawn($this);
    $other = $this->ledger->record(($this->credit)('ef-cn-3', 407, 93));
    $this->ledger->settle($other->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 2027-01'));

    expect((new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first()))->toBeNull();
});

it('finds a correction by the aFina id of its correcting document', function () {
    $queries = new CorrectionQueries();
    $other = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-7782', number: 'FA-2027-0002'))->document->id;
    $shared = afinaCreditNote($this->invoice, 'ef-cn-9', 2000, 460, links: [DocumentLink::order('scommerce', '42'),
        DocumentLink::document($this->invoice, 'corrects'), DocumentLink::document($other, 'corrects')]);
    $mine = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-9', 'EUR', [new CorrectionLine('23', -1500, -345, 'S')], documentId: $shared));

    // One correction so far: found without naming the original.
    expect($queries->forDocument($shared)?->id)->toBe($mine->id);

    $theirs = $this->ledger->record(new Correction($other, 'efaktura', 'ef-cn-9', 'EUR', [new CorrectionLine('23', -500, -115, 'S')], documentId: $shared));
    $voided = afinaVoidedCredit($this, 'ef-cn-1', 1000, 230);
    $this->ledger->withdraw($voided->id, 'issuer_voided');

    expect(afinaCorrectionRefused(fn () => $queries->forDocument($shared)))->toBe('document_ambiguous')
        ->and([$queries->forDocument($shared, $this->invoice)?->id, $queries->forDocument($shared, $other)?->id])->toBe([$mine->id, $theirs->id])
        ->and($queries->forDocument($voided->documentId)?->status)->toBe(CorrectionRecord::WITHDRAWN)
        ->and($queries->forDocument($voided->documentId, $other))->toBeNull()
        ->and($queries->forDocument($shared, (string) Str::uuid()))->toBeNull()
        ->and($queries->forDocument((string) Str::uuid()))->toBeNull()
        // A document that corrects nothing, such as the invoice itself until it is cancelled in place.
        ->and($queries->forDocument($this->invoice))->toBeNull();
});

it('finds a cancellation in place by the cancelled original itself', function () {
    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-22T08:00:00.000Z'));
    $storno = $this->ledger->record(afinaStornoInPlace($this));

    expect((new CorrectionQueries())->forDocument($this->invoice)?->id)->toBe($storno->id);
});
