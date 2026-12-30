<?php

require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../documents.php';

use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionPosition;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\MirroredRefund;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $app = afinaDocumentsWire(afinaFinanceBoot());
    $app->instance('app', $app);
    $app->singleton(ExternalMoneyLedger::class);
    $app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'invoice', 'order', '42', 'zoho-rev', 'test', 'scommerce'), 'inv-42'));
    $this->invoice = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $this->position = fn (): CorrectionPosition => (new CorrectionQueries())->position($this->invoice);
});

function afinaRevObserve(int $amount = 12300): void
{
    app(ExternalMoneyLedger::class)->observe(new ExternalMovement(source: 'zoho', connectionId: 'zoho-rev', environment: 'test', organization: 'org-1',
        kind: ExternalMovement::PAYMENT, remoteId: 'pay-1', money: new Money($amount, 'EUR'),
        candidates: [new AdoptionTarget(new OrderIdentity('test', 'scommerce', '42'), 'org-1', 'EUR', 12300,
            new ExternalIdentity('zoho', 'invoice', 'inv-42', 'zoho-rev', 'test'), 'INV-42')], occurredAt: '2026-12-05T12:00:00.000Z'));
}

function afinaRevDecide(string $action, array $inputs = []): void
{
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();
    app(ExternalMoneyLedger::class)->decide((int) $row->id, (int) $row->revision, $action, 'manager:7', '', $inputs);
}

/** Adopts the payment of the order, lets the service reverse it and takes it out of Finance; returns the refund's id. */
function afinaRevTakeOut(): string
{
    afinaRevObserve();
    app(ExternalMoneyLedger::class)->withdraw('test', 'zoho-rev', 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', ExternalMoneyLedger::REVERSED);
    afinaRevDecide(ExternalMoneyLedger::TAKE_OUT);

    return (string) DB::table('afina_refunds')->orderByDesc('id')->value('uuid');
}

/** A refund any package can record, with the very reason the ledger gives. */
function afinaRevPackageRefund(int $amount, string $reference = 'refund-1'): string
{
    $capture = (string) DB::table('afina_payments')->orderByDesc('id')->value('remote_payment_id');

    return DB::transaction(static fn () => app(InternalPayments::class)->refund(new InternalRefund('zoho', $reference, $capture, new Money($amount, 'EUR'),
        'external_money_reversed')))->refundId;
}

function afinaRevMigration(): object
{
    return require __DIR__ . '/../../database/migrations/2027_02_07_000001_add_afina_finance_external_money_refund.php';
}

/** The database as the version before left it: take-outs whose events name no refund. */
function afinaRevBefore(): void
{
    afinaRevMigration()->down();
}

/** @return list<array{0: string, 1: ?int, 2: ?string}> */
function afinaRevDuties(CorrectionPosition $position): array
{
    return array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->refundId], $position->duties);
}

it('asks for no correction of a refund that only follows a payment the service reversed, and leaves a note', function () {
    $refund = afinaRevTakeOut();
    $position = ($this->position)();

    expect($position->duties)->toBe([])
        ->and($position->mirrored)->toHaveCount(1)
        ->and($position->mirrored[0])->toBeInstanceOf(MirroredRefund::class)
        ->toMatchObject(['refundId' => $refund, 'amountMinor' => 12300, 'currency' => 'EUR', 'service' => 'zoho', 'closedAt' => null])
        ->and($position->mirrored[0]->refundedAt)->toStartWith('2027-01-15T')
        ->and((new MirroredRefunds())->has($refund))->toBeTrue()
        // Nothing is corrected by it: the invoice stands in full.
        ->and($position->remainingMinor)->toBe(12300);
});

it('tells the event of such a refund, also without its refund id, and no event of another source', function () {
    $event = static function (string $refund): IntegrationEvent {
        $fact = DB::table('afina_refunds')->where('uuid', $refund)->value('fact_id');
        $id = DB::table('afina_transactions')->where('fact_id', $fact)->value('event_id');

        return (new EventStore())->find((string) $id)->event;
    };
    $hidden = static fn (IntegrationEvent $e, array $o = []): IntegrationEvent => IntegrationEvent::fromArray($o + ['payload' => array_diff_key($e->payload, ['refund_id' => 1, 'fact_id' => 1])] + $e->toArray());
    $mirrors = new MirroredRefunds();
    $mirrored = $event(afinaRevTakeOut());
    afinaRevObserve();
    $other = $event(afinaRevPackageRefund(1000));

    expect([$mirrors->follows($mirrored), $mirrors->follows($hidden($mirrored)), $mirrors->follows($other), $mirrors->follows($hidden($other))])->toBe([true, true, false, false])
        ->and($mirrors->follows(IntegrationEvent::fromArray(['source' => 'shop'] + $mirrored->toArray())))->toBeFalse()
        ->and($mirrors->follows($hidden($mirrored, ['event_id' => IntegrationEvent::newId()])))->toBeFalse();

    afinaRevBefore();
    expect($mirrors->follows($mirrored))->toBeFalse();
});

