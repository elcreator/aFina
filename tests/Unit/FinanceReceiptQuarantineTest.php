<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Finance\Console\ProcessReceiptsCommand;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Elcreator\aFina\Hooks\SoftEvents;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Quarantined payment webhook receipts (K49): when they go into quarantine and who is told, and what an operator
 * does with them: list, replay and dismiss, never deleting a receipt.
 */

/** Collects the payloads of afina.FinanceReceiptQuarantined; a listener that throws comes first and is skipped. */
function afinaQuarantineListen(): ArrayObject
{
    $app = Illuminate\Container\Container::getInstance();
    $events = new Dispatcher($app);
    $app->instance('events', $events);
    $seen = new ArrayObject();
    $events->listen(SoftEvents::FINANCE_RECEIPT_QUARANTINED, static fn () => throw new RuntimeException('mailer down'));
    $events->listen(SoftEvents::FINANCE_RECEIPT_QUARANTINED, static function (array $payload) use ($seen) {
        $seen[] = $payload;
    });

    return $seen;
}

function afinaQuarantine(): ReceiptQuarantine
{
    return new ReceiptQuarantine(Illuminate\Container\Container::getInstance()->make(ReceiptProcessor::class));
}

function afinaReceipt(int $id): object
{
    return DB::table('afina_finance_webhook_receipts')->where('id', $id)->first();
}

