<?php

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\AdoptionResult;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMoneyReviews;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\MoneyPosition;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

const AFINA_UNB_CONNECTION = 'zoho-unb';

function afinaUnbSetUp(object $case, ?string $file = null): void
{
    $case->app = afinaFinanceBoot($file);
    $case->app->instance('app', $case->app);
    $case->app->singleton(ReviewSources::class);
    $case->app->singleton(ExternalMoneyLedger::class);
    $case->app->make(ReviewSources::class)->add(new ExternalMoneyReviews($case->app->make(ExternalMoneyLedger::class)));
    $case->app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $case->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $case->app->make(SubscriptionRegistry::class)->subscribe('tests/payments', ['PaymentCaptured', 'PaymentRefunded'], '', SubscriptionRegistry::ALL);
}

function afinaUnbLedger(): ExternalMoneyLedger
{
    return app(ExternalMoneyLedger::class);
}

function afinaUnbOrder(string $id = 'A'): OrderIdentity
{
    return new OrderIdentity('test', 'scommerce', $id);
}

function afinaUnbInvoice(string $id = '7'): ExternalIdentity
{
    return new ExternalIdentity('zoho', 'invoice', $id, AFINA_UNB_CONNECTION, 'test');
}

/** One binding of an order per role, so an order can have two invoices. */
function afinaUnbRef(string $order = 'A', string $invoice = '7'): ReferenceQuery
{
    return new ReferenceQuery('zoho', 'invoice', 'order', $order, AFINA_UNB_CONNECTION, 'test', 'scommerce', $invoice);
}

function afinaUnbBind(string $order = 'A', string $invoice = '7'): void
{
    app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(afinaUnbRef($order, $invoice), $invoice));
}

/** What a package does when the service unlinks the invoice. @return list<AdoptionResult> */
function afinaUnbUnlink(string $order = 'A', string $invoice = '7'): array
{
    return DB::transaction(static function () use ($order, $invoice) {
        $results = afinaUnbLedger()->unbound(afinaUnbInvoice($invoice), afinaUnbOrder($order), 'unlinked_in_service');
        app(ExternalReferenceRepository::class)->detach(afinaUnbRef($order, $invoice), 'unlinked_in_service');

        return $results;
    });
}

/** @param list<string> $orders the candidates, each owing 100.00 */
function afinaUnbMovement(string $kind = ExternalMovement::PAYMENT, int $amount = 10000, array $orders = ['A'], string $invoice = '7', array $overrides = []): ExternalMovement
{
    return new ExternalMovement(...array_replace(['source' => 'zoho', 'connectionId' => AFINA_UNB_CONNECTION, 'environment' => 'test', 'organization' => 'org-1',
        'kind' => $kind, 'remoteId' => 'mov-1', 'money' => new Money($amount, 'EUR'), 'occurredAt' => '2026-12-05T12:00:00.000Z',
        'candidates' => array_map(static fn (string $order) => new AdoptionTarget(afinaUnbOrder($order), 'org-1', 'EUR', 10000, afinaUnbInvoice($invoice), 'INV'), $orders),
    ], $overrides));
}

function afinaUnbObserve(string $kind = ExternalMovement::PAYMENT, int $amount = 10000, array $orders = ['A'], string $invoice = '7', array $overrides = []): AdoptionResult
{
    return afinaUnbLedger()->observe(afinaUnbMovement($kind, $amount, $orders, $invoice, $overrides));
}

function afinaUnbWithdraw(string $kind = ExternalMovement::PAYMENT, string $how = ExternalMoneyLedger::REVERSED): AdoptionResult
{
    return afinaUnbLedger()->withdraw('test', AFINA_UNB_CONNECTION, 'org-1', $kind, 'mov-1', '', $how);
}

function afinaUnbPosition(string $order = 'A'): MoneyPosition
{
    return afinaUnbLedger()->position(afinaUnbOrder($order), 'EUR', 10000);
}

function afinaUnbReview(): ?ReviewItem
{
    return app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->open(1)[0] ?? null;
}

function afinaUnbDecide(string $action, array $inputs = []): void
{
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWithInputs(afinaUnbReview()->id, $action, 'manager:7', '', $inputs);
}

function afinaUnbRow(string $remoteId = 'mov-1'): object
{
    return DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', $remoteId)->first();
}

/** A movement from before the ledger kept the invoice. */
function afinaUnbForget(): void
{
    DB::table(ExternalMoneyLedger::TABLE)->update(['bound_through' => null]);
}

