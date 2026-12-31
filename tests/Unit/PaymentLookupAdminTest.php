<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\ReportsPaymentStatus;
use Elcreator\aFina\Finance\Contracts\TellsPaymentDeadline;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\FactKind;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\PaymentStatusRequest;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\ApprovalCaptures;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentLookups;
use Elcreator\aFina\Finance\Payments\PendingPayment;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFina\Payments\PaymentSettlements;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/** As PayPal: no cancel call, a status lookup, and a known time after which an open payment ends. */
final class AfinaOpenEndedProvider implements PaymentProviderInterface, ReportsPaymentStatus, TellsPaymentDeadline
{
    public const ID = 'openended';
    /** @var (\Closure(PaymentStatusRequest): ProviderFacts)|null null: nothing new */
    public static ?\Closure $status = null;
    public static int $lookups = 0;
    public static bool $broken = false;

    public function manifest(): ProviderManifest
    {
        return new ProviderManifest(id: self::ID, name: 'Open ended', sdkVersion: '1.0', package: 'tests', version: '0.0.0');
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        return new PaymentResult(OutcomeStatus::PENDING, 'oe_1', 'https://pay.example.test/oe');
    }

    public function paymentStatus(PaymentStatusRequest $request): ProviderFacts
    {
        self::$lookups++;

        return self::$status === null ? ProviderFacts::none() : (self::$status)($request);
    }

    public function payableUntil(PendingPayment $payment, ConnectionInterface $connection): ?\DateTimeInterface
    {
        return self::$broken ? throw new RuntimeException('broken') : $payment->createdAt->modify('+6 hours');
    }
}

function afinaOpenEndedPayment(): string
{
    $connection = array_values(Container::getInstance()->make(ConnectionRepository::class)->list(AfinaOpenEndedProvider::ID))[0];

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION),
        new Money(5000, 'EUR'), 'scommerce', 'order', '77', 'checkout:77', 'final', 'card'))->paymentId;
}

/** A payment of the mock provider whose create answer was lost ten minutes ago. */
function afinaLostPayment(): string
{
    afinaFinanceMock()->nextOutcome = OutcomeStatus::UNKNOWN;
    $uuid = afinaFinancePay();
    Carbon::setTestNow(Carbon::now()->addMinutes(10));

    return $uuid;
}

/** The payment as afina.payment.list gives it. */
function afinaListedPaymentRow(string $uuid): array
{
    return array_values(array_filter(afinaMcpCall(Tools\PaymentsTool::class)['data']['payments'], static fn ($p) => $p['id'] === $uuid))[0];
}

function afinaAsk(string $method, array $a, string $channel = Access::MANAGER): AdminFailure|array
{
    try {
        return (new Operations(Container::getInstance(), Access::current($channel)))->{$method}($a);
    } catch (AdminFailure $e) {
        return $e;
    }
}

beforeEach(function () {
    $this->app = afinaManagerViews(afinaFinanceBoot());
    $this->app->instance(LoggerInterface::class, new AfinaMcpLog());
    $this->app->bind(PaymentCancellations::class, PaymentCancels::class);
    $this->app->bind(PaymentSettlements::class, PaymentLookups::class);
    $this->app->make(ProviderRegistry::class)->registerProvider((new AfinaOpenEndedProvider())->manifest(), AfinaOpenEndedProvider::class);
    $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange(AfinaOpenEndedProvider::ID, 'payment', 'test', 'acct_oe', 'active'));
    AfinaOpenEndedProvider::$status = null;
    AfinaOpenEndedProvider::$lookups = 0;
    AfinaOpenEndedProvider::$broken = false;
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::CAPTURE]);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('says why a payment cannot be ended', function () {
    $uuid = afinaFinancePay();
    $row = DB::table('afina_payments')->where('uuid', $uuid);
    $open = ['can_cancel' => true, 'cancel_blocked' => null, 'cancel_blocked_text' => null, 'can_look_up' => false, 'can_check' => false, 'payable_until' => null];

    expect(afinaListedPaymentRow($uuid))->toMatchArray($open);

    // The provider decides whether it still cancels a payment the bank processes.
    $row->update(['pending_stage' => 'processing']);
    expect(afinaListedPaymentRow($uuid))->toMatchArray($open);

    $row->update(['capture_due_at' => Carbon::now()]);
    expect(afinaListedPaymentRow($uuid))->toMatchArray(['can_cancel' => false, 'cancel_blocked' => 'capture_in_progress']);

    $row->update(['capture_due_at' => null]);
    $connection = (string) $row->value('connection_id');
    DB::table('afina_operations')->insert(['id' => '0192a4f0-0000-7000-8000-000000000001', 'idempotency_key' => ApprovalCaptures::operationKey($connection, $uuid),
        'state' => 'unknown'] + (array) DB::table('afina_operations')->where('scope', PaymentInitiator::SCOPE)->first());
    expect(afinaListedPaymentRow($uuid)['cancel_blocked'])->toBe('capture_in_progress');

    $row->update(['collection_owner' => 'external']);
    expect(afinaListedPaymentRow($uuid)['cancel_blocked'])->toBe('not_afina');

    $row->update(['collection_owner' => 'afina']);
    $this->app->make(ConnectionRepository::class)->transitionStatus($connection, 'disabled');
    expect(afinaListedPaymentRow($uuid))->toMatchArray(['can_cancel' => false, 'cancel_blocked' => 'connection_unavailable'])
        ->and(afinaListedPaymentRow($uuid)['cancel_blocked_text'])->toContain('connection is not active');

    $row->update(['status' => 'captured']);
    expect(afinaListedPaymentRow($uuid))->toMatchArray(['can_cancel' => false, 'cancel_blocked' => null]);
});

