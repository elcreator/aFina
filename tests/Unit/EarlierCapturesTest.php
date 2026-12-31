<?php

require_once __DIR__ . '/../Support/FakeModels.php';

if (!afinaRealSCommerce()) {
    require_once __DIR__ . '/../Support/SCommerceStubs.php';
}
require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../mcp.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\EarlierCaptureAdmin;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\SCommerce\Payments\EarlierCaptures;
use Elcreator\aFina\SCommerce\Payments\ManualMoney;
use Elcreator\aFina\SCommerce\Payments\ManualReceipts;
use Elcreator\aFina\SCommerce\Payments\ShopPayments;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;

beforeEach(function () {
    $this->app = afinaManagerBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    (new aFinaServiceProvider($this->app))->register();
    (new FinanceServiceProvider($this->app))->register();
    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('uuid')->nullable();
        $t->string('identifier')->default('');
        $t->unsignedBigInteger('user_id')->default(0);
        foreach (['user_info', 'delivery_info', 'payment_info', 'products', 'meta'] as $json) {
            $t->text($json)->nullable();
        }
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedInteger('sequence');
        $t->string('kind');
        $t->string('status');
        $t->decimal('amount', 12, 2);
        $t->char('currency', 3);
        $t->string('provider', 32);
        $t->string('provider_ref')->nullable();
        $t->text('metadata')->nullable();
        $t->timestamp('captured_at')->nullable();
        $t->timestamps();
        $t->unique(['provider', 'provider_ref']);
    });
    Schema::create('s_payment_methods', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('identifier')->default('');
        $t->boolean('active')->default(false);
        $t->unsignedInteger('position')->default(0);
        $t->text('title')->nullable();
    });
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    $this->app->instance('events', new Dispatcher($this->app));
    $this->app['config']->set('cms.settings.aFina.scommerce.paid_status', 'capture');
    $this->app['config']->set('cms.settings.aFina.scommerce.manual_methods', ['cash']);
    SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);
    $this->app->make(ShopPayments::class)->scan();
    Carbon::setTestNow('2027-01-20 10:01:00');
    $this->earlier = $this->app->make(EarlierCaptures::class);
    $this->money = $this->app->make(ManualMoney::class);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

/** A row in the ledger of an order, reported to aFina; returns its id. */
function afinaEarlierRow(FakeOrder $order, LedgerEntry $entry): int
{
    $id = (int) (new PaymentFlow())->record($order, $entry)->payment->id;
    $now = Carbon::now()->format('Y-m-d H:i:s');
    DB::table('s_order_payments')->where('id', $id)->update(['created_at' => $now, 'updated_at' => $now] + ($entry->status === 'captured' ? ['captured_at' => $now] : []));
    app(ShopPayments::class)->reported($id, true);

    return $id;
}

/** An order of 49.90 marked paid and counted at once: its payment in Finance. */
function afinaEarlierPaid(string $environment = 'live'): object
{
    $order = FakeOrder::query()->create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'identifier' => bin2hex(random_bytes(8)), 'user_id' => 42, 'user_info' => [], 'delivery_info' => [],
        'payment_info' => [], 'products' => [], 'cost' => '49.90', 'currency' => 'EUR', 'meta' => ['integration' => ['environment' => $environment, 'actorId' => 42, 'source' => 'storefront']]]);
    $row = afinaEarlierRow($order, new LedgerEntry('manual', 'captured', 49.90, 'EUR', 'manual', null, null,
        ['admin_override' => ['manager_user_id' => 5, 'changed_at' => '2026-12-20 10:00:00', 'note' => 'Created by manager']]));

    return DB::table('afina_payments')->where('remote_payment_id', 'ledger:' . $row)->first();
}

function afinaEarlierHeld(object $payment): int
{
    return app(ExternalMoneyLedger::class)->position(new OrderIdentity($payment->environment, 'scommerce', $payment->order_local_id), 'EUR', 4990)->cashMinor;
}

