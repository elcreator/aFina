<?php

use Carbon\Carbon;
use Elcreator\aFina\Commerce\CaptureRecordsInterface;
use Elcreator\aFina\Commerce\OrderCapture;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\MoneyOnItsWay;
use Elcreator\aFina\Finance\Payments\OrderMoneyLock;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\PaymentOnItsWay;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../finance.php';

/** A shop that has recorded the captures with the given provider ids; null: it cannot tell. */
final class AfinaMoneyShop implements CaptureRecordsInterface
{
    /** @param list<string>|null $refs */
    public function __construct(public ?array $refs = [])
    {
    }

    public function recorded(OrderIdentity $order, array $captures): ?array
    {
        return $this->refs === null ? null : array_values(array_map(static fn (OrderCapture $c) => $c->factId,
            array_filter($captures, fn (OrderCapture $c) => in_array($c->providerRef, $this->refs, true))));
    }
}

function afinaMoneyRow(string $status, array $row = []): string
{
    static $n = 0;
    $uuid = sprintf('0192a4f0-7c1e-7d3a-9b1e-%012d', ++$n);
    DB::table('afina_payments')->insert(array_replace([
        'uuid' => $uuid, 'connection_id' => 'c-1', 'provider' => 'mock', 'environment' => 'test', 'commerce_source' => 'scommerce', 'order_local_type' => 'order',
        'order_local_id' => '813', 'context' => '{}', 'amount_minor' => 1500, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => $status,
        'create_operation_key' => 'k-' . $uuid, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ], $row));

    return $uuid;
}

function afinaMoneyQueries(?string $connection = null, ?AfinaMoneyShop $shop = new AfinaMoneyShop()): PaymentQueries
{
    $sources = new OrderSources();
    $shop === null ? $sources->register('scommerce') : $sources->registerCaptureRecords('scommerce', $shop);

    return new PaymentQueries($connection, $sources);
}

function afinaMoneyAsk(?string $connection = null, ?AfinaMoneyShop $shop = new AfinaMoneyShop(), string $order = '813'): MoneyOnItsWay
{
    return DB::connection($connection)->transaction(static fn () => afinaMoneyQueries($connection, $shop)->onItsWay(new OrderIdentity('test', 'scommerce', $order)));
}

/** @return array{0: list<array{0: string, 1: int}>, 1: list<array{0: string, 1: int}>|null} */
function afinaMoneyLists(MoneyOnItsWay $money): array
{
    return [array_map(static fn (PaymentOnItsWay $p) => [$p->paymentId, $p->amountMinor], $money->submitted),
        $money->unrecorded === null ? null : array_map(static fn (OrderCapture $c) => [$c->providerRef, $c->amountMinor], $money->unrecorded)];
}

/** Applies a provider fact to a payment as a webhook does, in its own transaction. */
function afinaMoneyFact(FactKind $kind, string $payment, int $amount = 12500, string $id = 'cap_1'): string
{
    return DB::transaction(static fn () => app(PaymentJournal::class)->apply(afinaFinanceConnectionFor('test'), new ProviderFact($kind, $id,
        (string) afinaFinancePayment($payment)->remote_payment_id, $payment, new Money($amount, 'EUR'), '2026-12-06T09:59:00.000Z', 'card'), 'tests'));
}

function afinaMoneyGiftCard(string $reference = 'gift-1', string $order = '813', bool $shopRecorded = false): void
{
    DB::transaction(static fn () => app(InternalPayments::class)->capture(new InternalCapture(source: 'giftcard', reference: $reference,
        money: new Money(2500, 'EUR'), environment: 'test', ledgerKind: 'final', commerceSource: 'scommerce', orderLocalId: $order, shopRecorded: $shopRecorded)));
}

/** Whether the call gave up waiting for a lock the other session holds. */
function afinaMoneyWaits(callable $call): bool
{
    try {
        $call();
    } catch (PDOException $e) { // inside a nested transaction Laravel throws a DeadlockException instead of a QueryException
        return afinaIsLockTimeout($e) ?: throw $e;
    }

    return false;
}

