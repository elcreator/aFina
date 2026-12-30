<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\CorrectionAdmin;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot());
    afinaDecisionSetup($this);
    $this->money = static fn (): array => array_map(static fn (string $t) => DB::table($t)->count(), ['afina_refunds', 'afina_refund_requests', 'afina_operations', 'afina_events', 'afina_transactions']);
    $this->admin = static function (array $permissions = [Permissions::VIEW, Permissions::REFUND], string $channel = Access::MANAGER): CorrectionAdmin {
        afinaMcpAs(AFINA_MCP_MANAGER, $permissions);

        return (new Operations(Container::getInstance(), Access::current($channel)))->correctionAdmin();
    };
    $this->page = static function (array $permissions = [Permissions::VIEW, Permissions::REFUND]): string {
        afinaMcpAs(AFINA_MCP_MANAGER, $permissions);

        return (string) afinaManagerGet(['tab' => 'documents', 'number' => 'FA-2027-0001'])->getContent();
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

/** An issued invoice of order 42 over 123.00, paid in full, and what the tests ask of it. */
function afinaDecisionSetup(object $test): void
{
    $test->invoice = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $test->ledger = new CorrectionLedger();
    $test->decisions = new CorrectionDecisions();
    $test->payment = DB::table('afina_payments')->insertGetId([
        'uuid' => (string) Str::uuid(), 'connection_id' => (string) Str::uuid(), 'provider' => 'mock', 'environment' => 'test',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '42', 'context' => '{}',
        'amount_minor' => 12300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300,
        'create_operation_key' => 'checkout:' . Str::uuid(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $test->duties = fn (): array => array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], (new CorrectionQueries())->position($test->invoice)->duties);
    $test->seen = fn (string $id): string => $test->decisions->options($test->invoice)[$id]['seen'] ?? 'gone';
    $test->find = fn (string $id): CorrectionRecord => (new CorrectionQueries())->find($id);
}

function afinaDecisionRefund(int $paymentId, int $amount, string $status = 'confirmed'): string
{
    $uuid = (string) Str::uuid();
    DB::table('afina_refunds')->insert(['uuid' => $uuid, 'payment_id' => $paymentId, 'parent_fact_id' => (string) Str::uuid(), 'amount_minor' => $amount,
        'currency' => 'EUR', 'status' => $status, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $status === 'confirmed' && DB::table('afina_payments')->where('id', $paymentId)->increment('refunded_minor', $amount);

    return $uuid;
}

function afinaDecisionNote(string $invoiceId, string $externalId, int $base, int $vat, mixed ...$override): string
{
    return afinaDocRegistry()->record(afinaDocInvoice(...$override + [
        'kind' => LegalDocument::CREDIT_NOTE, 'externalId' => $externalId, 'series' => 'DB', 'number' => 'DB-' . $externalId,
        'totals' => new DocumentTotals(new Money($base + $vat, 'EUR'), new Money($base, 'EUR'), new Money($vat, 'EUR'),
            [['rate' => '23', 'base_minor' => $base, 'vat_minor' => $vat, 'category' => 'S']]),
        'links' => [DocumentLink::order('scommerce', '42'), DocumentLink::document($invoiceId, 'corrects')],
    ]))->document->id;
}

function afinaDecisionCredit(object $test, string $key, int $base, int $vat, mixed ...$more): Correction
{
    return new Correction($test->invoice, 'efaktura', $key, 'EUR', [new CorrectionLine('23', -$base, -$vat, 'S')], ...$more);
}

/** The stable code of a refusal, or `accepted`. */
function afinaDecisionRefused(Closure $call): string
{
    try {
        $call();
    } catch (CorrectionException $e) {
        return $e->reason;
    } catch (AdminFailure $e) {
        return $e->extra['refusal'] ?? $e->error;
    }

    return 'accepted';
}

it('tells when a refund that can settle a credit was recorded, before and after the migration of its seconds', function (array $row) {
    afinaSiteZone('Europe/Bratislava');

    try {
        $refund = afinaDecisionRefund($this->payment, 3000);
        DB::table('afina_refunds')->where('uuid', $refund)->update($row + ['created_at' => '2027-01-01 00:30:00']);
        $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));

        expect($this->decisions->options($this->invoice)[$credit->id]['settle']['refunds'][0]['created_at'])->toBe('2026-12-31T23:30:00.000Z');
    } finally {
        afinaSiteZone(null);
    }
})->with([
    'local time only' => [[]],
    'with seconds, of a website that moved' => [['created_ts' => 1798759800, 'day_zone' => 'America/New_York', 'created_at' => '2026-12-31 18:30:00']],
]);

it('settles a credit with a refund made through aFina, which moves no money', function () {
    $refund = afinaDecisionRefund($this->payment, 3000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $before = ($this->money)();
    $done = ($this->admin)()->settle(['correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'refund', 'refund' => $refund, 'confirm' => '1']);
    $settlement = ($this->find)($credit->id)->settlements[0];

    expect($done['settlement'])->toMatchArray(['kind' => Settlement::REFUND, 'amount_minor' => 3000])
        ->and([$settlement->ref, $settlement->amountMinor, $settlement->actor])->toBe([$refund, 3000, 'manager:5'])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1920, null]])
        ->and(($this->money)())->toBe($before)
        // The reason was left out: NULL, never a filler.
        ->and($this->decisions->history([$credit->id])[$credit->id])->toHaveCount(1)
        ->and($this->decisions->history([$credit->id])[$credit->id][0])->toMatchArray(['action' => 'settle', 'amount_minor' => 3000, 'note' => null, 'actor' => 'manager:5'])
        // The refund is used up: it is offered no more.
        ->and($this->decisions->options($this->invoice)[$credit->id]['settle']['refunds'])->toBe([]);
});

it('offers what the standing corrections left of a confirmed refund, and settles a second part under its own ref', function () {
    $refund = afinaDecisionRefund($this->payment, 6000);
    afinaDecisionRefund($this->payment, 500, 'pending');
    $first = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $second = $this->ledger->record(afinaDecisionCredit($this, 'cn-2', 2000, 460));
    $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $refund, 4000, 'EUR'));
    $offered = static fn (array $options): array => array_map(static fn (array $r) => [$r['id'], $r['left_minor'], $r['settles_minor']], $options['settle']['refunds']);
    $options = $this->decisions->options($this->invoice);
    $this->decisions->settleWithRefund($first->id, $refund, $options[$first->id]['seen'], 'manager:7');

    expect($offered($options[$first->id]))->toBe([[$refund, 2000, 920]])
        ->and($offered($options[$second->id]))->toBe([[$refund, 2000, 2000]])
        ->and(array_map(static fn ($s) => [$s->ref, $s->amountMinor], ($this->find)($first->id)->settlements))->toBe([[$refund, 4000], [$refund . '#2', 920]])
        ->and($offered($this->decisions->options($this->invoice)[$second->id]))->toBe([[$refund, 1080, 1080]]);
});