/** @return list<string> */
function afinaUnbEvents(): array
{
    return DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->pluck('kind')->all();
}

/** @return list<string> */
function afinaUnbActions(): array
{
    return array_map(static fn ($action) => $action->key, afinaUnbReview()->actions);
}

/** @return array<string, int> what Finance recorded and sent */
function afinaUnbFinance(): array
{
    return ['payments' => DB::table('afina_payments')->count(), 'refunds' => DB::table('afina_refunds')->count(), 'events' => DB::table('afina_events')->count()];
}

beforeEach(function () {
    afinaUnbSetUp($this);
    afinaUnbBind();
});

dataset('credits', [ExternalMovement::CREDIT, ExternalMovement::WRITE_OFF]);

it('asks a person about a payment whose invoice was unlinked, and leaves Finance and its state as they were', function () {
    $adopted = afinaUnbObserve();
    $finance = afinaUnbFinance();
    $results = afinaUnbUnlink();
    $review = afinaUnbReview();
    $event = DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'unbound')->first();

    expect($results)->toHaveCount(1)
        ->and([$results[0]->status, $results[0]->movementId, $results[0]->state, $results[0]->code, $results[0]->paymentId])
        ->toBe([AdoptionResult::REVIEW, $adopted->movementId, ExternalMoneyLedger::ADOPTED, 'EXTERNAL_MONEY_UNBOUND', $adopted->paymentId])
        ->and(afinaUnbFinance())->toBe($finance)
        ->and(afinaUnbPosition()->cashMinor)->toBe(10000)
        ->and([$review->code, $review->details['invoice_unlinked']])->toBe([ExternalMoneyLedger::UNBOUND, 'zoho invoice 7'])
        ->and(afinaUnbActions())->toBe([ExternalMoneyLedger::TAKE_OUT, ExternalMoneyLedger::SETTLED])
        ->and([$event->evidence, $event->reason, $event->actor, (int) $event->applied_delta_minor])->toBe(['7', 'unlinked_in_service', null, 0]);
});

it('takes a credit or write-off off the order with an event', function (string $kind) {
    afinaUnbObserve($kind);
    $before = afinaUnbPosition()->openMinor;
    $results = afinaUnbUnlink();
    $event = DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'unbound')->first();

    expect([$before, afinaUnbPosition()->openMinor])->toBe([0, 10000])
        ->and([$results[0]->status, $results[0]->state, $results[0]->code])->toBe([AdoptionResult::CHANGED, ExternalMoneyLedger::DEALLOCATED, null])
        ->and((int) $event->applied_delta_minor)->toBe(-10000)
        ->and(afinaUnbReview())->toBeNull();
})->with('credits');

it('asks about money whose invoice is not known, also a credit, and offers to keep it or take it off', function (string $kind) {
    afinaUnbObserve($kind);
    afinaUnbForget();
    $results = afinaUnbUnlink();
    $counted = afinaUnbPosition()->openMinor;
    $actions = afinaUnbActions();
    $review = afinaUnbReview();
    $finance = afinaUnbFinance();
    afinaUnbDecide(ExternalMoneyLedger::TAKE_OUT);

    expect([$results[0]->status, $results[0]->state, $results[0]->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::ADOPTED, ExternalMoneyLedger::UNBOUND])
        ->and([$counted, $actions])->toBe([0, [ExternalMoneyLedger::TAKE_OUT, ExternalMoneyLedger::SETTLED]])
        ->and([$review->actions[0]->permission, $review->actions[0]->needsConfirm])->toBe(['afina_capture', true])
        ->and($review->actions[0]->label)->toBe('aFina::global.review_external_money_' . ($kind === ExternalMovement::PAYMENT ? 'take_out_unbound' : 'take_off'))
        ->and($review->actions[1]->label)->toBe('aFina::global.review_external_money_keep')
        ->and(afinaUnbPosition()->openMinor)->toBe(10000)
        ->and(afinaUnbFinance()['refunds'] - $finance['refunds'])->toBe($kind === ExternalMovement::PAYMENT ? 1 : 0)
        ->and(afinaUnbRow()->state)->toBe(ExternalMoneyLedger::DEALLOCATED)
        // Still on the invoice of no order: it neither counts nor asks again.
        ->and(afinaUnbObserve($kind)->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaUnbReview())->toBeNull();
})->with([ExternalMovement::PAYMENT, ExternalMovement::CREDIT, ExternalMovement::WRITE_OFF]);

