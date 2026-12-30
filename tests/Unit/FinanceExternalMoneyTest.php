<?php

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\AdoptionResult;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMoneyReviews;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFina\Finance\External\OriginAllocation;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

const AFINA_EXT_CONNECTION = 'zoho-conn-1';

/** Binds the service's invoice $invoice to shop order $order, as an accounting package does when it exports the order. */
function afinaExtBind(string $order, string $invoice, string $environment = 'test'): ExternalIdentity
{
    app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(
        new ReferenceQuery('zoho', 'invoice', 'order', $order, AFINA_EXT_CONNECTION, $environment, 'scommerce'), $invoice));

    return new ExternalIdentity('zoho', 'invoice', $invoice, AFINA_EXT_CONNECTION, $environment);
}

function afinaExtTarget(string $order, ?int $due = 10000, bool $bound = true, string $environment = 'test', string $organization = 'org-1', string $currency = 'EUR'): AdoptionTarget
{
    return new AdoptionTarget(new OrderIdentity($environment, 'scommerce', $order), $organization, $currency, $due,
        $bound ? afinaExtBind($order, 'inv-' . $order, $environment) : null, 'INV-' . $order);
}

function afinaExtMovement(array $overrides = []): ExternalMovement
{
    return new ExternalMovement(...array_replace([
        'source' => 'zoho',
        'connectionId' => AFINA_EXT_CONNECTION,
        'environment' => 'test',
        'organization' => 'org-1',
        'kind' => ExternalMovement::PAYMENT,
        'remoteId' => 'pay-1',
        'money' => new Money(10000, 'EUR'),
        'candidates' => [afinaExtTarget('813')],
        'occurredAt' => '2026-12-05T12:00:00.000Z',
    ], $overrides));
}

/** Money the shop took for an order itself, as a gift card redemption. */
function afinaRecordGiftcard(string $order, int $amount): void
{
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(new Elcreator\aFina\Finance\Internal\InternalCapture(
        'giftcard', 'gc-' . $order, new Money($amount, 'EUR'), 'test', 'final', 'scommerce', $order)));
}

function afinaExtLedger(): ExternalMoneyLedger
{
    return app(ExternalMoneyLedger::class);
}

function afinaExtCounts(): array
{
    return array_map(static fn (string $table) => DB::table($table)->count(), [
        'payments' => 'afina_payments', 'transactions' => 'afina_transactions', 'events' => 'afina_events', 'deliveries' => 'afina_deliveries']);
}

function afinaExtPosition(string $order = '813', ?int $due = 10000): Elcreator\aFina\Finance\External\MoneyPosition
{
    return afinaExtLedger()->position(new OrderIdentity('test', 'scommerce', $order), 'EUR', $due);
}

/** The open review of a movement, as the Reviews tab lists it. */
function afinaExtReview(string $movementId): ?Elcreator\aFina\Review\ReviewItem
{
    foreach (app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->open(1) as $item) {
        if ($item->subject === "external_money:{$movementId}") {
            return $item;
        }
    }

    return null;
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->instance('app', $this->app);
    $this->app->singleton(ReviewSources::class);
    $this->app->singleton(ExternalMoneyLedger::class);
    $this->app->make(ReviewSources::class)->add(new ExternalMoneyReviews($this->app->make(ExternalMoneyLedger::class)));
    $this->app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $this->app->make(SubscriptionRegistry::class)->subscribe('tests/payments', ['PaymentCaptured'], '', SubscriptionRegistry::ALL);
});

it('adopts a manual bank payment once: one capture, one event, the same answer on a late repeat', function () {
    $before = afinaExtCounts();
    $first = afinaExtLedger()->observe(afinaExtMovement());
    $again = afinaExtLedger()->observe(afinaExtMovement());
    $after = afinaExtCounts();
    $payment = DB::table('afina_payments')->where('uuid', $first->paymentId)->first();

    expect($first->status)->toBe(AdoptionResult::ADOPTED)
        ->and($again->status)->toBe(AdoptionResult::UNCHANGED)
        ->and($again->paymentId)->toBe($first->paymentId)
        ->and($after['payments'] - $before['payments'])->toBe(1)
        ->and($after['transactions'] - $before['transactions'])->toBe(1)
        ->and($after['events'] - $before['events'])->toBe(1)
        ->and($payment->provider)->toBe('zoho')
        ->and($payment->order_local_id)->toBe('813')
        ->and((int) $payment->captured_minor)->toBe(10000)
        ->and($payment->method_code)->toBe('bank_transfer')
        ->and(afinaExtPosition()->openMinor)->toBe(0)
        ->and(afinaExtPosition()->cashMinor)->toBe(10000)
        ->and(app(ExternalOrigins::class)->adoptedFrom($first->paymentId))->toBe(AFINA_EXT_CONNECTION)
        ->and(app(ExternalOrigins::class)->mayExport(AFINA_EXT_CONNECTION, $first->paymentId))->toBeFalse()
        ->and(app(ExternalOrigins::class)->mayExport('dolibarr-conn', $first->paymentId))->toBeTrue()
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe(['adopted']);
});

it('never adopts back a payment aFina exported, also when its webhook comes late', function () {
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-1');
    $before = afinaExtCounts();

    $result = afinaExtLedger()->observe(afinaExtMovement());
    $late = afinaExtLedger()->observe(afinaExtMovement());

    expect($result->status)->toBe(AdoptionResult::OWN_EXPORT)
        ->and($late->status)->toBe(AdoptionResult::UNCHANGED)
        ->and($late->state)->toBe(ExternalMoneyLedger::OWN_EXPORT)
        ->and(afinaExtCounts())->toBe($before)
        ->and(afinaExtReview($result->movementId))->toBeNull();
});

it('holds money that may be an export whose outcome is open, and adopts it after it failed', function () {
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));

    $held = afinaExtLedger()->observe(afinaExtMovement());
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', 'local-pay-1');
    $recheck = afinaExtLedger()->observe(afinaExtMovement());

    expect($held->code)->toBe(ExternalMoneyLedger::EXPORT_UNCLEAR)
        ->and(afinaExtCounts()['payments'])->toBe(1)
        ->and($recheck->status)->toBe(AdoptionResult::ADOPTED);
});

it('holds money again while a retried export of a failed attempt is open, and never reopens a confirmed one', function () {
    $origins = app(ExternalOrigins::class);
    $order = new OrderIdentity('test', 'scommerce', '813');
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', $order, new Money(10000, 'EUR'));
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', 'local-pay-1');
    // The retry may reach the service while its answer is lost.
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', $order, new Money(10000, 'EUR'));

    $held = afinaExtLedger()->observe(afinaExtMovement());

    expect($held->code)->toBe(ExternalMoneyLedger::EXPORT_UNCLEAR)
        ->and(afinaExtCounts()['payments'])->toBe(0);

    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-1');
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', $order, new Money(10000, 'EUR'));

    expect($origins->isOwnExport('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'pay-1'))->toBeTrue()
        ->and(afinaExtLedger()->observe(afinaExtMovement())->state)->toBe(ExternalMoneyLedger::OWN_EXPORT);
});

it('never adopts an export confirmed while its money waited, neither on a recheck nor by a person', function () {
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));
    $held = afinaExtLedger()->observe(afinaExtMovement());
    $review = afinaExtReview($held->movementId);
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-1');

    expect(fn () => app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)
        ->resolveWithInputs($review->id, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:813']))->toThrow(ReviewException::class)
        ->and(afinaExtLedger()->observe(afinaExtMovement())->state)->toBe(ExternalMoneyLedger::OWN_EXPORT)
        ->and(afinaExtReview($held->movementId))->toBeNull()
        ->and(afinaExtCounts()['payments'])->toBe(0);

    // A second pass after a recheck, without the person: the same.
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-2', 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));
    afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2']));
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-2', 'payment', 'pay-2');

    expect(afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2']))->status)->toBe(AdoptionResult::OWN_EXPORT)
        ->and(afinaExtCounts()['payments'])->toBe(0);
});

it('refuses once to count money for a chosen order that was paid meanwhile, and shows the excess', function () {
    $result = afinaExtLedger()->observe(afinaExtMovement(['candidates' => [afinaExtTarget('813'), afinaExtTarget('814')]]));
    $review = afinaExtReview($result->movementId);
    afinaRecordGiftcard('814', 10000);
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);

    expect(fn () => $source->resolveWithInputs($review->id, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:814']))->toThrow(ReviewException::class)
        ->and(afinaExtReview($result->movementId)->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(afinaExtCounts()['payments'])->toBe(1);

    // Shown the excess, the person may still say both payments are real.
    $source->resolveWithInputs(afinaExtReview($result->movementId)->id, 'adopt', 'manager:7', 'both real', ['target' => 'scommerce:order:814']);
    expect(afinaExtPosition('814')->cashMinor)->toBe(20000)->and(afinaExtPosition('814')->openMinor)->toBe(-10000);
});

it('refuses a decision once when the order\'s open amount moved while the review stayed the same kind, and shows the new amount', function () {
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
    $more = static fn (string $order, string $ref, int $amount) => DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)
        ->capture(new Elcreator\aFina\Finance\Internal\InternalCapture('giftcard', $ref, new Money($amount, 'EUR'), 'test', 'final', 'scommerce', $order)));

    // An excess that grows: the order was paid on the site, then paid again.
    afinaRecordGiftcard('814', 10000);
    $excess = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-x', 'candidates' => [afinaExtTarget('814')]]));
    $shown = afinaExtReview($excess->movementId);
    $more('814', 'gc-814-again', 3000);

    expect($excess->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and($shown->details['candidate.1.open'])->toBe('0.00 EUR')
        ->and(fn () => $source->resolveWithInputs($shown->id, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:814']))->toThrow(ReviewException::class)
        ->and(afinaExtReview($excess->movementId)->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(afinaExtReview($excess->movementId)->id)->not->toBe($shown->id)
        ->and(afinaExtReview($excess->movementId)->details['candidate.1.open'])->toBe('-30.00 EUR')
        ->and(afinaExtPosition('814')->cashMinor)->toBe(13000);

    $source->resolveWithInputs(afinaExtReview($excess->movementId)->id, 'adopt', 'manager:7', 'all real', ['target' => 'scommerce:order:814']);
    expect(afinaExtPosition('814')->cashMinor)->toBe(23000);

    // A part that now happens to fit exactly: the person decided on other numbers.
    $partial = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-y', 'candidates' => [afinaExtTarget('815', 15000)]]));
    $seen = afinaExtReview($partial->movementId);
    $more('815', 'gc-815', 5000);

    expect($partial->code)->toBe(ExternalMoneyLedger::PARTIAL)
        ->and(fn () => $source->resolveWithInputs($seen->id, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:815']))->toThrow(ReviewException::class)
        ->and(afinaExtPosition('815', 15000)->cashMinor)->toBe(5000)
        ->and(afinaExtReview($partial->movementId)->details['candidate.1.open'])->toBe('100.00 EUR');
});

it('lets only a manager with the capture permission count money for an order through the review tool', function () {
    require_once __DIR__ . '/../mcp.php';
    $this->app->instance(Psr\Log\LoggerInterface::class, new AfinaMcpLog());
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'));
    $result = afinaExtLedger()->observe(afinaExtMovement(['candidates' => [afinaExtTarget('813'), afinaExtTarget('814')]]));
    $args = ['source' => ExternalMoneyReviews::KEY, 'id' => afinaExtReview($result->movementId)->id, 'action' => 'adopt',
        'inputs' => ['target' => 'scommerce:order:813'], 'reason' => 'bank line 14', 'confirm' => true];

    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE]);
    $refused = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args);

    expect($refused['ok'])->toBeFalse()->and(json_encode($refused))->toContain('afina_capture')->and(afinaExtCounts()['payments'])->toBe(0);

    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE, Elcreator\aFina\Security\Permissions::CAPTURE]);
    $done = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args);

    expect($done['ok'])->toBeTrue()
        ->and(afinaExtPosition('813')->openMinor)->toBe(0)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'adopted')->value('reason'))->toBe('bank line 14')
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'adopted')->value('actor'))->toContain((string) AFINA_MCP_MANAGER);
});

it('sends two equal payments for two orders to the manager, and adopts the chosen one with the capture permission', function () {
    $movement = afinaExtMovement(['candidates' => [afinaExtTarget('813'), afinaExtTarget('814')]]);
    $result = afinaExtLedger()->observe($movement);
    $review = afinaExtReview($result->movementId);
    $adopt = $review->actions[0];

    expect($result->code)->toBe(ExternalMoneyLedger::AMBIGUOUS)
        ->and(afinaExtCounts()['payments'])->toBe(0)
        ->and($review->closableBy)->toBe('actions_only')
        ->and(array_map(static fn ($a) => $a->key, $review->actions))->toBe(['adopt', 'decline'])
        ->and($adopt->permission)->toBe('afina_capture')
        ->and($adopt->needsConfirm)->toBeTrue()
        ->and($adopt->inputs[0]->options)->toBe(['scommerce:order:813', 'scommerce:order:814']);

    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
    $opened = DB::table(ExternalMoneyLedger::TABLE)->sole();

    expect((int) $opened->opened_ts)->toBe(Carbon\Carbon::now()->getTimestamp())
        ->and($source->openCount(Carbon\Carbon::now()->subMinute()))->toBe(1);
    $moment = $source->find($review->id)->createdAt->getTimestamp();
    // The website moves: the moment stays.
    afinaSiteZone('Pacific/Auckland');
    expect($source->find($review->id)->createdAt->getTimestamp())->toBe($moment);
    afinaSiteZone(null);
    Carbon\Carbon::setTestNow(Carbon\Carbon::createFromTimestamp($moment));

    expect(fn () => $source->dismiss($review->id, 'manager:7', 'looks fine'))->toThrow(ReviewException::class);

    $source->resolveWithInputs($review->id, 'adopt', 'manager:7', 'bank statement line 14', ['target' => 'scommerce:order:814']);

    expect(afinaExtPosition('814')->openMinor)->toBe(0)
        ->and(afinaExtPosition('813')->openMinor)->toBe(10000)
        ->and(afinaExtReview($result->movementId))->toBeNull()
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'adopted')->value('actor'))->toBe('manager:7')
        // A form sent twice is refused and changes nothing.
        ->and(fn () => $source->resolveWithInputs($review->id, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:814']))->toThrow(ReviewException::class)
        ->and(afinaExtCounts()['payments'])->toBe(1)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->sole())->toMatchObject(['opened_at' => null, 'opened_ts' => null]);
});

