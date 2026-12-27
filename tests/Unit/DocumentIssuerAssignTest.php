<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Console\DocumentIssuerCommand;
use Elcreator\aFina\Console\DocumentIssuersCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerReviews;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\ExecutionContext;
use Elcreator\aFina\Jobs\JobHandlerInterface;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobOutcome;
use Elcreator\aFina\Jobs\JobRequest;
use Elcreator\aFina\Jobs\JobRuntime;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Illuminate\Console\Application as Artisan;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/** A package's consumer as the docs describe it: claim, else return the outcome, else issue. */
final class AfinaIssuingSubscriber implements EventSubscriberInterface
{
    public int $issued = 0;
    /** Runs after the claim, before the answer. */
    public ?Closure $meanwhile = null;

    public function __construct(private string $provider, private DocumentIssuers $issuers)
    {
    }

    public function id(): string
    {
        return $this->provider . '-orders';
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $decision = $this->issuers->claim(afinaIssuerOrder(substr($event->source_entity_id, 4)), $this->provider);
        $this->meanwhile !== null && ($this->meanwhile)();

        if (($outcome = $decision->outcome()) !== null) {
            return $outcome;
        }

        $this->issued++;

        return DeliveryOutcome::succeeded();
    }
}

/** A consumer with the answer a test gives it. */
final class AfinaAnsweringSubscriber implements EventSubscriberInterface
{
    public int $runs = 0;

    /** @param Closure(): DeliveryOutcome $answer */
    public function __construct(private string $id, private Closure $answer)
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $this->runs++;

        return ($this->answer)();
    }
}

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    [$this->issuers, $this->fakes] = afinaIssuers('fakturoid', 'zoho');
    $this->reviews = new IssuerReviews($this->issuers, $this->app->make(IssuerRegistry::class),
        (static function () {
            $translator = new Translator(new FileLoader(new Filesystem(), afinaPath('lang')), 'en');
            $translator->addNamespace('aFina', afinaPath('lang'));

            return $translator;
        })());
    $subscriptions = $this->app->make(SubscriptionRegistry::class);
    $this->consumers = [];

    foreach (['fakturoid', 'zoho'] as $provider) {
        $subscriptions->register($this->consumers[$provider] = new AfinaIssuingSubscriber($provider, $this->issuers));
    }

    // A payment has a subject of its own, not the order's.
    $this->pay = fn (string $id = '42') => $this->app->make(EventPublisher::class)->publish(IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(), 'event_type' => 'ReceiptStored', 'schema_version' => 1, 'source' => 'scommerce',
        'source_entity_type' => 'payment', 'source_entity_id' => 'pay-' . $id, 'occurred_at' => '2027-01-15T09:00:00.000Z',
        'recorded_at' => '2027-01-15T09:00:00.000Z', 'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'payload' => [],
    ]));
    $this->work = fn () => (new DeliveryWorker($subscriptions, new EventStore(), new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max), new Heartbeat(), 60, 10))->run();
    $this->issued = fn (): array => array_map(static fn (AfinaIssuingSubscriber $c) => $c->issued, $this->consumers);
    $this->statuses = fn (): array => DB::table('afina_deliveries')->orderBy('consumer_id')->pluck('status', 'consumer_id')->all();
});

afterEach(fn () => afinaSiteZone(null));

it('shows one review for an order two services wait for, and one of them issues once it is chosen there', function () {
    ($this->pay)();
    ($this->work)();

    $open = $this->reviews->open(1);
    $item = $open[0]->toArray();

    expect(($this->issued)())->toBe(['fakturoid' => 0, 'zoho' => 0])
        ->and(($this->statuses)())->toBe(['fakturoid-orders' => 'parked', 'zoho-orders' => 'parked'])
        ->and($open)->toHaveCount(1)
        ->and($this->reviews->openCount())->toBe(1)
        ->and($item)->toMatchArray(['code' => 'ISSUER_NOT_CHOSEN', 'subject' => 'order:42', 'closable_by' => 'actions_only',
            'title' => 'No invoice is issued for order 42 yet: no service is chosen'])
        ->and($item['remedy'])->toContain('Invoicing tab')
        ->and($item['details'])->toMatchArray(['environment' => 'test', 'country' => 'SK'])
        ->and(array_column($item['actions'], 'key'))->toBe(['assign.fakturoid', 'assign.zoho', 'nobody'])
        ->and($item['actions'][0]['label'])->toBe('Fakturoid issues')
        ->and(fn () => $this->reviews->dismiss($item['id'], 'manager:5', 'x'))->toThrow(ReviewException::class);

    $this->reviews->resolveWith($item['id'], 'assign.zoho', 'manager:5', '');
    // Nothing waits for a later recheck.
    ($this->work)();

    expect(($this->issued)())->toBe(['fakturoid' => 0, 'zoho' => 1])
        ->and(($this->statuses)())->toBe(['fakturoid-orders' => 'succeeded', 'zoho-orders' => 'succeeded'])
        ->and($this->reviews->open(1))->toBe([])
        ->and($this->reviews->find($item['id']))->toBeNull()
        ->and((array) DB::table('afina_document_issuer_actions')->first(['from_state', 'from_provider', 'to_provider', 'actor_id', 'reason']))
        ->toBe(['from_state' => 'unresolved', 'from_provider' => '', 'to_provider' => 'zoho', 'actor_id' => 'manager:5', 'reason' => null])
        ->and(fn () => $this->reviews->resolveWith($item['id'], 'assign.fakturoid', 'manager:5', ''))->toThrow(ReviewException::class);
});

