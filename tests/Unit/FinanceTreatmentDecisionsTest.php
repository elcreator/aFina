<?php

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Events\PaymentTreatmentDecided;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalCaptureResult;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\TreatmentAlreadyDecided;
use Elcreator\aFina\Finance\Internal\TreatmentDecisions;
use Elcreator\aFina\Finance\Internal\TreatmentNeedsPerson;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\Finance\Payments\TreatmentReviews;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Mcp\Tools\ReviewActTool;
use Elcreator\aFina\Mcp\Tools\ReviewProposeTool;
use Elcreator\aFina\Mcp\Tools\ReviewsTool;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../mcp.php';

/** A gift card payment of 25.00 EUR; $treatment null: the source gives none. */
function afinaVoucherCapture(string $reference = 'use-1', ?string $treatment = 'unknown', string $order = '813', string $environment = 'live'): InternalCaptureResult
{
    return DB::transaction(static fn () => app(InternalPayments::class)->capture(new InternalCapture('giftcard', $reference, new Money(2500, 'EUR'), $environment, 'final',
        'scommerce', $order, treatment: $treatment === null ? null : new CaptureTreatment(
            $treatment === 'unknown' ? CaptureTreatment::REVIEW : TreatmentDecisions::role($treatment), $treatment, 'movement-' . $reference))));
}

function afinaDecideBySource(string $reference, string $treatment, string $source = 'giftcard'): Elcreator\aFina\Finance\Internal\TreatmentDecisionResult
{
    return DB::transaction(static fn () => app(InternalPayments::class)->decideTreatment($source, $reference, $treatment, 'manager:7', 'Sold as a voucher for any goods.'));
}

function afinaTreatmentReviews(?Translator $translator = null): TreatmentReviews
{
    return new TreatmentReviews(new TreatmentDecisions(app(EventPublisher::class)), $translator);
}

/** @return list<IntegrationEvent> */
function afinaTreatmentEvents(): array
{
    return array_values(array_filter(array_map(static fn ($r) => $r->event, (new EventStore())->after(0)), static fn ($e) => $e->event_type === PaymentTreatmentDecided::TYPE));
}

