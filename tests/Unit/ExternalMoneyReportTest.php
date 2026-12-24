<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\AdoptionResult;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMoneyReviews;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ManualEvidence;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Mcp\Tools\ExternalMoneyReportTool;
use Elcreator\aFina\Payments\ExternalMoneyReports;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * A person reports money seen in an accounting service no package reads, from the Payments tab or the MCP tool: the
 * evidence basis, aFina's own source and the named order as the only candidate, decided by the ledger's rules.
 */

function afinaReportOrder(string $id, int $total, string $environment = 'test'): OrderSnapshot
{
    return new OrderSnapshot('scommerce', $id, null, 1, $environment, null, null, [], [], 1, 1, '2026-12-01T09:00:00.000Z',
        '2026-12-01T09:00:00.000Z', 'EUR', new Money($total, 'EUR'), [], false);
}

/** The form's fields for a 50.00 EUR bank payment of order 813 on the efaktura connection. */
function afinaReportArgs(array $overrides = []): array
{
    return array_replace(['connection' => test()->connection, 'kind' => 'payment', 'remote_id' => 'pay-77', 'amount' => '50.00',
        'currency' => 'EUR', 'occurred_on' => '2026-12-04', 'evidence' => 'Bank statement 2026-12, line 14', 'order' => '813', 'confirm' => true], $overrides);
}

function afinaReportCounts(): array
{
    return array_map(static fn (string $table) => DB::table($table)->count(), ['payments' => 'afina_payments', 'events' => 'afina_events',
        'movements' => ExternalMoneyLedger::TABLE, 'ledger' => ExternalMoneyLedger::EVENTS]);
}

function afinaReportCan(array $extra = []): void
{
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, ...$extra]);
}

beforeEach(function () {
    $this->app = afinaManagerViews(afinaFinanceBoot());
    $this->app->instance('app', $this->app);
    $this->app->instance(LoggerInterface::class, $this->log = new AfinaMcpLog());
    $this->app->singleton(ReviewSources::class);
    $this->app->singleton(ExternalMoneyLedger::class);
    $this->app->make(ReviewSources::class)->add(new ExternalMoneyReviews($this->app->make(ExternalMoneyLedger::class), $this->app->make('translator')));
    $this->app->make(ProviderRegistry::class)->registerInternalSource(ManualEvidence::SOURCE);
    $this->app->bind(ExternalMoneyReports::class, ManualEvidence::class);

    $this->orders = new class () implements OrderProviderInterface {
        /** @var array<string, OrderSnapshot> */
        public array $orders = [];

        public function get(string $localId): OrderSnapshot
        {
            return $this->orders[$localId] ?? throw new NotFoundException('no order');
        }
    };
    $this->orders->orders = ['813' => afinaReportOrder('813', 5000), '814' => afinaReportOrder('814', 5000), '900' => afinaReportOrder('900', 5000, 'live')];
    $this->app->instance(OrderProviderInterface::class, $this->orders);

    // An accounting connection whose package exported order 813 as an invoice, but cannot read its payments.
    $this->connection = $this->app->make(ConnectionRepository::class)->upsert(new ConnectionChange('efaktura', 'accounting', 'test', 'acct-sk', 'active'))->id();
    $this->app->make(ExternalReferenceRepository::class)->attach(new ReferenceBinding(
        new ReferenceQuery('efaktura', 'invoice', 'order', '813', $this->connection, 'test', 'scommerce'), 'EF-2026-0813'));

    afinaReportCan([Permissions::CAPTURE]);
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('counts a reported bank payment for the bound order once, as a capture of its own source with the evidence basis', function () {
    $before = afinaReportCounts();
    $first = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs());
    $again = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs());
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();
    $payment = DB::table('afina_payments')->where('uuid', $first['data']['payment'])->first();
    $events = DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->get();

    expect($first['ok'])->toBeTrue()
        ->and($first['data']['status'])->toBe(AdoptionResult::ADOPTED)
        ->and($first['data']['basis'])->toBe(ExternalMovement::EVIDENCE)
        ->and($row->state)->toBe(ExternalMoneyLedger::ADOPTED)
        ->and($row->basis)->toBe(ExternalMovement::EVIDENCE)
        ->and($row->source)->toBe(ManualEvidence::SOURCE)
        ->and($row->evidence)->toBe('Bank statement 2026-12, line 14')
        ->and($row->occurred_at)->toStartWith('2026-12-04 00:00:00')
        ->and($payment->provider)->toBe(ManualEvidence::SOURCE)
        ->and((int) $payment->captured_minor)->toBe(5000)
        ->and($payment->order_local_id)->toBe('813')
        ->and($events->pluck('kind')->all())->toBe(['reported', 'adopted'])
        ->and($events->pluck('actor')->unique()->all())->toHaveCount(1)
        ->and($events->first()->actor)->toEndWith(':' . AFINA_MCP_MANAGER)
        // Skipped, the reason is null, never filler.
        ->and($events->pluck('reason')->unique()->all())->toBe([null])
        ->and($again['data']['status'])->toBe(AdoptionResult::UNCHANGED)
        ->and($again['data']['payment'])->toBe($first['data']['payment'])
        ->and(collect(afinaReportCounts())->map(static fn (int $n, string $table) => $n - $before[$table])->all())->toBe(['payments' => 1, 'events' => 1, 'movements' => 1, 'ledger' => 2])
        ->and(collect($this->log->records)->where('message', 'aFina external money report')->pluck('context.outcome')->all())->toBe(['adopted', 'unchanged']);
});