it('adopts the first of two equal payments for one order and holds the second as an excess', function () {
    $first = afinaExtLedger()->observe(afinaExtMovement());
    $second = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2']));

    expect($first->status)->toBe(AdoptionResult::ADOPTED)
        ->and($second->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(afinaExtCounts()['payments'])->toBe(1);

    // The person declines it as a duplicate: it never counts.
    $review = afinaExtReview($second->movementId);
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($review->id, 'decline', 'manager:7', 'same bank line twice');

    expect(afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2']))->state)->toBe(ExternalMoneyLedger::DECLINED)
        ->and(afinaExtCounts()['payments'])->toBe(1)
        ->and(afinaExtPosition()->openMinor)->toBe(0);
});

it('holds a bank payment for an order already paid on the site', function () {
    $payment = afinaFinancePay('test', 10000, '813');
    afinaFinanceDeliver(afinaFinanceBody('evt_1', 'payment.captured', $payment));

    $result = afinaExtLedger()->observe(afinaExtMovement());

    expect($result->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(afinaExtPosition()->cashMinor)->toBe(10000);
});

it('holds a partial payment unless the package allows parts, then adds the parts up exactly', function () {
    $held = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(4000, 'EUR')]));
    $part = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'money' => new Money(4000, 'EUR'), 'partialAllowed' => true]));
    $rest = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-3', 'money' => new Money(6000, 'EUR'), 'partialAllowed' => true]));

    expect($held->code)->toBe(ExternalMoneyLedger::PARTIAL)
        ->and($part->status)->toBe(AdoptionResult::ADOPTED)
        ->and($rest->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtPosition()->openMinor)->toBe(0);

    // The order is paid now: adopting the held part would be an excess, so the stale decision is refused and the review shows it.
    $review = afinaExtReview($held->movementId);
    expect(fn () => app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)
        ->resolveWithInputs($review->id, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:813']))->toThrow(ReviewException::class)
        ->and(afinaExtReview($held->movementId)->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(afinaExtCounts()['payments'])->toBe(2);
});

/** A voucher used on order 813. */
function afinaExtVoucher(int $amount, string $role, string $voucherTreatment, string $reference = 'use-1'): string
{
    return DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(new Elcreator\aFina\Finance\Internal\InternalCapture(
        'giftcard', $reference, new Money($amount, 'EUR'), 'test', 'final', 'scommerce', '813',
        treatment: new Elcreator\aFina\Finance\Internal\CaptureTreatment($role, $voucherTreatment, $reference))))->paymentId;
}

function afinaExtParts(?int $due = 10000): array
{
    $position = afinaExtPosition('813', $due);

    return [$position->cashMinor, $position->discountMinor, $position->openMinor, $position->settledMinor()];
}

it('counts a promotional voucher as a lower price and not as money: the rest is adopted, more is an excess', function (int $paid, bool $parts, string $status, ?string $code) {
    afinaExtVoucher(4000, 'discount', 'promotional');
    $before = afinaExtParts();
    $result = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money($paid, 'EUR'), 'partialAllowed' => $parts]));

    expect($before)->toBe([0, 4000, 6000, 4000])
        ->and(afinaExtParts(null))->toBe([$status === AdoptionResult::ADOPTED ? $paid : 0, 4000, null, $status === AdoptionResult::ADOPTED ? $paid + 4000 : 4000])
        ->and([$result->status, $result->code])->toBe([$status, $code]);
})->with([
    'the rest' => [6000, false, AdoptionResult::ADOPTED, null],
    'the whole total' => [10000, true, AdoptionResult::REVIEW, ExternalMoneyLedger::EXCESS],
    'a part' => [2000, false, AdoptionResult::REVIEW, ExternalMoneyLedger::PARTIAL],
]);

it('counts a voucher of unknown treatment as money until somebody decides, then by the decision, with the same amount open', function (string $decided, array $after) {
    $payment = afinaExtVoucher(4000, 'review', 'unknown');
    $before = afinaExtParts();
    $decide = static fn () => app(Elcreator\aFina\Finance\Internal\TreatmentDecisions::class)->decide($payment, $decided, 'person', 'manager:5');

    try {
        DB::transaction(static function () use ($decide) {
            $decide();
            throw new RuntimeException('stopped');
        });
    } catch (RuntimeException) {
    }

    $interrupted = afinaExtParts();
    $decide();
    $decide();

    expect($before)->toBe([4000, 0, 6000, 4000])
        ->and($interrupted)->toBe($before)
        ->and(afinaExtParts())->toBe($after);
})->with([
    'promotional' => ['promotional', [0, 4000, 6000, 4000]],
    'multi-purpose' => ['multi_purpose', [4000, 0, 6000, 4000]],
]);

it('counts what a refund left of a promotional voucher, beside a voucher that was paid for', function () {
    afinaExtVoucher(4000, 'discount', 'promotional');
    afinaExtVoucher(1000, 'payment', 'multi_purpose', 'use-2');
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
        'giftcard', 'back-1', 'use-1', new Money(1500, 'EUR'))));

    expect(afinaExtParts())->toBe([1000, 2500, 6500, 3500]);
});

it('keeps a partial credit apart from cash and never makes it a payment', function () {
    $credit = afinaExtLedger()->observe(afinaExtMovement(['kind' => ExternalMovement::CREDIT, 'remoteId' => 'cn-1', 'money' => new Money(2500, 'EUR'),
        'partialAllowed' => true, 'source' => 'unregistered_pkg']));
    $writeOff = afinaExtLedger()->observe(afinaExtMovement(['kind' => ExternalMovement::WRITE_OFF, 'remoteId' => 'wo-1', 'money' => new Money(500, 'EUR'), 'partialAllowed' => true]));
    $cash = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(7000, 'EUR')]));
    $position = afinaExtPosition();

    expect($credit->status)->toBe(AdoptionResult::ADOPTED)
        ->and($credit->paymentId)->toBeNull()
        ->and($writeOff->status)->toBe(AdoptionResult::ADOPTED)
        ->and($cash->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtCounts()['payments'])->toBe(1)
        ->and($position->cashMinor)->toBe(7000)
        ->and($position->creditMinor)->toBe(2500)
        ->and($position->writeOffMinor)->toBe(500)
        ->and($position->openMinor)->toBe(0);
});

it('adopts each part of a split allocation for its own order', function () {
    $a = afinaExtLedger()->observe(afinaExtMovement(['allocationId' => 'alloc-a', 'money' => new Money(6000, 'EUR'), 'candidates' => [afinaExtTarget('813', 6000)]]));
    $b = afinaExtLedger()->observe(afinaExtMovement(['allocationId' => 'alloc-b', 'money' => new Money(4000, 'EUR'), 'candidates' => [afinaExtTarget('814', 4000)]]));

    expect($a->status)->toBe(AdoptionResult::ADOPTED)
        ->and($b->status)->toBe(AdoptionResult::ADOPTED)
        ->and($a->paymentId)->not->toBe($b->paymentId)
        ->and(afinaExtPosition('813', 6000)->openMinor)->toBe(0)
        ->and(afinaExtPosition('814', 4000)->openMinor)->toBe(0);
});

it('records a reversal as a linked event: a credit stops counting, a payment stays in Finance and waits for a person', function () {
    afinaExtLedger()->observe(afinaExtMovement(['kind' => ExternalMovement::CREDIT, 'remoteId' => 'cn-1', 'money' => new Money(2500, 'EUR'), 'partialAllowed' => true]));
    $cash = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(7500, 'EUR')]));
    $before = afinaExtCounts();

    $credit = afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::CREDIT, 'cn-1', '', ExternalMoneyLedger::DEALLOCATED, 'credit removed from INV-813');
    $reversed = afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', ExternalMoneyLedger::REVERSED, 'payment voided');
    $position = afinaExtPosition();
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->get();

    expect($credit->status)->toBe(AdoptionResult::CHANGED)
        ->and($reversed->code)->toBe(ExternalMoneyLedger::CASH_REVERSED)
        ->and(afinaExtCounts())->toBe($before)
        ->and((int) DB::table('afina_payments')->where('uuid', $cash->paymentId)->value('captured_minor'))->toBe(7500)
        ->and($position->cashMinor)->toBe(7500)
        ->and($position->cashWithdrawnMinor)->toBe(7500)
        ->and($position->creditMinor)->toBe(0)
        ->and($position->openMinor)->toBe(10000)
        ->and($events->pluck('kind')->all())->toBe(['adopted', 'adopted', 'deallocated', 'reversed'])
        ->and((int) $events[2]->follows_id)->toBe((int) $events[0]->id)
        ->and((int) $events[2]->applied_delta_minor)->toBe(-2500)
        ->and((int) $events[3]->applied_delta_minor)->toBe(0);

    $review = afinaExtReview($cash->movementId);
    expect(array_map(static fn ($a) => $a->key, $review->actions))->toBe(['take_out', 'settled']);
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($review->id, 'settled', 'manager:7', 'refund booked by the accountant');

    expect(afinaExtReview($cash->movementId))->toBeNull()
        ->and(afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', ExternalMoneyLedger::REVERSED)->status)
        ->toBe(AdoptionResult::UNCHANGED);
});

it('counts a withdrawn payment refunded in Finance once: the refund takes it out of cash, not out of the open amount again', function () {
    $cash = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', ExternalMoneyLedger::REVERSED, 'payment voided');

    DB::table('afina_payments')->where('uuid', $cash->paymentId)->update(['refunded_minor' => 3000]);
    $partial = afinaExtPosition();
    DB::table('afina_payments')->where('uuid', $cash->paymentId)->update(['refunded_minor' => 10000]);
    $full = afinaExtPosition();

    expect([$partial->cashMinor, $partial->cashWithdrawnMinor, $partial->openMinor])->toBe([7000, 7000, 10000])
        ->and([$full->cashMinor, $full->cashWithdrawnMinor, $full->openMinor])->toBe([0, 0, 10000]);
});

it('records a later change of an adopted payment as a correction without rewriting Finance', function () {
    $first = afinaExtLedger()->observe(afinaExtMovement());
    $changed = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));

    expect($changed->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and((int) DB::table('afina_payments')->where('uuid', $first->paymentId)->value('captured_minor'))->toBe(10000)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe(['adopted', 'corrected']);
});

it('keeps the change of an adopted payment under review when it comes back at the changed amount, and closes it at the captured one', function () {
    $first = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', ExternalMoneyLedger::REVERSED, 'payment voided');
    $changed = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));

    expect($changed->state)->toBe(ExternalMoneyLedger::ADOPTED)
        ->and($changed->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(afinaExtReview($first->movementId)->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(afinaExtPosition()->cashWithdrawnMinor)->toBe(0);

    afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1', '', ExternalMoneyLedger::REVERSED, 'payment voided');
    $captured = afinaExtLedger()->observe(afinaExtMovement());

    expect($captured->status)->toBe(AdoptionResult::ADOPTED)
        ->and($captured->code)->toBeNull()
        ->and(afinaExtReview($first->movementId))->toBeNull()
        ->and((int) DB::table(ExternalMoneyLedger::TABLE)->where('uuid', $first->movementId)->value('amount_minor'))->toBe(10000)
        ->and((int) DB::table('afina_payments')->where('uuid', $first->paymentId)->value('captured_minor'))->toBe(10000);
});

it('restores a deallocated credit when it is applied again, and corrects its amount', function () {
    $credit = afinaExtMovement(['kind' => ExternalMovement::CREDIT, 'remoteId' => 'cn-1', 'money' => new Money(2500, 'EUR'), 'partialAllowed' => true]);
    afinaExtLedger()->observe($credit);
    afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::CREDIT, 'cn-1', '', ExternalMoneyLedger::DEALLOCATED);
    $back = afinaExtLedger()->observe($credit);
    $less = afinaExtLedger()->observe(afinaExtMovement(['kind' => ExternalMovement::CREDIT, 'remoteId' => 'cn-1', 'money' => new Money(2000, 'EUR')]));

    expect($back->status)->toBe(AdoptionResult::ADOPTED)
        ->and($less->status)->toBe(AdoptionResult::CHANGED)
        ->and(afinaExtPosition()->creditMinor)->toBe(2000)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->sum('applied_delta_minor'))->toEqual(2000);
});

it('matches by organization, environment, currency and binding', function () {
    $otherOrg = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-a', 'candidates' => [afinaExtTarget('813', organization: 'org-2')]]));
    $otherCurrency = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-b', 'candidates' => [afinaExtTarget('813', currency: 'CZK')]]));
    $live = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-c', 'candidates' => [afinaExtTarget('813', environment: 'live')]]));
    $unbound = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-d', 'candidates' => [afinaExtTarget('813', bound: false)]]));
    $wrongBinding = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-e', 'candidates' => [
        new AdoptionTarget(new OrderIdentity('test', 'scommerce', '813'), 'org-1', 'EUR', 10000, afinaExtBind('999', 'inv-999'))]]));
    $unknownDue = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-f', 'candidates' => [afinaExtTarget('813', null)]]));
    $liveBinding = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-g', 'candidates' => [
        new AdoptionTarget(new OrderIdentity('test', 'scommerce', '820'), 'org-1', 'EUR', 10000, afinaExtBind('820', 'inv-820', 'live'))]]));

    expect([$otherOrg->code, $otherCurrency->code, $live->code, $unbound->code, $wrongBinding->code, $unknownDue->code, $liveBinding->code])->toBe([
        ExternalMoneyLedger::UNMATCHED, ExternalMoneyLedger::UNMATCHED, ExternalMoneyLedger::UNMATCHED, ExternalMoneyLedger::UNMATCHED,
        ExternalMoneyLedger::UNMATCHED, ExternalMoneyLedger::OPEN_UNKNOWN, ExternalMoneyLedger::UNMATCHED])
        ->and(afinaExtCounts()['payments'])->toBe(0)
        ->and(afinaExtReview($otherOrg->movementId)->actions[0]->key)->toBe('decline')
        // An unbound suggestion can be chosen by a person.
        ->and(array_map(static fn ($a) => $a->key, afinaExtReview($unbound->movementId)->actions))->toBe(['adopt', 'decline']);
});

it('closes the change review when an adopted payment comes back at the captured amount', function () {
    $first = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    $back = afinaExtLedger()->observe(afinaExtMovement());

    expect($back->status)->toBe(AdoptionResult::ADOPTED)
        ->and($back->code)->toBeNull()
        ->and(afinaExtReview($first->movementId))->toBeNull()
        ->and((int) DB::table(ExternalMoneyLedger::TABLE)->where('uuid', $first->movementId)->value('amount_minor'))->toBe(10000);
});

it('does not hold money of one organization for an open export to another organization of the connection', function () {
    app(ExternalOrigins::class)->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));

    $other = afinaExtLedger()->observe(afinaExtMovement(['organization' => 'org-2', 'candidates' => [afinaExtTarget('813', organization: 'org-2')]]));
    $same = afinaExtLedger()->observe(afinaExtMovement());

    expect($other->status)->toBe(AdoptionResult::ADOPTED)
        ->and($same->code)->toBe(ExternalMoneyLedger::EXPORT_UNCLEAR);
});

it('keeps the same remote id in two organizations and environments apart', function () {
    $a = afinaExtLedger()->observe(afinaExtMovement());
    $b = afinaExtLedger()->observe(afinaExtMovement(['organization' => 'org-2', 'candidates' => [afinaExtTarget('814', organization: 'org-2')]]));
    $c = afinaExtLedger()->observe(afinaExtMovement(['environment' => 'live', 'candidates' => [afinaExtTarget('815', environment: 'live')]]));

    expect([$a->status, $b->status, $c->status])->toBe([AdoptionResult::ADOPTED, AdoptionResult::ADOPTED, AdoptionResult::ADOPTED])
        ->and(count(array_unique([$a->paymentId, $b->paymentId, $c->paymentId])))->toBe(3);
});