function afinaVoucherPayment(string $order = '813'): PaymentRecord
{
    return (new PaymentQueries())->forOrder($order, 'live')[0];
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->instance('app', $this->app);
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('gives the method, the order type and the treatment with its role for each payment of an order', function () {
    afinaFinancePay('live');
    afinaVoucherCapture('use-1', null);
    afinaVoucherCapture('use-2', 'promotional');
    afinaVoucherCapture('use-3', 'multi_purpose');
    afinaVoucherCapture('use-4');

    $rows = array_reverse((new PaymentQueries())->forOrder('813', 'live'));

    expect(array_map(static fn (PaymentRecord $p) => [$p->orderLocalType, $p->treatment?->role, $p->treatment?->voucherTreatment, $p->treatment?->movementRef, $p->treatmentDecidedAt], $rows))->toBe([
        ['order', null, null, null, null],
        ['order', null, null, null, null],
        ['order', 'discount', 'promotional', 'movement-use-2', null],
        ['order', 'payment', 'multi_purpose', 'movement-use-3', null],
        ['order', 'review', 'unknown', 'movement-use-4', null],
    ])->and(array_map(static fn (PaymentRecord $p) => $p->methodCode, array_slice($rows, 1)))->toBe(['giftcard', 'giftcard', 'giftcard', 'giftcard'])
        ->and($rows[0]->methodCode)->toBe(afinaFinancePayment($rows[0]->id)->method_code ?: null);
});

it('asks once per payment, only about an unknown treatment, and shows what it is about', function () {
    $translator = new Translator($loader = new FileLoader(new Filesystem(), afinaPath('lang')), 'en');
    $loader->addNamespace(aFinaServiceProvider::NAME, afinaPath('lang'));
    $reviews = afinaTreatmentReviews($translator);

    afinaVoucherCapture('use-1', null);
    afinaVoucherCapture('use-2', 'single_purpose');
    $asked = afinaVoucherCapture('use-3');
    afinaVoucherCapture('use-3'); // the source repeats the capture

    $items = $reviews->open(1);
    $item = $items[0]->toArray();

    expect($items)->toHaveCount(1)
        ->and($reviews->openCount())->toBe(1)
        ->and($reviews->openCount(Carbon::now()->addMinute()))->toBe(0)
        ->and($reviews->open(2))->toBe([])
        ->and($reviews->open(1, ['code' => 'OTHER']))->toBe([])
        ->and($reviews->open(1, ['code' => TreatmentReviews::CODE]))->toHaveCount(1)
        ->and($reviews->find($asked->paymentId)?->id)->toBe($asked->paymentId)
        ->and($reviews->find('nope'))->toBeNull()
        ->and($item)->toMatchArray(['id' => $asked->paymentId, 'code' => 'VOUCHER_TREATMENT_UNKNOWN', 'subject' => 'order:813', 'closable_by' => ReviewItem::CLOSABLE_ACTIONS_ONLY,
            'created_at' => '2026-12-06T10:00:00Z', 'title' => 'How is this voucher payment of 25.00 EUR treated (giftcard)?'])
        ->and($item['details'])->toMatchArray(['order' => 'scommerce:order:813', 'amount' => '25.00 EUR', 'movement' => 'movement-use-3', 'environment' => 'live'])
        ->and(array_column($item['actions'], 'key'))->toBe(TreatmentDecisions::TREATMENTS)
        ->and(array_unique(array_column($item['actions'], 'needs_confirm')))->toBe([true]);

    // Every text the review shows exists.
    foreach ([$reviews->label(), $item['remedy'], $item['consequence'], ...array_column($item['actions'], 'label'), ...array_column($item['actions'], 'confirm')] as $text) {
        $shown = str_starts_with($text, 'aFina::') ? $translator->get($text) : $text;
        expect($shown)->not->toStartWith('aFina::')->not->toStartWith('review_');
    }
});

it('records a person\'s decision once and publishes it as an event of its own', function (string $treatment, string $role) {
    $capture = afinaVoucherCapture();
    $before = (new EventStore())->after(0)[0];
    Carbon::setTestNow('2026-12-07 09:00:00');

    afinaTreatmentReviews()->resolveWith($capture->paymentId, $treatment, 'manager:42', 'Asked the accountant.');

    $events = afinaTreatmentEvents();
    $row = DB::table('afina_payment_treatments')->first();
    $record = afinaVoucherPayment();

    expect($events)->toHaveCount(1)
        ->and([$events[0]->source, $events[0]->source_entity_type, $events[0]->source_entity_id, $events[0]->connection_id, $events[0]->schema_version])
            ->toBe(['afina', 'payment_treatment', $capture->paymentId, null, 1])
        ->and([$events[0]->occurred_at, $events[0]->causation_id, $events[0]->correlation_id])->toBe(['2026-12-07T09:00:00.000Z', $capture->eventId, $before->event->correlation_id])
        ->and($events[0]->payload)->toEqual([
            'payment_id' => $capture->paymentId, 'capture_fact_id' => $capture->factId, 'environment' => 'live', 'provider' => 'giftcard', 'provider_ref' => 'use-1',
            'amount_minor' => 2500, 'currency' => 'EUR', 'method_code' => 'giftcard',
            'order' => ['commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '813'],
            'treatment' => ['role' => $role, 'voucher_treatment' => $treatment, 'movement_ref' => 'movement-use-1'],
            'decided_by' => 'person', 'decided_at' => '2026-12-07T09:00:00.000Z',
        ])
        ->and([$row->voucher_treatment, $row->decided_by, $row->actor, $row->reason, $row->event_id])->toBe([$treatment, 'person', 'manager:42', 'Asked the accountant.', $events[0]->event_id])
        ->and($record->treatment)->toEqual(new CaptureTreatment($role, $treatment, 'movement-use-1'))
        ->and($record->treatmentDecidedAt?->format('Y-m-d H:i:s'))->toBe('2026-12-07 09:00:00')
        ->and(afinaTreatmentReviews()->openCount())->toBe(0)
        // The capture is as it was: its event, its journal row and a repeat of it.
        ->and((new EventStore())->after(0)[0])->toEqual($before)
        ->and(afinaVoucherCapture()->status)->toBe(InternalPayments::DUPLICATE)
        ->and(DB::table('afina_payment_treatments')->count())->toBe(1);
})->with([
    ['multi_purpose', 'payment'], ['single_purpose', 'payment'], ['promotional', 'discount'], ['customer_credit', 'payment'],
]);

it('keeps the first decision, whoever made it', function () {
    $capture = afinaVoucherCapture();
    $first = afinaDecideBySource('use-1', 'multi_purpose');
    $again = afinaDecideBySource('use-1', 'multi_purpose');

    expect([$first->status, $first->eventId])->toBe([InternalPayments::APPLIED, afinaTreatmentEvents()[0]->event_id])
        ->and([$again->duplicate(), $again->eventId, $again->paymentId])->toBe([true, $first->eventId, $capture->paymentId])
        ->and(fn () => afinaDecideBySource('use-1', 'promotional'))->toThrow(TreatmentAlreadyDecided::class, 'multi_purpose')
        // A person who still has the review on the screen.
        ->and(fn () => afinaTreatmentReviews()->resolveWith($capture->paymentId, 'promotional', 'manager:42', ''))->toThrow(ReviewException::class, 'multi_purpose')
        ->and(fn () => afinaTreatmentReviews()->resolveWith($capture->paymentId, 'multi_purpose', 'manager:42', ''))->toThrow(ReviewException::class)
        ->and(afinaTreatmentEvents())->toHaveCount(1)
        ->and(afinaTreatmentEvents()[0]->payload['decided_by'])->toBe('source')
        ->and(DB::table('afina_payment_treatments')->value('actor'))->toBe('manager:7');
});

it('reads the capture and the question with a lock before it decides, so of two decisions at once one is heard', function () {
    afinaVoucherCapture();
    $statements = afinaLockedStatements();
    afinaDecideBySource('use-1', 'multi_purpose');
    $locked = array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'for update'));

    expect(array_filter($locked, static fn (string $sql) => str_contains($sql, 'afina_transactions')))->not->toBe([])
        ->and(array_filter($locked, static fn (string $sql) => str_contains($sql, 'afina_payment_treatments')))->not->toBe([]);
});