it('keeps the reason given with the events of the report', function () {
    afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['reason' => 'efaktura shows it paid, no package reads it']));

    expect(DB::table(ExternalMoneyLedger::EVENTS)->pluck('reason')->unique()->all())->toBe(['efaktura shows it paid, no package reads it']);
});

it('sends more than the order owes to the review as an excess, and never forces it', function () {
    $result = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['amount' => '80.00']));
    $review = collect(app(ReviewSources::class)->get(ExternalMoneyReviews::KEY)->open(1))->first();

    expect($result['data']['status'])->toBe(AdoptionResult::REVIEW)
        ->and($result['data']['code'])->toBe(ExternalMoneyLedger::EXCESS)
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and($review->subject)->toBe('external_money:' . $result['data']['movement'])
        ->and($review->actions[0]->inputs[0]->options)->toBe(['scommerce:order:813'])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe(['reported']);
});

it('sends money for an order the connection does not bind, or from a service without a connection, to the review', function () {
    $unbound = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['order' => '814']));
    $service = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['connection' => null, 'service' => '  eFaktura.sk ', 'remote_id' => 'pay-78']));

    expect($unbound['data']['code'])->toBe(ExternalMoneyLedger::UNMATCHED)
        ->and($service['data']['code'])->toBe(ExternalMoneyLedger::UNMATCHED)
        ->and($service['data']['connection'])->toBe('service:efaktura.sk')
        ->and($service['data']['environment'])->toBe('test')
        ->and(DB::table('afina_payments')->count())->toBe(0)
        // A person counts it for the named order from the review, with the capture permission there too.
        ->and(ExternalMoneyLedger::actionsOf(ExternalMoneyLedger::UNMATCHED, true))->toContain(ExternalMoneyLedger::ADOPT);
});

it('lets a person count money of a named service from its review, as one capture of its own source', function () {
    $reported = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['connection' => null, 'service' => 'efaktura.sk']));
    $row = DB::table(ExternalMoneyLedger::TABLE)->first();
    $adopted = app(ExternalMoneyLedger::class)->decide((int) $row->id, (int) $row->revision, ExternalMoneyLedger::ADOPT, 'manager:1', '',
        ['target' => 'scommerce:order:813']);
    $payment = DB::table('afina_payments')->where('uuid', $adopted->paymentId)->first();

    expect($reported['data']['code'])->toBe(ExternalMoneyLedger::UNMATCHED)
        ->and($adopted->status)->toBe(AdoptionResult::ADOPTED)
        ->and($payment->provider)->toBe(ManualEvidence::SOURCE)
        ->and((int) $payment->captured_minor)->toBe(5000)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->pluck('kind')->all())->toBe(['reported', 'adopted'])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->orderBy('seq')->pluck('reason')->all())->toBe([null, null]);
});

