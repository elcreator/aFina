<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\RefundRequest;
use Elcreator\aFina\Finance\Data\RefundResult;
use Elcreator\aFina\Finance\Payments\PaymentJournal;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundClaims;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundOutcome;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Illuminate\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A mock payment of order 813 for 125.00 EUR, captured by a verified webhook; returns its uuid. */
function afinaClaimsCaptured(): string
{
    $uuid = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $uuid, 'payment.captured', $uuid));

    return $uuid;
}

function afinaClaimsRefund(string $payment, int $amount, string $key = 'k-site'): RefundOutcome
{
    return Container::getInstance()->make(PaymentRefunder::class)->refund(new RefundInstruction($payment, new Money($amount, 'EUR'), $key, 'manager:7', 'damaged'));
}

/** A refund notification of the mock provider; without `refund_ref` it is a refund made in the provider's dashboard. */
function afinaClaimsNotify(string $eventId, string $type, string $payment, string $refundId, int $amount, ?string $refundRef = null): void
{
    afinaFinanceDeliver(afinaFinanceBody($eventId, $type, $payment, ['refund_id' => $refundId, 'amount_minor' => $amount]
        + ($refundRef === null ? [] : ['refund_ref' => $refundRef])));
}

/** @return array{journal: int, refunded: int, events: int} what money was recorded for the payment */
function afinaClaimsMoney(string $payment): array
{
    $row = afinaFinancePayment($payment);

    return [
        'journal' => DB::table('afina_transactions')->where('payment_id', $row->id)->where('type', 'refund')->count(),
        'refunded' => (int) $row->refunded_minor,
        'events' => DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count(),
    ];
}

function afinaClaimsRow(string $uuid): object
{
    return DB::table('afina_refunds')->where('uuid', $uuid)->first();
}

function afinaClaimsReceipt(string $eventId): object
{
    return DB::table('afina_finance_webhook_receipts')->where('provider_event_id', $eventId)->first();
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->singleton(PaymentRefunder::class);
    AfinaTestCore::$loginUserId = 7;
    AfinaTestCore::$permissions = ['afina_refund'];
    $this->mock = afinaFinanceMock();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lets one refund hold a provider refund id: a second claim gets the first holder and the key refuses a second row', function () {
    $connection = afinaFinanceConnectionFor('test')->id();

    expect(RefundClaims::claim($connection, 1, 're_1', 'refund-a'))->toBe('refund-a')
        ->and(RefundClaims::claim($connection, 1, 're_1', 'refund-b'))->toBe('refund-a')
        ->and(RefundClaims::claim($connection, 1, 're_1', 'refund-a'))->toBe('refund-a')
        // Ids are case-sensitive and per connection.
        ->and(RefundClaims::claim($connection, 1, 'RE_1', 'refund-b'))->toBe('refund-b')
        ->and(RefundClaims::claim(afinaFinanceConnectionFor('live')->id(), 2, 're_1', 'refund-c'))->toBe('refund-c')
        ->and(fn () => DB::table('afina_refund_claims')->insert(['connection_id' => $connection, 'provider_refund_id' => 're_1',
            'refund_uuid' => 'refund-b', 'payment_id' => 1]))->toThrow(QueryException::class)
        ->and(DB::table('afina_refund_claims')->count())->toBe(3);
});