it('changes nothing when called again, before and after a person kept the money, nor when it is observed again', function (string $kind) {
    afinaUnbObserve($kind);
    afinaUnbForget();
    afinaUnbUnlink();
    $open = afinaUnbRow();
    $repeat = afinaUnbUnlink();
    $observed = afinaUnbObserve($kind);

    expect([$repeat[0]->status, $repeat[0]->code, $observed->status])->toBe([AdoptionResult::UNCHANGED, ExternalMoneyLedger::UNBOUND, AdoptionResult::UNCHANGED])
        ->and(afinaUnbRow())->toEqual($open);

    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $kept = afinaUnbRow();

    expect([afinaUnbUnlink()[0]->status, afinaUnbObserve($kind)->status])->toBe([AdoptionResult::UNCHANGED, AdoptionResult::UNCHANGED])
        ->and(afinaUnbRow())->toEqual($kept)
        ->and(afinaUnbReview())->toBeNull()
        ->and(afinaUnbPosition()->openMinor)->toBe(0)
        ->and(afinaUnbEvents())->toBe(['adopted', 'unbound', 'settled']);
})->with([ExternalMovement::PAYMENT, ExternalMovement::CREDIT]);

it('leaves a credit taken off alone on a repeat and on every report while the invoice stays unlinked', function (string $kind) {
    afinaUnbObserve($kind);
    afinaUnbUnlink();
    $row = afinaUnbRow();

    expect([afinaUnbUnlink()[0]->status, afinaUnbObserve($kind)->status])->toBe([AdoptionResult::UNCHANGED, AdoptionResult::UNCHANGED])
        ->and(afinaUnbRow())->toEqual($row)
        // Another amount is recorded, and still does not count.
        ->and(afinaUnbObserve($kind, 9000)->status)->toBe(AdoptionResult::CHANGED)
        ->and(afinaUnbPosition()->openMinor)->toBe(10000)
        ->and(afinaUnbEvents())->toBe(['adopted', 'unbound', 'corrected']);
})->with('credits');

it('closes the review of a payment on its next report once the invoice is bound again, and asks again when it is unlinked again', function () {
    afinaUnbObserve();
    afinaUnbUnlink();
    afinaUnbBind();
    $back = afinaUnbObserve();
    $repeat = afinaUnbObserve();

    expect([$back->status, $back->code, $repeat->status])->toBe([AdoptionResult::ADOPTED, null, AdoptionResult::UNCHANGED])
        ->and(afinaUnbReview())->toBeNull()
        ->and(afinaUnbFinance()['payments'])->toBe(1)
        ->and(afinaUnbEvents())->toBe(['adopted', 'unbound', 'bound'])
        ->and(afinaUnbUnlink()[0]->code)->toBe(ExternalMoneyLedger::UNBOUND);
});

it('counts a credit again once when the invoice is bound again', function (string $kind) {
    afinaUnbObserve($kind, 4000, overrides: ['partialAllowed' => true]);
    afinaUnbUnlink();
    afinaUnbBind();
    // Reported as before, without the allowance: it was the order's already, so nobody is asked about a part.
    $back = afinaUnbObserve($kind, 4000);
    $repeat = afinaUnbObserve($kind, 4000);

    expect([$back->status, $back->state, $repeat->status])->toBe([AdoptionResult::ADOPTED, ExternalMoneyLedger::ADOPTED, AdoptionResult::UNCHANGED])
        ->and(afinaUnbPosition()->openMinor)->toBe(6000)
        ->and(afinaUnbEvents())->toBe(['adopted', 'unbound', 'restored'])
        ->and(afinaUnbUnlink()[0]->status)->toBe(AdoptionResult::CHANGED)
        ->and(afinaUnbPosition()->openMinor)->toBe(10000);
})->with('credits');

it('learns the invoice of a movement it did not know once it is bound again', function () {
    afinaUnbObserve(ExternalMovement::CREDIT);
    afinaUnbForget();
    afinaUnbUnlink();
    afinaUnbBind();
    $back = afinaUnbObserve(ExternalMovement::CREDIT);

    expect([$back->status, $back->code, afinaUnbPosition()->openMinor])->toBe([AdoptionResult::ADOPTED, null, 0])
        ->and(afinaUnbRow()->bound_through)->toBe('["zoho","invoice","7"]')
        ->and(afinaUnbUnlink()[0]->state)->toBe(ExternalMoneyLedger::DEALLOCATED);
});