it('runs a delivery again that waited longer than the park limit for the decision', function () {
    ($this->pay)();
    ($this->work)();
    Carbon::setTestNow(Carbon::now()->addDays(91));
    ($this->work)();
    $expired = ($this->statuses)();

    $this->issuers->assign(afinaIssuerIdentity(), 'fakturoid', 'manager:5', 'late');
    ($this->work)();

    expect($expired)->toBe(['fakturoid-orders' => 'dead', 'zoho-orders' => 'dead'])
        ->and(($this->issued)())->toBe(['fakturoid' => 1, 'zoho' => 0]);
});

it('wakes a delivery that waits for the owner when the first claim stores one', function () {
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $waits = fn () => DeliveryOutcome::park('AWAITING_INVOICE', 'No invoice yet.', [afinaIssuerIdentity()->issuerSubject()->toArray()]);
    $this->app->make(SubscriptionRegistry::class)->register($refunds = new AfinaAnsweringSubscriber('zoho-refunds',
        fn () => $this->issuers->assignment(afinaIssuerIdentity()) === null ? $waits() : DeliveryOutcome::succeeded()));
    ($this->pay)();
    DB::table('afina_deliveries')->where('consumer_id', '!=', 'zoho-refunds')->update(['next_at' => Carbon::now()->addSeconds(10)]);
    ($this->work)();
    $before = ($this->statuses)()['zoho-refunds'];

    // Before the safety recheck of a minute.
    Carbon::setTestNow(Carbon::now()->addSeconds(11));
    ($this->work)();
    ($this->work)();

    expect($before)->toBe('parked')
        ->and(($this->issued)())->toBe(['fakturoid' => 1, 'zoho' => 0])
        ->and(($this->statuses)()['zoho-refunds'])->toBe('succeeded')
        ->and($refunds->runs)->toBe(2);
});

it('does not wake the delivery whose own claim made the decision, only for a later change', function (bool $undecidedBefore, bool $parkedBefore, bool $changedToo) {
    $undecidedBefore && $this->issuers->claim(afinaIssuerOrder(), 'zoho');
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $park = fn () => DeliveryOutcome::park('AWAITING_PAYMENT', 'Not paid in full yet.', [afinaIssuerIdentity()->issuerSubject()->toArray()]);
    $claims = !$parkedBefore;
    $this->app->make(SubscriptionRegistry::class)->register($own = new AfinaAnsweringSubscriber('fakturoid-advances', function () use ($park, $changedToo, &$claims) {
        if ($claims) {
            $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');
            $changedToo && $this->app->make(Parking::class)->wake(afinaIssuerIdentity()->issuerSubject());
        }

        return $park();
    }));
    ($this->pay)();
    DB::table('afina_deliveries')->where('consumer_id', '!=', 'fakturoid-advances')->update(['next_at' => Carbon::now()->addDay()]);
    ($this->work)();

    if ($parkedBefore) {
        $claims = true;
        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        ($this->work)();
    }

    $runs = $own->runs;
    $claims = false;
    ($this->work)();

    expect($this->issuers->assignment(afinaIssuerIdentity())->provider)->toBe('fakturoid')
        ->and(($this->statuses)()['fakturoid-advances'])->toBe('parked')
        ->and($own->runs - $runs)->toBe($changedToo ? 1 : 0);
})->with(['first decision' => false, 'decided after a wait' => true], ['new park' => false, 'parked before' => true], ['own change only' => false, 'another change too' => true]);