it('closes the review with a treatment only', function (string $how) {
    $capture = afinaVoucherCapture();

    expect(fn () => afinaTreatmentReviews()->{$how}($capture->paymentId, 'manager:42', 'Harmless.'))->toThrow(ReviewException::class)
        ->and(fn () => afinaTreatmentReviews()->resolveWith($capture->paymentId, 'unknown', 'manager:42', ''))->toThrow(ReviewException::class)
        ->and(afinaTreatmentReviews()->openCount())->toBe(1)
        ->and(afinaTreatmentEvents())->toBe([]);
})->with(['resolve', 'dismiss']);

it('refuses to decide what waits for no decision', function () {
    afinaVoucherCapture('known', 'single_purpose');
    afinaVoucherCapture('plain', null);
    $gateway = afinaFinancePay('live');
    $known = afinaDecideBySource('known', 'single_purpose');

    expect([$known->duplicate(), $known->eventId])->toBe([true, null])
        ->and(fn () => afinaDecideBySource('known', 'multi_purpose'))->toThrow(TreatmentAlreadyDecided::class)
        ->and(fn () => afinaDecideBySource('plain', 'multi_purpose'))->toThrow(FinanceException::class, 'no voucher treatment')
        ->and(fn () => afinaDecideBySource('missing', 'multi_purpose'))->toThrow(FinanceException::class, 'No internal capture')
        ->and(fn () => afinaDecideBySource('known', 'multi_purpose', 'other'))->toThrow(FinanceException::class, 'not registered')
        ->and(fn () => app(InternalPayments::class)->decideTreatment('giftcard', 'known', 'multi_purpose'))->toThrow(FinanceException::class, 'transaction')
        ->and(fn () => (new TreatmentDecisions(app(EventPublisher::class)))->decide($gateway, 'multi_purpose', TreatmentDecisions::PERSON, 'manager:42'))->toThrow(FinanceException::class)
        ->and(afinaTreatmentEvents())->toBe([]);
});