it('looks only at the movements of the order when two orders share the invoice', function () {
    afinaUnbBind('B');
    afinaUnbObserve(orders: ['A']);
    afinaUnbObserve(orders: ['B'], overrides: ['remoteId' => 'mov-2']);
    afinaUnbObserve(ExternalMovement::CREDIT, 500, ['B'], overrides: ['remoteId' => 'mov-3']);
    $results = afinaUnbUnlink('A');

    expect($results)->toHaveCount(1)
        ->and($results[0]->movementId)->toBe(afinaUnbRow()->uuid)
        ->and([afinaUnbRow('mov-2')->code, afinaUnbRow('mov-2')->unbound_from])->toBe([null, null])
        ->and(afinaUnbObserve(orders: ['B'], overrides: ['remoteId' => 'mov-2'])->status)->toBe(AdoptionResult::UNCHANGED);
});

it('leaves the money of another invoice of the order alone, and of another connection', function () {
    afinaUnbBind('A', '8');
    afinaUnbObserve(ExternalMovement::CREDIT);

    expect(afinaUnbUnlink('A', '8'))->toBe([])
        ->and(afinaUnbLedger()->unbound(new ExternalIdentity('zoho', 'invoice', '7', 'zoho-other', 'test'), afinaUnbOrder(), 'unlinked'))->toBe([])
        ->and(afinaUnbLedger()->unbound(new ExternalIdentity('zoho', 'order', '7', AFINA_UNB_CONNECTION, 'test'), afinaUnbOrder(), 'unlinked'))->toBe([])
        ->and(afinaUnbPosition()->openMinor)->toBe(0)
        ->and(afinaUnbEvents())->toBe(['adopted']);
});

it('asks once about each unlinked invoice that may be the one of a movement', function () {
    afinaUnbBind('A', '8');
    afinaUnbObserve();
    afinaUnbForget();
    afinaUnbUnlink('A', '8');
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $second = afinaUnbUnlink('A', '7');
    $invoice = afinaUnbReview()->details['invoice_unlinked'];
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);

    expect([$second[0]->status, $second[0]->code, $invoice])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::UNBOUND, 'zoho invoice 7'])
        ->and([afinaUnbUnlink('A', '8')[0]->status, afinaUnbUnlink('A', '7')[0]->status])->toBe([AdoptionResult::UNCHANGED, AdoptionResult::UNCHANGED])
        ->and(afinaUnbReview())->toBeNull();
});

/** A decision sent from the page that showed $review. */
function afinaUnbDecideShown(ReviewItem $review, string $action = ExternalMoneyLedger::SETTLED): void
{
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWithInputs($review->id, $action, 'manager:7', '', []);
}

/** A payment of an order with two invoices, adopted before the ledger kept which. */
function afinaUnbUnknownOfTwo(): void
{
    afinaUnbBind('A', '8');
    afinaUnbObserve();
    afinaUnbForget();
}

it('keeps a second unlinked invoice pending and asks about each on its own, the first one first', function () {
    afinaUnbUnknownOfTwo();
    afinaUnbUnlink('A', '8');
    $first = afinaUnbReview();
    afinaUnbUnlink('A', '7');
    $both = afinaUnbReview();

    expect(fn () => afinaUnbDecideShown($first))->toThrow(ReviewException::class);

    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $second = afinaUnbReview();

    expect([$first->details['invoice_unlinked'], $both->details['invoice_unlinked'], $second?->details['invoice_unlinked']])
        ->toBe(['zoho invoice 8', 'zoho invoice 8', 'zoho invoice 7'])
        ->and($second->id)->not->toBe($both->id)
        ->and(fn () => afinaUnbDecideShown($both))->toThrow(ReviewException::class)
        ->and([afinaUnbUnlink('A', '8')[0]->status, afinaUnbUnlink('A', '7')[0]->status])->toBe([AdoptionResult::UNCHANGED, AdoptionResult::UNCHANGED]);

    afinaUnbDecide(ExternalMoneyLedger::SETTLED);

    expect(afinaUnbReview())->toBeNull()
        ->and([afinaUnbUnlink('A', '8')[0]->status, afinaUnbUnlink('A', '7')[0]->status])->toBe([AdoptionResult::UNCHANGED, AdoptionResult::UNCHANGED])
        ->and(afinaUnbPosition()->cashMinor)->toBe(10000)
        ->and(afinaUnbEvents())->toBe(['adopted', 'unbound', 'unbound', 'settled', 'settled']);
});