it('lets a delivery wait for a job that met an order of nobody or of another service', function () {
    $jobs = new JobHandlerRegistry();
    $issued = 0;
    // As docs/integration/document-issuer.md describes it.
    $publish = function () {
        $now = Timestamp::format(Carbon::now());
        $this->app->make(EventPublisher::class)->publish(new IntegrationEvent(event_id: IntegrationEvent::newId(), event_type: 'ExampleFinalInvoiceDue',
            schema_version: 1, source: 'example', source_entity_type: 'final_invoice', source_entity_id: 'test:42', connection_id: null, occurred_at: $now,
            recorded_at: $now, correlation_id: IntegrationEvent::newId(), causation_id: null, payload: ['environment' => 'test', 'order_id' => '42']));
    };
    $jobs->register('example.final', new class ($this->issuers, $publish, $issued) implements JobHandlerInterface {
        public function __construct(private DocumentIssuers $issuers, private Closure $publish, private int &$issued)
        {
        }

        public function execute(JobRequest $request, JobRuntime $runtime): JobOutcome
        {
            if (!$this->issuers->claim(afinaIssuerOrder(), 'zoho')->isMine()) {
                ($this->publish)();

                return JobOutcome::succeeded(['waits_in' => 'delivery']);
            }

            $this->issued++;

            return JobOutcome::succeeded();
        }
    });
    $queue = new DatabaseTaskQueue($jobs);
    $enqueue = fn () => $queue->enqueue(new JobRequest('example.final', 1, ['order_id' => '42'], new ExecutionContext('example', 'conn-1', 'test'), 'final:42'));
    $subscriptions = new SubscriptionRegistry();
    $subscriptions->register($final = new AfinaAnsweringSubscriber('zoho-final', function () use ($enqueue) {
        $outcome = $this->issuers->claim(afinaIssuerOrder(), 'zoho')->outcome();
        $outcome === null && $enqueue();

        return $outcome ?? DeliveryOutcome::succeeded();
    }), environment: 'test');
    $this->app->instance(SubscriptionRegistry::class, $subscriptions);
    $this->app->instance(EventPublisher::class, new OutboxPublisher($subscriptions, 'EU'));
    $work = function () use ($subscriptions, $jobs) {
        (new JobWorker($jobs, new Heartbeat()))->run();
        (new DeliveryWorker($subscriptions, new EventStore(), new Backoff(), new Heartbeat(), 60, 10))->run();
        (new JobWorker($jobs, new Heartbeat()))->run();
    };
    $seen = [];
    $enqueue();

    foreach ([null, 'fakturoid', 'zoho'] as $owner) {
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $owner !== null && $this->issuers->assign(afinaIssuerIdentity(), $owner, 'manager:5', 'why');
        $work();
        $seen[] = [($this->statuses)()['zoho-final'], $issued];
    }

    expect($seen)->toBe([['parked', 0], ['succeeded', 0], ['succeeded', 1]])
        ->and($final->runs)->toBe(3)
        ->and(DB::table('afina_events')->count())->toBe(1);
});

it('decides waiting orders by new rules after the next check, once per change', function () {
    ($this->pay)();
    ($this->work)();
    $command = fn (array $options = []) => afinaRunCommand(new DocumentIssuersCommand(), $options, $this->issuers, $this->app->make(IssuerRegistry::class), afinaAddressDuty($this->issuers));
    $command();
    ($this->work)();

    [$code, $same] = $command();
    $idle = ($this->work)()->claimed;
    $command(['--wake' => true]);
    $forced = ($this->work)()->claimed;
    AfinaIssuerRules::test(['match' => ['country' => 'SK'], 'provider' => 'fakturoid']);
    [, $changed] = $command();
    ($this->work)();

    expect($code)->toBe(0)
        ->and([$idle, $forced])->toBe([0, 2])
        ->and(str_replace("\r\n", "\n", $same))->toBe("[afina:documents:issuers] live: fakturoid, zoho.\n[afina:documents:issuers] test: fakturoid, zoho.")
        ->and($changed)->toContain('test: fakturoid, zoho; waiting orders are decided again.')
        ->and(($this->issued)())->toBe(['fakturoid' => 1, 'zoho' => 0])
        ->and($this->reviews->openCount())->toBe(0);
});

it('decides waiting orders again when a service is disabled, and reports wrong rules', function () {
    ($this->pay)();
    ($this->work)();
    $command = fn () => afinaRunCommand(new DocumentIssuersCommand(), [], $this->issuers, $this->app->make(IssuerRegistry::class), afinaAddressDuty($this->issuers));
    $command();
    $this->fakes['zoho']->issues = false;
    $command();
    ($this->work)();
    AfinaIssuerRules::test(['provider' => 'nope']);
    [$code, $out] = $command();

    expect(($this->issued)())->toBe(['fakturoid' => 1, 'zoho' => 0])
        ->and($code)->toBe(1)
        ->and($out)->toContain('test: rule 1: nope is not a service that issues documents here');
});