it('settles a credit with money returned elsewhere, with a day and evidence, up to what is open', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $args = fn (array $more = []): array => $more + ['correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'outside', 'amount' => '20.00',
        'settled_on' => '2027-01-14', 'evidence' => 'Statement 1/2027, line 4', 'reason' => 'agreed by phone', 'confirm' => '1'];
    $admin = ($this->admin)();

    expect(afinaDecisionRefused(fn () => $admin->settle($args(['amount' => '49.21']))))->toBe('exceeds_settleable')
        ->and(fn () => $admin->settle($args(['amount' => '0'])))->toThrow(AdminFailure::class, 'above zero')
        ->and(fn () => $admin->settle($args(['amount' => '1.234'])))->toThrow(AdminFailure::class, 'above zero')
        ->and(fn () => $admin->settle($args(['settled_on' => '2027-02-30'])))->toThrow(AdminFailure::class, 'YYYY-MM-DD')
        ->and(fn () => $admin->settle($args(['evidence' => ' '])))->toThrow(AdminFailure::class, 'evidence is required')
        ->and(fn () => $admin->settle($args(['with' => 'cash'])))->toThrow(AdminFailure::class, 'one of')
        ->and(fn () => $admin->settle($args(['confirm' => ''])))->toThrow(AdminFailure::class, 'Confirm')
        ->and(($this->find)($credit->id)->settlements)->toBe([]);

    $admin->settle($args());
    $settlement = ($this->find)($credit->id)->settlements[0];

    expect([$settlement->kind, $settlement->amountMinor, $settlement->settledOn, $settlement->evidence, $settlement->actor])
        ->toBe([Settlement::EXTERNAL_REFUND, 2000, '2027-01-14', 'Statement 1/2027, line 4', 'manager:5'])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2920, null]])
        // The same proof again would count one refund twice.
        ->and(afinaDecisionRefused(fn () => $admin->settle($args())))->toBe('already_recorded')
        ->and($this->decisions->history([$credit->id])[$credit->id])->toHaveCount(1);
});

it('applies a credit to what its own unpaid document had open, and offers it only then', function () {
    $paid = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));

    expect($this->decisions->options($this->invoice)[$paid->id]['settle']['applies_minor'])->toBe(0)
        ->and(afinaDecisionRefused(fn () => $this->decisions->applyToDocument($paid->id, ($this->seen)($paid->id), 'manager:7')))->toBe('exceeds_open');

    DB::table('afina_payments')->update(['captured_minor' => 10000]);
    ($this->admin)()->settle(['correction' => $paid->id, 'seen' => ($this->seen)($paid->id), 'with' => 'applied', 'confirm' => '1']);

    expect(array_map(static fn ($s) => [$s->kind, $s->ref, $s->amountMinor], ($this->find)($paid->id)->settlements))->toBe([[Settlement::APPLIED, $this->invoice, 2300]])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2620, null]]);
});

it('records a blocked reservation as issued by hand, by the number of the document aFina holds', function () {
    // The package named itself on its reservation: the person who issued it by hand is recorded all the same.
    $reserved = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 2000, 460, actor: 'efaktura', evidence: 'queue 9'));
    $this->ledger->block($reserved->id, 'second_correction_unsupported');
    $admin = ($this->admin)();
    $record = fn (string $number) => $admin->record(['correction' => $reserved->id, 'seen' => ($this->seen)($reserved->id), 'number' => $number,
        'evidence' => 'Issued in the service on 2027-01-15', 'confirm' => '1']);
    afinaDecisionNote($this->invoice, 'other', 100, 23);
    afinaDecisionNote($this->invoice, 'elsewhere', 2000, 460, links: [DocumentLink::order('scommerce', '42')]);

    expect(afinaDecisionRefused(fn () => $record('DB-none')))->toBe('document_unknown')
        ->and(afinaDecisionRefused(fn () => $record('DB-elsewhere')))->toBe('not_linked')
        ->and(afinaDecisionRefused(fn () => $record('DB-other')))->toBe('document_mismatch')
        ->and(($this->find)($reserved->id)->status)->toBe(CorrectionRecord::PENDING);

    $note = afinaDecisionNote($this->invoice, 'cn-hand', 2000, 460);
    $known = array_column($this->decisions->options($this->invoice)[$reserved->id]['record']['documents'], 'number');
    $record('DB-cn-hand');
    $issued = ($this->find)($reserved->id);

    expect($known)->toBe(['DB-other', 'DB-cn-hand'])
        ->and([$issued->status, $issued->route, $issued->documentId, $issued->issuedOn, $issued->blockedCode, $issued->actor, $issued->evidence])
        ->toBe([CorrectionRecord::ISSUED, Correction::EXTERNAL, $note, '2027-01-15', null, 'manager:5', 'Issued in the service on 2027-01-15'])
        ->and($this->decisions->history([$reserved->id])[$reserved->id][0])->toMatchArray(['action' => 'record', 'amount_minor' => 2460, 'actor' => 'manager:5']);
});

it('does not guess between two linked documents with one number', function () {
    $reserved = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 2000, 460));
    $this->ledger->block($reserved->id, 'credit_note_limit');

    foreach (['a', 'b'] as $series) {
        afinaDecisionNote($this->invoice, 'cn-' . $series, 2000, 460, series: $series, number: 'SAME-1');
    }

    expect(afinaDecisionRefused(fn () => $this->decisions->recordIssued($reserved->id, 'SAME-1', 'proof', ($this->seen)($reserved->id), 'manager:7')))->toBe('number_ambiguous');
});

it('records a reserved cancellation when the issuer cancelled the document in place', function () {
    $reserved = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'storno-1', 'EUR', relation: Correction::CANCELS));
    $this->ledger->block($reserved->id, 'cancel_unsupported');
    $record = fn () => $this->decisions->recordIssued($reserved->id, 'FA-2027-0001', 'cancelled in the service', ($this->seen)($reserved->id), 'manager:7');

    expect(afinaDecisionRefused($record))->toBe('original_not_cancelled');

    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    expect($record()->inPlace())->toBeTrue()
        ->and(($this->find)($reserved->id)->status)->toBe(CorrectionRecord::ISSUED);
});

