<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * Parked deliveries through the shared operations: the read tools and the Deliveries tab show what a
 * delivery waits for, and retry-now, retry by code and wake by subject are manage-only, audited
 * changes on every channel.
 */

/** A delivery parked on payment p-1 of order 813, due again in an hour. */
function afinaParkedDelivery(string $eventId, string $consumer = 'adolibarr.erp'): string
{
    $id = afinaMcpDelivery($eventId, $consumer, [
        'status' => DeliveryStatus::PARKED, 'park_code' => 'AWAITING_PAYMENT_RECORD', 'park_reason' => 'The shop has not recorded the payment yet.',
        'error_code' => 'AWAITING_PAYMENT_RECORD', 'last_error' => 'AWAITING_PAYMENT_RECORD: The shop has not recorded the payment yet.',
        'wake_on' => json_encode([['source' => 'scommerce', 'entity_type' => 'payment', 'entity_id' => 'p-1']]),
        'parked_at' => Carbon::now()->subDay(), 'parked_until' => Carbon::now()->addDays(89), 'park_checks' => 7, 'next_at' => Carbon::now()->addHour(),
    ]);
    DB::table('afina_delivery_wakes')->insert(['subject_key' => 'scommerce/payment/p-1', 'delivery_id' => $id]);

    return $id;
}

function afinaParkedError(string $operation, array $args): Elcreator\aFina\Admin\AdminFailure
{
    try {
        afinaMcpOps()->{$operation}($args);
    } catch (Elcreator\aFina\Admin\AdminFailure $e) {
        return $e;
    }

    throw new RuntimeException("{$operation} did not fail.");
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->connection = afinaMcpConnection();
    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->subscribe('adolibarr.erp', ['OrderCreated', 'PaymentCaptured'], $this->connection->id());
    $registry->subscribe('azoho.test', ['OrderCreated'], '', 'test');
    $this->parked = afinaParkedDelivery(afinaMcpEvent('813'));
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('shows the same start and deadline of a park after the website moved west', function () {
    // As parked while the website was in Tokyo.
    DB::table('afina_deliveries')->where('id', $this->parked)->update([
        'parked_at' => '2026-12-05 19:00:00', 'parked_ts' => (new DateTimeImmutable('2026-12-05T10:00:00Z'))->getTimestamp(),
        'parked_until' => '2027-03-05 19:00:00', 'parked_until_ts' => (new DateTimeImmutable('2027-03-05T10:00:00Z'))->getTimestamp(),
    ]);
    afinaMcpAs(7, [Permissions::VIEW]);

    expect(afinaMcpCall(Tools\DeliveriesTool::class, ['status' => 'parked'])['data']['deliveries'][0]['park'])
        ->toMatchArray(['since' => '2026-12-05T10:00:00.000Z', 'until' => '2027-03-05T10:00:00.000Z']);
});

it('lists parked deliveries with what they wait for, since when and until when, and counts them in health', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $list = afinaMcpCall(Tools\DeliveriesTool::class, ['status' => 'parked'])['data'];
    $byCode = afinaMcpOps()->deliveries(['code' => 'awaiting_payment_record']);

    expect($list['total'])->toBe(1)
        ->and($list['deliveries'][0])->toMatchArray([
            'id' => $this->parked, 'status' => 'parked', 'error_code' => 'AWAITING_PAYMENT_RECORD', 'next_at' => '2026-12-06T11:00:00.000Z',
            'park' => [
                'code' => 'AWAITING_PAYMENT_RECORD', 'reason' => 'The shop has not recorded the payment yet.', 'waits_for' => ['scommerce/payment/p-1'],
                'since' => '2026-12-05T10:00:00.000Z', 'until' => '2027-03-05T10:00:00.000Z', 'rechecks' => 7,
            ],
        ])
        ->and($byCode['total'])->toBe(1)
        ->and(afinaMcpOps()->health([])['queue'])->toMatchArray(['parked' => 1, 'queued' => 0])
        // Due again, but parked on purpose since yesterday: not lag.
        ->and((function () {
            Carbon::setTestNow(Carbon::now()->addHours(2));

            return afinaMcpOps()->health([])['lag_seconds'];
        })())->toBe(0)
        ->and(afinaMcpCall(Tools\DeliveryShowTool::class, ['delivery' => $this->parked])['data']['delivery']['park']['waits_for'])->toBe(['scommerce/payment/p-1']);

    // A delivery that went dead waiting keeps what it waited for and is found by its park code too.
    DB::table('afina_deliveries')->where('id', $this->parked)->update(['status' => DeliveryStatus::DEAD, 'error_code' => 'PARKED_EXPIRED']);
    expect(afinaMcpOps()->deliveries(['code' => 'AWAITING_PAYMENT_RECORD'])['deliveries'][0])->toMatchArray(['status' => 'dead', 'error_code' => 'PARKED_EXPIRED'])
        ->and(afinaMcpOps()->deliveries(['code' => 'PARKED_EXPIRED'])['total'])->toBe(1);
});