it('follows the ledger rules for another amount of a reported payment it adopted', function () {
    afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs());
    $changed = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['amount' => '45.00']));

    expect($changed['data']['code'])->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe(['reported', 'adopted', 'corrected']);
});

it('refuses without the capture permission, a confirmation or evidence, and writes nothing', function () {
    $before = afinaReportCounts();

    afinaReportCan();
    $forbidden = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs());

    afinaReportCan([Permissions::CAPTURE]);
    $unconfirmed = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['confirm' => null]));

    expect(ExternalMoneyReportTool::permission())->toBe(Permissions::CAPTURE)
        ->and($forbidden['data']['error'])->toBe('forbidden')
        ->and($unconfirmed['data']['errors'])->toHaveKey('confirm')
        // The confirmation names the amount and the order.
        ->and($unconfirmed['data']['message'])->toContain('50.00 EUR')->toContain('order 813')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['evidence' => ' ']))['data']['errors'])->toHaveKey('evidence')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['amount' => '50.005']))['data']['errors'])->toHaveKey('amount')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['amount' => '0']))['data']['errors'])->toHaveKey('amount')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['kind' => 'refund']))['data']['errors'])->toHaveKey('kind')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['occurred_on' => '2026-02-30']))['data']['errors'])->toHaveKey('occurred_on')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['service' => 'efaktura.sk']))['data']['errors'])->toHaveKey('connection')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['connection' => null, 'service' => str_repeat('s', 57)]))['data']['errors'])->toHaveKey('service')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['evidence' => str_repeat('e', 192)]))['data']['errors'])->toHaveKey('evidence')
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['order' => '999']))['data']['error'])->toBe('not_found')
        // A live order is no money of the test connection.
        ->and(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['order' => '900']))['data']['errors'])->toHaveKey('order')
        ->and(afinaReportCounts())->toBe($before);
});

it('refuses a repeat in another currency as a refusal, not an error', function () {
    afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs());
    $other = afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['currency' => 'CZK', 'amount' => '1250.00']));

    expect($other['data']['error'])->toBe('refused')->and($other['data']['message'])->toContain('The money was not recorded');
});

it('shows the form only with the capture permission, asks to confirm the amount and order, then reports', function () {
    afinaReportCan();
    $without = (string) afinaManagerGet(['tab' => 'payments'])->getContent();
    afinaReportCan([Permissions::CAPTURE]);
    $with = (string) afinaManagerGet(['tab' => 'payments'])->getContent();

    expect($without)->not->toContain('payments/external-money/report')
        ->and($with)->toContain('Report money recorded in an accounting service')->toContain('payments/external-money/report')
        ->not->toContain('ui_external_money')->not->toContain('aFina::');

    $fields = ['return' => 'tab=payments'] + array_map('strval', afinaReportArgs(['confirm' => null, 'reason' => '']));
    $asked = afinaManagerPost('externalMoneyReport', array_filter($fields, static fn ($v) => $v !== ''));
    $page = (string) $asked->getContent();

    expect($asked->getStatusCode())->toBe(422)
        ->and($page)->toContain('I confirm reporting 50.00 EUR for order 813.')
        ->and($page)->toContain('value="Bank statement 2026-12, line 14"')
        ->and(DB::table(ExternalMoneyLedger::TABLE)->count())->toBe(0);

    $done = afinaManagerPost('externalMoneyReport', array_filter($fields, static fn ($v) => $v !== '') + ['confirm' => '1']);

    expect($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('notice=external_money_adopted')
        ->and(DB::table(ExternalMoneyLedger::TABLE)->value('state'))->toBe(ExternalMoneyLedger::ADOPTED)
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('reason')->unique()->all())->toBe([null])
        ->and((string) afinaManagerGet(['tab' => 'payments', 'notice' => 'external_money_adopted'])->getContent())->toContain('the money counts for the order');

    afinaReportCan();
    expect(afinaManagerPost('externalMoneyReport', $fields + ['confirm' => '1'])->getStatusCode())->toBe(403);
});