it('releases a blocked reservation only, with a reason of the list, so its amount can be corrected again', function () {
    $reserved = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 10000, 2300));
    $admin = ($this->admin)();
    $abandon = fn (string $code = 'no_correction_due') => $admin->abandon(['correction' => $reserved->id, 'seen' => ($this->seen)($reserved->id), 'reason_code' => $code,
        'reason' => 'Goodwill, see ticket 17', 'confirm' => '1']);

    expect(afinaDecisionRefused($abandon))->toBe('not_blocked');

    $this->ledger->block($reserved->id, 'credit_note_limit');

    expect(fn () => $abandon('because'))->toThrow(AdminFailure::class, 'reason_code is one of')
        ->and($abandon()['status'])->toBe(CorrectionRecord::ABANDONED)
        ->and(($this->find)($reserved->id)->reasonCode)->toBe('no_correction_due')
        ->and((new CorrectionQueries())->position($this->invoice)->remainingMinor)->toBe(12300)
        ->and(($this->duties)())->toBe([])
        ->and($this->decisions->history([$reserved->id])[$reserved->id][0])->toMatchArray(['action' => 'abandon', 'reason_code' => 'no_correction_due', 'note' => 'Goodwill, see ticket 17', 'actor' => 'manager:5']);
});

it('refuses a decision without afina_refund, and any decision of an agent', function () {
    $refund = afinaDecisionRefund($this->payment, 4920);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $args = ['correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'refund', 'refund' => $refund, 'confirm' => '1'];

    foreach (['settle', 'record', 'abandon', 'move', 'release'] as $action) {
        expect(afinaDecisionRefused(fn () => ($this->admin)([Permissions::VIEW, Permissions::MANAGE, Permissions::DOCUMENTS])->{$action}($args)))->toBe('forbidden')
            ->and(fn () => ($this->admin)([Permissions::VIEW, Permissions::REFUND], Access::MCP)->{$action}($args))->toThrow(AdminFailure::class, 'Only a person');
    }

    expect(($this->find)($credit->id)->settlements)->toBe([]);
});

it('refuses a decision from a page shown before the correction changed', function () {
    $refund = afinaDecisionRefund($this->payment, 3000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $seen = ($this->seen)($credit->id);
    $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-42', 1000, 'EUR'));

    expect(afinaDecisionRefused(fn () => $this->decisions->settleWithRefund($credit->id, $refund, $seen, 'manager:7')))->toBe('changed')
        ->and(afinaDecisionRefused(fn () => $this->decisions->settleOutside($credit->id, 100, '2027-01-14', 'proof', $seen, 'manager:7')))->toBe('changed');

    // Another correction of the same order took the refund: the choice shown is no longer there.
    $seen = ($this->seen)($credit->id);
    $other = $this->ledger->record(afinaDecisionCredit($this, 'cn-2', 2000, 460));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 2460, 'EUR'));

    expect(afinaDecisionRefused(fn () => $this->decisions->settleWithRefund($credit->id, $refund, $seen, 'manager:7')))->toBe('changed')
        ->and(($this->find)($credit->id)->settledMinor())->toBe(1000)
        ->and($this->decisions->history([$credit->id]))->toBe([])
        ->and(afinaDecisionRefused(fn () => $this->decisions->applyToDocument((string) Str::uuid(), $seen, 'manager:7')))->toBe('correction_unknown');
});

/** A credit of 50.00 settled by the refund, whose credit note was voided: withdrawn, with the refund still on it. */
function afinaDecisionWithdrawn(object $test, string $refund, string $key = 'cn-old'): CorrectionRecord
{
    $note = afinaDecisionNote($test->invoice, $key, 4065, 935);
    $credit = $test->ledger->record(new Correction($test->invoice, 'efaktura', $key, 'EUR', documentId: $note));
    $test->ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 5000, 'EUR'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    return $test->ledger->withdraw($credit->id, 'issuer_voided');
}

it('moves the settlement of a withdrawn correction to one that stands, up to what that one owes, and releases the rest', function () {
    $refund = afinaDecisionRefund($this->payment, 5000);
    $old = afinaDecisionWithdrawn($this, $refund);
    $settlement = $old->settlements[0]->id;
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2439, 561));
    $this->ledger->reserve(afinaDecisionCredit($this, 'cn-pending', 100, 23));
    $debit = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'dn-1', 'EUR', [new CorrectionLine('23', 1000, 230, 'S')]));
    $before = ($this->money)();
    $admin = ($this->admin)();
    $args = fn (array $more = []): array => $more + ['correction' => $old->id, 'seen' => ($this->seen)($old->id), 'settlement' => $settlement, 'target' => $new->id, 'confirm' => '1'];

    // Neither a reservation nor a debit can take it.
    expect($this->decisions->options($this->invoice)[$old->id]['held'])->toBe([['id' => $settlement, 'kind' => Settlement::REFUND, 'refund_id' => $refund, 'held_minor' => 5000, 'hands_over_minor' => 0,
        'targets' => [['correction' => $new->id, 'key' => 'cn-new', 'document_id' => null, 'takes_minor' => 3000]]]])
        ->and(afinaDecisionRefused(fn () => $admin->move($args(['target' => $debit->id]))))->toBe('target_unknown')
        ->and(afinaDecisionRefused(fn () => $admin->move($args(['settlement' => (string) Str::uuid()]))))->toBe('settlement_unknown')
        ->and(fn () => $admin->move($args(['confirm' => ''])))->toThrow(AdminFailure::class, 'Confirm');

    $seen = ($this->seen)($old->id);
    $admin->move($args(['reason' => 'same return']));

    expect(array_map(static fn ($s) => [$s->kind, $s->ref, $s->amountMinor, $s->actor], ($this->find)($new->id)->settlements))->toBe([[Settlement::REFUND, $refund, 3000, 'manager:5']])
        // The withdrawn correction keeps what it was settled by; 20.00 of it is still for a person, and nothing is unknown.
        ->and([($this->find)($old->id)->settledMinor(), ($this->find)($old->id)->settlements[0]->heldMinor()])->toBe([5000, 2000])
        ->and(array_filter(($this->duties)(), static fn (array $d) => $d[0] === CorrectionDuty::REVIEW || $d[0] === CorrectionDuty::CORRECT))->toBe([[CorrectionDuty::REVIEW, 2000, 'withdrawn_settled']])
        ->and(afinaDecisionRefused(fn () => $admin->release($args(['seen' => $seen]))))->toBe('afina.conflict')
        ->and($this->decisions->options($this->invoice)[$old->id]['held'][0]['targets'])->toBe([]);

    $admin->release($args());

    // Released, it does not vanish: it is money returned without a correction again.
    expect(array_values(array_filter(($this->duties)(), static fn (array $d) => $d[0] === CorrectionDuty::REVIEW || $d[0] === CorrectionDuty::CORRECT)))->toBe([[CorrectionDuty::CORRECT, 2000, null]])
        ->and($this->decisions->options($this->invoice))->not->toHaveKey($old->id)
        ->and(($this->money)())->toBe($before);

    $history = $this->decisions->history([$old->id])[$old->id];
    $row = DB::table('afina_document_correction_decisions')->where('action', 'move')->first();
    $ids = DB::table('afina_document_correction_settlements')->pluck('uuid', 'id')->all();

    expect(array_map(static fn (array $d) => [$d['action'], $d['amount_minor'], $d['target'], $d['note'], $d['actor']], $history))
        ->toBe([['move', 3000, $new->id, 'same return', 'manager:5'], ['release', 2000, null, null, 'manager:5']])
        ->and([$ids[$row->settlement_id], $ids[$row->target_id]])->toBe([$settlement, ($this->find)($new->id)->settlements[0]->id]);
});