it('lets only one of two sessions claim a provider refund: the other cannot write meanwhile and then finds the winner', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-claims');
    $this->app = afinaBoot($file);
    $connection = 'conn-1';

    try {
        DB::beginTransaction();
        $won = RefundClaims::claim($connection, 1, 're_race', 'refund-a');
        // SQLite has one writer at a time: the second session cannot claim while the first holds its transaction.
        $blocked = null;

        try {
            RefundClaims::claim($connection, 1, 're_race', 'refund-b', 'peer');
        } catch (QueryException $e) {
            $blocked = $e;
        }

        DB::commit();
        $late = RefundClaims::claim($connection, 1, 're_race', 'refund-b', 'peer');

        expect($won)->toBe('refund-a')
            ->and($blocked)->toBeInstanceOf(QueryException::class)
            ->and(afinaIsLockTimeout($blocked))->toBeTrue()
            ->and($late)->toBe('refund-a')
            ->and(DB::connection('peer')->table('afina_refund_claims')->count())->toBe(1);
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

it('records nothing for a site refund whose answer names a dashboard refund a webhook recorded meanwhile: unknown, recorded elsewhere', function () {
    $payment = afinaClaimsCaptured();
    // The dashboard refund's webhook is recorded between the provider's work and its answer, which adopts that refund.
    $this->mock->beforeRefundAnswer = function (RefundRequest $request, RefundResult $applied) use ($payment) {
        afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, $applied->providerRefundId, 4000);
    };

    $site = afinaClaimsRefund($payment, 4000);
    $dashboard = DB::table('afina_refunds')->whereNull('idempotency_key')->first();
    $records = $this->app->make(RefundQueries::class)->forPayment($payment);

    expect([$site->status, $site->errorCode, $site->providerRefundId])->toBe([RefundStatus::UNKNOWN, PaymentRefunder::RECORDED_ELSEWHERE, null])
        ->and($dashboard)->toMatchObject(['status' => 'confirmed', 'amount_minor' => 4000])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1])
        ->and(DB::table('afina_refund_claims')->pluck('refund_uuid')->all())->toBe([$dashboard->uuid])
        ->and(array_map(static fn ($r) => [$r->origin, $r->status, $r->errorCode], $records))->toBe([
            ['afina', 'unknown', PaymentRefunder::RECORDED_ELSEWHERE],
            ['provider', 'confirmed', null],
        ])
        // The site refund keeps its amount until it is settled: 125.00 - 40.00 - 40.00 is left.
        ->and(afinaRefundClaimsRefusal(fn () => afinaClaimsRefund($payment, 4501, 'k-more')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE);

    // Asking again with the same key replays the stored answer and still records nothing.
    $again = afinaClaimsRefund($payment, 4000);

    expect([$again->status, $again->errorCode])->toBe([RefundStatus::UNKNOWN, PaymentRefunder::RECORDED_ELSEWHERE])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1])
        ->and($this->mock->refunds)->toHaveCount(1);
});

it('never links a pending answer to a provider refund another refund holds', function () {
    $payment = afinaClaimsCaptured();
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $this->mock->beforeRefundAnswer = function (RefundRequest $request, RefundResult $applied) use ($payment) {
        afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, $applied->providerRefundId, 4000);
    };

    $site = afinaClaimsRefund($payment, 4000);

    expect([$site->status, $site->errorCode, $site->providerRefundId])->toBe([RefundStatus::UNKNOWN, PaymentRefunder::RECORDED_ELSEWHERE, null])
        ->and(DB::table('afina_refunds')->whereNotNull('provider_refund_id')->count())->toBe(1)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1]);
});

it('records nothing for a confirmed answer naming a refund the provider reported pending under its own row, which then confirms once', function () {
    $payment = afinaClaimsCaptured();
    // The provider row holds the refund but has no journal row yet: the claim alone decides.
    $this->mock->beforeRefundAnswer = function (RefundRequest $request, RefundResult $applied) use ($payment) {
        afinaClaimsNotify('evt_dash_pending', 'refund.pending', $payment, $applied->providerRefundId, 4000);
    };

    $site = afinaClaimsRefund($payment, 4000);
    $provider = DB::table('afina_refunds')->whereNull('idempotency_key')->first();

    expect([$site->status, $site->errorCode, $site->providerRefundId])->toBe([RefundStatus::UNKNOWN, PaymentRefunder::RECORDED_ELSEWHERE, null])
        ->and($provider)->toMatchObject(['status' => 'pending', 'amount_minor' => 4000])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 0, 'refunded' => 0, 'events' => 0]);

    // A failure echoing the site refund for the provider row's refund is not the site refund's.
    afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $payment, ['refund_id' => $provider->provider_refund_id, 'refund_ref' => $site->refundId]));
    afinaClaimsNotify('evt_done', 'refund.succeeded', $payment, $provider->provider_refund_id, 4000);

    expect(afinaClaimsReceipt('evt_failed')->last_error_code)->toBe('refund_mismatch')
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'unknown', 'provider_refund_id' => null])
        ->and(afinaClaimsRow($provider->uuid)->status)->toBe('confirmed')
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1]);
});