/** @return list<string> the types of the events published so far */
function afinaEarlierEvents(): array
{
    return DB::table('afina_events')->orderBy('stream_seq')->pluck('event_type')->all();
}

function afinaEarlierRefused(callable $call): string
{
    try {
        $call();
    } catch (ReviewException $e) {
        return $e->getMessage();
    }

    return 'accepted';
}

it('confirms a payment once, keeps who, when and why, and changes nothing in Finance', function () {
    $payment = afinaEarlierPaid();
    $before = [afinaEarlierEvents(), DB::table('afina_payments')->get()->all(), DB::table('afina_transactions')->get()->all()];

    expect($this->money->earlier()['rows'])->toHaveCount(1)
        ->and($this->earlier->confirm($payment->uuid, 'manager:7', 'statement of December', 'VS 17'))->toBeTrue()
        ->and($this->earlier->confirm($payment->uuid, 'manager:8', 'again'))->toBeFalse()
        ->and($this->money->earlier()['rows'])->toBe([])
        ->and([afinaEarlierEvents(), DB::table('afina_payments')->get()->all(), DB::table('afina_transactions')->get()->all()])->toEqual($before)
        ->and((array) DB::table(ManualMoney::TABLE)->sole())->toMatchArray(['state' => 'confirmed', 'decision' => 'confirmed', 'decided_by' => 'manager:7', 'reason' => 'statement of December',
            'transaction_ref' => 'VS 17', 'payment_uuid' => $payment->uuid, 'code' => null, 'amount_minor' => 4990])
        ->and((string) Carbon::parse(DB::table(ManualMoney::TABLE)->value('decided_at')))->toBe('2027-01-20 10:01:00')
        // An accounting service's copy is matched as before: the confirmation is no receipt with details.
        ->and($this->money->referenceOf($payment->uuid))->toBeNull()
        ->and($this->money->misdated()['rows'])->toBe([])
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:8', 'no')))->toContain('confirmed this payment already')
        ->and(afinaEarlierEvents())->toBe($before[0]);
});

it('reverses a payment once: one refund now, the capture and its day stay', function () {
    $payment = afinaEarlierPaid();
    $capture = DB::table('afina_transactions')->sole();
    Carbon::setTestNow('2027-02-10 09:00:00');

    expect($this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'a private reason'))->toBeTrue()
        ->and($this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'a private reason'))->toBeFalse()
        ->and(afinaEarlierRefused(fn () => $this->earlier->confirm($payment->uuid, 'manager:8', 'yes')))->toContain('reversed this payment already')
        ->and(DB::table('afina_transactions')->where('type', 'capture')->sole())->toEqual($capture)
        ->and(DB::table('afina_transactions')->where('type', 'refund')->sole()->occurred_at)->toStartWith('2027-02-10 09:00:00')
        ->and((array) DB::table('afina_refunds')->sole())->toMatchArray(['amount_minor' => 4990, 'reason' => 'paid_status_reversed', 'actor' => 'manager:7', 'provider_refund_id' => 'reversal:' . $payment->uuid])
        ->and(array_count_values(afinaEarlierEvents())['PaymentRefunded'])->toBe(1)
        ->and((string) DB::table('afina_events')->where('event_type', 'PaymentRefunded')->value('payload'))->not->toContain('private')
        ->and(afinaEarlierHeld($payment))->toBe(0)
        ->and($this->money->earlier()['rows'])->toBe([])
        ->and(DB::table(ManualMoney::TABLE)->sole()->state)->toBe('reversed');
});

it('leaves the invoice of the order due for a correction, as any refund does, and tells it no other way', function () {
    require_once __DIR__ . '/../documents.php';
    $payment = afinaEarlierPaid();
    $invoice = $this->app->make(DocumentRegistry::class)->record(afinaDocInvoice(environment: 'live', links: [DocumentLink::order('scommerce', $payment->order_local_id)]))->document->id;
    $this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'paid on another day');
    $position = (new CorrectionQueries())->position($invoice);

    expect(array_map(static fn ($duty) => $duty->kind, $position->duties))->toBe([CorrectionDuty::CORRECT])->and($position->mirrored)->toBe([]);
});