it('leaves neither the decision nor its event when the caller rolls back', function () {
    afinaVoucherCapture();

    try {
        DB::transaction(static function () {
            app(InternalPayments::class)->decideTreatment('giftcard', 'use-1', 'multi_purpose');
            throw new RuntimeException('The card could not be classified.');
        });
    } catch (RuntimeException) {
    }

    expect(afinaTreatmentEvents())->toBe([])
        ->and(afinaTreatmentReviews()->openCount())->toBe(1)
        ->and(afinaVoucherPayment()->treatment?->role)->toBe('review');
});

it('stores a long actor and reason within the columns, and none as NULL', function () {
    $one = afinaVoucherCapture('use-1');
    $two = afinaVoucherCapture('use-2');
    afinaTreatmentReviews()->resolveWith($one->paymentId, 'customer_credit', str_repeat('ž', 300), str_repeat('ž', 600));
    afinaTreatmentReviews()->resolveWith($two->paymentId, 'customer_credit', '', '');
    [$long, $none] = DB::table('afina_payment_treatments')->orderBy('id')->get()->all();

    expect([mb_strlen($long->actor), mb_strlen($long->reason)])->toBe([191, 500])
        ->and([$none->actor, $none->reason])->toBe([null, null]);
});

it('reaches a consumer whose capture is parked, wakes that capture and shows it the decision', function () {
    $consumer = new class implements EventSubscriberInterface {
        public array $log = [];

        public function id(): string
        {
            return 'tests/books';
        }

        public function eventTypes(): array
        {
            return [PaymentCaptured::TYPE, PaymentTreatmentDecided::TYPE];
        }

        public function handle(IntegrationEvent $event): DeliveryOutcome
        {
            $payment = $event->source_entity_id;
            $treatment = (new PaymentQueries())->forOrder('813', 'live')[0]->treatment;
            $this->log[] = [$event->event_type, $treatment->voucherTreatment];

            return $treatment->role !== CaptureTreatment::REVIEW ? DeliveryOutcome::succeeded() : DeliveryOutcome::park('AWAITING_VOUCHER_TREATMENT', 'Not decided yet.',
                ['source' => PaymentTreatmentDecided::SOURCE, 'entity_type' => PaymentTreatmentDecided::ENTITY, 'entity_id' => $payment]);
        }
    };
    $subscriptions = $this->app->make(SubscriptionRegistry::class);
    $subscriptions->register($consumer);
    $worker = new DeliveryWorker($subscriptions, new EventStore(), new Backoff(3, 30, 3600), new Heartbeat());
    $capture = afinaVoucherCapture();
    $worker->run();

    expect($consumer->log)->toBe([[PaymentCaptured::TYPE, 'unknown']])
        ->and(DB::table('afina_deliveries')->value('status'))->toBe('parked');

    afinaTreatmentReviews()->resolveWith($capture->paymentId, 'single_purpose', 'manager:42', '');
    $worker->run();
    $seen = array_slice($consumer->log, 1);
    sort($seen);

    expect($seen)->toBe([[PaymentCaptured::TYPE, 'single_purpose'], [PaymentTreatmentDecided::TYPE, 'single_purpose']])
        ->and(DB::table('afina_deliveries')->pluck('status')->unique()->values()->all())->toBe(['succeeded']);
});

it('sends a decision about a test payment to test consumers only', function () {
    $subscriptions = $this->app->make(SubscriptionRegistry::class);
    $subscriptions->subscribe('tests/live', [PaymentTreatmentDecided::TYPE]);
    $subscriptions->subscribe('tests/test', [PaymentTreatmentDecided::TYPE], '', 'test');
    afinaVoucherCapture('use-1', environment: 'test');
    $result = afinaDecideBySource('use-1', 'multi_purpose');

    expect(DB::table('afina_deliveries')->where('event_id', $result->eventId)->pluck('consumer_id')->all())->toBe(['tests/test']);
});