it('stores the provider refund id of a pending answer on its own refund through the claim', function () {
    $payment = afinaClaimsCaptured();
    $this->mock->nextRefund = OutcomeStatus::PENDING;

    $site = afinaClaimsRefund($payment, 4000);

    expect([$site->status, $site->errorCode])->toBe([RefundStatus::PENDING, null])
        ->and($site->providerRefundId)->toStartWith('re_mock_')
        ->and(RefundClaims::holder(afinaFinanceConnectionFor('test')->id(), $site->providerRefundId)->refund_uuid)->toBe($site->refundId)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 0, 'refunded' => 0, 'events' => 0]);
});

it('adds a webhook of a refund confirmed under a site refund to that refund, never a second row', function () {
    $payment = afinaClaimsCaptured();
    $site = afinaClaimsRefund($payment, 4000);

    // The same Stripe refund, seen later as if made outside aFina (no metadata), and once more as pending.
    afinaClaimsNotify('evt_plain', 'refund.succeeded', $payment, $site->providerRefundId, 4000);
    afinaClaimsNotify('evt_late_pending', 'refund.pending', $payment, $site->providerRefundId, 4000);

    expect(DB::table('afina_refunds')->count())->toBe(1)
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'confirmed', 'provider_refund_id' => $site->providerRefundId])
        ->and(afinaClaimsReceipt('evt_plain')->status)->toBe('done')
        ->and(afinaClaimsReceipt('evt_late_pending')->status)->toBe('done')
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1]);
});

it('quarantines a webhook naming a site refund for a provider refund recorded under another refund, and never relinks it', function () {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, 're_dash_1', 4000);
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($payment, 4000);

    // A later refund.updated: the provider put the site refund's metadata on the dashboard refund.
    afinaClaimsNotify('evt_relink', 'refund.succeeded', $payment, 're_dash_1', 4000, $site->refundId);

    expect(afinaClaimsReceipt('evt_relink'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'unknown', 'provider_refund_id' => null, 'fact_id' => null])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1]);
});

it('never relinks a journaled refund to another refund row, even without a claim from before the upgrade', function () {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, 're_dash_1', 4000);
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($payment, 4000);
    DB::table('afina_refund_claims')->delete();
    $fact = new ProviderFact(FactKind::REFUND, 're_dash_1', afinaFinancePayment($payment)->remote_payment_id, $payment, new Money(4000, 'EUR'),
        '2026-12-06T10:00:00.000Z', refundRef: $site->refundId);

    try {
        DB::transaction(fn () => $this->app->make(PaymentJournal::class)->apply(afinaFinanceConnectionFor('test'), $fact, 'test'));
        $quarantine = null;
    } catch (QuarantineException $e) {
        $quarantine = $e;
    }

    $dashboard = DB::table('afina_refunds')->whereNull('idempotency_key')->value('uuid');

    expect([$quarantine?->reason, $quarantine?->claimedBy])->toBe(['refund_mismatch', $dashboard])
        ->and(afinaClaimsRow($site->refundId)->status)->toBe('unknown');
});