it('does not count the row of a reversed payment again, and counts the true receipt once', function () {
    $this->app['config']->set('cms.settings.aFina.scommerce.paid_status', 'review');
    $payment = afinaEarlierPaid();
    $rowId = (int) substr($payment->remote_payment_id, 7);
    $shop = $this->app->make(ShopPayments::class);
    $row = DB::table('s_order_payments')->where('id', $rowId)->first();
    $order = FakeOrder::query()->find($payment->order_local_id);
    $receipts = $this->app->make(ManualReceipts::class);
    $this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'paid on another day');

    // Still paid in the shop: reported again, scanned again, asked about again.
    $shop->reported($rowId, false);
    DB::table('s_order_payments')->where('id', $rowId)->update(['updated_at' => '2027-01-20 10:05:00']);
    Carbon::setTestNow('2027-01-20 10:06:00');
    $shop->scan();
    $this->money->recorded($row, $order, 'live', 'manual', $payment->uuid);
    $this->money->hold($row, $order, 'live', 'manual');
    expect($this->money->keepsOut($rowId))->toBeTrue()
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(DB::table(ManualMoney::TABLE)->sole()->state)->toBe('reversed')
        ->and(afinaEarlierHeld($payment))->toBe(0)
        ->and($receipts->outstanding($order))->toBe(0);

    // Set to pending the amount stays reserved; set to canceled the form takes the money again.
    DB::table('s_order_payments')->where('id', $rowId)->update(['status' => 'pending']);
    $shop->reported($rowId, false);
    expect($receipts->outstanding($order))->toBe(0);
    DB::table('s_order_payments')->where('id', $rowId)->update(['status' => 'canceled']);
    $shop->reported($rowId, false);
    expect($receipts->outstanding($order))->toBe(4990)
        ->and(DB::table(ManualMoney::TABLE)->sole()->state)->toBe('reversed');

    $receipt = $receipts->record((int) $order->id, '49.90', 'cash', '', str_repeat('a', 32), 7, '2027-01-04', 'slip 9');
    $shop->reported($receipt['payment'], true);
    $shop->reported($receipt['payment'], true);
    $shop->scan();

    $captures = DB::table('afina_transactions')->where('type', 'capture')->orderBy('id')->get();
    expect($captures)->toHaveCount(2)
        ->and($captures[1]->occurred_at)->toStartWith('2027-01-04 12:00:00')
        ->and(afinaEarlierHeld($payment))->toBe(4990)
        ->and($this->money->earlier()['rows'])->toBe([]);
});

it('reverses only what a partly refunded payment still holds, and nothing of one refunded in full', function () {
    $refund = function (object $payment, float $amount, string $ref): void {
        afinaEarlierRow(FakeOrder::query()->find($payment->order_local_id), new LedgerEntry('refund', 'refunded', $amount, 'EUR', 'manual', $ref));
    };
    $part = afinaEarlierPaid();
    $refund($part, 10.00, 'r1');
    $full = afinaEarlierPaid();
    $refund($full, 49.90, 'r2');
    $rows = array_column($this->money->earlier()['rows'], null, 'payment');

    expect($rows[$part->uuid])->toMatchArray(['holds' => '39.90 EUR', 'held_minor' => 3990, 'amount' => '49.90 EUR'])
        ->and($rows[$full->uuid]['held_minor'])->toBe(0)
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($part->uuid, $part->order_local_id, 4990, 'manager:7', 'x')))->toContain('changed since it was shown')
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($part->uuid, '999', 3990, 'manager:7', 'x')))->toContain('changed since it was shown')
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($full->uuid, $full->order_local_id, 0, 'manager:7', 'x')))->toContain('nothing is left')
        ->and(DB::table(ManualMoney::TABLE)->count())->toBe(0)
        ->and($this->earlier->reverse($part->uuid, $part->order_local_id, 3990, 'manager:7', 'x'))->toBeTrue()
        ->and(afinaEarlierHeld($part))->toBe(0)
        ->and($this->earlier->confirm($full->uuid, 'manager:7', 'x'))->toBeTrue();
});