it('brings the form back to correct, not to confirm, after another refusal', function () {
    $fields = ['return' => 'tab=payments'] + array_map('strval', afinaReportArgs(['confirm' => null, 'reason' => null, 'order' => '999']));
    $page = (string) afinaManagerPost('externalMoneyReport', array_filter($fields, static fn ($v) => $v !== ''))->getContent();

    expect($page)->toContain('value="999"')
        ->not->toContain('I confirm reporting')
        ->not->toMatch('/name="order"[^>]*readonly/');
});

it('registers its own internal source with Finance, next to a provider of another id', function () {
    $app = afinaFinanceBoot();
    (new FinanceServiceProvider($app))->register();

    expect($app->make(ProviderRegistry::class)->hasInternalSource(ManualEvidence::SOURCE))->toBeTrue()
        ->and($app->make(ProviderRegistry::class)->has('mock'))->toBeFalse()
        ->and($app->make(ExternalMoneyReports::class))->toBeInstanceOf(ManualEvidence::class);
});

it('finds the live bindings of an order on a connection, also typed with the source, and not detached ones', function () {
    $refs = app(ExternalReferenceRepository::class);
    $refs->attach(new ReferenceBinding(new ReferenceQuery('efaktura', 'proforma', 'scommerce.order', '813', $this->connection, 'test'), 'PF-1'));
    $refs->attach(new ReferenceBinding(new ReferenceQuery('efaktura', 'invoice', 'order', '813', 'other-conn', 'test', 'scommerce'), 'EF-9'));
    $refs->attach(new ReferenceBinding(new ReferenceQuery('efaktura', 'invoice', 'shopify.order', '813', $this->connection, 'test'), 'SH-1'));
    $refs->detach(new ReferenceQuery('efaktura', 'invoice', 'order', '813', $this->connection, 'test', 'scommerce'), 'unlinked');

    expect(array_map(static fn ($r) => $r->externalId, $refs->ofLocal($this->connection, 'test', 'scommerce', 'order', '813')))->toBe(['PF-1'])
        ->and($refs->ofLocal($this->connection, 'live', 'scommerce', 'order', '813'))->toBe([]);

    // The proforma the package left bound still binds the order.
    expect(afinaMcpCall(ExternalMoneyReportTool::class, afinaReportArgs(['remote_id' => 'pay-90']))['data']['status'])->toBe(AdoptionResult::ADOPTED);
});

it('names a service with at most 64 bytes, lowercase and with single spaces', function () {
    expect(ManualEvidence::serviceConnection(" My  Books\tSK "))->toBe('service:my books sk')
        ->and(fn () => ManualEvidence::serviceConnection(str_repeat('a', 57)))->toThrow(Elcreator\aFina\Finance\FinanceException::class)
        ->and(strlen(ManualEvidence::serviceConnection(str_repeat('a', 56))))->toBe(64);

    $movement = app(ManualEvidence::class)->movement('service:x', 'test', '', ExternalMovement::CREDIT, 'cn-1', new Money(100, 'EUR'), '2026-12-04',
        'credit note CN-1', null, new OrderIdentity('test', 'scommerce', '813'), 'EUR', 5000);

    expect($movement->candidates[0]->binding)->toBeNull()->and($movement->basis)->toBe(ExternalMovement::EVIDENCE)
        // The day a person saw is reported as a day, whatever the time zone of the website.
        ->and([$movement->occurredOn, $movement->occurredAt])->toBe(['2026-12-04', null]);
});
