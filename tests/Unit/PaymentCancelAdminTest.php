<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Finance\Payments\PaymentCancels;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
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

/** The refusal of a payment action a person posts, or null when it went through. */
function afinaPersonRefusal(callable $call): ?AdminFailure
{
    try {
        $call();
    } catch (AdminFailure $e) {
        return $e;
    }

    return null;
}

function afinaPersonOperations(string $channel = Access::MANAGER): Operations
{
    return new Operations(Container::getInstance(), Access::current($channel));
}

it('refuses an agent over MCP whatever it may do, says who can, and changes nothing', function () {
    $uuid = afinaFinancePay();

    foreach ([[Permissions::VIEW], [Permissions::VIEW, Permissions::MANAGE, Permissions::CAPTURE]] as $permissions) {
        afinaMcpAs(AFINA_MCP_MANAGER, $permissions);
        $refused = afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid, 'reason' => 'other method', 'confirm' => true])['data'];

        expect($refused)->toMatchArray(['error' => 'refused', 'status' => 403])
            ->and($refused['message'])->toContain('afina_capture')->toContain('Payments tab');
    }

    // Also with the destructive scope switched off: the answer says who can, not which scope is missing.
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = false;

    expect(afinaMcpCall(Tools\PaymentCancelTool::class, ['payment' => $uuid])['data']['message'])->toContain('afina_capture')
        ->and(new Tools\PaymentCancelTool())->not->toBeInstanceOf(\EvolutionCMS\eMCP\Contracts\WritesSite::class)
        ->and(afinaFinanceMock()->cancels)->toBe([])
        ->and(afinaFinancePayment($uuid)->status)->toBe('pending')
        ->and(afinaMcpCall(Tools\PaymentsTool::class)['data']['payments'][0])->toMatchArray(['can_cancel' => true, 'cancel' => null]);
});

it('checks what a person sends and audits the cancel', function () {
    $uuid = afinaFinancePay();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::CAPTURE]);
    $cancel = static fn (array $a) => afinaPersonRefusal(static fn () => afinaPersonOperations()->paymentCancel($a));

    expect($cancel(['payment' => $uuid, 'confirm' => true])->payload()['errors'])->toHaveKey('reason')
        ->and($cancel(['payment' => $uuid, 'reason' => 'x'])->payload()['errors'])->toHaveKey('confirm')
        ->and($cancel(['payment' => 'nope', 'reason' => 'x', 'confirm' => true])->payload()['errors'])->toHaveKey('payment')
        ->and($cancel(['payment' => '0192a4f0-0000-7000-8000-000000000000', 'reason' => 'x', 'confirm' => true])->error)->toBe('not_found')
        ->and(afinaFinanceMock()->cancels)->toBe([])
        ->and(afinaPersonOperations()->paymentCancel(['payment' => $uuid, 'reason' => 'other method', 'confirm' => true]))->toBe(['payment' => $uuid, 'outcome' => 'canceled']);

    $log = array_values(array_filter(afinaMcpLog()->records, static fn ($r) => $r['message'] === 'aFina payment cancel'));
    $listed = afinaMcpCall(Tools\PaymentsTool::class)['data']['payments'][0];

    expect(end($log)['context'])->toMatchArray(['payment' => $uuid, 'actor_id' => 'manager:5', 'reason' => 'other method', 'outcome' => 'canceled'])
        ->and($listed)->toMatchArray(['can_cancel' => false, 'cancel' => ['at' => $listed['cancel']['at'], 'by' => 'manager:5', 'reason' => 'other method']]);
});

it('explains a refusal while an approval capture is queued and logs it', function () {
    $uuid = afinaFinancePay();
    DB::table('afina_payments')->where('uuid', $uuid)->update(['capture_due_at' => Carbon::now()]);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::CAPTURE]);

    $refused = afinaPersonRefusal(static fn () => afinaPersonOperations()->paymentCancel(['payment' => $uuid, 'reason' => 'other method', 'confirm' => true]));
    $log = array_values(array_filter(afinaMcpLog()->records, static fn ($r) => $r['message'] === 'aFina payment cancel'));

    expect($refused->payload())->toMatchArray(['error' => 'refused', 'refusal' => 'capture_in_progress'])
        ->and($refused->getMessage())->toContain('capture is queued, in progress or was sent')
        ->and(end($log)['context']['outcome'])->toBe('refused:capture_in_progress')
        ->and(afinaFinancePayment($uuid)->status)->toBe('pending');
});

it('shows the cancel action in the Payments tab to afina_capture only, not to afina_manage and cancels from there', function () {
    $uuid = afinaFinancePay();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $page = afinaManagerGet(['tab' => 'payments'])->getContent();

    expect($page)->not->toContain('payments/cancel')
        ->and(afinaManagerPost('paymentCancel', ['payment' => $uuid, 'reason' => 'other method', 'confirm' => '1'])->getStatusCode())->toBe(403);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::CAPTURE]);

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('payments/cancel')->toContain('Cancel payment');

    $done = afinaManagerPost('paymentCancel', ['payment' => $uuid, 'reason' => 'other method', 'confirm' => '1']);

    expect($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('notice=payment_cancel_canceled')
        ->and(afinaManagerGet(['tab' => 'payments', 'notice' => 'payment_cancel_canceled'])->getContent())
        ->toContain('Payment canceled at the provider')->toContain('Cancel requested by manager:5')->not->toContain('payments/cancel');
});