it('shows the remedy a subscriber parked with, so the operator knows what to do without the package', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    DB::table('afina_deliveries')->where('id', $this->parked)->update(['remedy' => 'aExample::global.remedy_resend_ledger']);
    $listed = afinaMcpOps()->deliveries(['status' => 'parked'])['deliveries'][0];

    expect($listed)->toMatchArray(['remedy' => 'aExample::global.remedy_resend_ledger', 'remedy_key' => 'aExample::global.remedy_resend_ledger'])
        ->and($listed['park']['code'])->toBe('AWAITING_PAYMENT_RECORD');
});

it('lets only a manager with afina_manage retry now, retry by code and wake by subject', function () {
    afinaMcpAs(7, [Permissions::VIEW]);

    foreach ([
        [Tools\RetryTool::class, ['delivery' => $this->parked, 'reason' => 'x']],
        [Tools\RetryCodeTool::class, ['code' => 'AWAITING_PAYMENT_RECORD', 'reason' => 'x']],
        [Tools\WakeTool::class, ['subject' => 'scommerce:payment:p-1', 'reason' => 'x']],
    ] as [$tool, $args]) {
        expect(afinaMcpCall($tool, $args)['data'])->toMatchArray(['ok' => false, 'error' => 'forbidden'], $tool);
    }

    expect(DB::table('afina_delivery_actions')->count())->toBe(0)
        ->and(Carbon::parse(DB::table('afina_deliveries')->where('id', $this->parked)->value('next_at'))->greaterThan(Carbon::now()))->toBeTrue();

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    expect(afinaMcpCall(Tools\WakeTool::class, ['subject' => 'scommerce:payment:p-1', 'consumer' => 'adolibarr.erp', 'reason' => 'payment recorded'])['data'])
        ->toBe(['subject' => 'scommerce/payment/p-1', 'consumer' => 'adolibarr.erp', 'woken' => 1])
        ->and(afinaMcpCall(Tools\RetryTool::class, ['delivery' => $this->parked, 'reason' => 'again'])['data'])
        ->toBe(['delivery' => $this->parked, 'changed' => false, 'status' => 'parked'])
        ->and(afinaMcpCall(Tools\RetryCodeTool::class, ['code' => 'AWAITING_PAYMENT_RECORD', 'subject' => 'scommerce:order:813', 'reason' => 'bulk'])['data'])
        ->toBe(['code' => 'AWAITING_PAYMENT_RECORD', 'consumers' => null, 'subject' => 'scommerce/order/813', 'retried' => 0])
        ->and(DB::table('afina_delivery_actions')->orderBy('reason')->get(['action', 'actor_id', 'affected'])->map(fn ($r) => (array) $r)->all())->toBe([
            ['action' => 'retry_now', 'actor_id' => 'mcp:5', 'affected' => 0],
            ['action' => 'retry_code', 'actor_id' => 'mcp:5', 'affected' => 0],
            ['action' => 'wake', 'actor_id' => 'mcp:5', 'affected' => 1],
        ]);
});

it('resolves the environment of a bulk retry to the consumers registered for it, and checks code and subject', function () {
    $result = afinaMcpOps()->deliveriesRetry(['code' => 'AWAITING_PAYMENT_RECORD', 'environment' => 'test', 'reason' => 'test only']);
    $live = afinaMcpOps()->deliveriesRetry(['code' => 'AWAITING_PAYMENT_RECORD', 'environment' => 'live', 'reason' => 'live']);

    expect($result)->toMatchArray(['consumers' => ['azoho.test'], 'retried' => 0])
        ->and($live)->toMatchArray(['consumers' => ['adolibarr.erp'], 'retried' => 1])
        ->and(afinaParkedError('deliveriesRetry', ['code' => 'bad code', 'reason' => 'x'])->extra['errors'])->toHaveKey('code')
        ->and(afinaParkedError('deliveriesRetry', ['code' => 'X_CODE', 'subject' => 'scommerce:order', 'reason' => 'x'])->extra['errors'])->toHaveKey('subject')
        ->and(afinaParkedError('deliveriesWake', ['reason' => 'x'])->extra['errors'])->toHaveKey('subject')
        ->and(afinaParkedError('deliveryRetryNow', ['delivery' => '00000000-0000-4000-8000-000000000000', 'reason' => 'x'])->error)->toBe('not_found');

    DB::table('afina_deliveries')->where('id', $this->parked)->update(['status' => DeliveryStatus::SUCCEEDED]);
    expect(afinaParkedError('deliveryRetryNow', ['delivery' => $this->parked, 'reason' => 'x'])->error)->toBe('afina.conflict');
});