it('keeps a released refund among the refunds made through aFina when it tells what is open', function () {
    // 50.00 refunded and released, 10.00 returned outside aFina for another credit: the payment shows only the first.
    $refund = afinaDecisionRefund($this->payment, 5000);
    $old = afinaDecisionWithdrawn($this, $refund);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 813, 187));
    $this->ledger->settle($credit->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 1000, 'EUR', evidence: 'statement 1'));
    $open = fn (): ?int => (new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first());
    $before = $open();
    $this->decisions->release($old->id, $old->settlements[0]->id, ($this->seen)($old->id), 'manager:7');

    expect([$before, $open()])->toBe([5000, 5000]);
});

it('moves money returned outside aFina once, and the refund it was identified as with it', function () {
    $note = afinaDecisionNote($this->invoice, 'cn-old', 2000, 460);
    $old = $this->ledger->record(new Correction($this->invoice, 'efaktura', 'cn-old', 'EUR', documentId: $note));
    $external = $this->ledger->settle($old->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 2460, 'EUR', '2027-01-14', 'statement 1', 'efaktura'));
    $refund = afinaDecisionRefund($this->payment, 2460);
    $this->ledger->identifySettlement($external->id, $refund);
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));
    $this->ledger->withdraw($old->id, 'issuer_voided');
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2000, 460));
    $moved = $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7');

    expect([$moved->kind, $moved->ref, $moved->settledOn, $moved->evidence, $moved->actor, $moved->identifiedAs])
        ->toBe([Settlement::EXTERNAL_REFUND, 'bank-1', '2027-01-14', 'statement 1', 'manager:7', $refund])
        ->and(($this->duties)())->toBe([])
        ->and(afinaDecisionRefused(fn () => $this->ledger->releaseSettlement($external->id)))->toBe('exceeds_held')
        ->and(afinaDecisionRefused(fn () => $this->ledger->releaseSettlement($moved->id)))->toBe('not_withdrawn');
});

/** 24.60 returned outside aFina for a credit withdrawn since, identified as an aFina refund of the same amount. */
function afinaDecisionIdentified(object $test): array
{
    $note = afinaDecisionNote($test->invoice, 'cn-old', 2000, 460);
    $old = $test->ledger->record(new Correction($test->invoice, 'efaktura', 'cn-old', 'EUR', documentId: $note));
    $external = $test->ledger->settle($old->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 2460, 'EUR', evidence: 'statement 1'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    return [$test->ledger->withdraw($old->id, 'issuer_voided'), $external, afinaDecisionRefund($test->payment, 2460)];
}

it('refuses to identify a settlement a part of which was moved away, and identifies the one that took it', function () {
    [$old, $external, $refund] = afinaDecisionIdentified($this);
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 813, 187));
    $moved = $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7');

    expect(($this->find)($old->id)->settlements[0]->heldMinor())->toBe(1460)
        ->and(afinaDecisionRefused(fn () => $this->ledger->identifySettlement($external->id, $refund)))->toBe('exceeds_held')
        ->and(($this->find)($old->id)->settlements[0]->identifiedAs)->toBeNull()
        ->and($this->ledger->identifySettlement($moved->id, $refund)->identifiedAs)->toBe($refund);
});

it('moves an identified external refund only as far as the refund has left', function () {
    [$old, $external, $refund] = afinaDecisionIdentified($this);
    $this->ledger->identifySettlement($external->id, $refund);
    $other = $this->ledger->record(afinaDecisionCredit($this, 'cn-other', 813, 187));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 1000, 'EUR'));
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2000, 460));

    expect($this->decisions->options($this->invoice)[$old->id]['held'][0]['targets'][0]['takes_minor'])->toBe(1460)
        ->and(afinaDecisionRefused(fn () => $this->ledger->moveSettlement($external->id, $new->id, 1461, 'manager:7')))->toBe('refund_exhausted');

    $moved = $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7');

    expect([$moved->amountMinor, $moved->identifiedAs])->toBe([1460, $refund])
        ->and($this->decisions->options($this->invoice))->not->toHaveKey($old->id);
});

it('moves all of an external refund whose identified aFina refund failed, as money of no refund', function () {
    [$old, $external, $refund] = afinaDecisionIdentified($this);
    $this->ledger->identifySettlement($external->id, $refund);
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2000, 460));
    $moved = $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7');

    expect([$moved->amountMinor, $moved->identifiedAs])->toBe([2460, null]);
});

it('moves no more than is held when the identified refund was failed for a while', function () {
    [$old, $external, $refund] = afinaDecisionIdentified($this);
    $this->ledger->identifySettlement($external->id, $refund);
    $status = static fn (string $status) => DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => $status]);
    $status('failed');
    $first = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 813, 187));
    $this->ledger->moveSettlement($external->id, $first->id, 1000, 'manager:7');
    $status('confirmed');
    $second = $this->ledger->record(afinaDecisionCredit($this, 'cn-next', 1187, 273));
    $moved = $this->ledger->moveSettlement($external->id, $second->id, 1460, 'manager:7');
    $rows = DB::table('afina_document_correction_moves')->orderBy('id')->get(['amount_minor', 'refund_minor'])->map(static fn (object $m) => [(int) $m->amount_minor, (int) $m->refund_minor])->all();

    expect([$moved->identifiedAs, $moved->identifiedMinor])->toBe([$refund, 1460])
        ->and($rows)->toBe([[1000, 0], [1460, 1460]])
        ->and(($this->find)($old->id)->settlements[0]->heldMinor())->toBe(0);
});

