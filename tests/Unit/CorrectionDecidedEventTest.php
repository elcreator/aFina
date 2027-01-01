<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../corrections.php';

use Carbon\Carbon;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDecided;
use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\PublishResult;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot());
    afinaDecisionSetup($this);
    /** The payloads published so far, without the ids and times every event has. */
    $this->told = static fn (): array => array_map(static fn ($r) => array_diff_key((array) $r->event->payload, ['decision_id' => 1, 'decided_at' => 1]), afinaCorrectionDecidedEvents());
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return list<object> */
function afinaCorrectionDecidedEvents(): array
{
    return array_values(array_filter((new EventStore())->after(0), static fn ($r) => $r->event->event_type === CorrectionDecided::TYPE));
}

/** What every event about this correction has. */
function afinaCorrectionDecidedCommon(object $test, CorrectionRecord $correction, array $more): array
{
    return ['correction_id' => $correction->id, 'correction_source' => 'efaktura', 'document_id' => $test->invoice, 'environment' => 'test', 'currency' => 'EUR', 'decided_by' => 'person'] + $more;
}

it('tells how a person settled a credit: a refund, money outside aFina, or the document itself', function () {
    $refund = afinaDecisionRefund($this->payment, 1000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $one = $this->decisions->settleWithRefund($credit->id, $refund, ($this->seen)($credit->id), 'manager:7');
    $two = $this->decisions->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7');
    DB::table('afina_payments')->update(['captured_minor' => 10000]);
    $three = $this->decisions->applyToDocument($credit->id, ($this->seen)($credit->id), 'manager:7');
    $common = afinaCorrectionDecidedCommon($this, $credit, ['decision' => 'settle']);

    expect(($this->told)())->toEqual([
        $common + ['amount_minor' => 1000, 'settlement_id' => $one->id, 'settlement_kind' => Settlement::REFUND, 'refund_id' => $refund],
        $common + ['amount_minor' => 500, 'settlement_id' => $two->id, 'settlement_kind' => Settlement::EXTERNAL_REFUND],
        $common + ['amount_minor' => $three->amountMinor, 'settlement_id' => $three->id, 'settlement_kind' => Settlement::APPLIED],
    ]);

    // The event, its row and history() are the same decision at the same moment.
    $event = afinaCorrectionDecidedEvents()[0]->event;
    $row = DB::table('afina_document_correction_decisions')->orderBy('id')->first();

    expect([$event->source, $event->source_entity_type, $event->source_entity_id, $event->payload['decision_id']])->toBe(['afina', 'document_correction', $credit->id, $row->uuid])
        ->and([$event->occurred_at, $event->payload['decided_at']])->toBe(array_fill(0, 2, $this->decisions->history([$credit->id])[$credit->id][0]['at']));
});

it('tells that a reserved correction was issued by hand, and that none is due', function () {
    $issued = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 2000, 460));
    $this->ledger->block($issued->id, 'credit_note_limit');
    $note = afinaDecisionNote($this->invoice, 'cn-hand', 2000, 460);
    $this->decisions->recordIssued($issued->id, 'DB-cn-hand', 'proof', ($this->seen)($issued->id), 'manager:7');
    $dropped = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-10', 1000, 230));
    $this->ledger->block($dropped->id, 'credit_note_limit');
    $this->decisions->abandon($dropped->id, 'no_correction_due', ($this->seen)($dropped->id), 'manager:7');

    expect(($this->told)())->toEqual([
        afinaCorrectionDecidedCommon($this, $issued, ['decision' => 'record', 'amount_minor' => 2460, 'correcting_document_id' => $note]),
        afinaCorrectionDecidedCommon($this, $dropped, ['decision' => 'abandon', 'amount_minor' => 1230, 'reason_code' => 'no_correction_due']),
    ]);
});

it('tells which correction took the money of a withdrawn one over, and what a release left to nobody', function () {
    $refund = afinaDecisionRefund($this->payment, 5000);
    $old = afinaDecisionWithdrawn($this, $refund);
    $held = $old->settlements[0]->id;
    $new = $this->ledger->record(afinaDecisionCredit($this, 'cn-new', 2439, 561));
    $moved = $this->decisions->move($old->id, $held, $new->id, ($this->seen)($old->id), 'manager:7');
    $this->decisions->release($old->id, $held, ($this->seen)($old->id), 'manager:7');
    $common = afinaCorrectionDecidedCommon($this, $old, ['correcting_document_id' => $old->documentId, 'settlement_id' => $held, 'settlement_kind' => Settlement::REFUND, 'refund_id' => $refund]);

    expect(($this->told)())->toEqual([
        $common + ['decision' => 'move', 'amount_minor' => 3000, 'target_correction_id' => $new->id, 'target_settlement_id' => $moved->id],
        $common + ['decision' => 'release', 'amount_minor' => 2000, 'handed_over_minor' => 0],
    ]);
});

