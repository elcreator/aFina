<?php

require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Console\ProcessReceiptsCommand;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\PrebindReceipts;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Hooks\SoftEvents;
use Illuminate\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Payment webhooks verified before the connection's account key is bound (K51f): they wait as `awaiting_binding`,
 * are processed exactly once after the binding, and time out into quarantine when the binding never comes.
 */

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->seen = new ArrayObject();
    $events = new Dispatcher($this->app);
    $this->app->instance('events', $events);
    $events->listen(SoftEvents::FINANCE_RECEIPT_QUARANTINED, fn (array $payload) => $this->seen[] = $payload['code']);

    $this->payment = afinaFinancePay();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->connection = afinaFinanceConnectionFor('test');
    // The connection as it is between the connect and the binding.
    DB::table('afina_connections')->where('id', $this->connection->id())
        ->update(['account_key' => Connection::provisionalAccountKey($this->connection->id()), 'account_key_bound_at' => null]);
    $this->deliver = fn (string $body) => $this->app->make(WebhookReceiver::class)->receive($this->connection->publicId(), $body,
        ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_test', Carbon::now()->getTimestamp())]);
    $this->bind = fn (string $key = 'acct_demo') => $this->repo->bindAccountKey($this->repo->get($this->connection->id()), $key);
    $this->receipt = fn () => DB::table(ReceiptProcessor::TABLE)->first();
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaPrebindCaptured(): array
{
    return [DB::table('afina_transactions')->count(), DB::table('afina_events')->where('event_type', 'PaymentCaptured')->count()];
}

it('keeps a webhook verified before the binding unprocessed and processes it once after the binding', function () {
    $body = afinaFinanceBody('evt_2', 'payment.captured', $this->payment);
    $first = ($this->deliver)($body);
    $waiting = ($this->receipt)();

    expect($first->status)->toBe(200)
        ->and($waiting->status)->toBe('quarantined')
        ->and($waiting->last_error_code)->toBe(PrebindReceipts::AWAITING)
        ->and($waiting->account_key)->toBe(Connection::provisionalAccountKey($this->connection->id()))
        ->and($this->seen->getArrayCopy())->toBe([]) // a wait, no alert
        ->and(afinaPrebindCaptured())->toBe([0, 0])
        ->and(($this->deliver)($body)->outcome)->toBe('duplicate');

    $processor = $this->app->make(ReceiptProcessor::class);
    expect($processor->processDue())->toBe(0); // nothing runs before the binding

    ($this->bind)();
    $released = ($this->receipt)();

    expect($released->status)->toBe('received')
        ->and($released->last_error_code)->toBeNull()
        ->and($released->account_key)->toBe('acct_demo')
        ->and($processor->processDue())->toBe(1)
        ->and($processor->processDue())->toBe(0)
        // The provider sends it again after the binding: the event id moved with the receipt.
        ->and(($this->deliver)($body)->outcome)->toBe('duplicate')
        ->and(DB::table(ReceiptProcessor::TABLE)->count())->toBe(1)
        ->and(($this->receipt)()->status)->toBe('done')
        ->and(afinaPrebindCaptured())->toBe([1, 1])
        ->and(afinaFinancePayment($this->payment)->status)->toBe('captured');
});

it('quarantines a waiting webhook for another account when it is processed after the binding', function () {
    $body = json_decode(afinaFinanceBody('evt_2', 'payment.captured', $this->payment), true);
    $body['account'] = 'acct_other';
    ($this->deliver)(json_encode($body));
    ($this->bind)();

    expect($this->app->make(ReceiptProcessor::class)->processDue())->toBe(1)
        ->and(($this->receipt)()->status)->toBe('quarantined')
        ->and(($this->receipt)()->last_error_code)->toBe('binding_mismatch')
        ->and($this->seen->getArrayCopy())->toBe(['binding_mismatch'])
        ->and(afinaPrebindCaptured())->toBe([0, 0]);
});

it('quarantines a webhook for another environment at once even before the binding', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment, livemode: true));
    ($this->bind)();

    expect(($this->receipt)()->status)->toBe('quarantined')
        ->and(($this->receipt)()->last_error_code)->toBe('binding_mismatch')
        ->and($this->seen->getArrayCopy())->toBe(['binding_mismatch']);
});

it('leaves waiting webhooks waiting when the binding is refused', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    afinaFinanceConnection('test', 'acct_taken');

    expect(fn () => ($this->bind)('acct_taken'))->toThrow(UniqueConstraintViolationException::class)
        ->and(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::AWAITING)
        ->and(($this->receipt)()->account_key)->toBe(Connection::provisionalAccountKey($this->connection->id()))
        ->and($this->app->make(ReceiptProcessor::class)->processDue())->toBe(0)
        ->and(afinaPrebindCaptured())->toBe([0, 0]);
});