it('quarantines a refund journaled for another payment instead of counting it as a duplicate', function () {
    $first = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash', 'refund.succeeded', $first, 're_shared', 4000);
    $second = afinaFinancePay('test', 12500, '814');
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_814', 'payment.captured', $second, ['capture_id' => 'cap_2']));

    afinaClaimsNotify('evt_other', 'refund.succeeded', $second, 're_shared', 4000);
    afinaClaimsNotify('evt_other_pending', 'refund.pending', $second, 're_shared', 4000);

    expect(afinaClaimsReceipt('evt_other'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(afinaClaimsReceipt('evt_other_pending'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(DB::table('afina_refunds')->where('payment_id', afinaFinancePayment($second)->id)->count())->toBe(0);
});

it('releases a refund recorded elsewhere once findRefund answers not this refund, and only then', function () {
    $payment = afinaClaimsCaptured();
    $this->mock->beforeRefundAnswer = function (RefundRequest $request, RefundResult $applied) use ($payment) {
        afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, $applied->providerRefundId, 4000);
    };
    $site = afinaClaimsRefund($payment, 4000);
    $this->mock->beforeRefundAnswer = null;
    $held = DB::table('afina_refunds')->whereNull('idempotency_key')->value('provider_refund_id');
    $refunder = $this->app->make(PaymentRefunder::class);

    // The provider still answers with the refund recorded elsewhere: nothing changes, and it is asked again later.
    afinaAdvance(60);

    expect($refunder->recover())->toBe(0)
        ->and($this->mock->refundLookups)->toBe(1)
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'unknown', 'error_code' => PaymentRefunder::RECORDED_ELSEWHERE, 'recover_attempts' => 1]);

    // "Not this refund" naming a provider refund aFina does not hold under another refund proves nothing.
    $key = array_key_last($this->mock->remoteRefunds);
    $this->mock->remoteRefunds[$key] = RefundResult::recordedElsewhere('re_unheld')->toArray();
    afinaAdvance(120);

    expect($refunder->recover())->toBe(0)
        ->and(afinaClaimsRow($site->refundId)->status)->toBe('unknown');

    $this->mock->remoteRefunds[$key] = RefundResult::recordedElsewhere($held)->toArray();
    afinaAdvance(240);

    expect($refunder->recover())->toBe(1)
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'failed', 'error_code' => PaymentRefunder::RECORDED_ELSEWHERE, 'provider_refund_id' => null])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1])
        ->and($this->mock->refunds)->toHaveCount(1);

    // The released amount is free again, and a late notification with the site refund's metadata relinks nothing.
    afinaClaimsNotify('evt_relink', 'refund.succeeded', $payment, $held, 4000, $site->refundId);
    $this->mock->remoteRefunds = [];

    expect(afinaClaimsReceipt('evt_relink')->last_error_code)->toBe('refund_mismatch')
        ->and(afinaClaimsRow($site->refundId)->status)->toBe('failed')
        ->and(afinaClaimsRefund($payment, 8500, 'k-rest')->status)->toBe(RefundStatus::CONFIRMED);
});

it('releases an unknown refund through the operation lookup only when the refund it names is held by another refund', function (bool $held, string $status) {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, 're_dash_1', 4000);
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($payment, 4000);
    $this->mock->remoteRefunds[array_key_last($this->mock->remoteRefunds)] = RefundResult::recordedElsewhere($held ? 're_dash_1' : 're_nobody')->toArray();

    $again = afinaClaimsRefund($payment, 4000);

    expect($again->status)->toBe($status)
        ->and($again->errorCode)->toBe($held ? PaymentRefunder::RECORDED_ELSEWHERE : null)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 4000, 'events' => 1])
        ->and($this->mock->refunds)->toHaveCount(1);
})->with([
    'held by the dashboard refund' => [true, RefundStatus::FAILED],
    'held by nobody' => [false, RefundStatus::UNKNOWN],
]);

it('treats a recordedElsewhere answer as a rejection carrying the refund id, round trip included', function () {
    $result = RefundResult::recordedElsewhere('re_1', ['refund' => 're_1']);
    $back = RefundResult::fromArray($result->toArray());

    expect([$result->status, $result->errorCode, $result->providerRefundId])->toBe([OutcomeStatus::REJECTED, 'refund_recorded_elsewhere', 're_1'])
        ->and($back->isRecordedElsewhere())->toBeTrue()
        ->and(RefundResult::rejected('refund_recorded_elsewhere')->isRecordedElsewhere())->toBeFalse()
        ->and(RefundResult::rejected('declined')->isRecordedElsewhere())->toBeFalse();
});

it('reserves a refund the provider holds as pending without money or an event, then confirms it once', function () {
    $payment = afinaClaimsCaptured();

    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 10000);
    afinaClaimsNotify('evt_pending_again', 'refund.pending', $payment, 're_sepa', 10000);
    $row = DB::table('afina_refunds')->first();
    $records = $this->app->make(RefundQueries::class)->forPayment($payment);

    expect($row)->toMatchObject(['status' => 'pending', 'provider_refund_id' => 're_sepa', 'amount_minor' => 10000, 'idempotency_key' => null,
        'operation_id' => null, 'fact_id' => null])
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 0, 'refunded' => 0, 'events' => 0])
        ->and(array_map(static fn ($r) => [$r->providerRefundId, $r->status, $r->origin], $records))->toBe([['re_sepa', 'pending', 'provider']])
        ->and(afinaRefundClaimsRefusal(fn () => afinaClaimsRefund($payment, 2501, 'k-1')))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE);

    // A site refund of what is left is sent with the pending one listed as recorded.
    $site = afinaClaimsRefund($payment, 2500, 'k-2');
    // The background recovery never looks up a refund aFina did not send: its notifications settle it.
    afinaAdvance(3600);
    $this->app->make(PaymentRefunder::class)->recover();

    expect($site->status)->toBe(RefundStatus::CONFIRMED)
        ->and($this->mock->refunds[0]['recorded_refund_refs'])->toBe(['re_sepa'])
        ->and($this->mock->refundLookups)->toBe(0);

    afinaClaimsNotify('evt_done', 'refund.succeeded', $payment, 're_sepa', 10000);
    afinaClaimsNotify('evt_pending_late', 'refund.pending', $payment, 're_sepa', 10000);

    expect(DB::table('afina_refunds')->where('uuid', $row->uuid)->first())->toMatchObject(['status' => 'confirmed', 'provider_refund_id' => 're_sepa'])
        ->and(DB::table('afina_refunds')->count())->toBe(2)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 2, 'refunded' => 12500, 'events' => 2])
        ->and(afinaClaimsReceipt('evt_pending_late')->status)->toBe('done');
});