it('tells an export to one organization from money with the same remote id in another organization of the connection', function () {
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', new OrderIdentity('test', 'scommerce', '900'), new Money(10000, 'EUR'));
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-1');

    $other = afinaExtLedger()->observe(afinaExtMovement(['organization' => 'org-2', 'candidates' => [afinaExtTarget('814', organization: 'org-2')]]));
    $own = afinaExtLedger()->observe(afinaExtMovement());

    expect($other->status)->toBe(AdoptionResult::ADOPTED)
        ->and($own->status)->toBe(AdoptionResult::OWN_EXPORT)
        ->and(afinaExtCounts()['payments'])->toBe(1);
});

it('adopts an unmatched payment by itself once a recheck finds its binding, and keeps the review id while nothing changed', function () {
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));
    $id = afinaExtReview($held->movementId)->id;
    afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));
    $same = afinaExtReview($held->movementId)->id;
    afinaExtLedger()->observe(afinaExtMovement(['candidates' => [afinaExtTarget('813', bound: false), afinaExtTarget('814', bound: false)]]));
    $changed = afinaExtReview($held->movementId)->id;
    $adopted = afinaExtLedger()->observe(afinaExtMovement());

    expect($same)->toBe($id)
        ->and($changed)->not->toBe($id)
        ->and($adopted->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtReview($held->movementId))->toBeNull()
        ->and(fn () => app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($changed, 'decline', 'manager:7', ''))->toThrow(ReviewException::class);
});

it('takes verified evidence for a service it cannot read, and refuses cash from a status or a balance alone', function () {
    $evidence = afinaExtLedger()->observe(afinaExtMovement(['basis' => ExternalMovement::EVIDENCE, 'evidence' => 'bank statement 2026-12 line 14']));

    expect($evidence->status)->toBe(AdoptionResult::ADOPTED)
        ->and(fn () => afinaExtMovement(['basis' => ExternalMovement::EVIDENCE]))->toThrow(FinanceException::class)
        ->and(fn () => afinaExtMovement(['remoteId' => '']))->toThrow(FinanceException::class)
        ->and(fn () => afinaExtMovement(['money' => new Money(0, 'EUR')]))->toThrow(FinanceException::class)
        ->and(fn () => afinaExtLedger()->observe(afinaExtMovement(['source' => 'unregistered_pkg', 'remoteId' => 'pay-9'])))->toThrow(FinanceException::class);
});

it('answers unknown for a withdrawal of a movement it never saw', function () {
    expect(afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'nope', '', ExternalMoneyLedger::REVERSED)->status)
        ->toBe(AdoptionResult::UNKNOWN);
});

it('registers its review source with Finance', function () {
    $app = afinaFinanceBoot();
    $app->singleton(ReviewSources::class);
    (new Elcreator\aFina\Finance\FinanceServiceProvider($app))->register();

    expect($app->make(ReviewSources::class)->get(ExternalMoneyReviews::KEY))->toBeInstanceOf(ExternalMoneyReviews::class)
        ->and($app->make(ExternalMoneyLedger::class))->toBe($app->make(ExternalMoneyLedger::class));
});

it('has an English title, remedy and labels for every review code and decision', function () {
    $lang = require afinaPath('lang/en/global.php');

    foreach ([...ExternalMoneyLedger::SELECTION, ...ExternalMoneyLedger::CASH, ExternalMoneyLedger::UNBOUND] as $code) {
        expect($lang)->toHaveKeys(['review_' . strtolower($code), 'review_' . strtolower($code) . '_remedy']);
    }

    foreach ([ExternalMoneyLedger::ADOPT, ExternalMoneyLedger::DECLINE, ExternalMoneyLedger::SETTLED, ExternalMoneyLedger::TAKE_OUT,
        ExternalMoneyLedger::TAKE_DIFFERENCE, 'keep', 'take_out_unbound', 'take_off'] as $action) {
        expect($lang)->toHaveKeys(['review_external_money_' . $action, 'review_external_money_' . $action . '_confirm']);
    }

    expect($lang)->toHaveKeys(['review_external_money', 'review_external_money_target', 'review_external_money_difference', 'review_external_money_waits', 'review_external_money_cash_waits', 'review_external_money_unbound_waits']);
});

it('links a payment the service shows with the reference of one a person recorded, and adds no money', function () {
    afinaRecordGiftcard('813', 10000);
    $recorded = DB::table('afina_payments')->value('uuid');
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $recorded ? 'VS 2026 0042' : null);
    $before = afinaExtCounts();
    $result = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'vs20260042']));
    $again = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'vs20260042']));

    expect([$result->status, $result->code])->toBe([AdoptionResult::MATCHED, null])
        ->and($result->paymentId)->toBe($recorded)
        ->and($again->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaExtCounts())->toBe($before)
        ->and(afinaExtPosition()->cashMinor)->toBe(10000)
        ->and(afinaExtPosition()->openMinor)->toBe(0)
        // The recorded payment is in the service already: an exporter must not send it there again.
        ->and(app(ExternalOrigins::class)->mayExport(AFINA_EXT_CONNECTION, $recorded))->toBeFalse()
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe(['matched']);
});

it('links the service\'s copy of a recorded payment refunded in part meanwhile: refunds are movements of their own', function () {
    afinaRecordGiftcard('813', 10000);
    $recorded = DB::table('afina_payments')->value('uuid');
    DB::table('afina_payments')->where('uuid', $recorded)->update(['refunded_minor' => 3000]);
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $recorded ? 'VS-1' : null);
    $before = afinaExtCounts();
    $result = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-1']));

    expect([$result->status, $result->code, $result->paymentId])->toBe([AdoptionResult::MATCHED, null, $recorded])
        ->and(afinaExtCounts())->toBe($before);

    // Refunded in full and only the amount matches: a person links it, and the review still finds the payment.
    afinaRecordGiftcard('814', 10000);
    $second = DB::table('afina_payments')->where('order_local_id', '814')->value('uuid');
    DB::table('afina_payments')->where('uuid', $second)->update(['refunded_minor' => 10000]);
    $before = afinaExtCounts();
    afinaExtLedger()->recognise(static fn () => 'VS-1');
    $held = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-3', 'reference' => 'VS-3', 'candidates' => [afinaExtTarget('814', 10000)]]));

    expect($held->code)->toBe(ExternalMoneyLedger::RECORDED);

    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaExtReview($held->movementId)->id, 'same', 'manager:1', 'one bank line');

    expect(DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', 'pay-3')->value('payment_uuid'))->toBe($second)
        ->and(afinaExtCounts())->toBe($before);
});

it('asks a person when only the amount matches a recorded payment, and links it on their word', function () {
    afinaRecordGiftcard('813', 10000);
    $recorded = DB::table('afina_payments')->value('uuid');
    afinaExtLedger()->recognise(static fn () => 'VS-1');
    $held = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-2']));
    $review = afinaExtReview($held->movementId);

    expect($held->code)->toBe(ExternalMoneyLedger::RECORDED)
        ->and(array_map(static fn ($a) => $a->key, $review->actions))->toBe(['same', 'adopt', 'decline']);

    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($review->id, 'same', 'manager:1', 'one bank line');

    expect(DB::table('afina_payments')->count())->toBe(1)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->value('payment_uuid'))->toBe($recorded)
        ->and((array) DB::table(ExternalMoneyLedger::EVENTS)->first(['kind', 'applied_delta_minor', 'actor', 'reason']))
        ->toBe(['kind' => 'matched', 'applied_delta_minor' => 0, 'actor' => 'manager:1', 'reason' => 'one bank line'])
        ->and(afinaExtPosition()->openMinor)->toBe(0);
});

it('never links to a payment that crossed to the service already or when two of the amount were recorded', function () {
    afinaRecordGiftcard('813', 10000);
    $first = DB::table('afina_payments')->value('uuid');
    afinaExtLedger()->recognise(static fn () => 'VS-1');
    // Adopted from the same connection before as another movement.
    app(ExternalOrigins::class)->adopted('test', AFINA_EXT_CONNECTION, 'org-1', $first, 'payment', 'pay-0', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));

    expect(afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-1']))->code)->toBe(ExternalMoneyLedger::EXCESS);

    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(new Elcreator\aFina\Finance\Internal\InternalCapture(
        'giftcard', 'gc-814a', new Money(5000, 'EUR'), 'test', 'final', 'scommerce', '814')));
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(new Elcreator\aFina\Finance\Internal\InternalCapture(
        'giftcard', 'gc-814b', new Money(5000, 'EUR'), 'test', 'final', 'scommerce', '814')));

    expect(afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'money' => new Money(5000, 'EUR'), 'reference' => 'VS-1',
        'candidates' => [afinaExtTarget('814', 10000)]]))->code)->toBe(ExternalMoneyLedger::RECORDED);
});

/** The shop's receipt of 100.00 for order 813, which a package recognises by the reference VS-1. */
function afinaExtReceipt(): string
{
    afinaRecordGiftcard('813', 10000);
    $receipt = (string) DB::table('afina_payments')->value('uuid');
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $receipt ? 'VS-1' : null);

    return $receipt;
}

function afinaExtSend(string $payment): void
{
    app(ExternalOrigins::class)->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', $payment, 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));
}

it('links the service\'s copy of a receipt whose export the service refused, and lets no retry send it', function () {
    $receipt = afinaExtReceipt();
    $origins = app(ExternalOrigins::class);
    afinaExtSend($receipt);
    $open = $origins->crossed(AFINA_EXT_CONNECTION, $receipt);
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', $receipt);
    $failed = $origins->crossed(AFINA_EXT_CONNECTION, $receipt);
    $before = afinaExtCounts();
    $linked = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-1']));

    expect([$open, $failed])->toBe([true, false])
        ->and([$linked->status, $linked->paymentId])->toBe([AdoptionResult::MATCHED, $receipt])
        ->and(afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-1']))->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaExtCounts())->toBe($before)
        ->and(afinaExtPosition()->cashMinor)->toBe(10000)
        ->and($origins->crossed(AFINA_EXT_CONNECTION, $receipt))->toBeTrue()
        ->and($origins->mayExport(AFINA_EXT_CONNECTION, $receipt))->toBeFalse();
});

it('asks a person about an equal amount of a refused export, also while the order owes more', function () {
    afinaExtSend($receipt = afinaExtReceipt());
    app(ExternalOrigins::class)->failed('test', AFINA_EXT_CONNECTION, 'payment', $receipt);
    $before = afinaExtCounts();

    expect(afinaExtLedger()->observe(afinaExtMovement(['candidates' => [afinaExtTarget('813', 20000)]]))->code)->toBe(ExternalMoneyLedger::RECORDED)
        ->and(afinaExtCounts())->toBe($before);
});

it('holds the service\'s copy while the retry of a refused export is open, and as an excess once it was made', function () {
    afinaExtSend($receipt = afinaExtReceipt());
    $origins = app(ExternalOrigins::class);
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', $receipt);
    afinaExtSend($receipt);
    $open = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-1']));
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', $receipt, 'payment', 'pay-2');

    expect($open->code)->toBe(ExternalMoneyLedger::EXPORT_UNCLEAR)
        ->and(afinaExtLedger()->observe(afinaExtMovement(['reference' => 'VS-1']))->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and(afinaExtCounts()['payments'])->toBe(1);
});

it('keeps an export a package writes as failed again and again failed, also after an interrupted run', function () {
    // aFinaFakturoid up to 0.1.29 asks crossed() before it writes a failed export for a first send without an origin.
    $origins = app(ExternalOrigins::class);
    $backfill = function (bool $interrupted = false) use ($origins): void {
        $origins->crossed(AFINA_EXT_CONNECTION, 'local-pay-1') || DB::transaction(function () use ($origins, $interrupted) {
            afinaExtSend('local-pay-1');
            $interrupted ? throw new RuntimeException('stopped') : $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', 'local-pay-1');
        });
    };
    $rows = fn () => DB::table(ExternalOrigins::TABLE)->orderBy('id')->get(['local_ref', 'state', 'amount_minor', 'remote_id'])->map(static fn ($r) => (array) $r)->all();
    $backfill();
    $first = $rows();
    $backfill();
    expect(fn () => $backfill(true))->toThrow(RuntimeException::class, 'stopped');

    expect($rows())->toEqual($first)
        ->and(array_column($first, 'state'))->toBe([ExternalOrigins::FAILED])
        ->and($origins->openAttempt('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', [new OrderIdentity('test', 'scommerce', '813')], new Money(10000, 'EUR')))->toBeFalse();

    // Once the first send turned out to be made, the failed export becomes that one.
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-7');

    expect($origins->crossed(AFINA_EXT_CONNECTION, 'local-pay-1'))->toBeTrue()
        ->and(DB::table(ExternalOrigins::TABLE)->count())->toBe(1)
        ->and(afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-7']))->status)->toBe(AdoptionResult::OWN_EXPORT);
});

it('holds a copy of one of two equal recorded payments while the order still owes more, and links it on a person\'s word', function () {
    $capture = static fn (string $id) => DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(
        new Elcreator\aFina\Finance\Internal\InternalCapture('giftcard', $id, new Money(5000, 'EUR'), 'test', 'final', 'scommerce', '815')));
    $capture('gc-815a');
    $capture('gc-815b');
    $first = DB::table('afina_payments')->orderBy('id')->value('uuid');
    afinaExtLedger()->recognise(static fn () => 'VS-1');
    $copy = static fn (string $remoteId, string $reference) => afinaExtLedger()->observe(afinaExtMovement(['remoteId' => $remoteId,
        'money' => new Money(5000, 'EUR'), 'reference' => $reference, 'candidates' => [afinaExtTarget('815', 20000)]]));
    $held = $copy('pay-815', 'VS-9');

    expect($held->code)->toBe(ExternalMoneyLedger::RECORDED)
        // Two recorded payments carry the reference: it names neither of them.
        ->and($copy('pay-815r', 'VS-1')->code)->toBe(ExternalMoneyLedger::RECORDED)
        ->and(DB::table('afina_payments')->count())->toBe(2);

    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaExtReview($held->movementId)->id, 'same', 'manager:1', '');

    expect(DB::table('afina_payments')->count())->toBe(2)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', 'pay-815')->value('payment_uuid'))->toBe($first);
});

it('links the one of two equal recorded payments that has the reference, the other on a person\'s word, then checks new money as usual', function () {
    $capture = static fn (string $id) => DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(
        new Elcreator\aFina\Finance\Internal\InternalCapture('giftcard', $id, new Money(5000, 'EUR'), 'test', 'final', 'scommerce', '816')));
    $capture('gc-816a');
    $capture('gc-816b');
    [$first, $second] = DB::table('afina_payments')->orderBy('id')->pluck('uuid')->all();
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $first ? 'VS-A' : ($payment === $second ? 'VS-B' : null));
    $copy = static fn (string $remoteId, string $reference) => afinaExtLedger()->observe(afinaExtMovement(['remoteId' => $remoteId,
        'money' => new Money(5000, 'EUR'), 'reference' => $reference, 'candidates' => [afinaExtTarget('816', 20000)]]));
    $matched = $copy('pay-816b', 'VS-B');
    $held = $copy('pay-816x', 'VS-9');

    expect([$matched->status, $matched->paymentId])->toBe([AdoptionResult::MATCHED, $second])
        ->and($held->code)->toBe(ExternalMoneyLedger::RECORDED);

    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaExtReview($held->movementId)->id, 'same', 'manager:1', '');
    $new = $copy('pay-816c', 'VS-C');

    expect(DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', 'pay-816x')->value('payment_uuid'))->toBe($first)
        // Both recorded payments stand for a movement now: a third one goes to the usual check of what the order owes.
        ->and($new->code)->toBe(ExternalMoneyLedger::PARTIAL)
        ->and(DB::table('afina_payments')->count())->toBe(2);
});

