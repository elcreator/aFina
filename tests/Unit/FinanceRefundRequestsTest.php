<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Finance\Console\RecoverCommand;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Payments\RefundRequestDecisions;
use Elcreator\aFina\Payments\RefundRequestException;
use Elcreator\aFina\Payments\RefundRequestRecord;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A mock payment of 125.00 EUR captured by a verified webhook. */
function afinaRequestsCaptured(int $amount = 12500): string
{
    $uuid = afinaFinancePay('test', $amount);
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $uuid, 'payment.captured', $uuid));

    return $uuid;
}

function afinaRequests(): RefundRequests
{
    return \Illuminate\Container\Container::getInstance()->make(RefundRequests::class);
}

function afinaRequestCreate(string $payment, ?int $amount = null, string $key = 'withdrawal/sub_1', string $reason = 'withdrawal'): RefundRequestRecord
{
    return afinaRequests()->create($payment, $amount, $reason, 'customer', 'afina-subscriptions', $key, 'withdrew within 14 days',
        ['waiver_acknowledged' => false, 'withdrawn_at' => '2026-12-06T09:00:00Z']);
}

function afinaRequestFailure(callable $call): ?RefundRequestException
{
    try {
        $call();
    } catch (RefundRequestException $e) {
        return $e;
    }

    return null;
}

/** @return list<\Elcreator\aFina\Events\IntegrationEvent> */
function afinaRequestEvents(string $type): array
{
    return DB::table('afina_events')->where('event_type', $type)->orderBy('stream_seq')->pluck('event_id')
        ->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->singleton(PaymentRefunder::class);
    $this->app->singleton(RefundRequests::class);
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock = afinaFinanceMock();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('records one request per requester key and announces it once, without the note or the evidence', function () {
    $payment = afinaRequestsCaptured();
    $first = afinaRequestCreate($payment);
    $again = afinaRequestCreate($payment);
    $events = afinaRequestEvents('RefundRequested');

    expect($again->id)->toBe($first->id)
        ->and($first)->toMatchObject(['status' => 'requested', 'amountMinor' => 12500, 'currency' => 'EUR', 'full' => true, 'paymentId' => $payment,
            'reasonCode' => 'withdrawal', 'requestedBy' => 'customer', 'evidence' => ['waiver_acknowledged' => false, 'withdrawn_at' => '2026-12-06T09:00:00Z']])
        ->and(DB::table('afina_refund_requests')->count())->toBe(1)
        ->and($events)->toHaveCount(1)
        ->and($events[0]->source_entity_type)->toBe('refund_request')
        ->and($events[0]->payload)->toMatchArray(['request_id' => $first->id, 'payment_id' => $payment, 'amount_minor' => 12500, 'full' => true,
            'reason_code' => 'withdrawal', 'source' => 'afina-subscriptions', 'requested_by' => 'customer'])
        ->and(json_encode($events[0]->payload))->not->toContain('withdrew')->not->toContain('waiver');
});

it('refuses the same key for another request, invalid input and more than is left', function () {
    $payment = afinaRequestsCaptured();
    afinaRequestCreate($payment, 5000);

    expect(afinaRequestFailure(fn () => afinaRequestCreate($payment, 6000))?->reason)->toBe(RefundRequestException::CONFLICT)
        ->and(afinaRequestFailure(fn () => afinaRequestCreate($payment, null))?->reason)->toBe(RefundRequestException::CONFLICT)
        ->and(afinaRequestFailure(fn () => afinaRequestCreate($payment, 5000, 'k2', 'refund_now'))?->field)->toBe('reason_code')
        ->and(afinaRequestFailure(fn () => afinaRequestCreate($payment, 12501, 'k3'))?->field)->toBe('amount')
        ->and(afinaRequestFailure(fn () => afinaRequestCreate('0192a4f0-0000-7000-8000-000000000000', null, 'k4'))?->reason)->toBe(RefundRequestException::NOT_FOUND)
        ->and(afinaRequestFailure(fn () => afinaRequests()->create($payment, null, 'trial', 'customer', 'Bad Source', 'k5'))?->field)->toBe('source')
        ->and(DB::table('afina_refund_requests')->count())->toBe(1);
});

it('refunds an approved request once, however often it is approved, and announces the decision once', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment);
    $approved = afinaRequests()->approve($request->id, 'manager:7', 10000, 'kept the welcome pack');
    $again = afinaRequests()->approve($request->id, 'manager:8', 2000, 'other');
    $decided = afinaRequestEvents('RefundRequestDecided');

    expect($approved)->toMatchObject(['status' => 'refunded', 'approvedMinor' => 10000, 'decidedBy' => 'manager:7', 'decisionReason' => 'kept the welcome pack'])
        ->and($approved->refundId)->not->toBeNull()
        ->and($again)->toMatchObject(['status' => 'refunded', 'approvedMinor' => 10000, 'decidedBy' => 'manager:7', 'refundId' => $approved->refundId])
        ->and($this->mock->refunds)->toHaveCount(1)
        ->and($this->mock->refunds[0]['money']['amount_minor'])->toBe(10000)
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and((int) afinaFinancePayment($payment)->refunded_minor)->toBe(10000)
        ->and($decided)->toHaveCount(1)
        ->and($decided[0]->payload)->toMatchArray(['decision' => 'approved', 'amount_minor' => 10000, 'reason' => 'kept the welcome pack',
            'refund_id' => $approved->refundId, 'decided_by' => 'manager:7', 'bank_days' => 10]);
});