it('releases a pending provider refund that fails', function () {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 12500);
    afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $payment, ['refund_id' => 're_sepa', 'failure_code' => 'expired_card']));

    expect(DB::table('afina_refunds')->first())->toMatchObject(['status' => 'failed', 'error_code' => 'expired_card'])
        ->and(afinaClaimsRefund($payment, 12500)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 12500, 'events' => 1]);
});

it('quarantines a pending provider refund that would hold back more than is left', function () {
    $payment = afinaClaimsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaClaimsRefund($payment, 10000);

    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 2501);

    expect(afinaClaimsReceipt('evt_pending'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'over_refund'])
        ->and(DB::table('afina_refunds')->count())->toBe(1);
});

it('moves a site refund to pending on a pending notification that echoes it, and refuses one for another amount', function () {
    $payment = afinaClaimsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($payment, 4000);

    afinaClaimsNotify('evt_wrong', 'refund.pending', $payment, 're_site', 3000, $site->refundId);
    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_site', 4000, $site->refundId);

    expect(afinaClaimsReceipt('evt_wrong')->last_error_code)->toBe('refund_mismatch')
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'pending', 'provider_refund_id' => 're_site'])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 0, 'refunded' => 0, 'events' => 0]);
});

it('keeps a failure reported before any pending notice: the pending notice reserves nothing, a later success is recorded', function () {
    $payment = afinaClaimsCaptured();
    $connection = afinaFinanceConnectionFor('test')->id();

    afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $payment, ['refund_id' => 're_sepa', 'failure_code' => 'expired_card']));
    afinaFinanceDeliver(afinaFinanceBody('evt_failed_again', 'refund.failed', $payment, ['refund_id' => 're_sepa', 'failure_code' => 'expired_card']));
    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 12500);

    expect(RefundClaims::holder($connection, 're_sepa'))->toMatchObject(['error_code' => 'expired_card'])
        ->and(RefundClaims::isTombstone(RefundClaims::holder($connection, 're_sepa')))->toBeTrue()
        ->and(afinaClaimsReceipt('evt_pending')->status)->toBe('done')
        ->and(DB::table('afina_refunds')->count())->toBe(0)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 0, 'refunded' => 0, 'events' => 0]);

    // Money the provider reports returned after all is recorded; the claim keeps when it failed.
    afinaClaimsNotify('evt_done', 'refund.succeeded', $payment, 're_sepa', 12500);
    $row = DB::table('afina_refunds')->first();

    expect($row)->toMatchObject(['status' => 'confirmed', 'provider_refund_id' => 're_sepa'])
        ->and(RefundClaims::holder($connection, 're_sepa'))->toMatchObject(['refund_uuid' => $row->uuid, 'error_code' => 'expired_card'])
        ->and(RefundClaims::holder($connection, 're_sepa')->failed_at)->not->toBeNull()
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 12500, 'events' => 1]);
});

it('releases a pending provider refund whichever of its pending and failed notices comes first', function (array $order) {
    $payment = afinaClaimsCaptured();
    $notices = [
        'pending' => fn () => afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 12500),
        'failed' => fn () => afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $payment, ['refund_id' => 're_sepa', 'failure_code' => 'expired_card'])),
    ];

    foreach ($order as $notice) {
        $notices[$notice]();
    }

    expect(DB::table('afina_refunds')->whereIn('status', RefundStatus::RESERVING)->count())->toBe(0)
        ->and(afinaClaimsRefund($payment, 12500)->status)->toBe(RefundStatus::CONFIRMED)
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 12500, 'events' => 1]);
})->with([
    'pending, then failed' => [['pending', 'failed']],
    'failed, then pending' => [['failed', 'pending']],
]);