/** The binding of order $order to the service's invoice $invoice, as a package detaches it. */
function afinaExtRefOf(string $order): ReferenceQuery
{
    return new ReferenceQuery('zoho', 'invoice', 'order', $order, AFINA_EXT_CONNECTION, 'test', 'scommerce');
}

/** A payment on invoice $invoice for order $order that binds nothing by itself, unlike afinaExtMovement(). */
function afinaExtOnInvoice(string $remoteId, int $amount, string $order = 'A', string $invoice = '7'): ExternalMovement
{
    return new ExternalMovement('zoho', AFINA_EXT_CONNECTION, 'test', 'org-1', ExternalMovement::PAYMENT, $remoteId, new Money($amount, 'EUR'),
        [new AdoptionTarget(new OrderIdentity('test', 'scommerce', $order), 'org-1', 'EUR', 10000,
            new ExternalIdentity('zoho', 'invoice', $invoice, AFINA_EXT_CONNECTION, 'test'), 'INV-' . $invoice)]);
}

it('adopts only for a live binding: a detach sends new money to review and keeps what was adopted, a re-attach binds again', function () {
    $references = app(ExternalReferenceRepository::class);
    $references->attach(new ReferenceBinding(afinaExtRefOf('A'), '7'));
    $first = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));

    $references->detach(afinaExtRefOf('A'), 'unlinked');
    $second = afinaExtLedger()->observe(afinaExtOnInvoice('pay-2', 4000));
    $repeat = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));

    $relinked = $references->attach(new ReferenceBinding(afinaExtRefOf('A'), '7'));

    expect($first->status)->toBe(AdoptionResult::ADOPTED)
        ->and($second->status)->toBe(AdoptionResult::REVIEW)
        ->and($second->code)->toBe(ExternalMoneyLedger::UNMATCHED)
        ->and($repeat->status)->toBe(AdoptionResult::UNCHANGED)
        ->and($repeat->paymentId)->toBe($first->paymentId)
        ->and(afinaExtPosition('A')->cashMinor)->toBe(10000)
        ->and($relinked->isLive())->toBeTrue()
        ->and(DB::table('afina_external_refs')->where('local_id', 'A')->count())->toBe(1)
        // Bound again, the held payment is checked against what the order owes on its next report: nothing any more.
        ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-2', 4000))->code)->toBe(ExternalMoneyLedger::EXCESS);
});

it('classifies a review that lost its only binding again on its next report', function () {
    $references = app(ExternalReferenceRepository::class);
    $references->attach(new ReferenceBinding(afinaExtRefOf('A'), '7'));
    $held = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 4000));
    $shown = afinaExtReview($held->movementId)->id;

    $references->detach(afinaExtRefOf('A'), 'unlinked');
    $again = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 4000));

    expect($held->code)->toBe(ExternalMoneyLedger::PARTIAL)
        ->and($again->code)->toBe(ExternalMoneyLedger::UNMATCHED)
        ->and(afinaExtReview($held->movementId)->id)->not->toBe($shown)
        ->and(json_decode((string) DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', 'pay-1')->value('candidates'), true)[0]['bound'])->toBeFalse()
        ->and(afinaExtCounts()['payments'])->toBe(0);
});

it('keeps a payment adopted when the detach lands right after the binding was read', function () {
    $references = app(ExternalReferenceRepository::class);
    $references->attach(new ReferenceBinding(afinaExtRefOf('A'), '7'));
    $detached = null;
    $fired = false;
    DB::connection()->listen(function ($query) use (&$detached, &$fired, $references) {
        if (!$fired && str_contains($query->sql, 'afina_external_refs') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $fired = true;
            $detached = $references->detach(afinaExtRefOf('A'), 'unlinked');
        }
    });

    $adopted = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));

    expect($detached?->isLive())->toBeFalse()
        ->and($adopted->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000))->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-2', 500))->code)->toBe(ExternalMoneyLedger::UNMATCHED);
});

/** Runs $test with a second session `peer` on the same database, set up like beforeEach. */
function afinaExtRace(object $case, callable $test): void
{
    $file = tempnam(sys_get_temp_dir(), 'afina-ext');
    $case->app = afinaFinanceBoot($file);
    $case->app->instance('app', $case->app);
    $case->app->singleton(ReviewSources::class);
    $case->app->singleton(ExternalMoneyLedger::class);
    $case->app->make(ReviewSources::class)->add(new ExternalMoneyReviews($case->app->make(ExternalMoneyLedger::class)));
    $case->app->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $peer = DB::connection('peer');

    try {
        app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(afinaExtRefOf('A'), '7'));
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

/** Whether $call gave up waiting for a lock another session holds. */
function afinaExtWaits(callable $call): bool
{
    try {
        $call();
    } catch (PDOException $e) {
        return afinaIsLockTimeout($e) ?: throw $e;
    }

    return false;
}

/** The detach a package's other worker runs, on the session $db. */
function afinaExtDetachOn(Illuminate\Database\Connection $db): int
{
    $id = (string) $db->table('afina_external_refs')->where('local_id', 'A')->value('id');

    return $db->table('afina_external_refs')->where('id', $id)->where('detached_key', '')
        ->update(['detached_key' => $id, 'detached_at' => '2026-12-06 10:00:00.000', 'detach_reason' => 'unlinked']);
}

it('makes an observe wait for a detach in flight, then sends the money to review', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        $peer->beginTransaction();
        afinaExtDetachOn($peer);
        $waited = afinaExtWaits(fn () => afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000)));
        $peer->commit();
        $after = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));

        expect($waited)->toBeTrue()
            ->and($after->code)->toBe(ExternalMoneyLedger::UNMATCHED)
            ->and(afinaExtCounts()['payments'])->toBe(0);
    });
});

it('makes a detach wait for an observe in flight, and the adopted payment stays', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        DB::beginTransaction();
        $adopted = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));
        $waited = afinaExtWaits(fn () => afinaExtDetachOn($peer));
        DB::commit();
        $detached = afinaExtDetachOn($peer);

        expect($adopted->status)->toBe(AdoptionResult::ADOPTED)
            ->and($waited)->toBeTrue()
            ->and($detached)->toBe(1)
            ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000))->status)->toBe(AdoptionResult::UNCHANGED)
            ->and(app(ExternalReferenceRepository::class)->find(afinaExtRefOf('A')))->toBeNull();
    });
});

it('tells the ledger kind of the payment adopted or linked, and none while nothing counts', function () {
    $adopted = afinaExtLedger()->observe(afinaExtMovement(['ledgerKind' => 'deposit']));
    afinaRecordGiftcard('900', 10000);
    $recorded = DB::table('afina_payments')->where('order_local_id', '900')->value('uuid');
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $recorded ? 'VS 900' : null);
    $linked = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'ledgerKind' => 'deposit', 'reference' => 'vs900', 'candidates' => [afinaExtTarget('900')]]));
    $held = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-3', 'candidates' => [afinaExtTarget('901', bound: false)]]));

    expect([$adopted->status, $adopted->ledgerKind])->toBe([AdoptionResult::ADOPTED, 'deposit'])
        // The shop's receipt keeps its own kind; the movement's is only what a new capture would have.
        ->and([$linked->status, $linked->ledgerKind])->toBe([AdoptionResult::MATCHED, 'final'])
        ->and([$held->status, $held->ledgerKind])->toBe([AdoptionResult::REVIEW, null])
        ->and(afinaExtLedger()->observe(afinaExtMovement(['ledgerKind' => 'deposit']))->ledgerKind)->toBe('deposit')
        ->and((new AdoptionResult(AdoptionResult::UNKNOWN, '', ''))->ledgerKind)->toBeNull();
});

it('binds an invoice whose reference names the order type with the order\'s source, and no other source\'s order', function () {
    $references = app(ExternalReferenceRepository::class);
    $references->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'invoice', 'scommerce.order', 'A', AFINA_EXT_CONNECTION, 'test', ''), '7'));
    $references->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'invoice', 'shopify.order', 'B', AFINA_EXT_CONNECTION, 'test', ''), '8'));
    $references->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'invoice', 'scommerce.order', 'C', AFINA_EXT_CONNECTION, 'test', 'shopify'), '9'));

    expect(afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000, 'A', '7'))->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-2', 10000, 'B', '8'))->code)->toBe(ExternalMoneyLedger::UNMATCHED)
        // A reference of another source never binds, whatever its type says.
        ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-3', 10000, 'C', '9'))->code)->toBe(ExternalMoneyLedger::UNMATCHED)
        // The binding by the plain type still holds.
        ->and(afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-4']))->status)->toBe(AdoptionResult::ADOPTED);
});

it('refuses an export and an adoption before the origins table exists', function () {
    DB::connection()->getSchemaBuilder()->drop(ExternalOrigins::TABLE);
    $origins = app(ExternalOrigins::class);
    $order = new OrderIdentity('test', 'scommerce', '813');

    $exporting = fn () => $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', $order, new Money(10000, 'EUR'));
    $exported = fn () => $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-9');

    expect($exporting)->toThrow(FinanceException::class, 'run the aFina migrations first')
        ->and($exported)->toThrow(FinanceException::class, 'run the aFina migrations first');

    // Nothing was recorded, so there is nothing to end.
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', 'local-pay-1');

    // An adoption is refused rather than made without its origin.
    expect(fn () => $origins->adopted('test', AFINA_EXT_CONNECTION, 'org-1', 'local-pay-1', 'payment', 'pay-9', $order, new Money(10000, 'EUR')))->toThrow(FinanceException::class)
        ->and($origins->mayExport(AFINA_EXT_CONNECTION, 'local-pay-1'))->toBeTrue()
        ->and($origins->adoptedFrom('local-pay-1'))->toBeNull()
        ->and($origins->exportedTo(AFINA_EXT_CONNECTION, 'local-pay-1'))->toBeFalse()
        ->and($origins->crossed(AFINA_EXT_CONNECTION, 'local-pay-1'))->toBeFalse()
        ->and($origins->openAttempt('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', [$order], new Money(10000, 'EUR')))->toBeFalse()
        // Arguments are still checked: a wrong call is a bug before and after the migration.
        ->and(fn () => $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'Payment', 'x', 'payment', $order, new Money(1, 'EUR')))->toThrow(FinanceException::class, 'origin kind');

    // The interrupted export goes on once the migrations ran.
    (require dirname(__DIR__, 2) . '/database/migrations/2027_01_04_000001_create_afina_finance_external_money.php')->up();
    $exporting();
    $exported();
    $exported();

    expect(DB::table(ExternalOrigins::TABLE)->pluck('state')->all())->toBe([ExternalOrigins::CONFIRMED])
        ->and(afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-9']))->status)->toBe(AdoptionResult::OWN_EXPORT);
});

it('finds a movement\'s state without observing it, and nothing for one it never saw', function () {
    $find = fn (string $remoteId) => afinaExtLedger()->find('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, $remoteId);
    $held = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'candidates' => [afinaExtTarget('900', bound: false)]]));
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    $before = DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get()->all();

    $review = $find('pay-2');
    $counted = $find('pay-1');

    expect($find('pay-9'))->toBeNull()
        ->and(afinaExtLedger()->find('test', AFINA_EXT_CONNECTION, 'org-2', ExternalMovement::PAYMENT, 'pay-1'))->toBeNull()
        ->and([$review->movementId, $review->state, $review->code, $review->order, $review->paymentId])
        ->toBe([$held->movementId, ExternalMoneyLedger::REVIEW, ExternalMoneyLedger::UNMATCHED, null, null])
        ->and($review->inReview())->toBeTrue()
        ->and([$counted->state, $counted->code, $counted->paymentId, $counted->ledgerKind])->toBe([ExternalMoneyLedger::ADOPTED, null, $adopted->paymentId, 'final'])
        ->and($counted->order?->localId)->toBe('813')
        ->and([$counted->money->amount_minor, $counted->money->currency])->toBe([10000, 'EUR'])
        ->and(DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get()->all())->toEqual($before);

    DB::connection()->getSchemaBuilder()->drop(ExternalMoneyLedger::EVENTS);
    DB::connection()->getSchemaBuilder()->drop(ExternalMoneyLedger::TABLE);
    expect($find('pay-1'))->toBeNull();
});

/** A payment the package captured itself before it reported money to the ledger. */
function afinaExtCapturedBefore(string $order = '813', int $amount = 10000, string $source = 'zoho', string $ledgerKind = 'final'): string
{
    return DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->capture(new Elcreator\aFina\Finance\Internal\InternalCapture(
        $source, "old-{$source}-{$order}-{$amount}", new Money($amount, 'EUR'), 'test', $ledgerKind, 'scommerce', $order)))->paymentId;
}

it('adopts a payment the package captured before as it is: no second capture, never exported back, unchanged when observed', function () {
    $captured = afinaExtCapturedBefore(ledgerKind: 'deposit');
    $before = afinaExtCounts();

    $result = afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);
    $repeat = afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);
    $observed = afinaExtLedger()->observe(afinaExtMovement());

    expect([$result->status, $result->code, $result->paymentId, $result->ledgerKind])->toBe([AdoptionResult::ADOPTED, null, $captured, 'deposit'])
        ->and($result->state)->toBe(ExternalMoneyLedger::ADOPTED)
        ->and([$repeat->status, $repeat->paymentId])->toBe([AdoptionResult::UNCHANGED, $captured])
        ->and([$observed->status, $observed->paymentId])->toBe([AdoptionResult::UNCHANGED, $captured])
        ->and(afinaExtCounts())->toBe($before)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->count())->toBe(1)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe(['existing'])
        ->and(app(ExternalOrigins::class)->mayExport(AFINA_EXT_CONNECTION, $captured))->toBeFalse()
        ->and(app(ExternalOrigins::class)->adoptedFrom($captured))->toBe(AFINA_EXT_CONNECTION)
        ->and(afinaExtPosition()->cashMinor)->toBe(10000)
        ->and(afinaExtPosition()->openMinor)->toBe(0)
        ->and(afinaExtLedger()->find('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1')?->order?->localId)->toBe('813');
});

