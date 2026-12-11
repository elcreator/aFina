<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    $this->app = afinaManagerViews(afinaFinanceBoot());
    $this->app->instance(LoggerInterface::class, new AfinaMcpLog());
    $this->app->singleton(PaymentCancels::class);
    $this->app->bind(PaymentCancellations::class, PaymentCancels::class);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lets only afina_manage cancel over MCP, with a reason and confirm, behind the destructive gate, and audits it', function () {
    $uuid = afinaFinancePay();

    expect(afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid, 'reason' => 'other method', 'confirm' => true])['data']['error'])->toBe('forbidden')
        ->and(Tools\PaymentCancelTool::permission())->toBe(Permissions::MANAGE)
        ->and(new Tools\PaymentCancelTool())->toBeInstanceOf(\EvolutionCMS\eMCP\Contracts\DestructiveSite::class)
        ->and(afinaMcpCall(Tools\PaymentsTool::class)['data']['payments'][0])->toMatchArray(['can_cancel' => true, 'cancel' => null]);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    expect(afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid, 'confirm' => true])['data']['errors'])->toHaveKey('reason')
        ->and(afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid, 'reason' => 'other method'])['data']['errors'])->toHaveKey('confirm')
        ->and(afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => 'nope', 'reason' => 'x', 'confirm' => true])['data']['errors'])->toHaveKey('payment')
        ->and(afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => '0192a4f0-0000-7000-8000-000000000000', 'reason' => 'x', 'confirm' => true])['data']['error'])
        ->toBe('not_found')
        ->and(afinaFinanceMock()->cancels)->toBe([]);

    $done = afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid, 'reason' => 'other method', 'confirm' => true])['data'];
    $log = array_values(array_filter(afinaMcpLog()->records, static fn ($r) => $r['message'] === 'aFina payment cancel'));

    expect($done)->toBe(['payment' => $uuid, 'outcome' => 'canceled'])
        ->and(afinaFinancePayment($uuid)->status)->toBe('failed')
        ->and(end($log)['context'])->toMatchArray(['payment' => $uuid, 'actor_id' => 'mcp:5', 'reason' => 'other method', 'outcome' => 'canceled'])
        ->and(afinaMcpCall(Tools\PaymentsTool::class)['data']['payments'][0])->toMatchArray(['can_cancel' => false,
            'cancel' => ['at' => afinaMcpCall(Tools\PaymentsTool::class)['data']['payments'][0]['cancel']['at'], 'by' => 'mcp:5', 'reason' => 'other method']]);
});

it('explains a refusal while an approval capture is queued and logs it', function () {
    $uuid = afinaFinancePay();
    DB::table('afina_payments')->where('uuid', $uuid)->update(['capture_due_at' => Carbon::now()]);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    $refused = afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid, 'reason' => 'other method', 'confirm' => true])['data'];
    $log = array_values(array_filter(afinaMcpLog()->records, static fn ($r) => $r['message'] === 'aFina payment cancel'));

    expect($refused)->toMatchArray(['error' => 'refused', 'refusal' => 'capture_in_progress'])
        ->and($refused['message'])->toContain('capture is queued, in progress or was sent')
        ->and(end($log)['context']['outcome'])->toBe('refused:capture_in_progress')
        ->and(afinaFinancePayment($uuid)->status)->toBe('pending');
});

it('shows the cancel action in the Payments tab to afina_manage only and cancels from there', function () {
    $uuid = afinaFinancePay();
    $page = afinaManagerGet(['tab' => 'payments'])->getContent();

    expect($page)->not->toContain('payments/cancel')
        ->and(afinaManagerPost('paymentCancel', ['payment' => $uuid, 'reason' => 'other method', 'confirm' => '1'])->getStatusCode())->toBe(403);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('payments/cancel')->toContain('Cancel payment');

    $done = afinaManagerPost('paymentCancel', ['payment' => $uuid, 'reason' => 'other method', 'confirm' => '1']);

    expect($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('notice=payment_cancel_canceled')
        ->and(afinaManagerGet(['tab' => 'payments', 'notice' => 'payment_cancel_canceled'])->getContent())
        ->toContain('Payment canceled at the provider')->toContain('Cancel requested by manager:5')->not->toContain('payments/cancel');
});