it('tells how much of a release was handed over to external settlement', function () {
    $old = afinaDecisionOutside($this);
    $this->decisions->release($old->id, $old->settlements[0]->id, ($this->seen)($old->id), 'manager:7', 'By the bank');

    expect(($this->told)()[0])->toMatchArray(['decision' => 'release', 'amount_minor' => 2460, 'handed_over_minor' => 2460, 'settlement_kind' => Settlement::EXTERNAL_REFUND])
        ->not->toHaveKey('refund_id')->not->toHaveKey('target_correction_id');
});

it('carries nothing a person or package wrote, and only that an agent decided', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'key-of-jana', 4000, 920));
    $this->decisions->settleOutside($credit->id, 500, '2027-01-14', 'IBAN of Jana', ($this->seen)($credit->id), 'mcp:77', 'Jana called');
    $old = afinaDecisionOutside($this, Settlement::RETAINED, 'balance of Jana');
    $this->decisions->release($old->id, $old->settlements[0]->id, ($this->seen)($old->id), 'manager:78', 'Jana keeps it');

    expect(array_column(($this->told)(), 'decided_by'))->toBe(['agent', 'person']);

    foreach (afinaCorrectionDecidedEvents() as $record) {
        expect(json_encode($record->event->toArray()))->not->toContain('Jana')->not->toContain('jana')->not->toContain('mcp:')->not->toContain('manager:')->not->toContain('statement 1')
            ->not->toContain('2027-01-14');
    }
});

it('publishes nothing for a decision sent again or refused', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $seen = ($this->seen)($credit->id);
    $settle = fn (string $seen) => afinaDecisionRefused(fn () => $this->decisions->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', $seen, 'manager:7'));

    expect([$settle($seen), $settle($seen), $settle(($this->seen)($credit->id))])->toBe(['accepted', 'changed', 'already_recorded'])
        ->and(afinaCorrectionDecidedEvents())->toHaveCount(1);
});

it('stores neither the decision nor what it changed when its event cannot be stored', function (Closure $decisions, string $error) {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $failing = $decisions();

    expect(fn () => $failing->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7'))->toThrow($error)
        ->and(($this->find)($credit->id)->settlements)->toBe([])
        ->and(DB::table('afina_document_correction_decisions')->count())->toBe(0)
        ->and(afinaCorrectionDecidedEvents())->toBe([]);

    // Nothing is left behind: the same form goes through afterwards.
    $this->decisions->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7');

    expect(afinaCorrectionDecidedEvents())->toHaveCount(1);
})->with([
    'the outbox fails' => [fn () => new CorrectionDecisions(publisher: new class implements EventPublisher {
        public function publish(IntegrationEvent $event): PublishResult
        {
            throw new RuntimeException('disk full');
        }
    }), 'disk full'],
]);

it('refuses a decision when the outbox uses another connection, whose transaction is another one', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-decided');
    afinaDocumentsWire(afinaBoot($file));

    try {
        afinaDecisionSetup($this);
        $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
        $apart = new CorrectionDecisions(publisher: new OutboxPublisher(new SubscriptionRegistry(), 'local', 'peer'));

        expect(fn () => $apart->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7'))->toThrow(LogicException::class, 'another database connection')
            ->and(($this->find)($credit->id)->settlements)->toBe([])
            ->and(DB::table('afina_document_correction_decisions')->count())->toBe(0);
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

it('goes with the transaction around it', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));

    DB::beginTransaction();
    $this->decisions->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7');
    DB::rollBack();

    expect(afinaCorrectionDecidedEvents())->toBe([])->and(($this->find)($credit->id)->settlements)->toBe([]);
});

it('reaches the consumers of its type and of the environment of the document', function () {
    $subscriptions = $this->app->make(SubscriptionRegistry::class);
    $subscriptions->subscribe('tests/live', [CorrectionDecided::TYPE]);
    $subscriptions->subscribe('tests/test', [CorrectionDecided::TYPE], '', 'test');
    $subscriptions->subscribe('tests/refunds', ['PaymentRefunded']);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $this->decisions->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7');

    expect(DB::table('afina_deliveries')->pluck('consumer_id')->all())->toBe(['tests/test']);
});

it('decides as before in code that uses the class without the service provider of aFina', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $this->app->offsetUnset(EventPublisher::class);
    (new CorrectionDecisions())->settleOutside($credit->id, 500, '2027-01-14', 'Statement 1', ($this->seen)($credit->id), 'manager:7');

    expect(($this->find)($credit->id)->settledMinor())->toBe(500)->and(afinaCorrectionDecidedEvents())->toBe([]);
});