it('lets the new owner issue after a reassignment, though its delivery had ended as not its own', function () {
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $this->issuers->claim(afinaIssuerOrder(), 'zoho');
    ($this->pay)();
    // fakturoid is down: only zoho's delivery ran.
    DB::table('afina_deliveries')->where('consumer_id', 'fakturoid-orders')->update(['next_at' => Carbon::now()->addHour()]);
    ($this->work)();
    $before = ($this->statuses)();

    $assigned = $this->issuers->assign(afinaIssuerIdentity(), 'zoho', 'manager:5', 'Fakturoid is being closed');
    ($this->work)();
    Carbon::setTestNow(Carbon::now()->addHours(2));
    ($this->work)();

    expect($before)->toBe(['fakturoid-orders' => 'queued', 'zoho-orders' => 'succeeded'])
        ->and($assigned)->toMatchObject(['provider' => 'zoho', 'rule' => 'operator', 'assignedBy' => 'manager:5'])
        ->and(($this->issued)())->toBe(['fakturoid' => 0, 'zoho' => 1])
        ->and(($this->statuses)())->toBe(['fakturoid-orders' => 'succeeded', 'zoho-orders' => 'succeeded'])
        ->and(DB::table('afina_document_issuer_actions')->value('reason'))->toBe('Fakturoid is being closed')
        ->and(DB::table('afina_delivery_actions')->where('action', 'requeue_skipped')->pluck('consumer_id')->all())->toBe(['zoho-orders']);
});

it('refuses a reassignment while the owner may be writing, has a document or has not finished creating one', function () {
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');
    $assign = fn (string $to = 'zoho') => $this->issuers->assign(afinaIssuerIdentity(), $to, 'manager:5', 'why');

    expect($assign)->toThrow(IssuerException::class, 'may be issuing for this order right now');

    Carbon::setTestNow(Carbon::now()->addSeconds(DocumentIssuers::MIN_CLAIM_SECONDS));
    $this->fakes['fakturoid']->holdings['42'] = IssuerHolding::unfinished();
    expect($assign)->toThrow(IssuerException::class, 'fakturoid has a document of this order or has not finished creating one')
        ->and(fn () => $assign('nobody'))->toThrow(IssuerException::class);

    $this->fakes['fakturoid']->holdings = [];
    expect(fn () => $assign('efaktura'))->toThrow(IssuerException::class, 'not a service that issues documents here');
    $this->fakes['zoho']->issues = false;
    expect($assign)->toThrow(IssuerException::class, 'no connection that issues documents')
        ->and(DB::table('afina_document_issuer_actions')->count())->toBe(0)
        ->and($this->issuers->assignment(afinaIssuerIdentity())->provider)->toBe('fakturoid');

    $this->fakes['zoho']->issues = true;
    $assign();
    expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid')->owner)->toBe('zoho');
});

it('refuses a decision while a delivery of the order is running, so its answer cannot get lost', function (string $zone) {
    afinaSiteZone('Europe/Bratislava');
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $refused = null;
    $this->consumers['zoho']->meanwhile = function () use (&$refused, $zone) {
        afinaSiteZone($zone);
        Carbon::setTestNow(Carbon::now()->addSeconds(30));

        try {
            DB::table('afina_document_issuers')->update(['claimed_at' => null, 'claimed_ts' => null]);
            $this->issuers->assign(afinaIssuerIdentity(), 'zoho', 'manager:5', 'why');
        } catch (IssuerException $e) {
            $refused = $e->getMessage();
        }
    };
    ($this->pay)();
    ($this->work)();

    expect($refused)->toContain('A delivery of this order is running now')
        ->and($this->issuers->assignment(afinaIssuerIdentity())->provider)->toBe('fakturoid');
})->with(['the zone of the website stays' => ['Europe/Bratislava'], 'the website moves east meanwhile' => ['Asia/Tokyo']]);

it('assigns an order no service asked about, and leaves no row behind a refused decision', function () {
    expect(fn () => $this->issuers->assign(afinaIssuerIdentity('7'), 'nope', 'manager:5', 'why'))->toThrow(IssuerException::class)
        ->and(DB::table('afina_document_issuers')->count())->toBe(0);

    $this->issuers->assign(afinaIssuerIdentity('7'), 'nobody', 'manager:5', 'invoiced by hand');
    ($this->pay)('7');
    ($this->work)();

    expect(($this->issued)())->toBe(['fakturoid' => 0, 'zoho' => 0])
        ->and(($this->statuses)())->toBe(['fakturoid-orders' => 'succeeded', 'zoho-orders' => 'succeeded']);
});