it('asks about a change of the payment only after the last pending invoice', function () {
    afinaUnbUnknownOfTwo();
    afinaUnbUnlink('A', '8');
    // Reported on the unlinked invoice: one on a bound invoice would end the questions.
    afinaUnbObserve(amount: 9000, invoice: '8');
    afinaUnbUnlink('A', '7');
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $second = afinaUnbReview();
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);

    expect([$second->code, $second->details['invoice_unlinked']])->toBe([ExternalMoneyLedger::UNBOUND, 'zoho invoice 7'])
        ->and(afinaUnbReview()?->code)->toBe(ExternalMoneyLedger::CASH_CHANGED);
});

it('asks about each invoice unlinked while the payment was withdrawn, and once more after a later return', function () {
    afinaUnbUnknownOfTwo();
    afinaUnbWithdraw();
    afinaUnbUnlink('A', '8');
    afinaUnbUnlink('A', '7');
    afinaUnbObserve();
    $asked = [afinaUnbReview()->details['invoice_unlinked']];
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $asked[] = afinaUnbReview()?->details['invoice_unlinked'];
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $closed = afinaUnbReview();
    afinaUnbWithdraw();
    afinaUnbObserve();
    $asked[] = afinaUnbReview()?->details['invoice_unlinked'];
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);

    expect($asked)->toBe(['zoho invoice 8', 'zoho invoice 7', 'zoho invoice 7'])
        ->and([$closed, afinaUnbReview()])->toBe([null, null]);
});

it('ends every pending question when the money is taken off', function (string $kind) {
    afinaUnbBind('A', '8');
    afinaUnbObserve($kind);
    afinaUnbForget();
    afinaUnbUnlink('A', '8');
    afinaUnbUnlink('A', '7');
    afinaUnbDecide(ExternalMoneyLedger::TAKE_OUT);

    expect(afinaUnbReview())->toBeNull()
        ->and(afinaUnbPosition()->openMinor)->toBe(10000);
})->with([ExternalMovement::PAYMENT, ExternalMovement::CREDIT]);

it('closes a review about an unknown invoice when the movement turns out to be on one still bound', function () {
    afinaUnbBind('A', '8');
    afinaUnbObserve();
    afinaUnbForget();
    afinaUnbUnlink('A', '8');

    expect(afinaUnbObserve()->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaUnbReview())->toBeNull()
        ->and(afinaUnbUnlink('A', '7')[0]->code)->toBe(ExternalMoneyLedger::UNBOUND);
});

it('rolls back with the caller\'s transaction, together with the detach', function () {
    afinaUnbObserve(ExternalMovement::CREDIT);
    $row = afinaUnbRow();

    try {
        DB::transaction(static function () {
            afinaUnbUnlink();

            throw new DomainException('the caller failed');
        });
    } catch (DomainException) {
    }

    expect(afinaUnbRow())->toEqual($row)
        ->and(afinaUnbEvents())->toBe(['adopted'])
        ->and(app(ExternalReferenceRepository::class)->find(afinaUnbRef())?->isLive())->toBeTrue()
        ->and(afinaUnbUnlink()[0]->status)->toBe(AdoptionResult::CHANGED);
});

it('takes an unbound payment out of Finance once, and counts it as new money when its invoice is bound to an order', function (string $order) {
    $first = afinaUnbObserve();
    afinaUnbUnlink();
    afinaUnbDecide(ExternalMoneyLedger::TAKE_OUT);
    $payload = (string) DB::table('afina_events')->where('event_type', 'PaymentRefunded')->value('payload');
    $quiet = afinaUnbObserve();
    $taken = afinaUnbPosition();
    afinaUnbBind($order);
    $again = afinaUnbObserve(orders: [$order]);

    expect($payload)->toContain('external_money_unbound')
        ->and([$quiet->status, $quiet->state, $quiet->paymentId])->toBe([AdoptionResult::UNCHANGED, ExternalMoneyLedger::DEALLOCATED, null])
        ->and([$taken->cashMinor, $taken->cashWithdrawnMinor, $taken->openMinor])->toBe([0, 0, 10000])
        ->and($again->status)->toBe(AdoptionResult::ADOPTED)
        ->and($again->paymentId)->not->toBe($first->paymentId)
        ->and(afinaUnbPosition($order)->openMinor)->toBe(0)
        ->and(afinaUnbFinance()['refunds'])->toBe(1);
})->with(['A', 'B']);