it('rejects with a reason and refunds nothing; a decided request takes no other decision', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment);

    expect(afinaRequestFailure(fn () => afinaRequests()->reject($request->id, 'manager:7', ' '))?->field)->toBe('reason');

    $rejected = afinaRequests()->reject($request->id, 'manager:7', 'used the service for 20 days');

    expect($rejected)->toMatchObject(['status' => 'rejected', 'decidedBy' => 'manager:7', 'decisionReason' => 'used the service for 20 days'])
        ->and(afinaRequests()->reject($request->id, 'manager:7', 'again')->decisionReason)->toBe('used the service for 20 days')
        ->and(afinaRequestFailure(fn () => afinaRequests()->approve($request->id, 'manager:7'))?->reason)->toBe(RefundRequestException::CONFLICT)
        ->and($this->mock->refunds)->toBe([])
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(afinaRequestEvents('RefundRequestDecided'))->toHaveCount(1)
        ->and(afinaRequestEvents('RefundRequestDecided')[0]->payload)->toMatchArray(['decision' => 'rejected', 'amount_minor' => 12500])
        ->and(afinaRequestEvents('RefundRequestDecided')[0]->payload)->not->toHaveKey('bank_days');

    $other = afinaRequestCreate($payment, 100, 'k2');
    afinaRequests()->approve($other->id, 'manager:7');

    expect(afinaRequestFailure(fn () => afinaRequests()->reject($other->id, 'manager:7', 'late'))?->reason)->toBe(RefundRequestException::CONFLICT);
});

it('refuses a decision without afina_refund and leaves the request waiting', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment);
    AfinaTestCore::$permissions = ['afina_manage'];

    expect(afinaRequestFailure(fn () => afinaRequests()->approve($request->id, 'manager:7'))?->reason)->toBe(RefundRequestException::PERMISSION_DENIED)
        ->and(afinaRequestFailure(fn () => afinaRequests()->reject($request->id, 'manager:7', 'no'))?->reason)->toBe(RefundRequestException::PERMISSION_DENIED)
        ->and(afinaRequests()->find($request->id)->status)->toBe('requested')
        ->and($this->mock->refunds)->toBe([]);
});

it('never raises the requested amount and puts a request the refunder refuses back to requested', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 5000);

    expect(afinaRequestFailure(fn () => afinaRequests()->approve($request->id, 'manager:7', 5001))?->field)->toBe('amount');

    // Refunded directly meanwhile: what is left no longer covers the request.
    $this->app->make(PaymentRefunder::class)->refund(new \Elcreator\aFina\Finance\Refunds\RefundInstruction($payment,
        new \Elcreator\aFina\Events\Money(10000, 'EUR'), 'direct/1', 'manager:7', 'damaged'));
    $refused = afinaRequestFailure(fn () => afinaRequests()->approve($request->id, 'manager:7', null, 'ok'));

    expect($refused?->reason)->toBe(RefundRequestException::REFUSED)
        ->and($refused?->refusal)->toBe('exceeds_refundable')
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'requested', 'approvedMinor' => null, 'decidedBy' => null,
            'errorCode' => 'exceeds_refundable'])
        ->and(afinaRequestEvents('RefundRequestDecided'))->toBe([])
        ->and(afinaRequests()->approve($request->id, 'manager:7', 2500)->status)->toBe('refunded');
});