it('retries an ignored delivery for an agent with a fresh budget, while retry now elsewhere still refuses it', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $row = fn () => DB::table('afina_deliveries')->where('id', $this->parked)->first();
    DB::table('afina_deliveries')->where('id', $this->parked)->update(['status' => DeliveryStatus::IGNORED, 'attempts' => 4, 'completed_at' => Carbon::now()]);

    expect(afinaParkedError('deliveryRetryNow', ['delivery' => $this->parked, 'reason' => 'x'])->error)->toBe('afina.conflict')
        ->and(afinaMcpCall(Tools\RetryTool::class, ['delivery' => $this->parked, 'reason' => 'not a duplicate'])['data'])
        ->toBe(['delivery' => $this->parked, 'changed' => true, 'status' => 'queued'])
        ->and((int) $row()->attempts)->toBe(0)
        ->and($row()->completed_at)->toBeNull()
        ->and(DB::table('afina_delivery_actions')->get(['action', 'from_status'])->map(fn ($r) => (array) $r)->all())->toBe([['action' => 'retry_now', 'from_status' => 'ignored']]);

    foreach ([DeliveryStatus::SUCCEEDED, DeliveryStatus::RUNNING] as $status) {
        DB::table('afina_deliveries')->where('id', $this->parked)->update(['status' => $status]);
        expect(afinaMcpCall(Tools\RetryTool::class, ['delivery' => $this->parked, 'reason' => 'x'])['data']['error'])->toBe('afina.conflict', $status);
    }
});

it('wakes by subject or by consumer, and refuses neither and a connection next to a subject', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $wake = fn (array $a) => afinaMcpCall(Tools\WakeTool::class, $a + ['reason' => 'x'])['data'];

    expect($wake([])['errors'])->toHaveKey('subject')
        ->and($wake(['connection' => 'c'])['errors'])->toHaveKey('subject')
        ->and($wake(['subject' => 'scommerce:payment:p-1', 'connection' => 'c'])['errors'])->toHaveKey('connection')
        ->and($wake(['subject' => 'scommerce:payment', 'consumer' => 'adolibarr.erp'])['errors'])->toHaveKey('subject')
        ->and(DB::table('afina_delivery_actions')->count())->toBe(0)
        ->and($wake(['consumer' => 'adolibarr.erp']))->toBe(['consumer' => 'adolibarr.erp', 'connection' => null, 'woken' => 1, 'more' => false])
        ->and(DB::table('afina_delivery_actions')->pluck('action')->all())->toBe(['wake_parked']);
});

it('shows parked deliveries on the Deliveries tab with retry now, and posts the three actions audited as the manager', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $html = (string) afinaManagerGet(['tab' => 'deliveries', 'status' => 'parked', 'code' => 'AWAITING_PAYMENT_RECORD'])->getContent();
    $details = (string) afinaManagerGet(['tab' => 'deliveries', 'delivery' => $this->parked])->getContent();

    expect($html)->toContain('Waiting for a condition')->toContain('Wakes on news about: scommerce/payment/p-1')->toContain('Gives up 2027-03-05 10:00:00 UTC')
        ->toContain('deliveries/retry-now')->toContain('Retry all with code AWAITING_PAYMENT_RECORD')->toContain('deliveries/wake')
        ->and($details)->toContain('Waiting since 2026-12-05 10:00:00 UTC')->toContain('next check 2026-12-06 11:00:00 UTC');

    $now = afinaManagerPost('retryNow', ['delivery' => $this->parked, 'reason' => 'checked the shop', 'return' => 'status=parked']);
    parse_str((string) parse_url((string) $now->headers->get('Location'), PHP_URL_QUERY), $query);
    $again = afinaManagerPost('retryNow', ['delivery' => $this->parked, 'reason' => 'twice']);
    parse_str((string) parse_url((string) $again->headers->get('Location'), PHP_URL_QUERY), $againQuery);
    $wake = afinaManagerPost('wake', ['subject' => 'scommerce:payment:p-1', 'reason' => 'paid']);
    parse_str((string) parse_url((string) $wake->headers->get('Location'), PHP_URL_QUERY), $wakeQuery);
    $bulk = afinaManagerPost('retryCode', ['code' => 'AWAITING_PAYMENT_RECORD', 'consumer' => 'adolibarr.erp', 'reason' => 'all']);
    parse_str((string) parse_url((string) $bulk->headers->get('Location'), PHP_URL_QUERY), $bulkQuery);

    expect($now->getStatusCode())->toBe(303)
        ->and($query)->toBe(['tab' => 'deliveries', 'status' => 'parked', 'notice' => 'retried_now'])
        ->and($againQuery['notice'])->toBe('already_due')
        ->and($wakeQuery)->toMatchArray(['notice' => 'woken', 'n' => '0'])
        ->and($bulkQuery)->toMatchArray(['notice' => 'retried', 'n' => '0'])
        ->and(DB::table('afina_delivery_actions')->distinct()->pluck('actor_id')->all())->toBe(['manager:5'])
        ->and((string) afinaManagerGet(['tab' => 'deliveries', 'notice' => 'woken', 'n' => 3])->getContent())->toContain('Deliveries woken: 3.');

    $refused = afinaManagerPost('wake', ['subject' => 'nonsense', 'reason' => 'x']);
    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('Enter the record as source:type:id');

    afinaMcpAs(7, [Permissions::VIEW]);
    expect((string) afinaManagerGet(['tab' => 'deliveries', 'code' => 'AWAITING_PAYMENT_RECORD'])->getContent())->not->toContain('deliveries/retry-now')
        ->not->toContain('deliveries/wake');
});