/** 7.00 returned outside aFina, 5.00 of it an aFina refund (of 5.00 unless told), for a replacement whose credit note was voided too. */
function afinaDecisionPartlyIdentified(object $test, int $refunded = 500): array
{
    $void = static fn (string $note) => afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));
    $issue = static fn (string $key, int $base, int $vat) => $test->ledger->record(new Correction($test->invoice, 'efaktura', $key, 'EUR', documentId: afinaDecisionNote($test->invoice, $key, $base, $vat)));
    $first = $issue('cn-first', 407, 93);
    $refund = afinaDecisionRefund($test->payment, $refunded);
    $test->ledger->identifySettlement($test->ledger->settle($first->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 500, 'EUR', evidence: 'statement 1'))->id, $refund);
    $void($first->documentId);
    $test->ledger->withdrawAndReserve($first->id, 'issuer_voided', afinaDecisionCredit($test, 'cn-old', 569, 131));
    $old = $issue('cn-old', 569, 131);
    $external = $test->ledger->settle($old->id, new Settlement(Settlement::EXTERNAL_REFUND, 'bank-1', 700, 'EUR', evidence: 'statement 1'));

    return [$old, $external, $refund, static function () use ($void, $test, $old): void {
        $void($old->documentId);
        $test->ledger->withdraw($old->id, 'issuer_voided');
    }];
}

it('moves a partly identified external refund with its identified part, and tells how much of it is the refund', function () {
    [$old, $external, $refund, $withdraw] = afinaDecisionPartlyIdentified($this);
    $open = fn (): ?int => (new CorrectionQueries())->openMinor(DB::connection(), DB::table('afina_documents')->where('uuid', $this->invoice)->first());

    // 123.00, less 118.00 paid net of the refund, less the 5.00 of it that settled the credit; the other 2.00 are in no payment.
    expect($open())->toBe(0)
        ->and(($this->page)())->toContain('5.00 EUR of it is the aFina refund');

    $withdraw();
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2000, 460));
    $moved = $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7');

    expect([$moved->amountMinor, $moved->identifiedAs, $moved->identifiedMinor])->toBe([700, $refund, 500])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1760, null]]);

    // Another refund of the payment may be the 2.00: what is open is not known.
    afinaDecisionRefund($this->payment, 200);
    expect($open())->toBeNull();
});

it('moves no more of a partly identified external refund as the refund than was identified, also when the refund has more', function () {
    [$old, $external, $refund, $withdraw] = afinaDecisionPartlyIdentified($this, 700);
    $withdraw();
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 569, 131));
    $moved = $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7');

    expect([$moved->amountMinor, $moved->identifiedAs, $moved->identifiedMinor])->toBe([700, $refund, 500])
        ->and(($this->duties)())->toBe([[CorrectionDuty::CORRECT, 200, null]]);
});

it('asks only about the part of a partly identified external refund that no standing correction uses', function (string $action) {
    [$old, $external, $refund, $withdraw] = afinaDecisionPartlyIdentified($this);
    $withdraw();
    $other = $this->ledger->record(afinaDecisionCredit($this, 'cn-other', 407, 93));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2000, 460));
    $held = $this->decisions->options($this->invoice)[$old->id]['held'][0];

    expect([$held['held_minor'], $held['targets'][0]['takes_minor']])->toBe([200, 200])
        ->and(($this->duties)())->toContain([CorrectionDuty::REVIEW, 200, 'withdrawn_settled']);

    $action === 'move' ? $this->decisions->move($old->id, $external->id, $new->id, ($this->seen)($old->id), 'manager:7')
        : $this->decisions->release($old->id, $external->id, ($this->seen)($old->id), 'manager:7', 'Settled by the accountant');
    $left = ($this->find)($old->id)->settlements[0];

    // The identified part keeps its refund on the withdrawn correction, and no correction is due for it.
    expect([$left->heldMinor(), $left->heldRefundMinor()])->toBe([500, 500])
        ->and($this->decisions->history([$old->id])[$old->id][0]['amount_minor'])->toBe(200)
        ->and($this->decisions->options($this->invoice))->not->toHaveKey($old->id)
        ->and(array_filter(($this->duties)(), static fn (array $d) => $d[0] !== CorrectionDuty::SETTLE))->toBe([]);
})->with(['move', 'release']);

it('asks about all of an identified external refund again once the refund that settled another correction failed', function () {
    [$old, $external, $refund, $withdraw] = afinaDecisionPartlyIdentified($this);
    $withdraw();
    $other = $this->ledger->record(afinaDecisionCredit($this, 'cn-other', 407, 93));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 500, 'EUR'));
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => 'failed']);

    // The 7.00 did go back outside aFina, whatever became of the refund: they can settle the other credit now.
    expect(($this->duties)())->toBe([[CorrectionDuty::REVIEW, 700, 'withdrawn_settled'], [CorrectionDuty::SETTLE, 500, null]])
        ->and($this->decisions->options($this->invoice)[$old->id]['held'])->toBe([['id' => $external->id, 'kind' => Settlement::EXTERNAL_REFUND, 'refund_id' => $refund, 'held_minor' => 700, 'hands_over_minor' => 700,
            'targets' => [['correction' => $other->id, 'key' => 'cn-other', 'document_id' => null, 'takes_minor' => 500]]]]);

    $this->decisions->move($old->id, $external->id, $other->id, ($this->seen)($old->id), 'manager:7');
    // None of it is money of the failed refund, so all of the rest is handed over.
    expect($this->decisions->options($this->invoice)[$old->id]['held'][0]['hands_over_minor'])->toBe(200);
    $this->decisions->release($old->id, $external->id, ($this->seen)($old->id), 'manager:7', 'Settled by the accountant');

    expect(($this->duties)())->toBe([])
        ->and(array_column($this->decisions->history([$old->id])[$old->id], 'amount_minor'))->toBe([500, 200])
        ->and(array_column($this->decisions->history([$old->id])[$old->id], 'handed_over_minor'))->toBe([null, 200]);
});

it('shows the forms of a withdrawn correction with afina_refund only, and decides from the page', function () {
    $refund = afinaDecisionRefund($this->payment, 5000);
    $old = afinaDecisionWithdrawn($this, $refund);
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2439, 561));

    expect(($this->page)([Permissions::VIEW]))->toContain('withdrawn_settled')->not->toContain('documents/corrections/move')->not->toContain('documents/corrections/release')
        ->and($this->decisions->options($this->invoice))->toHaveKeys([$old->id, $new->id])
        ->and(($this->page)())->toContain('documents/corrections/move')->toContain('documents/corrections/release')->toContain('cn-new takes 30.00 EUR')
        ->toContain('Release 50.00 EUR')->not->toContain('aFina::global.');

    $fields = fn (): array => ['return' => 'tab=documents&number=FA-2027-0001', 'correction' => $old->id, 'seen' => ($this->seen)($old->id), 'settlement' => $old->settlements[0]->id, 'confirm' => '1'];
    $moved = afinaManagerPost('correctionMove', $fields() + ['target' => $new->id]);
    $released = afinaManagerPost('correctionRelease', $fields());

    expect((string) $moved->headers->get('Location'))->toContain('notice=correction_moved')
        ->and((string) $released->headers->get('Location'))->toContain('notice=correction_released')
        ->and(($this->page)())->toContain('moved to another correction:')->toContain('released from this correction:')->toContain('50.00 EUR moved or released')
        ->toContain('Money returned without a correction')->not->toContain('withdrawn_settled')->not->toContain('aFina::global.');
});