/** A capture of a payment nobody knows yet: no reference, a remote id no payment has. */
function afinaQuarantineOrphan(string $eventId = 'evt_orphan', string $remote = 'pi_later'): int
{
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody($eventId, 'payment.captured', $payment, ['payment_ref' => null, 'payment_id' => $remote]));

    return (int) DB::table('afina_finance_webhook_receipts')->where('provider_event_id', $eventId)->value('id');
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->seen = afinaQuarantineListen();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('stamps the time and tells listeners once for every way a receipt goes into quarantine', function () {
    $payment = afinaFinancePay();
    $connection = afinaFinanceConnectionFor('test');

    $responses = [
        afinaFinanceDeliver(afinaFinanceBody('evt_live', 'payment.captured', $payment, livemode: true)),           // binding_mismatch
        afinaFinanceDeliver(afinaFinanceBody('evt_unknown', 'payment.captured', $payment, ['payment_ref' => '00000000-0000-4000-8000-000000000001'])),
        afinaFinanceDeliver(afinaFinanceBody('evt_pending', 'payment.pending', $payment)),
    ];
    // Still waiting for a worker when the provider sends the same event id with another body.
    DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_pending')->update(['status' => 'received']);
    $responses[] = afinaFinanceDeliver(afinaFinanceBody('evt_pending', 'payment.pending', $payment, ['occurred_at' => '2026-12-06T09:59:30.000Z']));
    // Exhausted attempts: an unreadable payload on its last try.
    $broken = (int) DB::table('afina_finance_webhook_receipts')->insertGetId(['connection_id' => $connection->id(), 'provider' => MockPaymentProvider::ID,
        'account_key' => 'acct_demo', 'environment' => 'test', 'provider_event_id' => 'evt_broken', 'event_type' => 'payment.captured',
        'body_hash' => 'sha256:' . str_repeat('0', 64), 'payload' => 'not-encrypted', 'status' => 'retry', 'attempts' => 9, 'next_at' => Carbon::now(),
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $this->app->make(ReceiptProcessor::class)->process($broken);

    $codes = DB::table('afina_finance_webhook_receipts')->orderBy('id')->pluck('last_error_code', 'provider_event_id')->all();

    expect(array_column($responses, 'status'))->toBe([200, 200, 200, 200])
        ->and($codes)->toBe(['evt_live' => 'binding_mismatch', 'evt_unknown' => 'unknown_payment', 'evt_pending' => 'body_hash_mismatch', 'evt_broken' => 'processing_failed'])
        ->and(DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->whereNotNull('quarantined_at')->count())->toBe(4)
        ->and(array_column($this->seen->getArrayCopy(), 'code'))->toBe(['binding_mismatch', 'unknown_payment', 'body_hash_mismatch', 'processing_failed'])
        ->and($this->seen[1])->toBe([
            'receipt_id' => (int) DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_unknown')->value('id'),
            'connection_id' => $connection->id(),
            'provider' => MockPaymentProvider::ID,
            'environment' => 'test',
            'event_type' => 'payment.captured',
            'code' => 'unknown_payment',
            'at' => '2026-12-06T10:00:00.000Z',
        ])
        ->and(json_encode($this->seen->getArrayCopy()))->not->toContain($payment);
});

it('tells nobody again when a provider retries a quarantined, settled or dismissed event with another body', function () {
    $payment = afinaFinancePay();
    $orphan = afinaQuarantineOrphan();
    afinaFinanceDeliver(afinaFinanceBody('evt_done', 'payment.pending', $payment));
    afinaQuarantineOrphan('evt_dismissed', 'pi_other');
    $dismissed = (int) DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_dismissed')->value('id');
    afinaQuarantine()->dismiss($dismissed, 'manager:7', 'not ours');
    $before = afinaReceipt($dismissed);

    $outcomes = [
        afinaFinanceDeliver(afinaFinanceBody('evt_orphan', 'payment.captured', $payment, ['payment_ref' => null, 'amount_minor' => 1]))->outcome,
        afinaFinanceDeliver(afinaFinanceBody('evt_done', 'payment.pending', $payment, ['occurred_at' => '2026-12-06T09:59:30.000Z']))->outcome,
        afinaFinanceDeliver(afinaFinanceBody('evt_dismissed', 'payment.captured', $payment, ['payment_ref' => null, 'amount_minor' => 1]))->outcome,
    ];

    expect($outcomes)->toBe(['quarantined', 'quarantined', 'quarantined'])
        ->and(array_column($this->seen->getArrayCopy(), 'receipt_id'))->toBe([$orphan, $dismissed])
        ->and(afinaReceipt($orphan)->last_error_code)->toBe('body_hash_mismatch')
        ->and(DB::table('afina_finance_webhook_receipts')->where('provider_event_id', 'evt_done')->first())->toMatchObject(['status' => 'done', 'last_error_code' => 'body_hash_mismatch'])
        ->and(afinaReceipt($dismissed))->toEqual($before);
});

it('replays a receipt once its cause is fixed: one fact, and a second replay changes nothing', function () {
    $orphan = afinaQuarantineOrphan();
    $payment = DB::table('afina_payments')->first();
    // The operator finds the payment: the provider's remote id was recorded under another object.
    DB::table('afina_payments')->where('id', $payment->id)->update(['remote_payment_id' => 'pi_later']);
    Carbon::setTestNow('2026-12-06 10:05:00');

    $after = afinaQuarantine()->replay($orphan, 'manager:7');
    $receipt = afinaReceipt($orphan);

    expect($after)->toBe(['status' => 'done', 'code' => null])
        ->and($receipt)->toMatchObject(['status' => 'done', 'replays' => 1, 'replayed_by' => 'manager:7', 'attempts' => 1])
        ->and(Carbon::parse($receipt->replayed_at)->format('H:i'))->toBe('10:05')
        ->and(DB::table('afina_transactions')->count())->toBe(1)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentCaptured')->count())->toBe(1)
        ->and(fn () => afinaQuarantine()->replay($orphan, 'manager:7'))->toThrow(FinanceException::class, 'is done, not quarantined')
        ->and(afinaReceipt($orphan))->toEqual($receipt)
        ->and(DB::table('afina_transactions')->count())->toBe(1);
});

it('quarantines a replay that still cannot be applied again, counting the replays and telling listeners', function () {
    $orphan = afinaQuarantineOrphan();
    Carbon::setTestNow('2026-12-06 10:05:00');

    $first = afinaQuarantine()->replay($orphan, '');
    $second = afinaQuarantine()->replay($orphan, 'manager:7');

    expect([$first, $second])->toBe([['status' => 'quarantined', 'code' => 'unknown_payment'], ['status' => 'quarantined', 'code' => 'unknown_payment']])
        ->and(afinaReceipt($orphan))->toMatchObject(['replays' => 2, 'replayed_by' => 'manager:7'])
        ->and(Carbon::parse(afinaReceipt($orphan)->quarantined_at)->format('H:i'))->toBe('10:05')
        ->and(count($this->seen))->toBe(3)
        ->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('never replays a notification for another environment or account, and refuses unknown receipts', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_live', 'payment.captured', $payment, livemode: true));
    $id = (int) DB::table('afina_finance_webhook_receipts')->value('id');

    expect(fn () => afinaQuarantine()->replay($id, 'manager:7'))->toThrow(FinanceException::class, 'binding_mismatch')
        ->and(afinaReceipt($id))->toMatchObject(['status' => 'quarantined', 'replays' => 0])
        ->and(fn () => afinaQuarantine()->replay(999, 'manager:7'))->toThrow(FinanceException::class, 'No webhook receipt 999')
        ->and(fn () => afinaQuarantine()->dismiss(999, 'manager:7', 'x'))->toThrow(FinanceException::class, 'No webhook receipt 999')
        ->and(DB::table('afina_transactions')->count())->toBe(0);
});

it('keeps a notification for another binding unreplayable when the provider resends it with another body', function () {
    $payment = afinaFinancePay();
    afinaFinanceDeliver(afinaFinanceBody('evt_live', 'payment.captured', $payment, livemode: true));
    $outcome = afinaFinanceDeliver(afinaFinanceBody('evt_live', 'payment.captured', $payment, ['amount_minor' => 1], livemode: true))->outcome;
    $id = (int) DB::table('afina_finance_webhook_receipts')->value('id');

    expect($outcome)->toBe('quarantined')
        ->and(afinaReceipt($id))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'binding_mismatch'])
        ->and(fn () => afinaQuarantine()->replay($id, 'manager:7'))->toThrow(FinanceException::class, 'binding_mismatch')
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(count($this->seen))->toBe(1);
});

it('dismisses a receipt with who, when and why, keeps its payload and never processes it', function () {
    $orphan = afinaQuarantineOrphan();
    $payload = afinaReceipt($orphan)->payload;
    Carbon::setTestNow('2026-12-06 10:07:00');

    expect(fn () => afinaQuarantine()->dismiss($orphan, 'manager:7', '  '))->toThrow(FinanceException::class, 'reason');

    afinaQuarantine()->dismiss($orphan, 'manager:7', 'Refund of another shop on the same account');
    DB::table('afina_payments')->update(['remote_payment_id' => 'pi_later']);
    $processed = $this->app->make(ReceiptProcessor::class)->processDue();

    expect(afinaReceipt($orphan))->toMatchObject(['status' => 'dismissed', 'dismissed_by' => 'manager:7',
        'dismiss_reason' => 'Refund of another shop on the same account', 'payload' => $payload, 'last_error_code' => 'unknown_payment'])
        ->and(Carbon::parse(afinaReceipt($orphan)->dismissed_at)->format('H:i'))->toBe('10:07')
        ->and($processed)->toBe(0)
        ->and(DB::table('afina_transactions')->count())->toBe(0)
        ->and(fn () => afinaQuarantine()->replay($orphan, 'manager:7'))->toThrow(FinanceException::class, 'is dismissed')
        ->and(fn () => afinaQuarantine()->dismiss($orphan, 'manager:7', 'again'))->toThrow(FinanceException::class, 'is dismissed');
});

it('lists quarantined receipts by their metadata only, newest first, and dismissed ones on request', function () {
    $orphan = afinaQuarantineOrphan();
    $other = afinaQuarantineOrphan('evt_orphan_2', 'pi_other');
    afinaQuarantine()->dismiss($orphan, 'manager:7', 'not ours');

    $open = afinaQuarantine()->list()['receipts'];
    $all = afinaQuarantine()->list(withDismissed: true)['receipts'];

    expect(array_column($open, 'id'))->toBe([$other])
        ->and(array_column($all, 'id'))->toBe([$orphan, $other])
        ->and(array_keys($open[0]))->toBe(['id', 'connection_id', 'provider', 'environment', 'event_type', 'provider_event_id', 'status', 'code', 'attempts',
            'replays', 'received_at', 'quarantined_at', 'dismissed_at', 'dismissed_by', 'dismiss_reason', 'zone', 'zone_from'])
        ->and($open[0])->toMatchArray(['provider' => MockPaymentProvider::ID, 'environment' => 'test', 'event_type' => 'payment.captured',
            'provider_event_id' => 'evt_orphan_2', 'code' => 'unknown_payment', 'quarantined_at' => '2026-12-06T10:00:00.000Z'])
        ->and($all[0])->toMatchArray(['status' => 'dismissed', 'dismissed_by' => 'manager:7', 'dismiss_reason' => 'not ours'])
        ->and(json_encode($all))->not->toContain('pi_other')
        ->and(json_encode($all))->not->toContain((string) DB::table('afina_payments')->value('uuid'));
});

it('reaches every one of 600 quarantined receipts page by page, from the service and from the console', function () {
    $connection = afinaFinanceConnectionFor('test');
    $rows = [];

    for ($i = 1; $i <= 600; $i++) {
        $rows[] = ['connection_id' => $connection->id(), 'provider' => MockPaymentProvider::ID, 'account_key' => 'acct_demo', 'environment' => 'test',
            'provider_event_id' => 'evt_bulk_' . $i, 'event_type' => 'payment.captured', 'body_hash' => 'sha256:' . str_repeat('0', 64), 'payload' => 'x',
            'status' => $i % 7 === 0 ? 'done' : 'quarantined', 'last_error_code' => 'unknown_payment', 'attempts' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('afina_finance_webhook_receipts')->insert($chunk);
    }

    $expected = DB::table('afina_finance_webhook_receipts')->where('status', 'quarantined')->orderBy('id')->pluck('id')->map(static fn ($id) => (int) $id)->all();
    $seen = [];
    $after = 0;
    $pages = 0;

    do {
        $page = afinaQuarantine()->list(500, $after);
        $seen = [...$seen, ...array_column($page['receipts'], 'id')];
        $after = $page['next_after'] ?? 0;
        $pages++;
    } while ($page['next_after'] !== null);

    $processor = $this->app->make(ReceiptProcessor::class);
    $console = [];
    $cursor = '0';
    $commands = 0;

    do {
        [$code, $out] = afinaRunCommand(new ProcessReceiptsCommand(), ['--list' => true, '--after' => $cursor, '--limit' => '200'], $processor);
        preg_match_all('/^\|\s+(\d+)\s+\|/m', $out, $m);
        $console = [...$console, ...array_map('intval', $m[1])];
        $cursor = preg_match('/more: --after=(\d+)/', $out, $next) === 1 ? $next[1] : null;
        $commands++;
    } while ($code === 0 && $cursor !== null);

    [$tooMany] = afinaRunCommand(new ProcessReceiptsCommand(), ['--list' => true, '--limit' => '5000'], $processor);

    expect(count($expected))->toBe(515)
        ->and($seen)->toBe($expected)
        ->and($pages)->toBe(2)
        ->and($console)->toBe($expected)
        ->and($commands)->toBe(3)
        ->and(count(afinaQuarantine()->list(5000)['receipts']))->toBe(ReceiptQuarantine::MAX_LIMIT)
        ->and(afinaQuarantine()->list()['receipts'])->toHaveCount(100)
        ->and($tooMany)->toBe(0)
        ->and(afinaRunCommand(new ProcessReceiptsCommand(), ['--list' => true, '--after' => 'x'], $processor)[0])->toBe(1);
});

it('lists, replays and dismisses from afina:finance-receipts, and still processes due receipts without options', function () {
    $orphan = afinaQuarantineOrphan();
    $other = afinaQuarantineOrphan('evt_orphan_2', 'pi_other');
    $processor = $this->app->make(ReceiptProcessor::class);
    $run = static fn (array $options) => afinaRunCommand(new ProcessReceiptsCommand(), $options, $processor);

    [$listCode, $list] = $run(['--list' => true]);
    [$noReason, $noReasonOut] = $run(['--dismiss' => (string) $other]);
    [$badId, $badIdOut] = $run(['--replay' => 'abc']);
    [$dismissCode, $dismissOut] = $run(['--dismiss' => (string) $other, '--reason' => 'not ours', '--actor' => 'ops:anna']);
    DB::table('afina_payments')->update(['remote_payment_id' => 'pi_later']);
    [$replayCode, $replayOut] = $run(['--replay' => (string) $orphan]);
    [$emptyCode, $empty] = $run(['--list' => true]);
    [$allCode, $all] = $run(['--list' => true, '--all' => true]);
    [$runCode, $runOut] = $run([]);

    expect($listCode)->toBe(0)
        ->and($list)->toContain('evt_orphan_2')->toContain('unknown_payment')->toContain('payment.captured')->not->toContain('pi_other')
        ->and([$noReason, $noReasonOut])->toBe([1, '[afina:finance-receipts] A reason of 1 to 500 characters is required to dismiss a receipt.'])
        ->and([$badId, $badIdOut])->toBe([1, '[afina:finance-receipts] A receipt id is a positive number from --list.'])
        ->and([$dismissCode, $dismissOut])->toBe([0, "[afina:finance-receipts] receipt {$other} dismissed."])
        ->and(afinaReceipt($other)->dismissed_by)->toBe('ops:anna')
        ->and([$replayCode, $replayOut])->toBe([0, "[afina:finance-receipts] receipt {$orphan} replayed: done."])
        ->and([$emptyCode, $empty])->toBe([0, '[afina:finance-receipts] no quarantined receipts.'])
        ->and($all)->toContain('ops:anna: not ours')
        ->and([$runCode, $runOut])->toBe([0, '[afina:finance-receipts] processed 0.']);
});

it('binds the quarantine service and the refund queries through the Finance service provider', function () {
    (new FinanceServiceProvider($this->app))->register();
    $this->app->make(Elcreator\aFina\Finance\ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    expect($this->app->make(ReceiptQuarantine::class))->toBe($this->app->make(ReceiptQuarantine::class))
        ->and($this->app->make(Elcreator\aFina\Finance\Refunds\RefundQueries::class))->toBeInstanceOf(Elcreator\aFina\Finance\Refunds\RefundQueries::class);
});

it('adds the quarantine trail and the subscription sequence to a 0.1.8 install, idempotently, keeping its rows', function () {
    $migration = afinaPath('database/migrations/2026_12_19_000001_add_afina_finance_receipt_quarantine.php');
    $schema = DB::getSchemaBuilder();
    $schema->table('afina_finance_webhook_receipts', static function (Illuminate\Database\Schema\Blueprint $table) {
        $table->dropIndex('afina_finance_webhook_receipts_status');
        $table->dropColumn(['quarantined_at', 'replays', 'replayed_at', 'replayed_by', 'dismissed_at', 'dismissed_by', 'dismiss_reason']);
    });
    $schema->table('afina_subscriptions', static fn (Illuminate\Database\Schema\Blueprint $table) => $table->dropColumn('sequence'));
    // A receipt quarantined by 0.1.8.
    $orphan = (int) DB::table('afina_finance_webhook_receipts')->insertGetId(['connection_id' => afinaFinanceConnectionFor('test')->id(),
        'provider' => MockPaymentProvider::ID, 'account_key' => 'acct_demo', 'environment' => 'test', 'provider_event_id' => 'evt_018',
        'event_type' => 'payment.captured', 'body_hash' => 'sha256:' . str_repeat('0', 64), 'payload' => 'kept', 'status' => 'quarantined',
        'last_error_code' => 'unknown_payment', 'attempts' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

    (require $migration)->up();
    (require $migration)->up();

    expect($schema->hasColumns('afina_finance_webhook_receipts', ['quarantined_at', 'replays', 'replayed_at', 'replayed_by', 'dismissed_at', 'dismissed_by', 'dismiss_reason']))->toBeTrue()
        ->and($schema->hasColumn('afina_subscriptions', 'sequence'))->toBeTrue()
        ->and(afinaReceipt($orphan))->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'unknown_payment', 'replays' => 0, 'quarantined_at' => null])
        ->and(afinaQuarantine()->list()['receipts'][0]['quarantined_at'])->toBe('2026-12-06T10:00:00.000Z');
});