it('records captures before the migration ran, which then asks about the unknown ones, also when it runs twice', function () {
    Schema::drop('afina_payment_treatments');
    $unknown = afinaVoucherCapture('use-1');
    afinaVoucherCapture('use-2', 'promotional');
    afinaVoucherCapture('use-3', null);

    expect(afinaVoucherPayment()->treatment)->toBeNull()
        ->and((new PaymentQueries())->forOrder('813', 'live')[2]->treatment?->role)->toBe('review')
        ->and(afinaTreatmentReviews()->openCount())->toBe(0)
        ->and(afinaTreatmentReviews()->open(1))->toBe([])
        ->and(afinaTreatmentReviews()->find($unknown->paymentId))->toBeNull()
        ->and(fn () => afinaDecideBySource('use-1', 'multi_purpose'))->toThrow(FinanceException::class, 'migrations');

    $migration = require afinaPath('database/migrations/2027_01_15_000019_create_afina_finance_payment_treatments.php');
    $migration->up();
    $migration->up();

    $items = afinaTreatmentReviews()->open(1);

    expect(array_map(static fn (ReviewItem $i) => $i->id, $items))->toBe([$unknown->paymentId])
        ->and($items[0]->createdAt->format('Y-m-d H:i:s'))->toBe('2026-12-06 10:00:00')
        ->and(afinaDecideBySource('use-1', 'multi_purpose')->status)->toBe(InternalPayments::APPLIED);

    $migration->up();
    expect(afinaTreatmentReviews()->openCount())->toBe(0);
});

it('takes the decision in the Reviews tab and refuses to close the review without one', function () {
    $this->app->singleton(ReviewSources::class);
    (new FinanceServiceProvider($this->app))->register();
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard'); // the provider made a new registry
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $operations = new Operations($this->app, new Access(AFINA_MCP_MANAGER));
    $capture = afinaVoucherCapture();
    $args = ['source' => TreatmentReviews::KEY, 'id' => $capture->paymentId, 'reason' => 'Asked the accountant.', 'confirm' => 'true'];
    $listed = static fn () => array_values(array_filter($operations->reviews([])['sources'], static fn (array $s) => $s['source'] === TreatmentReviews::KEY))[0]['items'];

    expect(array_column($listed()[0]['actions'], 'key'))->toBe(TreatmentDecisions::TREATMENTS)
        ->and(fn () => $operations->reviewDismiss($args))->toThrow(AdminFailure::class)
        ->and(fn () => $operations->reviewResolve($args))->toThrow(AdminFailure::class)
        ->and(fn () => $operations->reviewAct(['action' => 'multi_purpose', 'confirm' => ''] + $args))->toThrow(AdminFailure::class)
        ->and(afinaTreatmentEvents())->toBe([]);

    $operations->reviewAct(['action' => 'multi_purpose'] + $args);
    $row = DB::table('afina_payment_treatments')->first();

    expect($listed())->toBe([])
        ->and([$row->voucher_treatment, $row->reason])->toBe(['multi_purpose', 'Asked the accountant.'])
        ->and($row->actor)->toEndWith(':' . AFINA_MCP_MANAGER)
        ->and(afinaTreatmentEvents())->toHaveCount(1)
        ->and(fn () => $operations->reviewAct(['action' => 'promotional'] + $args))->toThrow(AdminFailure::class);
});