it('says until when a payment without a cancel call can be paid, as an assumption', function () {
    $uuid = afinaOpenEndedPayment();

    expect(afinaListedPaymentRow($uuid))->toMatchArray(['can_cancel' => false, 'cancel_blocked' => 'provider_cannot_cancel', 'can_check' => true, 'payable_until' => '2026-12-06T16:00:00.000Z'])
        ->and(afinaManagerGet(['tab' => 'payments'])->getContent())
        ->toContain('its provider has no such function')->toContain('probably pay until about 2026-12-06 16:00:00 UTC');

    AfinaOpenEndedProvider::$broken = true;
    expect(afinaListedPaymentRow($uuid)['payable_until'])->toBeNull();

    DB::table('afina_payments')->where('uuid', $uuid)->update(['pending_stage' => 'processing']);
    expect(afinaListedPaymentRow($uuid))->toMatchArray(['cancel_blocked' => 'bank_processing', 'payable_until' => null]);
});

it('tells a create that can be looked up from one in progress and one nobody can look up', function () {
    $uuid = afinaLostPayment();
    $operation = DB::table('afina_operations')->where('scope', PaymentInitiator::SCOPE);

    expect(afinaListedPaymentRow($uuid))->toMatchArray(['cancel_blocked' => 'create_unclear', 'can_look_up' => true, 'look_up_after' => null, 'can_check' => false]);

    $until = Carbon::now()->addMinute();
    $operation->update(['lease_token' => 'other', 'lease_until' => $until, 'lease_until_ts' => $until->getTimestamp()]);
    expect(afinaListedPaymentRow($uuid))->toMatchArray(['cancel_blocked' => 'create_in_progress', 'can_look_up' => false, 'look_up_after' => '2026-12-06T10:11:00.000Z']);

    $refused = afinaAsk('paymentLookUp', ['payment' => $uuid, 'reason' => 'x', 'confirm' => true]);
    expect($refused->payload())->toMatchArray(['error' => 'refused', 'refusal' => 'in_progress', 'retry_at' => '2026-12-06T10:11:00.000Z'])
        ->and($refused->getMessage())->toContain('2026-12-06 10:11:00 UTC');

    $operation->delete();
    expect(afinaListedPaymentRow($uuid))->toMatchArray(['cancel_blocked' => 'create_no_lookup', 'can_look_up' => false]);
});

it('reads the operations of a page in one query', function () {
    foreach (['1', '2', '3'] as $order) {
        afinaFinancePay(order: $order);
    }

    DB::enableQueryLog();
    afinaMcpCall(Tools\PaymentsTool::class);
    $operations = array_filter(DB::getQueryLog(), static fn ($q) => str_contains($q['query'], 'afina_operations'));
    DB::disableQueryLog();

    expect($operations)->toHaveCount(1);
});