/** A withdrawn credit of 24.60 settled by money that is no aFina refund. */
function afinaDecisionOutside(object $test, string $kind = Settlement::EXTERNAL_REFUND, ?string $ref = 'bank-1'): CorrectionRecord
{
    $note = afinaDecisionNote($test->invoice, 'cn-out', 2000, 460);
    $credit = $test->ledger->record(new Correction($test->invoice, 'efaktura', 'cn-out', 'EUR', documentId: $note));
    $test->ledger->settle($credit->id, new Settlement($kind, $ref ?? $test->invoice, 2460, 'EUR', '2027-01-14', 'statement 1', 'efaktura'));
    afinaDocRegistry()->transition($note, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    return $test->ledger->withdraw($credit->id, 'issuer_voided');
}

it('hands money outside aFina over to external settlement, with a reason, and tells no return of it', function (string $kind) {
    $old = afinaDecisionOutside($this, $kind);
    $settlement = $old->settlements[0]->id;
    $before = ($this->money)();
    $admin = ($this->admin)();
    $args = fn (array $more = []): array => $more + ['correction' => $old->id, 'seen' => ($this->seen)($old->id), 'settlement' => $settlement, 'confirm' => '1'];

    expect($this->decisions->options($this->invoice)[$old->id]['held'][0]['hands_over_minor'])->toBe(2460)
        ->and(afinaDecisionRefused(fn () => $admin->release($args())))->toBe('reason_required')
        ->and(afinaDecisionRefused(fn () => $admin->release($args(['reason' => '  ']))))->toBe('reason_required')
        ->and(afinaDecisionRefused(fn () => $this->decisions->release($old->id, $settlement, ($this->seen)($old->id), 'manager:7', ' ')))->toBe('reason_required')
        ->and(DB::table('afina_document_correction_moves')->count() + DB::table('afina_document_correction_decisions')->count())->toBe(0)
        ->and($admin->release($args(['reason' => 'The bank settles it']))['handed_over_minor'])->toBe(2460);

    $decision = $this->decisions->history([$old->id])[$old->id][0];
    $left = ($this->find)($old->id)->settlements[0];

    // The duty closes as it did; all that was decided can be read back from the decision.
    expect(($this->duties)())->toBe([])
        ->and(($this->money)())->toBe($before)
        ->and((int) DB::table('afina_document_correction_decisions')->value('handed_over_minor'))->toBe(2460)
        ->and([$left->heldMinor(), $left->freedMinor, $left->handedOverMinor])->toBe([0, 2460, 2460])
        ->and(array_diff_key($decision, ['at' => 1]))->toBe(['action' => 'release', 'amount_minor' => 2460, 'currency' => 'EUR', 'reason_code' => null, 'evidence' => 'statement 1',
            'note' => 'The bank settles it', 'actor' => 'manager:5', 'target' => null, 'settlement' => ['id' => $settlement, 'kind' => $kind, 'ref' => 'bank-1'],
            'handed_over_minor' => 2460, 'reason' => CorrectionDecisions::REASON_RECORDED])
        ->and($decision['at'])->not->toBe('');
})->with([Settlement::EXTERNAL_REFUND, Settlement::RETAINED]);

it('answers a release with what it handed over, not with a decision recorded right after it', function () {
    $old = afinaDecisionOutside($this);
    $raced = false;

    // Another decision about the correction is stored before the answer is built.
    DB::listen(function ($query) use (&$raced) {
        if (!$raced && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'insert into afina_document_correction_decisions')) {
            $raced = true;
            $row = (array) DB::table('afina_document_correction_decisions')->orderByDesc('id')->first();
            DB::table('afina_document_correction_decisions')->insert(['uuid' => (string) Str::uuid(), 'action' => 'settle', 'handed_over_minor' => null] + array_diff_key($row, ['id' => 1]));
        }
    });

    $answer = ($this->admin)()->release(['correction' => $old->id, 'seen' => ($this->seen)($old->id), 'settlement' => $old->settlements[0]->id, 'reason' => 'By the bank', 'confirm' => '1']);

    expect($raced)->toBeTrue()
        ->and($answer['handed_over_minor'])->toBe(2460);
});

it('returns the released settlement with what was handed over', function () {
    $old = afinaDecisionOutside($this);

    expect($this->decisions->release($old->id, $old->settlements[0]->id, ($this->seen)($old->id), 'manager:7', 'By the bank')->handedOverMinor)->toBe(2460);
});

it('hands over nothing of an aFina refund, nor of a credit applied to the document, and asks no reason for them', function () {
    $refund = afinaDecisionWithdrawn($this, afinaDecisionRefund($this->payment, 5000));
    $released = $this->decisions->release($refund->id, $refund->settlements[0]->id, ($this->seen)($refund->id), 'manager:7');

    expect($released->handedOverMinor)->toBe(0)
        ->and(array_column($this->decisions->history([$refund->id])[$refund->id], 'reason', 'handed_over_minor'))->toBe([0 => null])
        ->and(($this->duties)())->toBe([[CorrectionDuty::CORRECT, 5000, null]]);

    $applied = afinaDecisionOutside($this, Settlement::APPLIED, null);

    expect($this->decisions->release($applied->id, $applied->settlements[0]->id, ($this->seen)($applied->id), 'manager:7')->handedOverMinor)->toBe(0);
});

it('hands over only the part of a settlement that is not the refund it was identified as', function () {
    [$old, $external, , $withdraw] = afinaDecisionPartlyIdentified($this);
    $withdraw();

    expect($this->decisions->options($this->invoice)[$old->id]['held'][0]['hands_over_minor'])->toBe(200)
        ->and(($this->page)())->toContain('Hand over 2.00 EUR to external settlement')->toContain('The other 5.00 EUR is a refund made through aFina')
        ->and(afinaDecisionRefused(fn () => $this->decisions->release($old->id, $external->id, ($this->seen)($old->id), 'manager:7')))->toBe('reason_required');

    $this->decisions->release($old->id, $external->id, ($this->seen)($old->id), 'manager:7', 'By the bank');
    $decision = $this->decisions->history([$old->id])[$old->id][0];

    expect([$decision['amount_minor'], $decision['handed_over_minor']])->toBe([700, 200])
        ->and(($this->duties)())->toBe([[CorrectionDuty::CORRECT, 500, null]])
        ->and(($this->page)())->toContain('handed over to external settlement: 2.00 EUR')->toContain('released from this correction: 5.00 EUR');
});