it('settles a conflict only in favour of a service that has a document', function () {
    $this->fakes['fakturoid']->holdings['42'] = IssuerHolding::document('conn-f');
    $this->fakes['zoho']->holdings['42'] = IssuerHolding::document('conn-z');
    $this->issuers->claim(afinaIssuerOrder(), 'zoho');
    $item = $this->reviews->open(1)[0];

    expect($item->code)->toBe('ISSUER_CONFLICT')
        ->and($item->title)->toBe('Order 42 has documents in several services: fakturoid, zoho')
        ->and(array_column($item->toArray()['actions'], 'label'))->toBe(['Keep Fakturoid', 'Keep Zoho'])
        ->and(fn () => $this->issuers->assign(afinaIssuerIdentity(), 'nobody', 'manager:5', 'why'))->toThrow(IssuerException::class);

    $this->reviews->resolveWith($item->id, 'assign.fakturoid', 'manager:5', 'Zoho one is a copy');

    expect($this->issuers->assignment(afinaIssuerIdentity()))->toMatchObject(['provider' => 'fakturoid', 'connectionId' => 'conn-f'])
        ->and($this->issuers->claim(afinaIssuerOrder(), 'zoho')->owner)->toBe('fakturoid');
});

it('shows and changes the owner of an order from the shell', function () {
    $sources = new OrderSources();
    $sources->register('scommerce');
    $run = fn (array $options) => afinaRunCommand(new DocumentIssuerCommand(), ['order' => '42', '--environment' => 'test'] + $options, $this->issuers, $sources);
    $none = $run([]);
    $this->issuers->claim(afinaIssuerOrder(), 'zoho');

    expect($none)->toBe([0, '[afina:documents:issuer] no service asked to issue for this order yet.'])
        ->and($run([])[1])->toContain('not decided: ISSUER_NOT_CHOSEN.')
        ->and($run(['--to' => 'zoho']))->toBe([1, '--to needs --actor and --reason.'])
        ->and($run(['--source' => 'shop'])[1])->toBe('Unknown --source; known: scommerce.')
        ->and($run(['--to' => 'nope', '--actor' => 'artur', '--reason' => 'why'])[0])->toBe(1)
        ->and($run(['--to' => 'zoho', '--actor' => 'artur', '--reason' => 'why']))
        ->toBe([0, '[afina:documents:issuer] zoho (operator), since 2027-01-15 09:30:00 by artur.']);
});

it('has a remedy text for every code an order can wait with', function () {
    $lang = require afinaPath('lang/en/global.php');

    foreach ((new ReflectionClass(Elcreator\aFina\Documents\Issuers\IssuerDecision::class))->getConstants() as $value) {
        if (str_starts_with($value, 'ISSUER_')) {
            expect($lang)->toHaveKey('remedy_' . strtolower($value));
        }
    }
});

it('is wired by the service provider: shipped rules are empty, the reviews are listed and the check runs every minute', function () {
    $this->app = afinaBoot();
    afinaSchedule($this->app);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    Artisan::forgetBootstrappers();
    $registry = $this->app->make(IssuerRegistry::class);
    $registry->register(new AfinaFakeIssuer('fakturoid'));
    $registry->register(new AfinaFakeIssuer('zoho'));
    $issuers = $this->app->make(DocumentIssuers::class);

    $undecided = $issuers->claim(afinaIssuerOrder(), 'zoho');
    $this->app['config']->set('cms.settings.aFina.document_issuers.rules.test', [['provider' => 'zoho']]);

    expect($undecided->code)->toBe('ISSUER_NOT_CHOSEN')
        ->and($this->app->make(ReviewSources::class)->get(IssuerReviews::KEY)->openCount())->toBe(1)
        ->and($issuers->claim(afinaIssuerOrder(), 'zoho')->isMine())->toBeTrue()
        ->and(afinaScheduled($this->app, 'afina:documents:issuers'))->toHaveCount(1)
        ->and(afinaScheduled($this->app, 'afina:documents:issuers')[0]->expression)->toBe('* * * * *');

    // A published config from before the update has no such setting.
    $this->app['config']->set('cms.settings.aFina.document_issuers', null);
    expect($issuers->ruleErrors('test'))->toBe([]);
});