it('keeps an approval with a pending refund approved until the refund settles, then refunded or failed', function () {
    $payment = afinaRequestsCaptured();
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $a = afinaRequests()->approve(afinaRequestCreate($payment, 5000, 'a')->id, 'manager:7');
    $b = afinaRequests()->approve(afinaRequestCreate($payment, 3000, 'b')->id, 'manager:7');

    expect($a->status)->toBe('approved')->and($b->status)->toBe('approved')->and(afinaRequests()->sync())->toBe(0);

    $refundA = DB::table('afina_refunds')->where('uuid', $a->refundId)->first();
    $refundB = DB::table('afina_refunds')->where('uuid', $b->refundId)->first();
    afinaFinanceDeliver(afinaFinanceBody('evt_rf_a', 'refund.succeeded', $payment, ['refund_id' => $refundA->provider_refund_id, 'amount_minor' => 5000]));
    afinaFinanceDeliver(afinaFinanceBody('evt_rf_b', 'refund.failed', $payment, ['refund_id' => $refundB->provider_refund_id, 'failure_code' => 'expired_card']));

    $command = new RecoverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    expect(DB::table('afina_refunds')->orderBy('id')->pluck('status')->all())->toBe(['confirmed', 'failed'])
        ->and($command->handle($this->app->make(PaymentRefunder::class), afinaRequests()))->toBe(0)
        ->and($output->fetch())->toContain('Refund requests settled: 2')
        ->and(afinaRequests()->find($a->id)->status)->toBe('refunded')
        ->and(afinaRequests()->find($b->id))->toMatchObject(['status' => 'failed', 'errorCode' => 'expired_card'])
        ->and(afinaRequestEvents('RefundRequestDecided'))->toHaveCount(2);
});

it('lets the requester cancel a waiting request only', function () {
    $payment = afinaRequestsCaptured();
    afinaRequestCreate($payment, 1000, 'c1');
    $approved = afinaRequestCreate($payment, 1000, 'c2');
    afinaRequests()->approve($approved->id, 'manager:7');

    expect(afinaRequests()->cancel('afina-subscriptions', 'c1')->status)->toBe('cancelled')
        ->and(afinaRequests()->cancel('afina-subscriptions', 'c1')->status)->toBe('cancelled')
        ->and(afinaRequestFailure(fn () => afinaRequests()->cancel('afina-subscriptions', 'c2'))?->reason)->toBe(RefundRequestException::CONFLICT)
        ->and(afinaRequestFailure(fn () => afinaRequests()->cancel('afina-subscriptions', 'none'))?->reason)->toBe(RefundRequestException::NOT_FOUND)
        ->and(afinaRequests()->findByKey('afina-subscriptions', 'c2')?->id)->toBe($approved->id);
});

it('binds the decisions contract to the refund requests through the Finance service provider', function () {
    $app = afinaFinanceBoot();
    $app['config']->set('cms.settings.aFina.finance.refund_bank_days', 5);
    (new FinanceServiceProvider($app))->register();
    $app->make(\Elcreator\aFina\Finance\ProviderRegistry::class)->registerProvider(\Elcreator\aFina\Finance\Testing\MockPaymentProvider::manifestDefinition(),
        \Elcreator\aFina\Finance\Testing\MockPaymentProvider::class);
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $payment = afinaRequestsCaptured();
    $app->make(RefundRequests::class)->approve(afinaRequestCreate($payment)->id, 'manager:7');

    expect(afinaRequestEvents('RefundRequestDecided')[0]->payload['bank_days'])->toBe(5)
        ->and($app->make(RefundRequestDecisions::class))->toBeInstanceOf(RefundRequests::class)
        ->and($app->make(RefundRequestDecisions::class))->toBe($app->make(RefundRequests::class));
});