it('counts a credit for another order the invoice is bound to since, not for the one it left', function () {
    afinaUnbObserve(ExternalMovement::CREDIT);
    afinaUnbUnlink();
    afinaUnbBind('B');
    $moved = afinaUnbObserve(ExternalMovement::CREDIT, orders: ['B']);

    expect($moved->status)->toBe(AdoptionResult::ADOPTED)
        ->and([afinaUnbPosition('A')->openMinor, afinaUnbPosition('B')->openMinor])->toBe([10000, 0]);
});

it('keeps asking about the invoice when the payment changes too, and asks about the change after it', function () {
    afinaUnbObserve();
    afinaUnbUnlink();
    $shown = afinaUnbReview()->id;
    $changed = afinaUnbObserve(amount: 9000);
    $id = afinaUnbReview()->id;
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);
    $next = afinaUnbReview();
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);

    expect([$changed->status, $changed->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::UNBOUND])
        ->and($id)->not->toBe($shown)
        ->and($next->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(afinaUnbReview())->toBeNull()
        ->and(afinaUnbObserve(amount: 9000)->status)->toBe(AdoptionResult::UNCHANGED);
});

it('asks about a change that was open before the unlink again once the invoice is bound again', function () {
    afinaUnbObserve();
    afinaUnbObserve(overrides: ['occurredAt' => '2027-01-02T12:00:00.000Z']);
    $unbound = afinaUnbUnlink();
    afinaUnbBind();
    $back = afinaUnbObserve(overrides: ['occurredAt' => '2027-01-02T12:00:00.000Z']);

    expect($unbound[0]->code)->toBe(ExternalMoneyLedger::UNBOUND)
        ->and([$back->status, $back->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::CASH_REDATED])
        ->and(afinaUnbRow()->waiting_code)->toBeNull();
});

it('keeps an open question about a credit when its amount changes, as a new revision', function () {
    afinaUnbObserve(ExternalMovement::CREDIT);
    afinaUnbForget();
    afinaUnbUnlink();
    $shown = afinaUnbReview()->id;
    afinaUnbObserve(ExternalMovement::CREDIT, 9000);

    expect(afinaUnbReview()->code)->toBe(ExternalMoneyLedger::UNBOUND)
        ->and(afinaUnbReview()->id)->not->toBe($shown)
        ->and(afinaUnbPosition()->openMinor)->toBe(1000);
});

it('follows a payment withdrawn by the service after the unlink, and asks about the invoice again when it returns', function () {
    afinaUnbObserve();
    afinaUnbUnlink();
    $withdrawn = afinaUnbWithdraw();
    $back = afinaUnbObserve();

    expect($withdrawn->code)->toBe(ExternalMoneyLedger::CASH_REVERSED)
        ->and([$back->status, $back->state, $back->code])->toBe([AdoptionResult::REVIEW, ExternalMoneyLedger::ADOPTED, ExternalMoneyLedger::UNBOUND]);
});

it('remembers the unlink of money the service withdrew before, for its return', function () {
    afinaUnbObserve();
    afinaUnbObserve(ExternalMovement::CREDIT, 500, overrides: ['remoteId' => 'mov-2', 'candidates' => []]);
    afinaUnbWithdraw();
    $unbound = afinaUnbUnlink();
    $back = afinaUnbObserve();

    expect([$unbound[0]->status, $unbound[0]->code])->toBe([AdoptionResult::CHANGED, ExternalMoneyLedger::CASH_REVERSED])
        ->and($back->code)->toBe(ExternalMoneyLedger::UNBOUND);
});

it('never counts a credit again that was withdrawn and came back while its invoice is unlinked', function (bool $unlinkedFirst) {
    afinaUnbObserve(ExternalMovement::CREDIT);
    $unlinkedFirst ? afinaUnbUnlink() : afinaUnbWithdraw(ExternalMovement::CREDIT);
    $unlinkedFirst ? afinaUnbWithdraw(ExternalMovement::CREDIT) : afinaUnbUnlink();
    $back = afinaUnbObserve(ExternalMovement::CREDIT);

    expect($back->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaUnbPosition()->openMinor)->toBe(10000);
})->with([true, false]);