it('takes no decision of an agent on any way into the kernel', function () {
    $capture = afinaVoucherCapture();
    $decisions = new TreatmentDecisions(app(EventPublisher::class));

    foreach (['mcp:7', ' MCP:7'] as $agent) {
        expect(fn () => $decisions->decide($capture->paymentId, 'promotional', TreatmentDecisions::PERSON, $agent, 'Sure.'))->toThrow(TreatmentNeedsPerson::class)
            ->and(fn () => $decisions->handOver($capture->paymentId, 'promotional', $agent, 'azoho treatment:1'))->toThrow(TreatmentNeedsPerson::class)
            ->and(fn () => DB::transaction(static fn () => app(InternalPayments::class)->decideTreatment('giftcard', 'use-1', 'promotional', $agent)))->toThrow(TreatmentNeedsPerson::class)
            ->and(fn () => afinaTreatmentReviews()->resolveWith($capture->paymentId, 'promotional', $agent, 'Sure.'))->toThrow(ReviewException::class, 'Only a person');
    }

    expect(afinaTreatmentEvents())->toBe([])
        ->and(afinaTreatmentReviews()->openCount())->toBe(1)
        ->and(DB::table('afina_payment_treatments')->value('voucher_treatment'))->toBeNull();
});

it('keeps a proposal beside the question: no event, no treatment, the review stays open', function () {
    $capture = afinaVoucherCapture();
    $events = (new EventStore())->after(0);
    $payment = (array) DB::table('afina_payments')->where('uuid', $capture->paymentId)->first();
    $journal = DB::table('afina_transactions')->get()->all();

    afinaTreatmentReviews()->propose($capture->paymentId, 'promotional', 'mcp:7', 'Given away in the spring campaign.');
    Carbon::setTestNow('2026-12-07 09:00:00');
    afinaTreatmentReviews()->propose($capture->paymentId, 'multi_purpose', 'mcp:8', 'Order 700 sold it for 25.00 EUR.');

    $item = afinaTreatmentReviews()->find($capture->paymentId)->toArray();

    expect($item['details'])->toMatchArray(['proposed' => 'multi_purpose', 'proposed_by' => 'mcp:8', 'proposed_at' => '2026-12-07T09:00:00Z', 'proposal_reason' => 'Order 700 sold it for 25.00 EUR.'])
        ->and($item['pending'])->not->toBe('')
        ->and($item['created_at'])->toBe('2026-12-06T10:00:00Z')
        ->and(array_column($item['actions'], 'people_only'))->toBe([true, true, true, true])
        ->and((new EventStore())->after(0))->toEqual($events)
        ->and((array) DB::table('afina_payments')->where('uuid', $capture->paymentId)->first())->toBe($payment)
        ->and(DB::table('afina_transactions')->get()->all())->toEqual($journal)
        ->and(afinaVoucherPayment()->treatment?->role)->toBe('review')
        ->and(afinaVoucherPayment()->treatmentDecidedAt)->toBeNull()
        ->and(afinaTreatmentReviews()->openCount())->toBe(1);

    // The person decides otherwise, and that stands against any later proposal.
    afinaTreatmentReviews()->resolveWith($capture->paymentId, 'single_purpose', 'manager:42', 'Only for one service.');

    expect(afinaVoucherPayment()->treatment?->voucherTreatment)->toBe('single_purpose')
        ->and(fn () => afinaTreatmentReviews()->propose($capture->paymentId, 'multi_purpose', 'mcp:8', 'Again.'))->toThrow(ReviewException::class, 'single_purpose already')
        ->and(fn () => afinaTreatmentReviews()->propose($capture->paymentId, 'single_purpose', 'mcp:8', 'Again.'))->toThrow(ReviewException::class)
        ->and(DB::table('afina_payment_treatments')->value('proposed_reason'))->toBe('Order 700 sold it for 25.00 EUR.')
        ->and(afinaTreatmentEvents())->toHaveCount(1);
});