it('links an approval whose call died after the refund was reserved, and never reverts it on a later refusal', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    // The approving call stored its decision and reserved the refund, then died before linking it.
    DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['status' => 'approved', 'approved_minor' => 4000, 'decided_by' => 'manager:7',
        'decided_at' => Carbon::now()]);
    $this->app->make(PaymentRefunder::class)->refund(new \Elcreator\aFina\Finance\Refunds\RefundInstruction($payment,
        new \Elcreator\aFina\Events\Money(4000, 'EUR'), 'afina.refund_request:' . $request->id, 'manager:7', 'refund request withdrawal'));
    DB::table('afina_connections')->update(['status' => 'disabled']);

    expect(afinaRequestFailure(fn () => afinaRequests()->approve($request->id, 'manager:7'))?->refusal)->toBe('connection_unavailable')
        ->and(afinaRequests()->find($request->id)->status)->toBe('approved')
        ->and(afinaRequests()->sync())->toBe(1)
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'refunded', 'refundId' => DB::table('afina_refunds')->value('uuid')])
        ->and(afinaRequests()->sync())->toBe(0)
        ->and(afinaRequestEvents('RefundRequestDecided'))->toHaveCount(1)
        ->and(afinaRequestEvents('RefundRequestDecided')[0]->payload)->toMatchArray(['decision' => 'approved', 'refund_status' => 'confirmed'])
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('announces a stranded approval only once its reserved refund left requested, and only once', function (string $outcome, ?string $error, string $settled) {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['status' => 'approved', 'approved_minor' => 4000, 'decided_by' => 'manager:7',
        'decided_at' => Carbon::now()]);
    $this->app->make(PaymentRefunder::class)->refund(new \Elcreator\aFina\Finance\Refunds\RefundInstruction($payment,
        new \Elcreator\aFina\Events\Money(4000, 'EUR'), 'afina.refund_request:' . $request->id, 'manager:7', 'refund request withdrawal'));
    // Reserved but never dispatched: the approving call died before the provider call.
    DB::table('afina_refunds')->update(['status' => 'requested', 'error_code' => null]);

    expect(afinaRequests()->sync())->toBe(0)
        ->and(afinaRequestEvents('RefundRequestDecided'))->toBe([])
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'approved', 'refundId' => null]);

    DB::table('afina_refunds')->update(['status' => $outcome, 'error_code' => $error]);

    expect(afinaRequests()->sync())->toBe(1)
        ->and(afinaRequests()->sync())->toBe(0)
        ->and(afinaRequests()->find($request->id)->status)->toBe($settled)
        ->and(afinaRequestEvents('RefundRequestDecided'))->toHaveCount(1)
        ->and(afinaRequestEvents('RefundRequestDecided')[0]->payload)->toMatchArray(['decision' => 'approved', 'refund_status' => $outcome])
        ->and($this->mock->refunds)->toHaveCount(1);
})->with([
    'dispatched' => ['pending', null, 'approved'],
    'never dispatched' => ['failed', 'not_dispatched', 'failed'],
]);

it('announces an approval the provider refused at once with refund_status failed', function () {
    $payment = afinaRequestsCaptured();
    $this->mock->nextRefund = OutcomeStatus::REJECTED;
    $failed = afinaRequests()->approve(afinaRequestCreate($payment)->id, 'manager:7');

    expect($failed)->toMatchObject(['status' => 'failed', 'errorCode' => 'refund_declined'])
        ->and(afinaRequestEvents('RefundRequestDecided')[0]->payload)->toMatchArray(['decision' => 'approved', 'refund_status' => 'failed']);
});

it('reports the request times in UTC on a site in another time zone', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Bratislava');

    try {
        Carbon::setTestNow('2026-12-06 11:00:00');
        $request = afinaRequestCreate(afinaRequestsCaptured());
        $decided = afinaRequests()->reject($request->id, 'manager:7', 'no');

        expect($request->createdAt)->toBe('2026-12-06T10:00:00.000Z')
            ->and($decided->decidedAt)->toBe('2026-12-06T10:00:00.000Z')
            ->and(afinaRequestEvents('RefundRequested')[0]->occurred_at)->toBe('2026-12-06T10:00:00.000Z')
            ->and(afinaRequestEvents('RefundRequestDecided')[0]->occurred_at)->toBe('2026-12-06T10:00:00.000Z');
    } finally {
        date_default_timezone_set($zone);
    }
});