it('decides on a payment of a cancelled or erased order, and only while the shop still has its row', function () {
    $cancelled = afinaEarlierPaid();
    FakeOrder::query()->whereKey($cancelled->order_local_id)->update(['status' => 9]);
    $erased = afinaEarlierPaid();
    DB::table('s_orders')->where('id', $erased->order_local_id)->delete();
    $gone = afinaEarlierPaid();
    DB::table('s_order_payments')->where('id', (int) substr($gone->remote_payment_id, 7))->delete();

    expect($this->earlier->reverse($cancelled->uuid, $cancelled->order_local_id, 4990, 'manager:7', 'x'))->toBeTrue()
        ->and($this->earlier->reverse($erased->uuid, $erased->order_local_id, 4990, 'manager:7', 'x'))->toBeTrue()
        ->and(array_column($this->money->earlier()['rows'], 'payment'))->not->toContain($gone->uuid)
        ->and(afinaEarlierRefused(fn () => $this->earlier->confirm($gone->uuid, 'manager:7', 'x')))->toContain('does not show the paid status')
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($gone->uuid, $gone->order_local_id, 4990, 'manager:7', 'x')))->toContain('does not show the paid status')
        ->and(DB::table(ManualMoney::TABLE)->where('payment_uuid', $gone->uuid)->exists())->toBeFalse()
        ->and(DB::table('afina_refunds')->count())->toBe(2);
});

it('keeps listing a payment whose paid status the shop took back before anybody reversed it here', function () {
    $payment = afinaEarlierPaid();
    DB::table('s_order_payments')->where('id', (int) substr($payment->remote_payment_id, 7))
        ->update(['status' => 'canceled', 'metadata' => json_encode(['admin_override' => ['manager_user_id' => 5, 'from' => 'captured', 'to' => 'canceled']])]);

    expect(array_column($this->money->earlier()['rows'], 'payment'))->toBe([$payment->uuid])
        ->and($this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'never came'))->toBeTrue();
});

it('lets one of two people decide when the other one was faster by a moment', function (string $first, string $second, string $answer) {
    $payment = afinaEarlierPaid();
    $call = fn (string $what, string $who) => $what === 'confirm' ? $this->earlier->confirm($payment->uuid, $who, 'x') : $this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, $who, 'x');
    $raced = false;
    // The other person commits after this one read the payment and before it got the lock of the order.
    DB::listen(function ($query) use (&$raced, $call, $first): void {
        if (!$raced && str_starts_with(str_replace('`', '"', $query->sql), 'select * from "afina_payments" where "uuid"')) {
            $raced = true;
            $call($first, 'manager:8');
        }
    });

    $told = null;
    $result = afinaEarlierRefused(function () use ($call, $second, &$told): void {
        $told = $call($second, 'manager:7');
    });

    expect($raced)->toBeTrue()
        ->and($told === null ? $result : 'repeated')->toContain($answer)
        ->and($told)->not->toBeTrue()
        ->and(DB::table(ManualMoney::TABLE)->sole()->decided_by)->toBe('manager:8')
        ->and(DB::table('afina_refunds')->count())->toBe($first === 'reverse' ? 1 : 0);
})->with([['confirm', 'confirm', 'repeated'], ['reverse', 'reverse', 'repeated'], ['confirm', 'reverse', 'confirmed this payment already'], ['reverse', 'confirm', 'reversed this payment already']]);