it('refuses a proposal that cannot be shown or is about nothing open', function () {
    $capture = afinaVoucherCapture();
    $known = afinaVoucherCapture('use-2', 'promotional');
    $decisions = new TreatmentDecisions(app(EventPublisher::class));

    expect(fn () => $decisions->propose($capture->paymentId, 'unknown', 'mcp:7', 'Why'))->toThrow(FinanceException::class)
        ->and(fn () => $decisions->propose($capture->paymentId, 'promotional', 'mcp:7', ' '))->toThrow(FinanceException::class, 'reason')
        ->and(fn () => $decisions->propose($capture->paymentId, 'promotional', 'mcp:7', str_repeat('ž', 301)))->toThrow(FinanceException::class, 'reason')
        ->and(fn () => $decisions->propose($known->paymentId, 'multi_purpose', 'mcp:7', 'Why'))->toThrow(TreatmentAlreadyDecided::class)
        ->and(fn () => $decisions->propose('missing', 'multi_purpose', 'mcp:7', 'Why'))->toThrow(FinanceException::class);

    $decisions->propose($capture->paymentId, 'customer_credit', str_repeat('ž', 300), str_repeat('ž ', 149) . "\0žž");
    $row = DB::table('afina_payment_treatments')->first();

    expect([mb_strlen($row->proposed_by), mb_strlen($row->proposed_reason)])->toBe([191, 300])
        ->and(afinaTreatmentReviews()->find($capture->paymentId)->toArray()['details']['proposal_reason'])->toBe($row->proposed_reason);
});

it('takes a decision made earlier in a connector over once, with who made it and where', function () {
    $capture = afinaVoucherCapture();
    $decisions = new TreatmentDecisions(app(EventPublisher::class));
    $from = 'azoho azoho.voucher_treatment:813';

    $first = $decisions->handOver($capture->paymentId, 'multi_purpose', 'manager:5', $from, 'Accountant, by mail.');
    $row = DB::table('afina_payment_treatments')->first();
    $again = $decisions->handOver($capture->paymentId, 'multi_purpose', 'manager:9', 'adolibarr voucher_treatment:813');

    expect($first->status)->toBe(InternalPayments::APPLIED)
        ->and([$row->voucher_treatment, $row->decided_by, $row->actor, $row->reason, $row->handed_over_from])->toBe(['multi_purpose', 'person', 'manager:5', 'Accountant, by mail.', $from])
        ->and([$again->duplicate(), $again->eventId])->toBe([true, $first->eventId])
        ->and(fn () => $decisions->handOver($capture->paymentId, 'promotional', 'manager:9', 'adolibarr voucher_treatment:813'))->toThrow(TreatmentAlreadyDecided::class, 'multi_purpose')
        ->and(DB::table('afina_payment_treatments')->first())->toEqual($row)
        ->and(afinaTreatmentEvents())->toHaveCount(1)
        // The payload is that of any decision of a person.
        ->and(array_keys(afinaTreatmentEvents()[0]->payload))->toEqualCanonicalizing(['payment_id', 'capture_fact_id', 'environment', 'provider', 'provider_ref', 'amount_minor', 'currency',
            'method_code', 'order', 'treatment', 'decided_by', 'decided_at'])
        ->and(afinaTreatmentEvents()[0]->payload['decided_by'])->toBe('person')
        ->and(afinaTreatmentReviews()->openCount())->toBe(0);
});

it('hands nothing over against a decision in force, nor without a known person and an origin', function () {
    $capture = afinaVoucherCapture();
    $open = afinaVoucherCapture('use-2');
    $decisions = new TreatmentDecisions(app(EventPublisher::class));
    afinaTreatmentReviews()->resolveWith($capture->paymentId, 'promotional', 'manager:42', 'Campaign.');
    $rows = DB::table('afina_payment_treatments')->orderBy('id')->get()->all();

    expect(fn () => $decisions->handOver($capture->paymentId, 'multi_purpose', 'manager:5', 'azoho x:1'))->toThrow(TreatmentAlreadyDecided::class)
        ->and($decisions->handOver($capture->paymentId, 'promotional', 'manager:5', 'azoho x:1')->duplicate())->toBeTrue()
        ->and(fn () => $decisions->handOver($open->paymentId, 'multi_purpose', ' ', 'azoho x:2'))->toThrow(TreatmentNeedsPerson::class)
        ->and(fn () => $decisions->handOver($open->paymentId, 'multi_purpose', 'manager:5', ''))->toThrow(FinanceException::class, 'where')
        ->and(DB::table('afina_payment_treatments')->orderBy('id')->get()->all())->toEqual($rows)
        ->and(afinaTreatmentEvents())->toHaveCount(1);
});