it('never reserves a refund for an approval whose decision was reset and rejected while it was on its way', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    $publisher = $this->app->make(\Elcreator\aFina\Events\EventPublisher::class);
    $requests = null;
    // Runs inside refund() before the reservation: a concurrent approval was refused and rolled back, then a manager rejected.
    $refunder = $this->app->make(PaymentRefunder::class, ['permitted' => function () use (&$requests, $request) {
        DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['status' => 'requested', 'approved_minor' => null, 'decided_by' => null,
            'decided_at' => null]);
        $requests->reject($request->id, 'manager:8', 'outside the period');

        return true;
    }]);
    $requests = new RefundRequests($refunder, $publisher, static fn () => true);

    expect(afinaRequestFailure(fn () => $requests->approve($request->id, 'manager:7'))?->reason)->toBe(RefundRequestException::CONFLICT)
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and($this->mock->refunds)->toBe([])
        ->and(afinaRequests()->find($request->id)->status)->toBe('rejected');
});

it('never reserves the amount of a stale approval after the request was approved again for another amount', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    $publisher = $this->app->make(\Elcreator\aFina\Events\EventPublisher::class);
    $refunder = $this->app->make(PaymentRefunder::class, ['permitted' => function () use ($request) {
        DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['approved_minor' => 1000]);

        return true;
    }]);

    expect(afinaRequestFailure(fn () => (new RefundRequests($refunder, $publisher, static fn () => true))->approve($request->id, 'manager:7'))?->reason)
        ->toBe(RefundRequestException::CONFLICT)
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'approved', 'approvedMinor' => 1000]);
});

it('links a later stranded approval past older approvals that never reserved a refund', function () {
    $payment = afinaRequestsCaptured();
    $approve = static fn (string $id) => DB::table('afina_refund_requests')->where('uuid', $id)->update(['status' => 'approved', 'approved_minor' => 1000,
        'decided_by' => 'manager:7', 'decided_at' => Carbon::now()]);
    // Two approvals died before reserving anything, then one after reserving its refund.
    $approve(afinaRequestCreate($payment, 1000, 'w/1')->id);
    $approve(afinaRequestCreate($payment, 1000, 'w/2')->id);
    $later = afinaRequestCreate($payment, 1000, 'w/3');
    $approve($later->id);
    $this->app->make(PaymentRefunder::class)->refund(new \Elcreator\aFina\Finance\Refunds\RefundInstruction($payment,
        new \Elcreator\aFina\Events\Money(1000, 'EUR'), 'afina.refund_request:' . $later->id, 'manager:7', 'refund request withdrawal'));

    expect(afinaRequests()->sync(2))->toBe(1)
        ->and(afinaRequests()->find($later->id))->toMatchObject(['status' => 'refunded', 'refundId' => DB::table('afina_refunds')->value('uuid')])
        ->and(DB::table('afina_refund_requests')->where('status', 'approved')->whereNull('refund_uuid')->count())->toBe(2);
});

it('never sends a reserved, unlinked refund again when the approval is repeated while the provider answer is pending', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    // The approving call stored its decision, sent the refund (pending at the provider) and died before linking it.
    DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['status' => 'approved', 'approved_minor' => 4000, 'decided_by' => 'manager:7',
        'decided_at' => Carbon::now()]);
    $this->app->make(PaymentRefunder::class)->refund(new \Elcreator\aFina\Finance\Refunds\RefundInstruction($payment,
        new \Elcreator\aFina\Events\Money(4000, 'EUR'), 'afina.refund_request:' . $request->id, 'manager:7', 'refund request withdrawal'));

    expect(afinaRequests()->approve($request->id, 'manager:8'))->toMatchObject(['status' => 'approved', 'refundId' => DB::table('afina_refunds')->value('uuid')])
        ->and(afinaRequests()->approve($request->id, 'manager:8')->status)->toBe('approved')
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('never lets a stale refusal undo an approval made again meanwhile', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    $publisher = $this->app->make(\Elcreator\aFina\Events\EventPublisher::class);
    // While this call is on its way, another one was refused and reset, and a manager approved again for less; then this call is refused.
    $refunder = $this->app->make(PaymentRefunder::class, ['permitted' => function () use ($request) {
        DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['approved_minor' => 1000, 'decided_by' => 'manager:8',
            'decision_reason' => 'partial', 'decided_at' => Carbon::now()->addMinute()]);

        return false;
    }]);

    expect(afinaRequestFailure(fn () => (new RefundRequests($refunder, $publisher, static fn () => true))->approve($request->id, 'manager:7'))?->reason)
        ->toBe(RefundRequestException::REFUSED)
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'approved', 'approvedMinor' => 1000, 'decidedBy' => 'manager:8']);
});