it('fails a site refund on a pending notice of a refund the provider reported failed before', function () {
    $payment = afinaClaimsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($payment, 4000);
    afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $payment, ['refund_id' => 're_site', 'failure_code' => 'expired_card']));

    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_site', 4000, $site->refundId);

    expect(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'failed', 'provider_refund_id' => 're_site', 'error_code' => 'expired_card'])
        ->and(RefundClaims::holder(afinaFinanceConnectionFor('test')->id(), 're_site')->refund_uuid)->toBe($site->refundId);
});

it('never fails a site refund on a failure that names it with another provider refund id', function (bool $known) {
    $payment = afinaClaimsCaptured();
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($payment, 4000);

    if ($known) {
        afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_site', 4000, $site->refundId);
    } else {
        afinaClaimsNotify('evt_other', 'refund.pending', $payment, 're_other', 1000);
    }

    afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $payment,
        ['refund_id' => 're_other', 'refund_ref' => $site->refundId, 'failure_code' => 'expired_card']));

    expect(afinaClaimsReceipt('evt_failed'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => $known ? 'pending' : 'unknown', 'provider_refund_id' => $known ? 're_site' : null]);
})->with([
    'the refund has its own provider id' => [true],
    'the provider id is held by another refund' => [false],
]);

it('quarantines a pending notice of a refund journaled for a payment of another connection on the same account', function () {
    $first = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash', 'refund.succeeded', $first, 're_shared', 4000);
    // As if the first payment's connection were another binding of the same provider account: its claim is not ours.
    DB::table('afina_refund_claims')->update(['connection_id' => 'another-connection']);
    $second = afinaFinancePay('test', 12500, '814');
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_814', 'payment.captured', $second, ['capture_id' => 'cap_2']));

    afinaClaimsNotify('evt_other_pending', 'refund.pending', $second, 're_shared', 4000);
    afinaClaimsNotify('evt_other', 'refund.succeeded', $second, 're_shared', 4000);

    expect(afinaClaimsReceipt('evt_other_pending'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(afinaClaimsReceipt('evt_other'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(DB::table('afina_refunds')->where('payment_id', afinaFinancePayment($second)->id)->count())->toBe(0);
});

it('quarantines a pending notice of a refund still pending for a payment of another connection on the same account', function () {
    $first = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash_pending', 'refund.pending', $first, 're_shared', 4000);
    // As if the first payment's connection were another binding of the same provider account: its claim is not ours.
    DB::table('afina_refund_claims')->update(['connection_id' => 'another-connection']);
    $second = afinaFinancePay('test', 12500, '815');
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_815', 'payment.captured', $second, ['capture_id' => 'cap_3']));

    afinaClaimsNotify('evt_other_pending', 'refund.pending', $second, 're_shared', 4000);

    expect(afinaClaimsReceipt('evt_other_pending'))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'refund_mismatch'])
        ->and(DB::table('afina_refunds')->where('payment_id', afinaFinancePayment($second)->id)->count())->toBe(0);
});

it('hands a provider refund pending past finance.provider_pending_max_days to the operator, reserved, until its outcome arrives', function () {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 10000);
    $refunder = $this->app->make(PaymentRefunder::class);

    afinaAdvance(30 * 86400);

    expect($refunder->recover())->toBe(0)
        ->and(DB::table('afina_refunds')->value('status'))->toBe('pending');

    afinaAdvance(1);

    expect($refunder->recover())->toBe(1)
        ->and(DB::table('afina_refunds')->first())->toMatchObject(['status' => 'unknown', 'error_code' => PaymentRefunder::PROVIDER_PENDING_EXPIRED])
        ->and($this->mock->refundLookups)->toBe(0)
        ->and(afinaRefundClaimsRefusal(fn () => afinaClaimsRefund($payment, 2501)))->toBe(RefundRefusedException::EXCEEDS_REFUNDABLE)
        ->and($refunder->recover())->toBe(0);

    // A replayed pending notice does not revive it; its success settles it.
    afinaClaimsNotify('evt_pending_replayed', 'refund.pending', $payment, 're_sepa', 10000);
    $still = DB::table('afina_refunds')->value('status');
    afinaClaimsNotify('evt_done', 'refund.succeeded', $payment, 're_sepa', 10000);

    expect($still)->toBe('unknown')
        ->and(DB::table('afina_refunds')->first())->toMatchObject(['status' => 'confirmed', 'error_code' => null])
        ->and(afinaClaimsMoney($payment))->toBe(['journal' => 1, 'refunded' => 10000, 'events' => 1]);
});

it('never lets a refund of another payment take over a tombstone of the provider refund id', function () {
    $first = afinaClaimsCaptured();
    afinaFinanceDeliver(afinaFinanceBody('evt_failed', 'refund.failed', $first, ['refund_id' => 're_sepa', 'failure_code' => 'expired_card']));
    $second = afinaFinancePay('test', 12500, '814');
    afinaFinanceDeliver(afinaFinanceBody('evt_cap_814', 'payment.captured', $second, ['capture_id' => 'cap_2']));
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    $site = afinaClaimsRefund($second, 4000);
    $connection = afinaFinanceConnectionFor('test')->id();
    $before = (array) RefundClaims::holder($connection, 're_sepa');

    afinaClaimsNotify('evt_b_pending', 'refund.pending', $second, 're_sepa', 4000, $site->refundId);
    afinaClaimsNotify('evt_b_done', 'refund.succeeded', $second, 're_sepa', 4000, $site->refundId);
    afinaFinanceDeliver(afinaFinanceBody('evt_b_failed', 'refund.failed', $second, ['refund_id' => 're_sepa', 'refund_ref' => $site->refundId]));

    expect(array_map(static fn ($e) => afinaClaimsReceipt($e)->last_error_code, ['evt_b_pending', 'evt_b_done', 'evt_b_failed']))
        ->toBe(['refund_mismatch', 'refund_mismatch', 'refund_mismatch'])
        ->and((array) RefundClaims::holder($connection, 're_sepa'))->toBe($before)
        ->and(afinaClaimsRow($site->refundId))->toMatchObject(['status' => 'unknown', 'provider_refund_id' => null])
        ->and(afinaClaimsMoney($second))->toBe(['journal' => 0, 'refunded' => 0, 'events' => 0])
        ->and(RefundClaims::claim($connection, (int) afinaFinancePayment($second)->id, 're_sepa', $site->refundId))->toBe('');
});

it('spends one recover budget on expired provider pending refunds and the refunds it looks up', function () {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_p1', 'refund.pending', $payment, 're_p1', 1000);
    afinaClaimsNotify('evt_p2', 'refund.pending', $payment, 're_p2', 1000);
    $this->mock->nextRefund = OutcomeStatus::UNKNOWN;
    afinaClaimsRefund($payment, 1000, 'k-1');
    afinaClaimsRefund($payment, 1000, 'k-2');
    $refunder = $this->app->make(PaymentRefunder::class);
    afinaAdvance(30 * 86400 + 1);

    $first = $refunder->recover(2);
    $lookups = $this->mock->refundLookups;

    expect($first)->toBe(2)
        ->and($lookups)->toBe(0)
        ->and(DB::table('afina_refunds')->where('error_code', PaymentRefunder::PROVIDER_PENDING_EXPIRED)->count())->toBe(2);

    $refunder->recover(3);

    expect($this->mock->refundLookups)->toBe(2);
});

it('reads the provider pending life from the configuration', function () {
    $this->app['config']->set('cms.settings.aFina.finance.provider_pending_max_days', 2);
    (new Elcreator\aFina\Finance\FinanceServiceProvider($this->app))->register();
    $this->app->make(Elcreator\aFina\Finance\ProviderRegistry::class)
        ->registerProvider(Elcreator\aFina\Finance\Testing\MockPaymentProvider::manifestDefinition(), Elcreator\aFina\Finance\Testing\MockPaymentProvider::class);
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_pending', 'refund.pending', $payment, 're_sepa', 10000);

    afinaAdvance(2 * 86400 + 1);

    expect($this->app->make(PaymentRefunder::class)->recover())->toBe(1)
        ->and(DB::table('afina_refunds')->value('error_code'))->toBe(PaymentRefunder::PROVIDER_PENDING_EXPIRED);
});

it('requires a positive amount on a pending refund fact', function () {
    expect(fn () => new ProviderFact(FactKind::REFUND_PENDING, 're_1', 'pi_1', null, null, '2026-12-06T10:00:00.000Z'))
        ->toThrow(Elcreator\aFina\Finance\FinanceException::class);
});

it('adds the refund claims to a 0.1.9 install, idempotently, the journal naming the holder of a refund recorded twice', function () {
    $payment = afinaClaimsCaptured();
    afinaClaimsNotify('evt_dash', 'refund.succeeded', $payment, 're_dash_1', 4000);
    $this->mock->nextRefund = OutcomeStatus::PENDING;
    $pending = afinaClaimsRefund($payment, 2000, 'k-pending');
    $dashboard = DB::table('afina_refunds')->whereNull('idempotency_key')->value('uuid');
    DB::getSchemaBuilder()->drop('afina_refund_claims');
    // What 0.1.9 left behind: a site refund relinked to the dashboard refund it adopted, confirmed twice.
    $twice = (string) Illuminate\Support\Str::uuid();
    DB::table('afina_refunds')->insert(['uuid' => $twice, 'payment_id' => afinaFinancePayment($payment)->id,
        'parent_fact_id' => DB::table('afina_transactions')->where('type', 'capture')->value('fact_id'), 'amount_minor' => 4000, 'currency' => 'EUR',
        'status' => 'confirmed', 'provider_refund_id' => 're_dash_1', 'reason' => '', 'idempotency_key' => 'afina.payment.refund:legacy',
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $failed = (string) Illuminate\Support\Str::uuid();
    DB::table('afina_refunds')->insert(['uuid' => $failed, 'payment_id' => afinaFinancePayment($payment)->id,
        'parent_fact_id' => DB::table('afina_transactions')->where('type', 'capture')->value('fact_id'), 'amount_minor' => 500, 'currency' => 'EUR',
        'status' => 'failed', 'provider_refund_id' => 're_failed', 'error_code' => 'expired_card', 'reason' => '',
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $migration = afinaPath('database/migrations/2026_12_20_000001_create_afina_finance_refund_claims.php');

    (require $migration)->up();
    (require $migration)->up();

    expect(DB::table('afina_refund_claims')->orderBy('provider_refund_id')->pluck('refund_uuid', 'provider_refund_id')->all())
        ->toBe(['re_dash_1' => $dashboard, 're_failed' => $failed, $pending->providerRefundId => $pending->refundId])
        ->and(RefundClaims::holder(afinaFinanceConnectionFor('test')->id(), 're_failed'))->toMatchObject(['error_code' => 'expired_card'])
        ->and(RefundClaims::holder(afinaFinanceConnectionFor('test')->id(), 're_dash_1')->failed_at)->toBeNull()
        ->and(DB::table('afina_refunds')->where('uuid', $twice)->value('status'))->toBe('confirmed');

    // From now on the journal links nothing more to the second row.
    afinaClaimsNotify('evt_twice', 'refund.succeeded', $payment, 're_dash_1', 4000, $twice);

    expect(afinaClaimsReceipt('evt_twice')->last_error_code)->toBe('refund_mismatch');
});

it('adds the failure columns to a claims table created before them', function () {
    DB::getSchemaBuilder()->table('afina_refund_claims', static fn (Illuminate\Database\Schema\Blueprint $table) => $table->dropColumn(['failed_at', 'error_code']));

    (require afinaPath('database/migrations/2026_12_20_000001_create_afina_finance_refund_claims.php'))->up();

    expect(DB::getSchemaBuilder()->hasColumns('afina_refund_claims', ['failed_at', 'error_code']))->toBeTrue();
});

it('creates no refund claims where Finance has no refunds table', function () {
    $schema = DB::getSchemaBuilder();
    $schema->drop('afina_refund_claims');
    $schema->drop('afina_refunds');

    (require afinaPath('database/migrations/2026_12_20_000001_create_afina_finance_refund_claims.php'))->up();

    expect($schema->hasTable('afina_refund_claims'))->toBeFalse();
});

function afinaRefundClaimsRefusal(callable $call): ?string
{
    try {
        $call();
    } catch (RefundRefusedException $e) {
        return $e->reason;
    }

    return null;
}