it('records no decision when Finance refuses the refund, so the person can try again', function () {
    $payment = afinaEarlierPaid();
    $broken = new EarlierCaptures($this->money, new InternalPayments(new ProviderRegistry($this->app), $this->app->make(\Elcreator\aFina\Events\EventPublisher::class)));

    expect(afinaEarlierRefused(fn () => $broken->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'x')))->toContain('Finance could not reverse')
        ->and(DB::table(ManualMoney::TABLE)->count())->toBe(0)
        ->and(afinaEarlierHeld($payment))->toBe(4990)
        ->and($this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'x'))->toBeTrue();
});

it('decides on a payment whose question the shop took back earlier, and on no other payment', function () {
    $payment = afinaEarlierPaid();
    $rowId = (int) substr($payment->remote_payment_id, 7);
    DB::table(ManualMoney::TABLE)->insert(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'commerce_source' => 'scommerce', 'ledger_row_id' => $rowId, 'environment' => 'live',
        'order_local_id' => $payment->order_local_id, 'kind' => 'receipt', 'basis' => 'paid_flag', 'currency' => 'EUR', 'amount_minor' => 4990, 'state' => 'withdrawn']);
    $receipt = $this->app->make(ManualReceipts::class);
    $other = FakeOrder::query()->create(['uuid' => 'u2', 'identifier' => 'i2', 'user_info' => [], 'payment_info' => [], 'cost' => '49.90', 'currency' => 'EUR']);
    $row = $receipt->record((int) $other->id, '49.90', 'cash', '', str_repeat('b', 32), 7);
    $this->app->make(ShopPayments::class)->reported($row['payment'], true);
    $told = DB::table('afina_payments')->where('remote_payment_id', 'ledger:' . $row['payment'])->first();

    expect($this->earlier->confirm($payment->uuid, 'manager:7', 'x'))->toBeTrue()
        ->and(DB::table(ManualMoney::TABLE)->where('ledger_row_id', $rowId)->sole())->state->toBe('confirmed')->revision->toEqual(2)
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($told->uuid, $told->order_local_id, 4990, 'manager:7', 'x')))->toContain('decided on before')
        ->and(afinaEarlierRefused(fn () => $this->earlier->confirm('nope', 'manager:7', 'x')))->toContain('No payment');
});

it('confirms and reverses on the Reviews tab with a reason and a confirmation that names the order and the amount', function () {
    $live = afinaEarlierPaid();
    $test = afinaEarlierPaid('test');
    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->subscribe('books/live/refunds.v1', ['PaymentRefunded'], '', 'live');
    $registry->subscribe('books/test/refunds.v1', ['PaymentRefunded'], '', 'test');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::CAPTURE]);
    $page = fn (array $query = []) => html_entity_decode((string) afinaManagerGet(['tab' => 'reviews'] + $query)->getContent(), ENT_QUOTES);
    $reverse = ['payment' => $live->uuid, 'order' => $live->order_local_id, 'held' => '4990', 'reason' => 'never came', 'confirm' => '1'];

    expect($page())->toContain("Reverse 49.90 EUR of order {$live->order_local_id}")->toContain("I checked 49.90 EUR of order {$test->order_local_id}")
        ->toContain('The refund goes to: books/live/refunds.v1')->toContain('The refund goes to: books/test/refunds.v1')
        ->toContain('issue a credit note')->not->toContain('ui_captures')
        ->and($page(['source' => 'periods']))->not->toContain('af-captures')
        ->and($page(['captures_after' => (string) $live->id]))->not->toContain($live->uuid)->toContain($test->uuid)
        ->and(afinaManagerPost('captureReverse', ['confirm' => ''] + $reverse)->getStatusCode())->toBe(422)
        ->and(afinaManagerPost('captureReverse', ['reason' => ' '] + $reverse)->getStatusCode())->toBe(422)
        ->and(afinaManagerPost('captureReverse', ['held' => '1'] + $reverse)->getStatusCode())->toBe(409)
        ->and(afinaManagerPost('captureConfirm', ['payment' => $test->uuid, 'confirm' => '1'])->getStatusCode())->toBe(422)
        ->and(DB::table(ManualMoney::TABLE)->count())->toBe(0)
        ->and(afinaManagerPost('captureReverse', $reverse)->headers->get('Location'))->toContain('notice=capture_reversed')->toEndWith('#af-captures')
        ->and(afinaManagerPost('captureReverse', $reverse)->headers->get('Location'))->toContain('notice=capture_reversed_already')
        ->and(afinaManagerPost('captureConfirm', ['payment' => $test->uuid, 'reference' => 'line 4', 'confirm' => '1'])->headers->get('Location'))->toContain('notice=capture_confirmed')
        ->and($page())->toContain('reversed by manager:' . AFINA_MCP_MANAGER . '. Reason: never came')->toContain('Reason: line 4')->not->toContain('reviews/capture/')
        ->and(DB::table('afina_payments')->where('environment', 'test')->value('refunded_minor'))->toEqual(0);
});