it('says on the page that aFina follows handed over money no further and does not confirm its return', function () {
    $old = afinaDecisionOutside($this);
    $form = ($this->page)();

    expect($form)->toContain('Hand over 24.60 EUR to external settlement: aFina follows this money no further and does not confirm that it was returned.')
        ->toMatch('/name="reason" maxlength="500"\s+required/');

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);
    $fields = ['return' => 'tab=documents&number=FA-2027-0001', 'correction' => $old->id, 'seen' => ($this->seen)($old->id), 'settlement' => $old->settlements[0]->id, 'confirm' => '1'];
    $refused = afinaManagerPost('correctionRelease', $fields);
    $done = afinaManagerPost('correctionRelease', $fields + ['reason' => 'By the bank']);

    expect($refused->getStatusCode())->toBe(409)
        ->and((string) $refused->getContent())->toContain('Give a reason: this money is handed over')
        ->and((string) $done->headers->get('Location'))->toContain('notice=correction_handed_over');

    $viewer = ($this->page)([Permissions::VIEW]);
    $reader = ($this->page)([Permissions::VIEW, Permissions::DOCUMENTS]);

    // Neither "settled" nor "released": and what a person wrote only with the documents permission.
    expect($viewer)->toContain('handed over to external settlement: 24.60 EUR')->toContain('24.60 EUR handed over to external settlement; aFina does not confirm that it was returned')
        ->not->toContain('>settled</span>')->not->toContain('released from this correction')->not->toContain('moved or released')->not->toContain('withdrawn_settled')
        ->not->toContain('bank-1')->not->toContain('By the bank')->not->toContain('reason not recorded')->not->toContain('aFina::global.')
        ->and($reader)->toContain('<code>bank-1</code>')->toContain('By the bank');
});

it('keeps releases made before hand-overs were told readable, without inventing a reason', function () {
    $migration = require afinaPath('database/migrations/2027_01_17_000002_add_afina_correction_hand_overs.php');
    $outside = afinaDecisionOutside($this);
    [$partly, $external, , $withdraw] = afinaDecisionPartlyIdentified($this);
    $withdraw();
    Schema::table('afina_document_correction_decisions', static fn ($t) => $t->dropColumn('handed_over_minor'));

    // Before the migration a release works and tells no hand-over.
    $this->decisions->release($outside->id, $outside->settlements[0]->id, ($this->seen)($outside->id), 'manager:7', 'By the bank');
    $this->decisions->release($partly->id, $external->id, ($this->seen)($partly->id), 'manager:7', 'By the bank');
    $told = fn (string $id): array => array_map(static fn (array $d) => [$d['amount_minor'], $d['handed_over_minor'], $d['reason'], $d['note']], $this->decisions->history([$id])[$id]);

    expect($told($outside->id))->toBe([[2460, null, null, 'By the bank']])
        ->and(($this->find)($outside->id)->settlements[0]->handedOverMinor)->toBeNull()
        ->and(($this->page)([Permissions::VIEW]))->toContain('how much was handed over to external settlement is not known');

    // An older aFina asked for no reason.
    DB::table('afina_document_correction_decisions')->update(['note' => null]);
    $migration->up();
    $migration->up();

    expect($told($outside->id))->toBe([[2460, 2460, CorrectionDecisions::REASON_NOT_RECORDED, null]])
        // A part of this one is an identified refund: how it was treated then depended on a status nobody stored.
        ->and($told($partly->id))->toBe([[700, null, null, null]])
        ->and(($this->find)($partly->id)->settlements[0]->handedOverMinor)->toBeNull()
        ->and(($this->find)($outside->id)->settlements[0]->handedOverMinor)->toBe(2460)
        ->and(($this->page)([Permissions::VIEW]))->toContain('reason not recorded')->toContain('handed over to external settlement: 24.60 EUR');

    // Erased, nobody can tell whether there was one.
    DB::table('afina_documents')->where('uuid', $this->invoice)->update(['restricted_at' => '2027-01-15 09:00:00']);

    expect($told($outside->id)[0][2])->toBe(CorrectionDecisions::REASON_NOT_KEPT);
});

it('leaves the hand-over of an earlier release unknown when the status of its refund then cannot be told', function (string $now) {
    $migration = require afinaPath('database/migrations/2027_01_17_000002_add_afina_correction_hand_overs.php');
    [$old, $external, $refund, $withdraw] = afinaDecisionPartlyIdentified($this);
    $withdraw();
    $this->decisions->release($old->id, $external->id, ($this->seen)($old->id), 'manager:7', 'By the bank');
    Schema::table('afina_document_correction_decisions', static fn ($t) => $t->dropColumn('handed_over_minor'));
    DB::table('afina_refunds')->where('uuid', $refund)->update(['status' => $now]);
    $migration->up();
    $migration->up();

    expect(DB::table('afina_document_correction_decisions')->value('handed_over_minor'))->toBeNull()
        ->and($this->decisions->history([$old->id])[$old->id][0]['handed_over_minor'])->toBeNull()
        ->and(($this->page)([Permissions::VIEW]))->toMatch('/released from this correction: 7\.00 EUR\s+· how much was handed over to external settlement is not known/u')
        ->not->toContain('handed over to external settlement: ');
})->with(['failed', 'confirmed']);

it('tells nothing handed over of an earlier release of an aFina refund', function () {
    $migration = require afinaPath('database/migrations/2027_01_17_000002_add_afina_correction_hand_overs.php');
    $old = afinaDecisionWithdrawn($this, afinaDecisionRefund($this->payment, 5000));
    Schema::table('afina_document_correction_decisions', static fn ($t) => $t->dropColumn('handed_over_minor'));
    $this->decisions->release($old->id, $old->settlements[0]->id, ($this->seen)($old->id), 'manager:7');
    $told = fn (): array => [$this->decisions->history([$old->id])[$old->id][0]['handed_over_minor'], ($this->find)($old->id)->settlements[0]->handedOverMinor];

    expect($told())->toBe([0, 0]);
    $migration->up();
    expect($told())->toBe([0, 0]);
});