it('refuses to replay a waiting webhook before the binding', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    $id = (int) ($this->receipt)()->id;

    expect(fn () => (new ReceiptQuarantine($this->app->make(ReceiptProcessor::class)))->replay($id, 'ops'))
        ->toThrow(FinanceException::class, 'waits for its connection\'s account to be bound')
        ->and(afinaPrebindCaptured())->toBe([0, 0]);
});

it('never applies a receipt while the connection is still provisional', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    // As if forced to run: the processor checks the binding itself.
    DB::table(ReceiptProcessor::TABLE)->update(['status' => 'received', 'last_error_code' => null]);

    expect($this->app->make(ReceiptProcessor::class)->processDue())->toBe(1)
        ->and(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::AWAITING)
        ->and(afinaPrebindCaptured())->toBe([0, 0]);
});

it('times a waiting webhook out after the configured days, for the operator only', function () {
    $this->app['config']->set('cms.settings.aFina.finance.awaiting_binding_days', 3);
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    $processor = $this->app->make(ReceiptProcessor::class);
    $run = fn () => afinaRunCommand(new ProcessReceiptsCommand(), [], $processor);

    Carbon::setTestNow('2026-12-09 09:59:00');
    $run();
    expect(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::AWAITING);

    Carbon::setTestNow('2026-12-09 10:00:01');
    [$code, $out] = $run();
    $quarantine = new ReceiptQuarantine($processor);
    $id = (int) ($this->receipt)()->id;

    expect($code)->toBe(0)
        ->and($out)->toContain('1 timed out')
        ->and(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::TIMEOUT)
        ->and($this->seen->getArrayCopy())->toBe([PrebindReceipts::TIMEOUT])
        ->and(PrebindReceipts::expire(3))->toBe(0)
        ->and(fn () => $quarantine->replay($id, 'ops'))->toThrow(FinanceException::class);

    // A late binding does not release it; an operator replays it once the account is bound.
    ($this->bind)();

    expect(($this->receipt)()->status)->toBe('quarantined')
        ->and($processor->processDue())->toBe(0)
        ->and($quarantine->replay($id, 'ops')['status'])->toBe('done')
        ->and(afinaPrebindCaptured())->toBe([1, 1]);
});

it('does not release a webhook past the waiting limit when the binding comes before the receipts run', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    Carbon::setTestNow('2026-12-13 10:00:01'); // 7 days by default
    ($this->bind)();

    expect(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::AWAITING)
        ->and($this->app->make(ReceiptProcessor::class)->processDue())->toBe(0)
        ->and(PrebindReceipts::expire(PrebindReceipts::DEFAULT_DAYS))->toBe(1)
        ->and($this->seen->getArrayCopy())->toBe([PrebindReceipts::TIMEOUT])
        ->and(afinaPrebindCaptured())->toBe([0, 0]);
});

it('keeps the webhooks of a deleted connection until they time out, never replayable', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    $this->repo->delete($this->connection->id(), $this->repo->get($this->connection->id())->configRevision());
    $id = (int) ($this->receipt)()->id;

    expect(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::AWAITING);

    Carbon::setTestNow('2026-12-14 10:00:00');

    expect(PrebindReceipts::expire(PrebindReceipts::DEFAULT_DAYS))->toBe(1)
        ->and(($this->receipt)()->last_error_code)->toBe(PrebindReceipts::TIMEOUT)
        ->and($this->seen->getArrayCopy())->toBe([PrebindReceipts::TIMEOUT])
        ->and(fn () => (new ReceiptQuarantine($this->app->make(ReceiptProcessor::class)))->replay($id, 'ops'))
        ->toThrow(FinanceException::class, 'waits for its connection\'s account to be bound');
});

it('announces a waiting webhook redelivered with another body and never releases it', function () {
    ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment));
    $second = ($this->deliver)(afinaFinanceBody('evt_2', 'payment.captured', $this->payment, ['occurred_at' => '2026-12-06T09:59:30.000Z']));
    ($this->bind)();

    expect($second->outcome)->toBe('quarantined')
        ->and(($this->receipt)()->last_error_code)->toBe('body_hash_mismatch')
        ->and(($this->receipt)()->status)->toBe('quarantined')
        ->and($this->seen->getArrayCopy())->toBe(['body_hash_mismatch'])
        ->and($this->app->make(ReceiptProcessor::class)->processDue())->toBe(0)
        ->and(afinaPrebindCaptured())->toBe([0, 0]);
});