it('closes the question about a credit the service withdraws, and asks again when it returns', function () {
    afinaUnbObserve(ExternalMovement::CREDIT);
    afinaUnbForget();
    afinaUnbUnlink();
    afinaUnbWithdraw(ExternalMovement::CREDIT);

    expect(afinaUnbReview())->toBeNull()
        ->and(afinaUnbObserve(ExternalMovement::CREDIT)->code)->toBe(ExternalMoneyLedger::UNBOUND);
});

it('records the invoice of a movement a person counts, read when they decide', function (bool $bound, string $through, int $asked) {
    afinaUnbBind('B');
    // Fits two orders, so a person chooses.
    afinaUnbObserve(ExternalMovement::CREDIT, orders: ['A', 'B']);

    if (!$bound) {
        app(ExternalReferenceRepository::class)->detach(afinaUnbRef(), 'unlinked');
    }

    afinaUnbDecide(ExternalMoneyLedger::ADOPT, ['target' => 'scommerce:order:A']);

    expect(afinaUnbRow()->bound_through)->toBe($through)
        ->and(afinaUnbUnlink())->toHaveCount($asked);
})->with([[true, '["zoho","invoice","7"]', 1], [false, '', 0]]);

it('does not know the invoice of a movement counted from a review older than the binding', function () {
    afinaUnbObserve(ExternalMovement::CREDIT, 4000);
    $candidates = json_decode((string) afinaUnbRow()->candidates, true);
    unset($candidates[0]['binding']);
    DB::table(ExternalMoneyLedger::TABLE)->update(['candidates' => json_encode($candidates)]);
    afinaUnbDecide(ExternalMoneyLedger::ADOPT, ['target' => 'scommerce:order:A']);

    expect(afinaUnbRow()->bound_through)->toBeNull()
        ->and(afinaUnbUnlink()[0]->code)->toBe(ExternalMoneyLedger::UNBOUND);
});

it('records the invoice of an existing payment, and lets a person only keep one the shop recorded', function () {
    $capture = static fn (string $source) => DB::transaction(static fn () => app(InternalPayments::class)->capture(new InternalCapture(
        $source, 'ref-' . $source, new Money(10000, 'EUR'), 'test', 'final', 'scommerce', 'A')))->paymentId;
    afinaUnbLedger()->adoptExisting(afinaUnbMovement(), $capture('zoho'));
    $existing = afinaUnbUnlink();
    afinaUnbDecide(ExternalMoneyLedger::SETTLED);

    afinaUnbBind();
    $shop = $capture('giftcard');
    afinaUnbLedger()->recognise(static fn (string $uuid) => $uuid === $shop ? 'VS-1' : null);
    $matched = afinaUnbObserve(overrides: ['remoteId' => 'mov-2', 'reference' => 'VS-1']);
    afinaUnbUnlink();

    expect($existing[0]->code)->toBe(ExternalMoneyLedger::UNBOUND)
        ->and($matched->status)->toBe(AdoptionResult::MATCHED)
        ->and(afinaUnbRow('mov-2')->code)->toBe(ExternalMoneyLedger::UNBOUND)
        ->and(afinaUnbActions())->toBe([ExternalMoneyLedger::SETTLED])
        ->and(fn () => afinaUnbDecide(ExternalMoneyLedger::TAKE_OUT))->toThrow(ReviewException::class);
});

it('works as before until the migration ran, and refuses to unlink rather than do nothing', function () {
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_14_000001_add_afina_finance_external_money_binding.php';
    $migration->down();
    $this->app->forgetInstance(ExternalMoneyLedger::class);
    afinaUnbObserve();
    afinaUnbWithdraw();
    $back = afinaUnbObserve();
    $tracks = afinaUnbLedger()->tracksBindings();

    expect(fn () => afinaUnbUnlink())->toThrow(FinanceException::class, 'migrations')
        ->and(app(ExternalReferenceRepository::class)->find(afinaUnbRef())?->isLive())->toBeTrue();

    $migration->up();
    $migration->up();

    expect([$back->status, $tracks, afinaUnbLedger()->tracksBindings()])->toBe([AdoptionResult::ADOPTED, false, true])
        ->and(afinaUnbRow()->bound_through)->toBeNull()
        ->and(afinaUnbUnlink()[0]->code)->toBe(ExternalMoneyLedger::UNBOUND);
});