it('asks for no correction of the difference of a lowered payment', function () {
    afinaRevObserve();
    afinaRevObserve(12000);
    afinaRevDecide(ExternalMoneyLedger::TAKE_DIFFERENCE, ['amount' => '3.00 EUR']);

    expect(($this->position)()->duties)->toBe([])
        ->and(array_column(($this->position)()->mirrored, 'amountMinor'))->toBe([300]);
});

it('still asks for the correction of a refund a package made, whatever reason it gives', function () {
    afinaRevObserve();
    $refund = afinaRevPackageRefund(2300);
    $key = (string) DB::table(ExternalMoneyLedger::TABLE)->value('identity_key');
    $forged = afinaRevPackageRefund(1000, "external:{$key}:out:" . DB::table('afina_payments')->value('uuid'));

    expect(afinaRevDuties(($this->position)()))->toBe([[CorrectionDuty::CORRECT, 2300, $refund], [CorrectionDuty::CORRECT, 1000, $forged]])
        ->and(($this->position)()->mirrored)->toBe([])
        ->and((new MirroredRefunds())->has($refund))->toBeFalse();

    // Nor does the update take one for the ledger's: no take-out is recorded.
    afinaRevBefore();
    afinaRevMigration()->up();
    expect(afinaRevDuties(($this->position)()))->toHaveCount(2);
});

it('tells a duty a person settled from one that closed by itself', function () {
    $refund = afinaRevTakeOut();
    $ledger = new CorrectionLedger();
    $credit = $ledger->record(new Correction($this->invoice, 'efaktura', 'ef-cn-1', 'EUR', [new CorrectionLine('23', -10000, -2300, 'S')]));
    $ledger->settle($credit->id, new Settlement(Settlement::REFUND, $refund, 12300, 'EUR'));
    $position = ($this->position)();

    // The person's settlement holds the refund: there is nothing the rule would have closed.
    expect(array_filter($position->duties, static fn (CorrectionDuty $d) => $d->kind === CorrectionDuty::CORRECT))->toBe([])
        ->and($position->mirrored)->toBe([])
        ->and($position->corrections[0]->settlements)->toHaveCount(1);
});

it('closes the duties of older take-outs with a note that names the update, once', function () {
    $refund = afinaRevTakeOut();
    // Back on the invoice and reversed again: a second take-out of the same movement.
    $second = afinaRevTakeOut();
    afinaRevBefore();

    expect(afinaRevDuties(($this->position)()))->toBe([[CorrectionDuty::CORRECT, 12300, $refund], [CorrectionDuty::CORRECT, 12300, $second]])
        ->and((new MirroredRefunds())->has($refund))->toBeFalse();

    afinaRevMigration()->up();
    $position = ($this->position)();
    $stored = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all();

    expect($position->duties)->toBe([])
        ->and(array_column($position->mirrored, 'refundId'))->toBe([$refund, $second])
        ->and(array_filter(array_column($position->mirrored, 'closedAt')))->toHaveCount(2)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'taken_out')->orderBy('id')->pluck('refund_uuid')->all())->toBe([$refund, $second]);

    afinaRevMigration()->up();
    expect(DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all())->toBe($stored);
});

it('goes on with an update that stopped after its first column or its first movement', function () {
    $refund = afinaRevTakeOut();
    $second = afinaRevTakeOut();
    $event = DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'taken_out')->orderBy('id')->value('id');
    DB::table(ExternalMoneyLedger::EVENTS)->where('id', '!=', $event)->update(['refund_uuid' => null]);
    Schema::table(ExternalMoneyLedger::EVENTS, static fn ($t) => $t->dropColumn('refund_linked_ts'));
    expect((new MirroredRefunds())->has($refund))->toBeFalse();

    afinaRevMigration()->up();
    expect(array_column(($this->position)()->mirrored, 'refundId'))->toBe([$refund, $second])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('id', $event)->value('refund_linked_ts'))->toBeNull();
});

it('keeps the duty of an older take-out whose refund cannot be told for sure', function () {
    $refund = afinaRevTakeOut();
    afinaRevBefore();
    DB::table('afina_refunds')->where('uuid', $refund)->update(['provider_refund_id' => 'something else']);
    afinaRevMigration()->up();

    expect(afinaRevDuties(($this->position)()))->toBe([[CorrectionDuty::CORRECT, 12300, $refund]]);
});