it('never reserves a stale approval after the request was approved again by another manager for the same amount', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    $publisher = $this->app->make(\Elcreator\aFina\Events\EventPublisher::class);
    $refunder = $this->app->make(PaymentRefunder::class, ['permitted' => function () use ($request) {
        DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['decided_by' => 'manager:8', 'decided_at' => Carbon::now()->addMinute()]);

        return true;
    }]);

    expect(afinaRequestFailure(fn () => (new RefundRequests($refunder, $publisher, static fn () => true))->approve($request->id, 'manager:7'))?->reason)
        ->toBe(RefundRequestException::CONFLICT)
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'approved', 'decidedBy' => 'manager:8']);
});

it('refunds a retried approval in the name of the manager who decided it', function () {
    $payment = afinaRequestsCaptured();
    $request = afinaRequestCreate($payment, 4000);
    // The approving call stored its decision and died before reserving the refund; another manager retries.
    DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['status' => 'approved', 'approved_minor' => 4000, 'decided_by' => 'manager:7',
        'decided_at' => Carbon::now()]);

    expect(afinaRequests()->approve($request->id, 'manager:8'))->toMatchObject(['status' => 'refunded', 'decidedBy' => 'manager:7'])
        ->and(DB::table('afina_refunds')->value('actor'))->toBe('manager:7');
});

it('never takes a refund of another payment under the same key for the refund of a request', function () {
    $payment = afinaRequestsCaptured();
    $other = afinaFinancePay('test', 12500, '814');
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $other, 'payment.captured', $other, ['capture_id' => 'cap_2']));
    $request = afinaRequestCreate($payment, 4000);
    DB::table('afina_refund_requests')->where('uuid', $request->id)->update(['status' => 'approved', 'approved_minor' => 4000, 'decided_by' => 'manager:7',
        'decided_at' => Carbon::now()]);
    // A direct refund of another payment whose caller chose the key of this request.
    $this->app->make(PaymentRefunder::class)->refund(new \Elcreator\aFina\Finance\Refunds\RefundInstruction($other,
        new \Elcreator\aFina\Events\Money(4000, 'EUR'), 'afina.refund_request:' . $request->id, 'manager:7', 'damaged'));

    expect(afinaRequests()->sync())->toBe(0)
        ->and(afinaRequests()->find($request->id))->toMatchObject(['status' => 'approved', 'refundId' => null]);

    // A refusal of its own refund puts it back to requested: the other payment's refund reserved nothing for it.
    DB::table('afina_connections')->update(['status' => 'disabled']);

    expect(afinaRequestFailure(fn () => afinaRequests()->approve($request->id, 'manager:7'))?->refusal)->toBe('connection_unavailable')
        ->and(afinaRequests()->find($request->id)->status)->toBe('requested')
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('lists refund requests, the waiting ones first, on a site with a table prefix', function () {
    // Evolution CMS names the table evo_afina_refund_requests and the alias evo_q: raw SQL naming q.status failed there.
    afinaWithTablePrefix('evo_', function () {
        $this->app = afinaFinanceBoot();
        $this->app->singleton(PaymentRefunder::class);
        $this->app->singleton(RefundRequests::class);
        $this->mock = afinaFinanceMock();
        AfinaTestCore::$loginUserId = 7;
        AfinaTestCore::$permissions = ['afina_refund'];
        $payment = afinaRequestsCaptured();
        $decided = afinaRequestCreate($payment, 100, 'k1');
        afinaRequests()->reject($decided->id, 'manager:7', 'not eligible');
        $waiting = afinaRequestCreate($payment, 200, 'k2');
        AfinaTestCore::$permissions = ['afina_view'];

        $list = (new Operations($this->app, new Access(7)))->refundRequests([]);

        expect(DB::connection()->getTablePrefix())->toBe('evo_')
            ->and(array_column($list['refund_requests'], 'id'))->toBe([$waiting->id, $decided->id])
            ->and($list['waiting']['count'])->toBe(1);
    });
});