it('keeps an adopted existing payment unchanged on a repeat after its invoice was detached', function () {
    app(ExternalReferenceRepository::class)->attach(new ReferenceBinding(afinaExtRefOf('A'), '7'));
    $captured = afinaExtCapturedBefore('A');
    $adopted = afinaExtLedger()->adoptExisting(afinaExtOnInvoice('pay-1', 10000), $captured);
    app(ExternalReferenceRepository::class)->detach(afinaExtRefOf('A'), 'unlinked');

    $repeat = afinaExtLedger()->adoptExisting(afinaExtOnInvoice('pay-1', 10000), $captured);

    expect($adopted->status)->toBe(AdoptionResult::ADOPTED)
        ->and([$repeat->status, $repeat->paymentId, $repeat->code])->toBe([AdoptionResult::UNCHANGED, $captured, null])
        ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000))->status)->toBe(AdoptionResult::UNCHANGED);
});

it('closes the review of a payment observed before it was adopted as the existing capture', function () {
    $captured = afinaExtCapturedBefore();
    $held = afinaExtLedger()->observe(afinaExtMovement());

    $result = afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);

    expect($held->code)->toBe(ExternalMoneyLedger::EXCESS)
        ->and([$result->status, $result->movementId, $result->code])->toBe([AdoptionResult::ADOPTED, $held->movementId, null])
        ->and(afinaExtReview($held->movementId))->toBeNull()
        ->and(afinaExtCounts()['payments'])->toBe(1)
        ->and(afinaExtPosition()->openMinor)->toBe(0);
});

it('refuses an existing payment that does not fit the movement, and writes nothing', function () {
    $other = afinaExtCapturedBefore('900');
    $smaller = afinaExtCapturedBefore('813', 4000);
    $giftcard = afinaExtCapturedBefore('813', 10000, 'giftcard');
    $before = afinaExtCounts();
    $refused = fn (string $payment, array $movement = []) => afinaExtLedger()->adoptExisting(afinaExtMovement($movement), $payment);

    expect([$refused('no-such-payment')->status, $refused('no-such-payment')->code])->toBe([AdoptionResult::REFUSED, ExternalMoneyLedger::EXISTING_UNKNOWN])
        ->and($refused($smaller)->code)->toBe(ExternalMoneyLedger::EXISTING_DIFFERS)
        ->and($refused($giftcard)->code)->toBe(ExternalMoneyLedger::EXISTING_DIFFERS)
        ->and($refused($other)->code)->toBe(ExternalMoneyLedger::EXISTING_ORDER)
        ->and($refused($other, ['candidates' => [afinaExtTarget('900', bound: false)]])->code)->toBe(ExternalMoneyLedger::EXISTING_ORDER)
        ->and($refused($other, ['candidates' => [afinaExtTarget('900', organization: 'org-2')]])->code)->toBe(ExternalMoneyLedger::EXISTING_ORDER)
        ->and($refused($other)->movementId)->toBe('')
        ->and(DB::table(ExternalMoneyLedger::TABLE)->count())->toBe(0)
        ->and(DB::table(ExternalOrigins::TABLE)->count())->toBe(0)
        ->and(afinaExtCounts())->toBe($before)
        ->and(fn () => afinaExtLedger()->adoptExisting(afinaExtMovement(['kind' => ExternalMovement::CREDIT]), $other))->toThrow(FinanceException::class);
});

it('refuses an existing payment another movement stands for or aFina exported, and a movement that counts or was decided', function () {
    $captured = afinaExtCapturedBefore();
    $exported = afinaExtCapturedBefore('900');
    app(ExternalOrigins::class)->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', $exported, 'payment', new OrderIdentity('test', 'scommerce', '900'), new Money(10000, 'EUR'));
    afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);

    $twice = afinaExtLedger()->adoptExisting(afinaExtMovement(['remoteId' => 'pay-2']), $captured);
    $sent = afinaExtLedger()->adoptExisting(afinaExtMovement(['remoteId' => 'pay-3', 'candidates' => [afinaExtTarget('900')]]), $exported);

    $declined = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-4', 'candidates' => [afinaExtTarget('901', bound: false)]]));
    $row = DB::table(ExternalMoneyLedger::TABLE)->where('uuid', $declined->movementId)->first();
    afinaExtLedger()->decide((int) $row->id, (int) $row->revision, ExternalMoneyLedger::DECLINE, 'manager', '');
    $taken = afinaExtLedger()->adoptExisting(afinaExtMovement(['remoteId' => 'pay-4', 'candidates' => [afinaExtTarget('901')]]), afinaExtCapturedBefore('901'));
    // Observed first with no capture of the package yet, it was adopted as a new capture: the later one is the double.
    $new = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-5', 'candidates' => [afinaExtTarget('902')]]));
    $double = afinaExtLedger()->adoptExisting(afinaExtMovement(['remoteId' => 'pay-5', 'candidates' => [afinaExtTarget('902')]]), afinaExtCapturedBefore('902'));

    expect([$twice->status, $twice->code, $twice->movementId])->toBe([AdoptionResult::REFUSED, ExternalMoneyLedger::EXISTING_LINKED, ''])
        ->and($sent->code)->toBe(ExternalMoneyLedger::EXISTING_LINKED)
        ->and([$taken->status, $taken->code, $taken->state])->toBe([AdoptionResult::REFUSED, ExternalMoneyLedger::EXISTING_TAKEN, ExternalMoneyLedger::DECLINED])
        ->and($new->status)->toBe(AdoptionResult::ADOPTED)
        ->and([$double->code, $double->paymentId, $double->movementId])->toBe([ExternalMoneyLedger::EXISTING_TAKEN, $new->paymentId, $new->movementId])
        ->and(DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', 'pay-2')->exists())->toBeFalse();
});

it('closes a movement aFina exported as its own instead of adopting it for an existing payment', function () {
    $captured = afinaExtCapturedBefore();
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', new OrderIdentity('test', 'scommerce', '813'), new Money(10000, 'EUR'));
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-1');

    $result = afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);

    expect([$result->status, $result->state])->toBe([AdoptionResult::OWN_EXPORT, ExternalMoneyLedger::OWN_EXPORT])
        ->and($origins->mayExport(AFINA_EXT_CONNECTION, $captured))->toBeTrue();
});

/** Runs $call as another worker would, on the peer session. */
function afinaExtOnPeer(callable $call): mixed
{
    DB::setDefaultConnection('peer');

    try {
        return $call();
    } finally {
        DB::setDefaultConnection('default');
    }
}

it('makes an observe of the same movement wait for an adoption of the existing payment in flight, then leaves it unchanged', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        $captured = afinaExtCapturedBefore('A');
        DB::beginTransaction();
        $adopted = afinaExtLedger()->adoptExisting(afinaExtOnInvoice('pay-1', 10000), $captured);
        $waited = afinaExtWaits(fn () => afinaExtOnPeer(fn () => afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000))));
        DB::commit();
        $after = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));

        expect($adopted->status)->toBe(AdoptionResult::ADOPTED)
            ->and($waited)->toBeTrue()
            ->and([$after->status, $after->paymentId])->toBe([AdoptionResult::UNCHANGED, $captured])
            ->and(afinaExtCounts()['payments'])->toBe(1);
    });
});

it('makes an adoption of the existing payment wait for an observe in flight, then closes its review', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        $captured = afinaExtCapturedBefore('A');
        DB::beginTransaction();
        $held = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));
        $waited = afinaExtWaits(fn () => afinaExtOnPeer(fn () => afinaExtLedger()->adoptExisting(afinaExtOnInvoice('pay-1', 10000), $captured)));
        DB::commit();
        $adopted = afinaExtLedger()->adoptExisting(afinaExtOnInvoice('pay-1', 10000), $captured);

        // The capture made before already pays the order, so the observe never counts the money twice.
        expect($held->code)->toBe(ExternalMoneyLedger::EXCESS)
            ->and($waited)->toBeTrue()
            ->and([$adopted->status, $adopted->paymentId, $adopted->code])->toBe([AdoptionResult::ADOPTED, $captured, null])
            ->and(afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000))->status)->toBe(AdoptionResult::UNCHANGED)
            ->and(afinaExtCounts()['payments'])->toBe(1);
    });
});

it('reads a movement while another worker holds its row', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        $held = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 4000));
        $peer->beginTransaction();
        $peer->table(ExternalMoneyLedger::TABLE)->where('uuid', $held->movementId)->update(['updated_at' => '2026-12-06 10:00:00.000']);
        $found = null;
        $waited = afinaExtWaits(function () use (&$found) {
            $found = afinaExtLedger()->find('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1');
        });
        $peer->rollBack();

        expect($waited)->toBeFalse()
            ->and([$found?->state, $found?->code])->toBe([ExternalMoneyLedger::REVIEW, ExternalMoneyLedger::PARTIAL]);
    });
});

/** A part of one local payment the service applies to the invoice of $order. */
function afinaExtPart(string $order, int $amount): OriginAllocation
{
    return new OriginAllocation(new OrderIdentity('test', 'scommerce', $order), new Money($amount, 'EUR'));
}

/** The service's allocation of payment pay-1 to the invoice of $order. */
function afinaExtAllocated(string $order, int $amount, int $due): ExternalMovement
{
    return afinaExtMovement(['allocationId' => 'alloc-' . $order, 'money' => new Money($amount, 'EUR'), 'candidates' => [afinaExtTarget($order, $due)]]);
}

it('holds every allocation of one payment exported to two invoices while the answer is missing', function () {
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', [afinaExtPart('813', 6000), afinaExtPart('900', 4000)]);

    $first = afinaExtLedger()->observe(afinaExtAllocated('813', 6000, 6000));
    $second = afinaExtLedger()->observe(afinaExtAllocated('900', 4000, 4000));
    $origins->exported('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', 'pay-1');

    expect([$first->code, $second->code])->toBe([ExternalMoneyLedger::EXPORT_UNCLEAR, ExternalMoneyLedger::EXPORT_UNCLEAR])
        ->and(DB::table(ExternalOrigins::TABLE)->count())->toBe(1)
        ->and(DB::table(ExternalOrigins::ALLOCATIONS)->orderBy('seq')->pluck('order_local_id')->all())->toBe(['813', '900'])
        // Confirmed, the whole payment is aFina's own on every invoice.
        ->and(afinaExtLedger()->observe(afinaExtAllocated('813', 6000, 6000))->status)->toBe(AdoptionResult::OWN_EXPORT)
        ->and(afinaExtLedger()->observe(afinaExtAllocated('900', 4000, 4000))->status)->toBe(AdoptionResult::OWN_EXPORT)
        ->and(afinaExtCounts()['payments'])->toBe(0);
});

it('replaces the allocations when a failed export is retried, and keeps two equal parts of one order apart', function () {
    $origins = app(ExternalOrigins::class);
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', [afinaExtPart('813', 5000), afinaExtPart('813', 5000), afinaExtPart('900', 4000)]);
    $parts = DB::table(ExternalOrigins::ALLOCATIONS)->count();
    // A repeat while the outcome is open changes nothing, as with one order.
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', [afinaExtPart('901', 4000), afinaExtPart('902', 1000)]);
    $repeated = DB::table(ExternalOrigins::ALLOCATIONS)->orderBy('seq')->pluck('order_local_id')->all();
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', 'local-pay-1');
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', [afinaExtPart('813', 5000), afinaExtPart('901', 5000)]);

    expect($parts)->toBe(3)
        ->and($repeated)->toBe(['813', '813', '900'])
        ->and(DB::table(ExternalOrigins::ALLOCATIONS)->orderBy('seq')->pluck('order_local_id')->all())->toBe(['813', '901'])
        ->and(afinaExtLedger()->observe(afinaExtAllocated('900', 4000, 4000))->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtLedger()->observe(afinaExtAllocated('901', 5000, 5000))->code)->toBe(ExternalMoneyLedger::EXPORT_UNCLEAR);

    // A retry with one order keeps it on the origin row alone, as before the list.
    $origins->failed('test', AFINA_EXT_CONNECTION, 'payment', 'local-pay-1');
    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', [afinaExtPart('813', 5000)]);

    expect(DB::table(ExternalOrigins::ALLOCATIONS)->count())->toBe(0)
        ->and(DB::table(ExternalOrigins::TABLE)->where('origin', ExternalOrigins::AFINA)->value('order_local_id'))->toBe('813')
        ->and(afinaExtLedger()->observe(afinaExtAllocated('901', 5000, 5000))->status)->toBe(AdoptionResult::ADOPTED);
});

it('refuses an export with no allocation, a list with an amount, or one order without it', function () {
    $origins = app(ExternalOrigins::class);
    $export = fn (OrderIdentity|array $order, ?Money $money = null) => fn () => $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', $order, $money);

    expect($export([]))->toThrow(FinanceException::class)
        ->and($export([afinaExtPart('813', 1)], new Money(1, 'EUR')))->toThrow(FinanceException::class)
        ->and($export(new OrderIdentity('test', 'scommerce', '813')))->toThrow(FinanceException::class)
        ->and($export([new OrderIdentity('test', 'scommerce', '813')]))->toThrow(FinanceException::class)
        ->and($export(array_fill(0, ExternalOrigins::MAX_ALLOCATIONS + 1, afinaExtPart('813', 1))))->toThrow(FinanceException::class)
        ->and(DB::table(ExternalOrigins::TABLE)->count())->toBe(0);
});

it('adopts nothing before the origins table exists, and adopts once it does', function () {
    $schema = DB::connection()->getSchemaBuilder();
    $schema->drop(ExternalOrigins::ALLOCATIONS);
    $schema->drop(ExternalOrigins::TABLE);
    $before = afinaExtCounts();

    expect(fn () => afinaExtLedger()->observe(afinaExtMovement()))->toThrow(FinanceException::class)
        ->and(afinaExtCounts())->toBe($before)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->count())->toBe(0);

    (require dirname(__DIR__, 2) . '/database/migrations/2027_01_04_000001_create_afina_finance_external_money.php')->up();
    $adopted = afinaExtLedger()->observe(afinaExtMovement());

    expect($adopted->status)->toBe(AdoptionResult::ADOPTED)
        ->and(app(ExternalOrigins::class)->mayExport(AFINA_EXT_CONNECTION, $adopted->paymentId))->toBeFalse();
});

it('refuses an export to several orders before the allocations table exists, and holds a list of one', function () {
    DB::connection()->getSchemaBuilder()->drop(ExternalOrigins::ALLOCATIONS);
    $origins = app(ExternalOrigins::class);

    expect(fn () => $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-1', 'payment', [afinaExtPart('813', 6000), afinaExtPart('900', 4000)]))
        ->toThrow(FinanceException::class)
        ->and(DB::table(ExternalOrigins::TABLE)->count())->toBe(0);

    $origins->exporting('test', AFINA_EXT_CONNECTION, 'org-1', 'payment', 'local-pay-2', 'payment', [afinaExtPart('813', 6000)]);

    expect(afinaExtLedger()->observe(afinaExtAllocated('813', 6000, 6000))->code)->toBe(ExternalMoneyLedger::EXPORT_UNCLEAR);
});

it('numbers the next event of a movement from its locked row, so an adoption after a wait never reuses a sequence number', function () {
    $captured = afinaExtCapturedBefore();
    $held = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    afinaExtLedger()->observe(afinaExtMovement());
    $statements = afinaLockedStatements();
    $result = afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);
    $statements = new ArrayObject($statements->getArrayCopy());
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get(['id', 'seq', 'follows_id'])->all();

    expect($result->status)->toBe(AdoptionResult::ADOPTED)
        ->and($result->movementId)->toBe($held->movementId)
        ->and(array_map(static fn (object $e) => (int) $e->seq, $events))->toBe([1, 2])
        ->and((int) $events[1]->follows_id)->toBe((int) $events[0]->id)
        ->and(afinaExtCounter($held->movementId))->toBe([2, (int) $events[1]->id])
        ->and(afinaExtEventReads($statements))->toBe([])
        ->and(afinaExtCounterReads($statements))->not->toBe([])
        ->and(array_filter(afinaExtCounterReads($statements), static fn (string $sql) => !str_contains($sql, 'for update')))->toBe([]);
});