it('works before the migration of proposals ran, which then adds the columns, also when it runs twice', function () {
    Schema::drop('afina_payment_treatments');
    (require afinaPath('database/migrations/2027_01_15_000019_create_afina_finance_payment_treatments.php'))->up();
    $one = afinaVoucherCapture('use-1');
    $two = afinaVoucherCapture('use-2');
    $decisions = new TreatmentDecisions(app(EventPublisher::class));

    expect(afinaTreatmentReviews()->find($one->paymentId)->toArray()['details'])->not->toHaveKey('proposed')
        ->and(fn () => $decisions->propose($one->paymentId, 'promotional', 'mcp:7', 'Why'))->toThrow(FinanceException::class, 'migrations')
        ->and(fn () => $decisions->handOver($one->paymentId, 'promotional', 'manager:5', 'azoho x:1'))->toThrow(FinanceException::class, 'migrations')
        ->and($decisions->decide($one->paymentId, 'promotional', TreatmentDecisions::PERSON, 'manager:5')->status)->toBe(InternalPayments::APPLIED);

    $migration = require afinaPath('database/migrations/2027_01_17_000001_add_afina_payment_treatment_proposals.php');
    $migration->up();
    $migration->up();

    expect($decisions->handOver($two->paymentId, 'promotional', 'manager:5', 'azoho x:1')->status)->toBe(InternalPayments::APPLIED)
        ->and(DB::table('afina_payment_treatments')->where('voucher_treatment', 'promotional')->count())->toBe(2);
});

it('lets an agent propose through its tool and never decide', function () {
    $this->app->singleton(ReviewSources::class);
    (new FinanceServiceProvider($this->app))->register();
    $this->app->make(ProviderRegistry::class)->registerInternalSource('giftcard');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
    $capture = afinaVoucherCapture();
    $args = ['source' => TreatmentReviews::KEY, 'id' => $capture->paymentId, 'action' => 'multi_purpose', 'reason' => 'Order 700 sold it.'];

    try {
        $acted = afinaMcpCall(ReviewActTool::class, $args + ['confirm' => true]);
    } finally {
        \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = false;
    }

    $silent = afinaMcpCall(ReviewProposeTool::class, ['reason' => ''] + $args);
    $long = afinaMcpCall(ReviewProposeTool::class, ['reason' => str_repeat('ž', 301)] + $args);
    $bad = afinaMcpCall(ReviewProposeTool::class, ['action' => 'unknown'] + $args);
    $kept = afinaMcpCall(ReviewProposeTool::class, $args);
    $listed = array_column(afinaMcpCall(ReviewsTool::class, ['source' => TreatmentReviews::KEY])['data']['sources'], null, 'source')[TreatmentReviews::KEY]['items'][0];

    expect($acted['data'])->toMatchArray(['error' => 'refused', 'status' => 403])
        ->and($acted['data']['message'])->toContain('afina.review.propose')
        ->and([$silent['ok'], $long['ok'], $bad['ok']])->toBe([false, false, false])
        ->and($kept['data'])->toBe(['source' => TreatmentReviews::KEY, 'id' => $capture->paymentId, 'status' => 'proposed', 'action' => 'multi_purpose'])
        ->and($listed['takes_proposals'])->toBeTrue()
        ->and($listed['details'])->toMatchArray(['proposed' => 'multi_purpose', 'proposed_by' => 'mcp:' . AFINA_MCP_MANAGER])
        ->and(afinaTreatmentEvents())->toBe([]);

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    expect(afinaMcpCall(ReviewProposeTool::class, $args)['data']['error'])->toBe('forbidden');
});

it('registers the review source with Finance', function () {
    $this->app->singleton(ReviewSources::class);
    (new FinanceServiceProvider($this->app))->register();

    expect($this->app->make(ReviewSources::class)->get(TreatmentReviews::KEY))->toBeInstanceOf(TreatmentReviews::class);
});