it('refuses an invoice without an id, of another environment, or a reason that is missing or too long', function (ExternalIdentity $invoice, string $reason) {
    expect(fn () => afinaUnbLedger()->unbound($invoice, afinaUnbOrder(), $reason))->toThrow(FinanceException::class);
})->with([
    'no id' => fn () => [new ExternalIdentity('zoho', 'invoice', '', AFINA_UNB_CONNECTION, 'test'), 'unlinked'],
    'environment' => fn () => [new ExternalIdentity('zoho', 'invoice', '7', AFINA_UNB_CONNECTION, 'live'), 'unlinked'],
    'no reason' => fn () => [new ExternalIdentity('zoho', 'invoice', '7', AFINA_UNB_CONNECTION, 'test'), ' '],
    'long reason' => fn () => [new ExternalIdentity('zoho', 'invoice', '7', AFINA_UNB_CONNECTION, 'test'), str_repeat('x', 65)],
]);

it('stores the longest invoice id, and tells it apart from one that differs in its case', function () {
    $long = str_repeat('Ž', 95) . 'a';
    app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'invoice', 'order', 'C', AFINA_UNB_CONNECTION, 'test', 'scommerce'), $long));
    afinaUnbObserve(ExternalMovement::CREDIT, orders: ['C'], invoice: $long);

    expect(afinaUnbLedger()->unbound(afinaUnbInvoice(mb_strtolower($long)), afinaUnbOrder('C'), str_repeat('ž', 64)))->toBe([])
        ->and(afinaUnbLedger()->unbound(afinaUnbInvoice($long), afinaUnbOrder('C'), str_repeat('ž', 64))[0]->status)->toBe(AdoptionResult::CHANGED)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'unbound')->value('evidence'))->toBe($long);
});

/** Runs $test with a second session `peer` on the same database. */
function afinaUnbRace(object $case, callable $test): void
{
    $file = tempnam(sys_get_temp_dir(), 'afina-unb');
    afinaUnbSetUp($case, $file);
    $peer = DB::connection('peer');

    try {
        afinaUnbBind();
        $test($peer);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        while ($peer->transactionLevel() > 0) {
            $peer->rollBack();
        }
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
}

/** Whether $call, run as another worker, gave up waiting for a lock. */
function afinaUnbPeerWaits(callable $call): bool
{
    DB::setDefaultConnection('peer');

    try {
        $call();
    } catch (PDOException $e) {
        return afinaIsLockTimeout($e) ?: throw $e;
    } finally {
        DB::setDefaultConnection('default');
    }

    return false;
}

it('waits for an adoption in flight, and then finds the movement it adopted', function () {
    afinaUnbRace($this, function (Connection $peer) {
        DB::beginTransaction();
        afinaUnbObserve(ExternalMovement::CREDIT);
        $waited = afinaUnbPeerWaits(static fn () => afinaUnbUnlink());
        DB::commit();

        expect($waited)->toBeTrue()
            ->and(afinaUnbUnlink()[0]->status)->toBe(AdoptionResult::CHANGED)
            ->and(afinaUnbPosition()->openMinor)->toBe(10000);
    });
});

it('makes a report of the same money wait for an unlink in flight, and the credit stays off', function () {
    afinaUnbRace($this, function (Connection $peer) {
        afinaUnbObserve(ExternalMovement::CREDIT);
        DB::beginTransaction();
        afinaUnbUnlink();
        // Another amount, so that it writes: SQLite makes no reader wait.
        $waited = afinaUnbPeerWaits(static fn () => afinaUnbObserve(ExternalMovement::CREDIT, 9000));
        DB::commit();

        expect($waited)->toBeTrue()
            ->and(afinaUnbObserve(ExternalMovement::CREDIT, 9000)->status)->toBe(AdoptionResult::CHANGED)
            ->and(afinaUnbPosition()->openMinor)->toBe(10000);
    });
});

it('locks the order\'s money before the movements and the reference, as a report does', function () {
    afinaUnbObserve();
    $statements = afinaLockedStatements();
    afinaUnbUnlink();
    $locked = array_values(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'for update')));
    $detach = array_keys(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_starts_with($sql, 'update') && str_contains($sql, 'afina_external_refs')));
    $rows = array_keys(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'afina_finance_external_money') && str_contains($sql, 'for update')));

    expect($locked[0])->toContain('afina_order_money')
        ->and($locked[1])->toContain('afina_finance_external_money')
        ->and($rows[0])->toBeLessThan($detach[0]);
});