it('keeps the currency of a movement another worker recorded while the adoption of an existing payment inserted it', function () {
    afinaExtRace($this, function () {
        $captured = afinaExtCapturedBefore('A');
        $held = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(10000, 'USD'), 'candidates' => []]));
        $template = (array) DB::table(ExternalMoneyLedger::TABLE)->where('uuid', $held->movementId)->first();
        DB::table(ExternalMoneyLedger::TABLE)->delete();

        // The other worker's insert lands right after this call saw no row.
        $armed = true;
        DB::listen(static function ($query) use (&$armed, $template) {
            if ($armed && str_contains($query->sql, 'exists') && str_contains($query->sql, ExternalMoneyLedger::TABLE)) {
                $armed = false;
                DB::table(ExternalMoneyLedger::TABLE)->insert($template);
            }
        });

        $call = fn () => afinaExtLedger()->adoptExisting(afinaExtOnInvoice('pay-1', 10000), $captured);

        expect($call)->toThrow(FinanceException::class, 'keeps its currency');

        // The simulated peer shares the session, so the refusal rolled its row back too: nothing is linked.
        expect($armed)->toBeFalse()
            ->and(DB::table(ExternalMoneyLedger::TABLE)->where('state', ExternalMoneyLedger::ADOPTED)->count())->toBe(0)
            ->and(afinaExtCounts()['payments'])->toBe(1);
    });
});

/** Withdraws the adopted payment `pay-1` (or one of its allocations) the way the service reported it. */
function afinaExtWithdraw(string $how, string $allocationId = ''): AdoptionResult
{
    return afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1', $allocationId, $how, 'removed in the service');
}

function afinaExtRefunds(): array
{
    return DB::table('afina_events')->where('event_type', 'PaymentRefunded')->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn (string $id) => (new Elcreator\aFina\Outbox\EventStore())->find($id)->event)->all();
}

it('takes a reversed adopted payment out of Finance once, and counts it as new money when it comes back on its invoice', function () {
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
    $review = afinaExtReview($adopted->movementId);
    $before = afinaExtCounts();

    $source->resolveWith($review->id, 'take_out', 'manager:7', 'the customer got the money back');
    $refunds = afinaExtRefunds();
    $payment = afinaFinancePayment($adopted->paymentId);
    $position = afinaExtPosition();
    $capture = DB::table('afina_transactions')->where('payment_id', $payment->id)->where('type', 'capture')->first();
    $event = DB::table(ExternalMoneyLedger::EVENTS)->orderByDesc('id')->first();

    expect($refunds)->toHaveCount(1)
        ->and($refunds[0]->connection_id)->toBeNull()
        ->and($refunds[0]->payload)->toMatchArray(['provider' => 'zoho', 'amount_minor' => 10000, 'parent_fact_id' => $capture->fact_id,
            'parent_provider_ref' => $capture->provider_fact_id, 'reason' => 'external_money_reversed'])
        ->and($refunds[0]->payload['context']['actorId'])->toBe('manager:7')
        ->and([(int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([10000, 10000])
        ->and(DB::table('afina_refunds')->where('payment_id', $payment->id)->value('status'))->toBe('confirmed')
        ->and(afinaExtCounts())->toBe(['payments' => $before['payments'], 'transactions' => $before['transactions'] + 1, 'events' => $before['events'] + 1, 'deliveries' => $before['deliveries']])
        ->and([$position->cashMinor, $position->cashWithdrawnMinor, $position->openMinor])->toBe([0, 0, 10000])
        ->and(afinaExtReview($adopted->movementId))->toBeNull()
        ->and([$event->kind, $event->actor, $event->reason, (int) $event->applied_delta_minor])->toBe(['taken_out', 'manager:7', 'the customer got the money back', -10000])
        ->and(afinaExtLedger()->find('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1'))
        ->toMatchObject(['state' => ExternalMoneyLedger::REVERSED, 'code' => null, 'order' => null, 'paymentId' => null]);

    // Decided again: refused, nothing changes. Withdrawn the other way, it opens nothing.
    $after = afinaExtCounts();
    expect(fn () => $source->resolveWith($review->id, 'take_out', 'manager:8', ''))->toThrow(ReviewException::class)
        ->and(afinaExtWithdraw(ExternalMoneyLedger::DEALLOCATED)->code)->toBeNull()
        ->and(afinaExtCounts())->toBe($after);

    // Back on its invoice: one new adoption with a capture of its own, counted once.
    $back = afinaExtLedger()->observe(afinaExtMovement());
    $again = afinaExtLedger()->observe(afinaExtMovement());
    $position = afinaExtPosition();

    expect([$back->status, $back->code])->toBe([AdoptionResult::ADOPTED, null])
        ->and($back->paymentId)->not->toBe($adopted->paymentId)
        ->and($again->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->count())->toBe(2)
        ->and(afinaFinancePayment($back->paymentId)->remote_payment_id)->toEndWith(':2')
        ->and([$position->cashMinor, $position->cashWithdrawnMinor, $position->openMinor])->toBe([10000, 0, 0]);
});

it('takes a deallocated part out of Finance by the amount withdrawn', function () {
    $a = afinaExtLedger()->observe(afinaExtMovement(['allocationId' => 'alloc-a', 'money' => new Money(6000, 'EUR'), 'partialAllowed' => true]));
    $b = afinaExtLedger()->observe(afinaExtMovement(['allocationId' => 'alloc-b', 'money' => new Money(4000, 'EUR'), 'partialAllowed' => true]));
    $withdrawn = afinaExtWithdraw(ExternalMoneyLedger::DEALLOCATED, 'alloc-b');
    $review = afinaExtReview($b->movementId);

    expect($withdrawn->code)->toBe(ExternalMoneyLedger::CASH_DEALLOCATED)
        ->and(array_map(static fn ($a) => $a->key, $review->actions))->toBe(['take_out', 'settled']);

    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($review->id, 'take_out', 'manager:7', '');
    $position = afinaExtPosition();

    expect(array_map(static fn ($e) => [$e->payload['amount_minor'], $e->payload['reason']], afinaExtRefunds()))->toBe([[4000, 'external_money_deallocated']])
        ->and((int) afinaFinancePayment($b->paymentId)->refunded_minor)->toBe(4000)
        ->and((int) afinaFinancePayment($a->paymentId)->refunded_minor)->toBe(0)
        ->and([$position->cashMinor, $position->cashWithdrawnMinor, $position->openMinor])->toBe([6000, 0, 4000])
        // A blank reason is no reason.
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'taken_out')->value('reason'))->toBeNull();
});

it('takes out only what Finance still holds of a payment, and offers nothing to take once it holds none', function () {
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    $reference = afinaFinancePayment($adopted->paymentId)->remote_payment_id;
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
        'zoho', 'refund-1', $reference, new Money(3000, 'EUR'))));
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaExtReview($adopted->movementId)->id, 'take_out', 'manager:7', '');

    expect(array_map(static fn ($e) => $e->payload['amount_minor'], afinaExtRefunds()))->toBe([3000, 7000])
        ->and(afinaExtPosition()->cashMinor)->toBe(0);

    // A second payment whose capture was refunded in full before the reversal: only settled is left.
    $other = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'candidates' => [afinaExtTarget('814')]]));
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
        'zoho', 'refund-2', afinaFinancePayment($other->paymentId)->remote_payment_id, new Money(10000, 'EUR'))));
    afinaExtLedger()->withdraw('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-2', '', ExternalMoneyLedger::REVERSED);
    $review = afinaExtReview($other->movementId);

    expect(array_map(static fn ($a) => $a->key, $review->actions))->toBe(['settled'])
        ->and(fn () => app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith($review->id, 'take_out', 'manager:7', ''))
        ->toThrow(ReviewException::class, 'does not offer');
});

it('never takes out a linked payment the shop recorded, and offers only the difference of a lowered one', function () {
    afinaRecordGiftcard('813', 10000);
    $recorded = DB::table('afina_payments')->value('uuid');
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $recorded ? 'VS 2026 0042' : null);
    $linked = afinaExtLedger()->observe(afinaExtMovement(['reference' => 'vs20260042']));
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);

    $adopted = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'candidates' => [afinaExtTarget('814')]]));
    $changed = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'money' => new Money(9000, 'EUR'), 'candidates' => [afinaExtTarget('814')]]));
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);

    expect($linked->status)->toBe(AdoptionResult::MATCHED)
        ->and(array_map(static fn ($a) => $a->key, afinaExtReview($linked->movementId)->actions))->toBe(['settled'])
        ->and($changed->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(array_map(static fn ($a) => $a->key, afinaExtReview($adopted->movementId)->actions))->toBe(['take_difference', 'settled'])
        ->and(fn () => $source->resolveWith(afinaExtReview($linked->movementId)->id, 'take_out', 'manager:7', ''))->toThrow(ReviewException::class)
        ->and(fn () => $source->resolveWith(afinaExtReview($adopted->movementId)->id, 'take_out', 'manager:7', ''))->toThrow(ReviewException::class)
        ->and(DB::table('afina_refunds')->count())->toBe(0);
});

it('lets only a manager with the capture permission take a payment out of Finance, with a confirmation', function () {
    require_once __DIR__ . '/../mcp.php';
    $this->app->instance(Psr\Log\LoggerInterface::class, new AfinaMcpLog());
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'));
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    $review = afinaExtReview($adopted->movementId);
    $action = collect($review->actions)->firstWhere('key', 'take_out');
    $args = ['source' => ExternalMoneyReviews::KEY, 'id' => $review->id, 'action' => 'take_out', 'reason' => 'voided by the bank', 'confirm' => true];

    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE]);
    $refused = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args);

    expect([$action->needsConfirm, $action->permission])->toBe([true, 'afina_capture'])
        ->and($refused['ok'])->toBeFalse()->and(json_encode($refused))->toContain('afina_capture')
        ->and(DB::table('afina_refunds')->count())->toBe(0);

    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE, Elcreator\aFina\Security\Permissions::CAPTURE]);
    $unconfirmed = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, ['confirm' => false] + $args);

    expect($unconfirmed['ok'])->toBeFalse()->and(DB::table('afina_refunds')->count())->toBe(0);

    $done = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args);

    expect($done['ok'])->toBeTrue()
        ->and(afinaExtPosition()->cashMinor)->toBe(0)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'taken_out')->value('reason'))->toBe('voided by the bank')
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'taken_out')->value('actor'))->toContain((string) AFINA_MCP_MANAGER)
        ->and(DB::table('afina_refunds')->value('actor'))->toContain((string) AFINA_MCP_MANAGER);
});

it('lets only one of two people deciding the same reversed payment at once take it out', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        $adopted = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));
        afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
        $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
        $review = afinaExtReview($adopted->movementId);

        DB::beginTransaction();
        $source->resolveWith($review->id, 'take_out', 'manager:7', 'first');
        $waited = afinaExtWaits(fn () => afinaExtOnPeer(fn () => $source->resolveWith($review->id, 'take_out', 'manager:8', 'second')));
        DB::commit();

        expect($waited)->toBeTrue()
            ->and(fn () => afinaExtOnPeer(fn () => $source->resolveWith($review->id, 'take_out', 'manager:8', 'second')))->toThrow(ReviewException::class)
            ->and(fn () => $source->resolveWith($review->id, 'settled', 'manager:8', 'second'))->toThrow(ReviewException::class)
            ->and(DB::table('afina_refunds')->count())->toBe(1)
            ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe(1)
            ->and(DB::table(ExternalMoneyLedger::EVENTS)->whereIn('kind', ['taken_out', 'settled'])->pluck('actor')->all())->toBe(['manager:7'])
            ->and(afinaExtLedger()->position(new OrderIdentity('test', 'scommerce', 'A'), 'EUR', 10000)->openMinor)->toBe(10000);
    });
});

it('adopts a first payment without a locking read of the movement events it is about to write', function () {
    $statements = afinaLockedStatements();

    expect(afinaExtLedger()->observe(afinaExtMovement())->status)->toBe(AdoptionResult::ADOPTED)
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, ExternalMoneyLedger::EVENTS) && str_contains($sql, 'for update')))->toBe([]);
});

it('adopts an existing payment for a movement it inserts without a locking read of the movement events', function () {
    $captured = afinaExtCapturedBefore();
    $statements = afinaLockedStatements();

    expect(afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured)->status)->toBe(AdoptionResult::ADOPTED)
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, ExternalMoneyLedger::EVENTS) && str_contains($sql, 'for update')))->toBe([]);
});

/**
 * Plants the movement `pay-1` as another worker's row held for review, with one event of its own, right after the next
 * call saw no row; returns the event reads of the movement and whether the row was planted.
 *
 * @return array{0: ArrayObject, 1: Closure(): bool}
 */
function afinaExtInsertedByPeer(): array
{
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));
    $template = (array) DB::table(ExternalMoneyLedger::TABLE)->where('uuid', $held->movementId)->first();
    DB::table(ExternalMoneyLedger::TABLE)->delete();
    $statements = afinaLockedStatements();
    $armed = true;
    DB::listen(static function ($query) use (&$armed, $template) {
        if ($armed && str_contains($query->sql, 'exists') && str_contains($query->sql, ExternalMoneyLedger::TABLE)) {
            $armed = false;
            DB::table(ExternalMoneyLedger::TABLE)->insert($template);
            $event = DB::table(ExternalMoneyLedger::EVENTS)->insertGetId(['money_id' => $template['id'], 'seq' => 1, 'kind' => 'corrected',
                'amount_minor' => 10000, 'applied_delta_minor' => 0, 'created_at' => Carbon\Carbon::now()]);
            // What the peer's event() keeps on its row.
            DB::table(ExternalMoneyLedger::TABLE)->where('id', $template['id'])->update(['last_event_seq' => 1, 'last_event_id' => $event]);
        }
    });

    return [$statements, static function () use (&$armed): bool {
        return !$armed;
    }];
}

/** The reads of the last event of a movement, which numbered events before the counter on its row. */
function afinaExtEventReads(ArrayObject $statements): array
{
    return array_values(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_starts_with($sql, 'select')
        && str_contains($sql, 'from ' . ExternalMoneyLedger::EVENTS . ' ') && (str_contains($sql, 'order by seq') || str_contains($sql, 'for update'))));
}