/** Runs $test with a second session `peer` that began its transaction, with a snapshot, before $test. */
function afinaMoneyRace(object $case, callable $test, ?callable $before = null): void
{
    $file = tempnam(sys_get_temp_dir(), 'afina-money');
    $case->app = afinaFinanceBoot($file);
    $case->app->instance('app', $case->app);
    $case->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    $peer = DB::connection('peer');

    try {
        $given = $before === null ? null : $before();
        $peer->beginTransaction();
        // What a caller reads first, e.g. the order's totals: from here on a plain read on MySQL shows this state.
        $peer->table('afina_payments')->count();
        $test($peer, $given);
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

const AFINA_MONEY_SERVER = 'needs row locks: runs only with AFINA_TEST_DB=pgsql|mysql';

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->instance('app', $this->app);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('tells the submitted payments of exactly this order and their sum', function () {
    $paid = afinaMoneyRow('pending', ['pending_stage' => 'processing']);
    $part = afinaMoneyRow('partially_captured', ['pending_stage' => 'processing', 'captured_minor' => 400]);
    $approved = afinaMoneyRow('partially_captured', ['pending_stage' => 'awaiting_customer', 'captured_minor' => 500, 'capture_due_at' => Carbon::now()]);
    afinaMoneyRow('pending', ['pending_stage' => 'awaiting_customer']);
    afinaMoneyRow('failed', ['pending_stage' => 'processing']);
    afinaMoneyRow('captured', ['pending_stage' => 'processing', 'captured_minor' => 1500]);

    foreach ([['order_local_id' => '814'], ['environment' => 'live'], ['commerce_source' => 'other-shop'], ['order_local_type' => 'subscription']] as $other) {
        afinaMoneyRow('pending', ['pending_stage' => 'processing'] + $other);
    }

    $money = afinaMoneyAsk();

    expect(afinaMoneyLists($money))->toBe([[[$paid, 1500], [$part, 1100], [$approved, 1000]], []])
        ->and($money->known())->toBeTrue()
        ->and($money->none())->toBeFalse()
        ->and($money->minor('EUR'))->toBe(3600)
        ->and($money->minor('CZK'))->toBeNull()
        ->and(afinaMoneyAsk(order: '900')->none())->toBeTrue()
        ->and(afinaMoneyAsk(order: '900')->minor('EUR'))->toBe(0);
});

it('never takes what it cannot tell for zero', function (string $status, array $row) {
    $id = afinaMoneyRow($status, $row);
    $money = afinaMoneyAsk();

    expect($money->unknown)->toBe([$id])
        ->and($money->known())->toBeFalse()
        ->and($money->none())->toBeFalse()
        ->and($money->submittedMinor('EUR'))->toBeNull()
        ->and($money->unrecordedMinor('EUR'))->toBe(0)
        ->and($money->minor('EUR'))->toBeNull();
})->with([
    'pending before stages were stored' => ['pending', []],
    'a create without an answer' => ['created', []],
    'a create with an unclear answer' => ['unknown', []],
    'a part arrived, the rest unclear' => ['partially_captured', ['pending_stage' => 'awaiting_customer', 'captured_minor' => 400]],
    'a part arrived after a failure' => ['partially_captured', ['pending_stage' => 'processing', 'captured_minor' => 400, 'failure_code' => 'expired']],
]);

it('tells the captures the shop has not recorded, and that it cannot tell for a shop that does not say', function () {
    $payment = afinaFinancePay();
    afinaMoneyFact(FactKind::CAPTURE, $payment, 5000);
    afinaMoneyFact(FactKind::CAPTURE, $payment, 7500, 'cap_2');

    $money = afinaMoneyAsk(shop: new AfinaMoneyShop(['cap_1']));
    $fact = DB::table('afina_transactions')->where('provider_fact_id', 'cap_2')->value('fact_id');

    expect(afinaMoneyLists($money))->toBe([[], [['cap_2', 7500]]])
        ->and([$money->unrecorded[0]->factId, $money->unrecorded[0]->paymentId])->toBe([$fact, $payment])
        ->and($money->minor('EUR'))->toBe(7500)
        ->and(afinaMoneyAsk(shop: new AfinaMoneyShop(['cap_1', 'cap_2']))->none())->toBeTrue();

    foreach ([afinaMoneyAsk(shop: null), afinaMoneyAsk(shop: new AfinaMoneyShop(null))] as $unknown) {
        expect($unknown->unrecorded)->toBeNull()
            ->and($unknown->known())->toBeFalse()
            ->and($unknown->submittedMinor('EUR'))->toBe(0)
            ->and($unknown->minor('EUR'))->toBeNull();
    }

    // Without captures there is nothing the shop would have to tell.
    expect(afinaMoneyAsk(shop: null, order: '900')->none())->toBeTrue();
});

it('is asked only inside a transaction and finds nothing without Finance', function () {
    expect(fn () => afinaMoneyQueries()->onItsWay(new OrderIdentity('test', 'scommerce', '813')))->toThrow(FinanceException::class);

    Schema::drop('afina_payments');

    expect(afinaMoneyAsk()->none())->toBeTrue();
});

it('records money before the migration ran, but tells nobody that none is on its way', function () {
    Schema::drop(OrderMoneyLock::TABLE);
    $payment = afinaFinancePay();

    expect(afinaMoneyFact(FactKind::CAPTURE, $payment))->toBe(PaymentJournal::APPLIED)
        ->and((int) afinaFinancePayment($payment)->captured_minor)->toBe(12500)
        ->and(fn () => afinaMoneyAsk())->toThrow(FinanceException::class, 'run the aFina migrations');
});

it('locks the money of the order before the payment, whoever records the fact', function () {
    $payment = afinaFinancePay();
    $seen = afinaLockedStatements();
    $first = static function () use ($seen): array {
        $locks = array_values(array_filter($seen->getArrayCopy(), static fn (string $q) => str_contains($q, 'for update')
            && preg_match('/from afina_(order_money|payments) /', $q) === 1));
        $seen->exchangeArray([]);

        return array_map(static fn (string $q) => str_contains($q, 'afina_order_money') ? 'money' : 'payment', array_slice($locks, 0, 2));
    };

    afinaMoneyFact(FactKind::PENDING, $payment, 12500, 'pend_1');
    $pending = $first();
    afinaMoneyFact(FactKind::CAPTURE, $payment, 5000);
    $capture = $first();
    DB::transaction(static fn () => app(PaymentJournal::class)->lock(afinaFinancePayment($payment)));
    $lookup = $first();

    expect([$pending, $capture, $lookup])->toBe([['money', 'payment'], ['money', 'payment'], ['money', 'payment']]);
});

it('locks the money of all orders of one notification before its first event', function () {
    [$a, $b] = [afinaFinancePay(order: '813'), afinaFinancePay(order: '814')];
    $fact = static fn (string $p) => new ProviderFact(FactKind::CAPTURE, 'cap_' . $p, (string) afinaFinancePayment($p)->remote_payment_id, $p,
        new Money(12500, 'EUR'), '2026-12-06T09:59:00.000Z', 'card');
    $keys = static fn (array $facts) => DB::transaction(static function () use ($facts) {
        $seen = [];
        DB::listen(static function ($q) use (&$seen): void {
            str_contains($q->sql, OrderMoneyLock::TABLE) && str_starts_with($q->sql, 'select *') && $seen[] = $q->bindings[0];
        });
        app(PaymentJournal::class)->lockOrders(afinaFinanceConnectionFor('test'), $facts);

        return $seen;
    });
    $expected = [OrderMoneyLock::key('test', 'scommerce', 'order', '813'), OrderMoneyLock::key('test', 'scommerce', 'order', '814')];
    sort($expected);

    expect($keys([$fact($a), $fact($b)]))->toBe($expected);
});

it('lets a capture wait for a caller that asked first', function () {
    afinaMoneyRace($this, function ($peer, string $payment) {
        $first = afinaMoneyAsk('peer');
        // Both the notification and a package's own capture wait; money from the shop's own ledger does not.
        $pending = afinaMoneyWaits(fn () => afinaMoneyFact(FactKind::PENDING, $payment, 12500, 'pend_1'));
        $capture = afinaMoneyWaits(fn () => afinaMoneyFact(FactKind::CAPTURE, $payment));
        $gift = afinaMoneyWaits(fn () => afinaMoneyGiftCard());
        $shop = afinaMoneyWaits(fn () => afinaMoneyGiftCard('ledger:1', shopRecorded: true));
        $peer->commit();
        afinaMoneyFact(FactKind::PENDING, $payment, 12500, 'pend_1');

        expect($first->none())->toBeTrue()
            ->and([$pending, $capture, $gift, $shop])->toBe([true, true, true, false])
            ->and(afinaMoneyLists(afinaMoneyAsk('peer', new AfinaMoneyShop(['ledger:1']))))->toBe([[[$payment, 12500]], []]);
    }, fn () => afinaFinancePay());
})->skip(!afinaOnServer(), AFINA_MONEY_SERVER);

it('shows a caller the fact committed while it waited, though its transaction began before', function (FactKind $kind, array $expected) {
    afinaMoneyRace($this, function ($peer, string $payment) use ($kind, $expected) {
        DB::beginTransaction();
        afinaMoneyFact($kind, $payment, 12500, 'fact_1');
        $waited = afinaMoneyWaits(fn () => afinaMoneyAsk('peer'));
        DB::commit();

        expect($waited)->toBeTrue()
            ->and(afinaMoneyLists(afinaMoneyAsk('peer')))->toBe(str_contains($kind->value, 'pending') ? [[[$payment, 12500]], []] : $expected);
    }, fn () => afinaFinancePay());
})->with([
    'submitted' => [FactKind::PENDING, []],
    'captured' => [FactKind::CAPTURE, [[], [['fact_1', 12500]]]],
])->skip(!afinaOnServer(), AFINA_MONEY_SERVER);

it('shows payments opened and paid after the transaction of the caller began', function () {
    afinaMoneyRace($this, function () {
        $payment = afinaFinancePay();
        afinaMoneyFact(FactKind::PENDING, $payment, 12500, 'pend_1');
        afinaMoneyGiftCard();

        expect(afinaMoneyLists(afinaMoneyAsk('peer')))->toBe([[[$payment, 12500]], [['gift-1', 2500]]]);
    });
})->skip(!afinaOnServer(), AFINA_MONEY_SERVER);

it('holds no payment while it waits for the money of the order, so the caller never deadlocks with it', function () {
    afinaMoneyRace($this, function ($peer, string $payment) {
        OrderMoneyLock::take('test', 'scommerce', 'order', '813', 'peer');
        DB::beginTransaction();
        $waited = false;

        try {
            // MySQL keeps what the transaction locked before the failed statement, so a payment locked too early would block the peer.
            app(PaymentJournal::class)->apply(afinaFinanceConnectionFor('test'), new ProviderFact(FactKind::CAPTURE, 'cap_1',
                (string) afinaFinancePayment($payment)->remote_payment_id, $payment, new Money(12500, 'EUR'), '2026-12-06T09:59:00.000Z', 'card'), 'tests');
        } catch (QueryException $e) {
            $waited = afinaIsLockTimeout($e);
        }

        expect($waited)->toBeTrue()
            ->and(afinaMoneyAsk('peer')->none())->toBeTrue();
    }, fn () => afinaFinancePay());
})->skip(!afinaOnServer(), AFINA_MONEY_SERVER);

it('lets two callers take money for two new orders at once', function () {
    afinaMoneyRace($this, function () {
        expect(afinaMoneyAsk('peer', order: '814')->none())->toBeTrue();

        DB::transaction(function () {
            expect(afinaMoneyAsk()->none())->toBeTrue()
                ->and(afinaMoneyWaits(fn () => afinaMoneyGiftCard()))->toBeFalse();
        });
    });
})->skip(!afinaOnServer(), AFINA_MONEY_SERVER);