it('looks a payment up from the Payments tab, for afina_capture only, and audits it', function () {
    $uuid = afinaLostPayment();
    $fields = ['payment' => $uuid, 'reason' => 'the customer asks', 'confirm' => '1'];
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('Look it up to find out')->not->toContain('payments/look-up')
        ->and(afinaManagerPost('paymentLookUp', $fields)->getStatusCode())->toBe(403);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::CAPTURE]);

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('payments/look-up')
        ->and(afinaAsk('paymentLookUp', $fields, Access::MCP)->status)->toBe(403)
        ->and(afinaAsk('paymentLookUp', ['payment' => $uuid, 'confirm' => true])->payload()['errors'])->toHaveKey('reason')
        ->and(afinaAsk('paymentLookUp', ['payment' => $uuid, 'reason' => 'x'])->payload()['errors'])->toHaveKey('confirm')
        ->and(afinaFinancePayment($uuid)->status)->toBe('unknown');

    $done = afinaManagerPost('paymentLookUp', $fields);
    $log = array_values(array_filter(afinaMcpLog()->records, static fn ($r) => $r['message'] === 'aFina payment lookup'));

    expect($done->headers->get('Location'))->toContain('notice=payment_look_up_found')
        ->and(end($log)['context'])->toMatchArray(['payment' => $uuid, 'actor_id' => 'manager:5', 'outcome' => 'found', 'reason' => 'the customer asks'])
        // From here on it is canceled the normal way.
        ->and(afinaListedPaymentRow($uuid))->toMatchArray(['status' => 'pending', 'can_cancel' => true])
        ->and(afinaAsk('paymentCancel', $fields)['outcome'])->toBe('canceled');
});

it('shows a payment that never arrived as ended by its create', function () {
    $uuid = afinaLostPayment();
    afinaFinanceMock()->remote = [];

    expect(afinaAsk('paymentLookUp', ['payment' => $uuid, 'reason' => 'x', 'confirm' => true])['outcome'])->toBe('ended')
        ->and(afinaListedPaymentRow($uuid)['failure'])->toMatchArray(['reason' => 'create_never_arrived', 'source' => 'create'])
        ->and(afinaManagerGet(['tab' => 'payments', 'notice' => 'payment_look_up_ended'])->getContent())->toContain('The provider never got this payment');
});

it('checks a pending payment now, at most once a minute, and records what the provider proves', function () {
    $uuid = afinaOpenEndedPayment();
    $check = static fn (string $channel = Access::MANAGER) => afinaAsk('paymentCheck', ['payment' => $uuid], $channel);

    expect($check(Access::MCP)->status)->toBe(403)
        ->and($check()['outcome'])->toBe('unchanged')
        ->and($check()->payload()['refusal'])->toBe('just_asked')
        ->and(AfinaOpenEndedProvider::$lookups)->toBe(1);

    Carbon::setTestNow(Carbon::now()->addSeconds(61));
    AfinaOpenEndedProvider::$status = static fn () => new ProviderFacts(new ProviderFact(FactKind::EXPIRED, 'expired:oe_1', 'oe_1', $uuid, null, '2026-12-06T10:01:00.000Z', 'card'));

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('payments/check')
        ->and(afinaManagerPost('paymentCheck', ['payment' => $uuid])->headers->get('Location'))->toContain('notice=payment_check_changed')
        ->and(afinaFinancePayment($uuid))->toMatchArray(['status' => 'failed', 'failure_outcome' => 'expired'])
        ->and($check()->payload()['refusal'])->toBe('not_pending')
        ->and(AfinaOpenEndedProvider::$lookups)->toBe(2);
});

it('refuses a check the provider or the connection cannot answer', function () {
    $mock = afinaFinancePay();
    $uuid = afinaOpenEndedPayment();
    $this->app->make(ConnectionRepository::class)->transitionStatus(afinaFinancePayment($uuid)->connection_id, 'disabled');

    expect(afinaAsk('paymentCheck', ['payment' => $mock])->payload()['refusal'])->toBe('no_status')
        ->and(afinaAsk('paymentCheck', ['payment' => $uuid])->payload()['refusal'])->toBe('connection_unavailable')
        ->and(afinaAsk('paymentCheck', ['payment' => '0192a4f0-0000-7000-8000-000000000000'])->error)->toBe('not_found')
        ->and(AfinaOpenEndedProvider::$lookups)->toBe(0)
        ->and(afinaListedPaymentRow($uuid)['can_check'])->toBeFalse();
});

it('does not say what a provider can do when its package is not there', function () {
    $uuid = afinaOpenEndedPayment();
    $this->app->instance(ProviderRegistry::class, new ProviderRegistry());

    foreach (['pending', 'unknown'] as $status) {
        DB::table('afina_payments')->where('uuid', $uuid)->update(['status' => $status]);

        $row = afinaListedPaymentRow($uuid);

        expect($row)->toMatchArray(['can_cancel' => false, 'cancel_blocked' => 'provider_missing', 'can_check' => false, 'can_look_up' => false, 'payable_until' => null])
            ->and($row['cancel_blocked_text'])->toContain('package of its provider');
    }
});