/** The reads of a movement's event counter. */
function afinaExtCounterReads(ArrayObject $statements): array
{
    return array_values(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_starts_with($sql, 'select')
        && str_contains($sql, 'last_event_seq') && str_contains($sql, 'from ' . ExternalMoneyLedger::TABLE . ' ')));
}

/** @return array{0: int|null, 1: int|null} the last event's number and id kept on the movement $uuid */
function afinaExtCounter(string $uuid): array
{
    $row = DB::table(ExternalMoneyLedger::TABLE)->where('uuid', $uuid)->first(['last_event_seq', 'last_event_id']);

    return [$row->last_event_seq === null ? null : (int) $row->last_event_seq, $row->last_event_id === null ? null : (int) $row->last_event_id];
}

it('appends after the events of a movement another worker inserted first, numbered from its locked row', function (string $call) {
    // A payment captured before would be a person's record of the order to observe().
    $captured = $call === 'adoptExisting' ? afinaExtCapturedBefore() : '';
    [$statements, $planted] = afinaExtInsertedByPeer();

    $result = $call === 'observe' ? afinaExtLedger()->observe(afinaExtMovement()) : afinaExtLedger()->adoptExisting(afinaExtMovement(), $captured);
    $statements = new ArrayObject($statements->getArrayCopy());
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get(['id', 'seq', 'follows_id'])->all();

    expect($planted())->toBeTrue()
        ->and($result->status)->toBe(AdoptionResult::ADOPTED)
        ->and(array_map(static fn (object $e) => (int) $e->seq, $events))->toBe([1, 2])
        ->and((int) $events[1]->follows_id)->toBe((int) $events[0]->id)
        ->and(afinaExtEventReads($statements))->toBe([])
        ->and(afinaExtCounterReads($statements))->not->toBe([]);
})->with(['observe', 'adoptExisting']);

it('refuses to adopt a returned payment again for the capture taken out, as a read that missed the take-out would', function () {
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaExtReview($adopted->movementId)->id, 'take_out', 'manager:7', '');
    // What an older MySQL snapshot shows: no take-out event.
    DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'taken_out')->delete();
    $before = afinaExtCounts();

    expect(fn () => afinaExtLedger()->observe(afinaExtMovement()))->toThrow(FinanceException::class, 'taken out of Finance meanwhile')
        ->and(afinaExtCounts())->toBe($before)
        ->and(afinaExtLedger()->find('test', AFINA_EXT_CONNECTION, 'org-1', ExternalMovement::PAYMENT, 'pay-1')->paymentId)->toBeNull();
});

/** The statements that read the events table. */
function afinaExtEventSelects(ArrayObject $statements): array
{
    return array_values(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_starts_with($sql, 'select')
        && str_contains($sql, ExternalMoneyLedger::EVENTS)));
}

it('gives the first events to two movements held for review without reading the events table', function () {
    $a = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));
    $b = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'candidates' => []]));
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
    $reviews = [afinaExtReview($a->movementId)->id, afinaExtReview($b->movementId)->id];
    $statements = afinaLockedStatements();

    foreach ($reviews as $review) {
        $source->resolveWith($review, ExternalMoneyLedger::DECLINE, 'manager:7', 'twice');
    }
    $statements = new ArrayObject($statements->getArrayCopy());
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('id')->get(['id', 'money_id', 'seq', 'follows_id'])->all();

    expect(afinaExtEventSelects($statements))->toBe([])
        ->and(array_map(static fn (object $e) => [(int) $e->seq, $e->follows_id], $events))->toBe([[1, null], [1, null]])
        ->and(afinaExtCounter($a->movementId))->toBe([1, (int) $events[0]->id])
        ->and(afinaExtCounter($b->movementId))->toBe([1, (int) $events[1]->id]);
});

it('withdraws an adopted payment without reading the events table, after the events it has', function () {
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    $statements = afinaLockedStatements();
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    $statements = new ArrayObject($statements->getArrayCopy());
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get(['id', 'seq', 'follows_id', 'kind'])->all();

    expect(afinaExtEventSelects($statements))->toBe([])
        ->and(array_map(static fn (object $e) => [$e->kind, (int) $e->seq], $events))->toBe([['adopted', 1], [ExternalMoneyLedger::REVERSED, 2]])
        ->and((int) $events[1]->follows_id)->toBe((int) $events[0]->id)
        ->and(afinaExtCounter($adopted->movementId))->toBe([2, (int) $events[1]->id]);
});

it('lets two people decline two held movements at once without either waiting for the other', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        // SQLite locks the whole database for a writer; the gap lock this guards against is InnoDB's.
        $this->markTestSkipped('needs a server database (AFINA_TEST_DB=mysql|pgsql)');
    }

    afinaExtRace($this, function () {
        $a = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));
        $b = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'candidates' => []]));
        $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
        $reviewA = afinaExtReview($a->movementId)->id;
        $reviewB = afinaExtReview($b->movementId)->id;

        DB::beginTransaction();
        $source->resolveWith($reviewA, ExternalMoneyLedger::DECLINE, 'manager:7', '');
        $waited = afinaExtWaits(fn () => afinaExtOnPeer(fn () => $source->resolveWith($reviewB, ExternalMoneyLedger::DECLINE, 'manager:8', '')));
        DB::commit();

        expect($waited)->toBeFalse()
            ->and(DB::table(ExternalMoneyLedger::EVENTS)->orderBy('money_id')->pluck('seq')->map(static fn ($s) => (int) $s)->all())->toBe([1, 1])
            ->and(DB::table(ExternalMoneyLedger::TABLE)->where('state', ExternalMoneyLedger::DECLINED)->count())->toBe(2);
    });
});

it('fills the event counter of existing movements from their last events, and goes on after them', function () {
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    $held = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-2', 'candidates' => []]));
    $last = DB::table(ExternalMoneyLedger::EVENTS)->orderByDesc('seq')->first(['id', 'seq']);
    // A table from before the migration.
    DB::table(ExternalMoneyLedger::TABLE)->update(['last_event_seq' => null, 'last_event_id' => null]);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_11_000001_add_afina_finance_external_money_event_counter.php';

    $migration->up();
    $migration->up();

    expect(afinaExtCounter($adopted->movementId))->toBe([2, (int) $last->id])
        ->and((int) $last->seq)->toBe(2)
        ->and(afinaExtCounter($held->movementId))->toBe([0, null]);

    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    $next = DB::table(ExternalMoneyLedger::EVENTS)->orderByDesc('id')->first(['seq', 'follows_id']);

    expect([(int) $next->seq, (int) $next->follows_id])->toBe([3, (int) $last->id]);
});

it('numbers events from the events before the counter migration, and from the counter once it ran', function () {
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2027_01_11_000001_add_afina_finance_external_money_event_counter.php';
    $schema = DB::connection()->getSchemaBuilder();

    $migration->down();
    $dropped = [$schema->hasColumn(ExternalMoneyLedger::TABLE, 'last_event_seq'), $schema->hasColumn(ExternalMoneyLedger::TABLE, 'last_event_id')];
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    $migration->up();
    $filled = afinaExtCounter($adopted->movementId);
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get(['id', 'seq', 'follows_id'])->all();

    expect($dropped)->toBe([false, false])
        ->and($adopted->status)->toBe(AdoptionResult::ADOPTED)
        ->and(array_map(static fn (object $e) => (int) $e->seq, $events))->toBe([1, 2, 3])
        ->and([(int) $events[1]->follows_id, (int) $events[2]->follows_id])->toBe([(int) $events[0]->id, (int) $events[1]->id])
        ->and($filled)->toBe([2, (int) $events[1]->id])
        ->and(afinaExtCounter($adopted->movementId))->toBe([3, (int) $events[2]->id]);
});

function afinaExtCounterMigration(): object
{
    return require dirname(__DIR__, 2) . '/database/migrations/2027_01_11_000001_add_afina_finance_external_money_event_counter.php';
}

it('keeps numbering events written while the counter migration fills the rows, and keeps their number', function () {
    $migration = afinaExtCounterMigration();
    $migration->down();
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    $armed = true;
    // A writer between the migration's read of the last event and its update of the row.
    DB::listen(static function ($query) use (&$armed) {
        $sql = str_replace(['"', '`'], '', $query->sql);
        if ($armed && str_starts_with($sql, 'select') && str_contains($sql, 'from ' . ExternalMoneyLedger::EVENTS . ' ')) {
            $armed = false;
            afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
        }
    });

    $migration->up();
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get(['id', 'seq', 'follows_id'])->all();

    expect($armed)->toBeFalse()
        ->and(array_map(static fn (object $e) => (int) $e->seq, $events))->toBe([1, 2, 3])
        ->and([(int) $events[1]->follows_id, (int) $events[2]->follows_id])->toBe([(int) $events[0]->id, (int) $events[1]->id])
        ->and(afinaExtCounter($adopted->movementId))->toBe([3, (int) $events[2]->id]);
});

it('numbers events from the last event while the counter migration has added only its first column', function () {
    $migration = afinaExtCounterMigration();
    $migration->down();
    $adopted = afinaExtLedger()->observe(afinaExtMovement());
    DB::connection()->getSchemaBuilder()->table(ExternalMoneyLedger::TABLE, static fn (Illuminate\Database\Schema\Blueprint $t) => $t->unsignedInteger('last_event_seq')->nullable());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    $migration->up();
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get(['id', 'seq'])->all();

    expect(array_map(static fn (object $e) => (int) $e->seq, $events))->toBe([1, 2, 3])
        ->and(afinaExtCounter($adopted->movementId))->toBe([3, (int) $events[2]->id]);
});

it('adopts a first payment before the counter migration without a locking read of the movement events', function () {
    afinaExtCounterMigration()->down();
    $statements = afinaLockedStatements();

    expect(afinaExtLedger()->observe(afinaExtMovement())->status)->toBe(AdoptionResult::ADOPTED)
        ->and(afinaExtEventSelects($statements))->not->toBe([])
        ->and(array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, ExternalMoneyLedger::EVENTS) && str_contains($sql, 'for update')))->toBe([]);
});

it('starts the counter of a movement it inserts at 0, so its first event reads no events', function () {
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));

    expect(afinaExtCounter($held->movementId))->toBe([0, null]);
});

/** Collects the decision events of one source. */
function afinaExtDecisions(string $source = 'zoho'): ArrayObject
{
    $app = Illuminate\Container\Container::getInstance();

    if (!$app->bound('events')) {
        $app->instance('events', new Dispatcher($app));
    }

    $seen = new ArrayObject();
    $app->make('events')->listen(SoftEvents::EXTERNAL_MONEY_DECIDED . '.' . $source, static function (array $decided) use ($seen): void {
        $seen[] = $decided;
    });

    return $seen;
}

/** A person decides the open review of a movement in the Reviews tab. */
function afinaExtDecide(string $movementId, string $action, array $inputs = []): void
{
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWithInputs(afinaExtReview($movementId)->id, $action, 'manager:77', 'Jane said so', $inputs);
}

it('tells the package of the source once when a person counts its money for an order, without the person or the reason', function () {
    $this->app->make(ProviderRegistry::class)->registerInternalSource('fakturoid');
    $fakturoid = afinaExtDecisions('fakturoid');
    $zoho = afinaExtDecisions('zoho');
    afinaRecordGiftcard('813', 10000);
    $held = afinaExtLedger()->observe(afinaExtMovement(['source' => 'fakturoid', 'allocationId' => 'part-1']));

    expect($held->code)->toBe(ExternalMoneyLedger::EXCESS)->and($fakturoid->count())->toBe(0);

    afinaExtDecide($held->movementId, 'adopt', ['target' => 'scommerce:order:813']);
    $payment = DB::table('afina_payments')->where('provider', 'fakturoid')->value('uuid');

    expect($zoho->count())->toBe(0)
        ->and($fakturoid->getArrayCopy())->toBe([[
            'source' => 'fakturoid',
            'connection_id' => AFINA_EXT_CONNECTION,
            'environment' => 'test',
            'organization' => 'org-1',
            'kind' => 'payment',
            'remote_id' => 'pay-1',
            'allocation_id' => 'part-1',
            'movement_id' => $held->movementId,
            'decision' => 'adopt',
            'state' => 'adopted',
            'commerce_source' => 'scommerce',
            'order_local_type' => 'order',
            'order_local_id' => '813',
            'payment_id' => $payment,
            'ledger_kind' => 'final',
            'at' => '2026-12-06T10:00:00.000Z',
        ]]);
});

it('tells the package of every kind of decision with the state after it', function () {
    $seen = afinaExtDecisions();
    $told = static fn () => array_map(static fn (array $e) => [$e['decision'], $e['state'], $e['order_local_id'], $e['payment_id'], $e['ledger_kind']], $seen->getArrayCopy());

    $declined = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-d', 'candidates' => []]));
    afinaExtDecide($declined->movementId, 'decline');

    afinaRecordGiftcard('814', 10000);
    $recorded = DB::table('afina_payments')->value('uuid');
    afinaExtLedger()->recognise(static fn (string $payment) => $payment === $recorded ? 'VS-1' : null);
    $same = afinaExtLedger()->observe(afinaExtMovement(['remoteId' => 'pay-s', 'candidates' => [afinaExtTarget('814')]]));
    afinaExtDecide($same->movementId, 'same');

    // The ledger's own adoption and a change the service made are no decision of a person.
    $paid = afinaExtLedger()->observe(afinaExtMovement());
    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(9000, 'EUR')]));
    expect($seen->count())->toBe(2);

    afinaExtDecide($paid->movementId, 'settled');
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    afinaExtDecide($paid->movementId, 'take_out');

    $credit = afinaExtLedger()->observe(afinaExtMovement(['kind' => ExternalMovement::CREDIT, 'remoteId' => 'cn-1', 'money' => new Money(4000, 'EUR'), 'candidates' => [afinaExtTarget('815')]]));
    afinaExtDecide($credit->movementId, 'adopt', ['target' => 'scommerce:order:815']);

    expect($told())->toBe([
        ['decline', 'declined', null, null, null],
        ['same', 'adopted', '814', $recorded, 'final'],
        ['settled', 'adopted', '813', $paid->paymentId, 'final'],
        ['take_out', 'reversed', null, null, null],
        ['adopt', 'adopted', '815', null, null],
    ]);
});

it('tells nothing of a refused decision', function () {
    $seen = afinaExtDecisions();
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => [afinaExtTarget('813'), afinaExtTarget('814')]]));
    $stale = afinaExtReview($held->movementId)->id;
    afinaRecordGiftcard('814', 10000);
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);

    expect(fn () => $source->resolveWithInputs($stale, 'adopt', 'manager:7', '', ['target' => 'scommerce:order:814']))->toThrow(ReviewException::class, 'does not owe')
        ->and(fn () => $source->resolveWith($stale, 'decline', 'manager:7', ''))->toThrow(ReviewException::class)
        ->and(fn () => afinaExtDecide($held->movementId, 'take_out'))->toThrow(ReviewException::class)
        ->and($seen->count())->toBe(0);

    afinaExtDecide($held->movementId, 'decline');
    expect($seen->count())->toBe(1);
});

