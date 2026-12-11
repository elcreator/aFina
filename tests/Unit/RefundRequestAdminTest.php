<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Payments\RefundRequestDecisions;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/** A waiting withdrawal request of 40.00 EUR on a captured 125.00 EUR mock payment. */
function afinaAdminRequest(string $key = 'withdrawal/1', int $amount = 4000): string
{
    $payment = DB::table('afina_payments')->where('status', 'captured')->value('uuid');

    if ($payment === null) {
        $payment = afinaFinancePay('test', 12500);
        afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $payment, 'payment.captured', $payment));
    }

    return \Illuminate\Container\Container::getInstance()->make(RefundRequests::class)
        ->create($payment, $amount, 'withdrawal', 'customer', 'afina-subscriptions', $key, 'within 14 days', ['waiver_acknowledged' => false])->id;
}

beforeEach(function () {
    $this->app = afinaManagerViews(afinaFinanceBoot());
    $this->app->instance(LoggerInterface::class, new AfinaMcpLog());
    $this->app->singleton(PaymentRefunder::class);
    $this->app->singleton(RefundRequests::class);
    $this->app->bind(RefundRequestDecisions::class, RefundRequests::class);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lists refund requests for afina_view, waiting ones first, and marks old ones', function () {
    $old = afinaAdminRequest('a');
    afinaAdvance(8 * 86400);
    $fresh = afinaAdminRequest('b', 1000);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);
    afinaMcpCall(Tools\RefundRequestRejectTool::class, ['request' => $fresh, 'reason' => 'no', 'confirm' => true]);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $third = afinaAdminRequest('c', 500);

    $list = afinaMcpCall(Tools\RefundRequestsTool::class)['data'];

    expect($list['total'])->toBe(3)
        ->and($list['waiting'])->toBe(['count' => 2, 'old' => 1])
        ->and(array_column($list['refund_requests'], 'id'))->toBe([$old, $third, $fresh])
        ->and($list['refund_requests'][0])->toMatchArray(['status' => 'requested', 'amount_minor' => 4000, 'currency' => 'EUR', 'reason_code' => 'withdrawal',
            'requested_by' => 'customer', 'source' => 'afina-subscriptions', 'note' => 'within 14 days', 'evidence' => ['waiver_acknowledged' => false],
            'age_seconds' => 8 * 86400, 'old' => true, 'order' => ['source' => 'scommerce', 'type' => 'order', 'id' => '813']])
        ->and($list['refund_requests'][1]['old'])->toBeFalse()
        ->and($list['refund_requests'][2])->toMatchArray(['status' => 'rejected', 'age_seconds' => null, 'decision_reason' => 'no', 'decided_by' => 'mcp:5'])
        ->and(afinaMcpCall(Tools\RefundRequestsTool::class, ['status' => 'rejected'])['data']['total'])->toBe(1)
        ->and(afinaMcpCall(Tools\RefundRequestsTool::class, ['status' => 'nope'])['data']['error'])->toBe('invalid');
});

it('lets only afina_refund approve over MCP, with confirm, behind the destructive gate, and audits the decision', function () {
    $id = afinaAdminRequest();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    expect(afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => $id, 'confirm' => true])['data']['error'])->toBe('forbidden')
        ->and(Tools\RefundRequestApproveTool::permission())->toBe(Permissions::REFUND)
        ->and(new Tools\RefundRequestApproveTool())->toBeInstanceOf(\EvolutionCMS\eMCP\Contracts\DestructiveSite::class)
        ->and(new Tools\RefundRequestRejectTool())->toBeInstanceOf(\EvolutionCMS\eMCP\Contracts\DestructiveSite::class);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);

    expect(afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => $id])['data']['error'])->toBe('invalid')
        ->and(afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => $id, 'amount_minor' => 4001, 'confirm' => true])['data']['errors'])->toHaveKey('amount_minor')
        ->and(afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => 'nope', 'confirm' => true])['data']['errors'])->toHaveKey('request');

    $approved = afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => $id, 'amount_minor' => 3000, 'reason' => 'partly used', 'confirm' => true]);
    $again = afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => $id, 'confirm' => true]);
    $log = array_values(array_filter(afinaMcpLog()->records, static fn ($r) => $r['message'] === 'aFina refund request decision'));

    expect($approved['data']['refund_request'])->toMatchArray(['id' => $id, 'status' => 'refunded', 'approved_minor' => 3000, 'decided_by' => 'mcp:5'])
        ->and($again['data']['refund_request']['refund_id'])->toBe($approved['data']['refund_request']['refund_id'])
        ->and(afinaFinanceMock()->refunds)->toHaveCount(1)
        ->and(end($log)['context'])->toMatchArray(['request' => $id, 'decision' => 'approve', 'actor_id' => 'mcp:5', 'outcome' => 'refunded'])
        ->and($log[count($log) - 2]['context'])->toMatchArray(['amount_minor' => 3000, 'reason' => 'partly used', 'outcome' => 'refunded']);
});