it('lets only a person with both permissions decide; an agent reads the list', function () {
    $payment = afinaEarlierPaid();
    $calls = fn (EarlierCaptureAdmin $admin) => [fn () => $admin->confirm(['payment' => $payment->uuid, 'reason' => 'x', 'confirm' => true]),
        fn () => $admin->reverse(['payment' => $payment->uuid, 'order' => $payment->order_local_id, 'held' => 4990, 'reason' => 'x', 'confirm' => true])];
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::CAPTURE]);

    foreach ($calls((new Operations($this->app, Access::current(Access::MCP)))->earlierCaptureAdmin()) as $call) {
        expect($call)->toThrow(AdminFailure::class, 'Only a person');
    }

    $told = afinaMcpCall(ReviewsTool::class, ['source' => 'shop_manual_money'])['data'];
    expect($told['earlier_captures']['rows'][0])->toMatchArray(['payment' => $payment->uuid, 'order' => $payment->order_local_id, 'amount' => '49.90 EUR'])
        ->and($told['earlier_captures']['next'])->toBeNull()
        ->and(afinaMcpCall(ReviewsTool::class, ['source' => 'shop_manual_money', 'captures_after' => (int) $payment->id])['data']['earlier_captures']['rows'])->toBe([])
        ->and(afinaMcpCall(ReviewsTool::class, [])['data'])->not->toHaveKey('earlier_captures');

    foreach ([[Permissions::VIEW, Permissions::MANAGE], [Permissions::VIEW, Permissions::CAPTURE]] as $permissions) {
        afinaMcpAs(AFINA_MCP_MANAGER, $permissions);
        expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain($payment->uuid)->not->toContain('reviews/capture/');

        foreach ($calls((new Operations($this->app, Access::current(Access::MANAGER)))->earlierCaptureAdmin()) as $call) {
            expect($call)->toThrow(AdminFailure::class);
        }
    }

    expect(DB::table(ManualMoney::TABLE)->count())->toBe(0);
    $this->earlier->confirm($payment->uuid, 'manager:7', 'a private reason');
    expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain('confirmed by manager:7')->not->toContain('a private reason');
});

it('lists them without a decision until the migration has run', function () {
    $payment = afinaEarlierPaid();
    Schema::drop(ManualMoney::TABLE);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::CAPTURE]);

    expect((string) afinaManagerGet(['tab' => 'reviews'])->getContent())->toContain($payment->uuid)->toContain('Run the migrations')->not->toContain('reviews/capture/')
        ->and(afinaEarlierRefused(fn () => $this->earlier->confirm($payment->uuid, 'manager:7', 'x')))->toContain('Run the migrations')
        ->and(afinaEarlierRefused(fn () => $this->earlier->reverse($payment->uuid, $payment->order_local_id, 4990, 'manager:7', 'x')))->toContain('Run the migrations')
        ->and(DB::table('afina_refunds')->count())->toBe(0);
});