it('tells the package only after the caller\'s transaction commits, and nothing when it rolls back', function () {
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager());
    $seen = afinaExtDecisions();
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));

    try {
        DB::transaction(function () use ($held) {
            afinaExtDecide($held->movementId, 'decline');
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect($seen->count())->toBe(0)->and(afinaExtReview($held->movementId))->not->toBeNull();

    DB::transaction(function () use ($held, $seen) {
        afinaExtDecide($held->movementId, 'decline');
        expect($seen->count())->toBe(0);
    });

    expect($seen->count())->toBe(1)->and($seen[0]['state'])->toBe('declined');
});

it('tells nothing rather than too early when no transactions manager knows the caller\'s commit', function () {
    DB::connection()->unsetTransactionManager();
    $seen = afinaExtDecisions();
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));

    DB::transaction(fn () => afinaExtDecide($held->movementId, 'decline'));

    expect($seen->count())->toBe(0)
        ->and(DB::table(ExternalMoneyLedger::TABLE)->value('state'))->toBe(ExternalMoneyLedger::DECLINED);
});

it('keeps a decision when a listener throws, and a listener reads the new state with find()', function () {
    $events = new Dispatcher($this->app);
    $this->app->instance('events', $events);
    $found = new ArrayObject();
    $name = SoftEvents::EXTERNAL_MONEY_DECIDED . '.zoho';
    $events->listen($name, static fn () => throw new RuntimeException('package down'));
    $events->listen($name, static function (array $e) use ($found): void {
        $found[] = [DB::transactionLevel(), afinaExtLedger()->find($e['environment'], $e['connection_id'], $e['organization'], $e['kind'], $e['remote_id'], $e['allocation_id'])];
    });
    $held = afinaExtLedger()->observe(afinaExtMovement(['candidates' => []]));

    afinaExtDecide($held->movementId, 'decline');

    expect($found->count())->toBe(1)
        ->and($found[0][0])->toBe(0)
        ->and($found[0][1]->state)->toBe(ExternalMoneyLedger::DECLINED)
        ->and($found[0][1]->inReview())->toBeFalse()
        ->and(DB::table(ExternalMoneyLedger::TABLE)->value('state'))->toBe(ExternalMoneyLedger::DECLINED);
});

/** Adopts 100.00 and lets the service show $amount instead; returns the review of it. */
function afinaExtLowered(int $amount = 6000, array $overrides = []): Elcreator\aFina\Review\ReviewItem
{
    afinaExtLedger()->observe(afinaExtMovement());

    return afinaExtReview(afinaExtLedger()->observe(afinaExtMovement(['money' => new Money($amount, 'EUR')] + $overrides))->movementId);
}

function afinaExtTakeDifference(string $id, string $amount, string $actor = 'manager:7'): void
{
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWithInputs($id, 'take_difference', $actor, 'lowered by the bank', ['amount' => $amount]);
}

/** @return list<array{0: int, 1: string}> */
function afinaExtTaken(): array
{
    return array_map(static fn ($e) => [$e->payload['amount_minor'], $e->payload['reason']], afinaExtRefunds());
}

it('takes the difference of a lowered payment out of Finance once and keeps the rest on the order', function () {
    $review = afinaExtLowered();
    $action = $review->action('take_difference');

    expect($review->details['difference'])->toBe('40.00 EUR')
        ->and([$action->needsConfirm, $action->permission, $action->peopleOnly, $action->input('amount')->options])->toBe([true, 'afina_capture', true, ['40.00 EUR']])
        ->and($action->confirm)->toContain('40.00 EUR');

    afinaExtTakeDifference($review->id, '40.00 EUR');
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();
    $payment = afinaFinancePayment($row->payment_uuid);
    $event = DB::table(ExternalMoneyLedger::EVENTS)->orderByDesc('id')->first();
    $position = afinaExtPosition();

    expect(afinaExtTaken())->toBe([[4000, 'external_money_changed']])
        ->and([(int) $payment->captured_minor, (int) $payment->refunded_minor])->toBe([10000, 4000])
        ->and([$row->state, $row->code, (int) $row->applied_minor, $row->order_local_id])->toBe([ExternalMoneyLedger::ADOPTED, null, 6000, '813'])
        ->and([$event->kind, (int) $event->amount_minor, (int) $event->applied_delta_minor, $event->actor, $event->reason])
        ->toBe(['lowered', 6000, -4000, 'manager:7', 'lowered by the bank'])
        ->and($event->refund_uuid)->toBe(DB::table('afina_refunds')->value('uuid'))
        ->and([$position->cashMinor, $position->cashWithdrawnMinor, $position->openMinor])->toBe([6000, 0, 4000]);

    // Decided again, and reported again: nothing more happens.
    expect(fn () => afinaExtTakeDifference($review->id, '40.00 EUR', 'manager:8'))->toThrow(ReviewException::class)
        ->and(afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(6000, 'EUR')]))->status)->toBe(AdoptionResult::UNCHANGED)
        ->and(afinaExtTaken())->toHaveCount(1);
});

it('takes each further lowering and the reversal after it out once, never more than was captured', function () {
    afinaExtTakeDifference(afinaExtLowered()->id, '40.00 EUR');
    $again = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(5000, 'EUR')]));
    afinaExtTakeDifference(afinaExtReview($again->movementId)->id, '10.00 EUR');
    afinaExtWithdraw(ExternalMoneyLedger::REVERSED);
    app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->resolveWith(afinaExtReview($again->movementId)->id, 'take_out', 'manager:7', '');

    expect(afinaExtTaken())->toBe([[4000, 'external_money_changed'], [1000, 'external_money_changed'], [5000, 'external_money_reversed']])
        ->and(afinaExtPosition()->cashMinor)->toBe(0)
        // The next adoption is the second capture of the movement: only a full take-out ends one.
        ->and(afinaFinancePayment(afinaExtLedger()->observe(afinaExtMovement())->paymentId)->remote_payment_id)->toEndWith(':2');
});

it('counts a refund Finance has already against the difference', function (int $refunded, ?string $left) {
    $review = afinaExtLowered();
    $payment = DB::table('afina_payments')->first();
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
        'zoho', 'refund-1', $payment->remote_payment_id, new Money($refunded, 'EUR'))));

    // The page still shows 40.00: that amount is never taken.
    expect(fn () => afinaExtTakeDifference($review->id, '40.00 EUR'))->toThrow(ReviewException::class)
        ->and(afinaExtTaken())->toHaveCount(1);
    $now = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->find($review->id);

    expect($now->details['difference'] ?? null)->toBe($left)
        ->and($now->action('take_difference') === null)->toBe($left === null);

    if ($left !== null) {
        afinaExtTakeDifference($review->id, $left);
        expect((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(4000);
    }
})->with([[1500, '25.00 EUR'], [4000, null], [7000, null]]);

it('refuses the difference after the service changed again, without the amount, and of a raised payment', function () {
    $review = afinaExtLowered();
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);

    expect(fn () => $source->resolveWith($review->id, 'take_difference', 'manager:7', ''))->toThrow(ReviewException::class)
        ->and(fn () => $source->resolveWith($review->id, 'take_out', 'manager:7', ''))->toThrow(ReviewException::class);

    afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(7000, 'EUR')]));
    expect(fn () => afinaExtTakeDifference($review->id, '40.00 EUR'))->toThrow(ReviewException::class);

    $raised = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(12000, 'EUR')]));

    expect(array_map(static fn ($a) => $a->key, afinaExtReview($raised->movementId)->actions))->toBe(['settled'])
        ->and(DB::table('afina_refunds')->count())->toBe(0);
});

it('asks about a changed day on its own after the difference was taken out', function () {
    $review = afinaExtLowered(6000, ['occurredAt' => '2026-12-04T12:00:00.000Z']);
    afinaExtTakeDifference($review->id, '40.00 EUR');
    $next = afinaExtReview((string) DB::table(ExternalMoneyLedger::TABLE)->value('uuid'));

    expect($next->code)->toBe(ExternalMoneyLedger::CASH_REDATED)->and($next->id)->not->toBe($review->id);
});

it('leaves nothing behind when taking the difference out is interrupted, and takes it once when repeated', function () {
    $review = afinaExtLowered();
    $before = afinaExtCounts();
    $armed = true;
    DB::listen(static function ($query) use (&$armed) {
        if ($armed && str_starts_with($query->sql, 'insert') && str_contains($query->sql, ExternalMoneyLedger::EVENTS)) {
            $armed = false;
            throw new RuntimeException('stopped');
        }
    });

    expect(fn () => afinaExtTakeDifference($review->id, '40.00 EUR'))->toThrow(RuntimeException::class)
        ->and($armed)->toBeFalse()
        ->and(afinaExtCounts())->toBe($before)
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(0);

    afinaExtTakeDifference($review->id, '40.00 EUR');
    expect(afinaExtTaken())->toHaveCount(1);
});

it('does not take a refund of somebody else under its reference for its own', function () {
    $review = afinaExtLowered();
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();
    $payment = afinaFinancePayment($row->payment_uuid);
    // Without the money it returned, so the difference is still there.
    DB::transaction(static fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
        'zoho', "external:{$row->identity_key}:less:{$row->payment_uuid}:{$row->revision}", $payment->remote_payment_id, new Money(4000, 'EUR'), 'external_money_changed')));
    DB::table('afina_payments')->where('id', $payment->id)->update(['refunded_minor' => 0]);

    expect(fn () => afinaExtTakeDifference($review->id, '40.00 EUR'))->toThrow(ReviewException::class, 'another refund')
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->whereNotNull('refund_uuid')->count())->toBe(0)
        ->and((int) DB::table(ExternalMoneyLedger::TABLE)->value('applied_minor'))->toBe(10000);
});

it('does not offer the difference until the migration that keeps the refund with the event ran', function () {
    $review = afinaExtLowered();
    (require __DIR__ . '/../../database/migrations/2027_02_07_000001_add_afina_finance_external_money_refund.php')->down();
    $this->app->forgetInstance(ExternalMoneyLedger::class);
    $source = new ExternalMoneyReviews(app(ExternalMoneyLedger::class));

    expect(array_map(static fn ($a) => $a->key, $source->find($review->id)->actions))->toBe(['settled']);
});

it('shows an agent the question of a lowered payment, and lets it neither take the difference out nor propose it', function () {
    require_once __DIR__ . '/../mcp.php';
    $this->app->instance(Psr\Log\LoggerInterface::class, new AfinaMcpLog());
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'));
    $review = afinaExtLowered();
    $args = ['source' => ExternalMoneyReviews::KEY, 'id' => $review->id, 'action' => 'take_difference', 'reason' => 'lowered by the bank'];
    afinaMcpAs(AFINA_MCP_MANAGER, [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE, Elcreator\aFina\Security\Permissions::CAPTURE]);

    $listed = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewsTool::class, ['source' => ExternalMoneyReviews::KEY]);
    $done = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewActTool::class, $args + ['inputs' => ['amount' => '40.00 EUR'], 'confirm' => true]);
    $proposed = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ReviewProposeTool::class, $args);

    expect(json_encode($listed))->toContain('take_difference')->toContain('people_only')
        ->and($done['ok'])->toBeFalse()->and(json_encode($done))->toContain('Only a person')->not->toContain('afina.review.propose')
        ->and($proposed['ok'])->toBeFalse()->and(json_encode($proposed))->toContain('takes no proposals')
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(afinaExtReview((string) DB::table(ExternalMoneyLedger::TABLE)->value('uuid'))->id)->toBe($review->id);
});

it('lets only one of two people take the same difference out at once', function () {
    afinaExtRace($this, function (Illuminate\Database\Connection $peer) {
        afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 10000));
        $lowered = afinaExtLedger()->observe(afinaExtOnInvoice('pay-1', 6000));
        $review = afinaExtReview($lowered->movementId);

        DB::beginTransaction();
        afinaExtTakeDifference($review->id, '40.00 EUR');
        $waited = afinaExtWaits(fn () => afinaExtOnPeer(fn () => afinaExtTakeDifference($review->id, '40.00 EUR', 'manager:8')));
        DB::commit();

        expect($waited)->toBeTrue()
            ->and(fn () => afinaExtOnPeer(fn () => afinaExtTakeDifference($review->id, '40.00 EUR', 'manager:8')))->toThrow(ReviewException::class)
            ->and(DB::table('afina_refunds')->count())->toBe(1)
            ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(4000)
            ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'lowered')->pluck('actor')->all())->toBe(['manager:7']);
    });
});

it('counts a lowering settled before into the next difference, as Finance still holds that money', function () {
    $source = app(ReviewSources::class)->get(ExternalMoneyReviews::KEY);
    $source->resolveWith(afinaExtLowered(9000)->id, 'settled', 'manager:7', '');
    $again = afinaExtLedger()->observe(afinaExtMovement(['money' => new Money(6000, 'EUR')]));

    expect(afinaExtReview($again->movementId)->details['difference'])->toBe('40.00 EUR');
});

it('lets a person take the difference out on the Reviews tab, with the permission, a confirmation and the exact amount', function () {
    require_once __DIR__ . '/../manager.php';
    $this->app->instance(Psr\Log\LoggerInterface::class, new AfinaMcpLog());
    afinaManagerViews($this->app);
    $this->app->instance(ReviewSources::class, new ReviewSources());
    $this->app->make(ReviewSources::class)->add(new ExternalMoneyReviews(afinaExtLedger(), $this->app->make('translator')));
    $review = afinaExtLowered();
    $view = [Elcreator\aFina\Security\Permissions::VIEW, Elcreator\aFina\Security\Permissions::MANAGE];
    $fields = ['return' => 'tab=reviews', 'source' => ExternalMoneyReviews::KEY, 'id' => $review->id, 'action' => 'take_difference', 'inputs' => ['amount' => '40.00 EUR'],
        'reason' => 'lowered by the bank', 'confirm' => '1'];
    afinaMcpAs(AFINA_MCP_MANAGER, $view);
    $denied = afinaManagerPost('reviewAct', $fields);
    afinaMcpAs(AFINA_MCP_MANAGER, [...$view, Elcreator\aFina\Security\Permissions::CAPTURE]);
    $page = (string) afinaManagerGet(['tab' => 'reviews'])->getContent();
    $refused = [$denied, afinaManagerPost('reviewAct', ['confirm' => ''] + $fields), afinaManagerPost('reviewAct', ['inputs' => ['amount' => '30.00 EUR']] + $fields),
        afinaManagerPost('reviewAct', array_diff_key($fields, ['inputs' => 1]))];

    expect($page)->toContain('Take out the difference')->toContain('Finance records a refund of 40.00 EUR, once')->toContain('<option value="40.00 EUR">')->not->toContain(':amount')
        ->and(array_filter($refused, static fn ($r) => $r->getStatusCode() < 400))->toBe([])
        ->and(DB::table('afina_refunds')->count())->toBe(0);

    expect(afinaManagerPost('reviewAct', $fields)->getStatusCode())->toBe(303)
        ->and(afinaExtTaken())->toBe([[4000, 'external_money_changed']])
        ->and(afinaManagerPost('reviewAct', $fields)->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and(DB::table('afina_refunds')->count())->toBe(1);
});