it('shows a refusal of the refunder and keeps the request waiting; a rejection needs a reason', function () {
    $id = afinaAdminRequest();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);
    afinaFinanceMock()->nextRefund = \Elcreator\aFina\Finance\Data\OutcomeStatus::CONFIRMED;
    DB::table('afina_connections')->update(['status' => 'disabled']);
    $refused = afinaMcpCall(Tools\RefundRequestApproveTool::class, ['request' => $id, 'confirm' => true])['data'];

    expect($refused)->toMatchArray(['error' => 'refused', 'refusal' => 'connection_unavailable'])
        ->and(DB::table('afina_refund_requests')->value('status'))->toBe('requested')
        ->and(afinaMcpCall(Tools\RefundRequestRejectTool::class, ['request' => $id, 'confirm' => true])['data']['errors'])->toHaveKey('reason');
});

it('shows waiting requests in the Payments tab and decides them with afina_refund only', function () {
    $id = afinaAdminRequest();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $page = afinaManagerGet(['tab' => 'payments'])->getContent();

    expect($page)->toContain('Refund requests')->toContain('Withdrawal')->toContain('within 14 days')->toContain('waiting')
        ->not->toContain('Approve and refund')
        ->and(afinaManagerPost('refundRequestApprove', ['request' => $id, 'confirm' => '1'])->getStatusCode())->toBe(403);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('Approve and refund')->toContain('payments/refund-requests/reject');

    $done = afinaManagerPost('refundRequestApprove', ['request' => $id, 'amount_minor' => '2500', 'confirm' => '1']);

    expect($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('notice=refund_request_refunded')
        ->and(DB::table('afina_refund_requests')->first())->toMatchObject(['status' => 'refunded', 'approved_minor' => 2500, 'decided_by' => 'manager:5'])
        ->and(afinaManagerGet(['tab' => 'payments', 'notice' => 'refund_request_refunded'])->getContent())->toContain('the provider refunded the money');

    $other = afinaAdminRequest('withdrawal/2', 1000);
    $rejected = afinaManagerPost('refundRequestReject', ['request' => $other, 'reason' => 'outside the period', 'confirm' => '1']);

    expect($rejected->headers->get('Location'))->toContain('notice=refund_request_rejected')
        ->and(afinaManagerGet(['tab' => 'payments', 'request_status' => 'rejected'])->getContent())->toContain('outside the period');
});

it('lets a manager finish an approval that died before its refund was reserved, under the same key, once', function () {
    $id = afinaAdminRequest();
    $mock = afinaFinanceMock();
    // The approving call stored its decision and died before PaymentRefunder reserved anything.
    DB::table('afina_refund_requests')->where('uuid', $id)->update(['status' => 'approved', 'approved_minor' => 3000, 'decided_by' => 'manager:9',
        'decided_at' => Carbon::now()]);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);

    expect(afinaManagerGet(['tab' => 'payments'])->getContent())->toContain('Send the approved refund');

    $done = afinaManagerPost('refundRequestApprove', ['request' => $id, 'confirm' => '1']);

    expect($done->headers->get('Location'))->toContain('notice=refund_request_refunded')
        ->and(afinaManagerPost('refundRequestApprove', ['request' => $id, 'confirm' => '1'])->headers->get('Location'))->toContain('notice=refund_request_refunded')
        ->and(DB::table('afina_refunds')->get(['amount_minor', 'request_key'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['amount_minor' => 3000, 'request_key' => 'afina.refund_request:' . $id]])
        ->and($mock->refunds)->toHaveCount(1)
        ->and(DB::table('afina_refund_requests')->value('decided_by'))->toBe('manager:9')
        ->and(afinaManagerGet(['tab' => 'payments'])->getContent())->not->toContain('Send the approved refund');
});

it('pages the refund requests of the Payments tab', function () {
    $ids = array_map(static fn (int $i) => afinaAdminRequest('withdrawal/' . $i, 100), range(1, \Elcreator\aFina\Admin\Operations::PAGE_LIMIT + 1));
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);
    $first = afinaManagerGet(['tab' => 'payments'])->getContent();
    $second = afinaManagerGet(['tab' => 'payments', 'request_page' => '2'])->getContent();

    expect($first)->toContain($ids[0])->not->toContain(end($ids))->toContain('request_page=2')
        ->and($second)->toContain(end($ids))->not->toContain('value="' . $ids[0] . '"');
});