it('records only the first of two people settling the same credit at once', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-decisions');
    afinaDocumentsWire(afinaBoot($file));

    try {
        afinaDecisionSetup($this);
        $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
        $seen = ($this->seen)($credit->id);
        $peer = new CorrectionDecisions(new CorrectionQueries('peer'), null, 'peer');
        $second = static fn () => $peer->settleOutside($credit->id, 2000, '2027-01-14', 'Statement 2', $seen, 'manager:8');
        $raced = null;

        // The second person sends the form while the first decision holds the original and has stored its settlement.
        DB::listen(function ($query) use (&$raced, $second) {
            if ($raced === null && $query->connectionName === 'default' && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'insert into afina_document_correction_settlements')) {
                try {
                    $second();
                    $raced = 'accepted';
                } catch (Throwable $e) {
                    $raced = $e instanceof CorrectionException ? $e->reason : (afinaIsLockTimeout($e) ? 'lock_timeout' : get_class($e) . ': ' . $e->getMessage());
                }
            }
        });

        $this->decisions->settleOutside($credit->id, 2000, '2027-01-14', 'Statement 1', $seen, 'manager:7');

        expect($raced)->toBe('lock_timeout')
            ->and(afinaDecisionRefused($second))->toBe('changed')
            ->and(array_map(static fn ($s) => [$s->ref, $s->actor], ($this->find)($credit->id)->settlements))->toBe([['Statement 1', 'manager:7']])
            ->and($this->decisions->history([$credit->id])[$credit->id])->toHaveCount(1);
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

it('stores a decision of the widest size', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $actor = 'manager:' . str_repeat('9', 56);
    $this->decisions->settleOutside($credit->id, 100, '2027-01-14', str_repeat('é', 191), ($this->seen)($credit->id), $actor, str_repeat('ab ', 170));
    $stored = $this->decisions->history([$credit->id])[$credit->id][0];

    expect([$stored['evidence'], $stored['actor']])->toBe([str_repeat('é', 191), $actor])
        ->and(mb_strlen($stored['note']))->toBeLessThanOrEqual(500);
});

it('shows corrections and duties to a viewer, evidence with the documents permission, and forms with afina_refund only', function () {
    $refund = afinaDecisionRefund($this->payment, 1000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $this->decisions->settleOutside($credit->id, 2000, '2027-01-14', 'Statement 1/2027', ($this->seen)($credit->id), 'manager:7', 'Asked by the shop');
    $blocked = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 1000, 230));
    $this->ledger->block($blocked->id, 'second_correction_unsupported');

    $viewer = ($this->page)([Permissions::VIEW]);
    $reader = ($this->page)([Permissions::VIEW, Permissions::DOCUMENTS]);
    $holder = ($this->page)();

    expect($viewer)->toContain('Corrections and refunds')->toContain('-49.20 EUR')->toContain('Refund outside aFina 20.00 EUR')->toContain('second_correction_unsupported')
        ->toContain('Credit not settled')->toContain('29.20 EUR')->toContain('Money returned without a correction')->toContain('To be issued')
        ->not->toContain('Statement 1/2027')->not->toContain('manager:7')->not->toContain('Asked by the shop')->not->toContain('documents/corrections/')->not->toContain('aFina::global.')
        ->and($reader)->toContain('Statement 1/2027')->toContain('manager:7')->toContain('Asked by the shop')->not->toContain('documents/corrections/')
        ->and($holder)->toContain('documents/corrections/settle')->toContain('documents/corrections/record')->toContain('documents/corrections/abandon')
        ->toContain('id="correction-' . $credit->id . '"')
        ->toContain('<option value="' . $refund . '">')->toContain('of which 29.20 EUR is still open')->toContain('No money moves now')
        ->not->toContain('Statement 1/2027')->not->toContain('aFina::global.');
});

it('shows a refund that only follows money of the accounting service as a note, not as work to do', function () {
    $refund = afinaDecisionRefund($this->payment, 1000);
    expect(($this->page)([Permissions::VIEW]))->toContain('Money returned without a correction')->not->toContain('No correction needed');

    $money = DB::table('afina_finance_external_money')->insertGetId(['uuid' => (string) Str::uuid(), 'identity_key' => str_repeat('a', 64), 'source' => 'zoho',
        'connection_id' => 'zoho-1', 'environment' => 'test', 'organization' => '', 'kind' => 'payment', 'remote_id' => 'pay-1', 'allocation_id' => '', 'basis' => 'api',
        'currency' => 'EUR', 'amount_minor' => 1000, 'state' => 'reversed', 'ledger_kind' => 'final', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    DB::table('afina_finance_external_money_events')->insert(['money_id' => $money, 'seq' => 1, 'kind' => 'taken_out', 'amount_minor' => 1000, 'applied_delta_minor' => -1000,
        'refund_uuid' => $refund, 'refund_linked_ts' => 1800000000, 'created_at' => Carbon::now()]);
    $page = ($this->page)([Permissions::VIEW]);

    // The only thing about the document: the note alone is reason enough to show it.
    expect($page)->toContain('No correction needed')->toContain('10.00 EUR')->toContain('in zoho')->toContain('2027-01-15 08:00:00 UTC')->toContain($refund)
        ->not->toContain('Money returned without a correction</span>')->not->toContain('aFina::global.');
});

it('shows no corrections on documents without any, nor to agents', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND, Permissions::DOCUMENTS]);
    $rows = static fn (string $channel): array => (new Operations(Container::getInstance(), Access::current($channel)))->documents(['order' => '42'])['documents'];

    expect($rows(Access::MANAGER)[0]['corrections'])->toBeNull()
        ->and(($this->page)())->not->toContain('Corrections and refunds');

    afinaDecisionRefund($this->payment, 1000);
    afinaDecisionNote($this->invoice, 'cn-1', 4000, 920);
    $shown = array_column($rows(Access::MANAGER), 'corrections', 'kind');

    // The refund and the credit note are duties of the invoice, not of the credit note.
    expect(array_column($shown['invoice']['duties'], 'kind'))->toBe([CorrectionDuty::RECORD, CorrectionDuty::CORRECT])
        ->and($shown['credit_note'])->toBeNull()
        ->and($rows(Access::MCP)[0])->not->toHaveKey('corrections');
});

it('decides from the manager page, and shows the tab again with the refusal', function () {
    $refund = afinaDecisionRefund($this->payment, 4920);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);
    $fields = ['return' => 'tab=documents&number=FA-2027-0001', 'correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'refund', 'refund' => $refund, 'confirm' => '1'];
    $done = afinaManagerPost('correctionSettle', $fields);
    $again = afinaManagerPost('correctionSettle', $fields);

    expect($done->getStatusCode())->toBe(303)
        ->and((string) $done->headers->get('Location'))->toContain('notice=correction_settled')->toContain('number=FA-2027-0001')
        ->and($again->getStatusCode())->toBe(409)
        ->and((string) $again->getContent())->toContain('changed after the page was shown')
        ->and(afinaManagerRoute('POST', '/documents/corrections/settle', $fields + ['_token' => 'wrong'])->getStatusCode())->not->toBe(303)
        ->and(($this->find)($credit->id)->settlements)->toHaveCount(1);
});
