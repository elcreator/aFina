<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\DeliverCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\ErrorCode;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A translator with an aDolibarr message in English and German, as packages load theirs. */
function afinaRemedyTranslator(string $locale = 'en'): Translator
{
    $loader = new ArrayLoader();
    $loader->addMessages('en', 'global', ['error_minimisation_policy_missing' => 'Restore the aDolibarr minimisation policy, then redeliver.',
        'error_order_source_missing' => 'Install sCommerce or fix the order source, then redeliver.'], 'aDolibarr');
    $loader->addMessages('de', 'global', ['error_order_source_missing' => 'sCommerce installieren, dann erneut zustellen.'], 'aDolibarr');
    $translator = new Translator($loader, $locale);
    $translator->setFallback('en');

    return $translator;
}

final class AfinaRemedySubscriber implements EventSubscriberInterface
{
    public function __construct(private string $remedy, private ?DeliveryOutcome $outcome = null)
    {
    }

    public function id(): string
    {
        return 'erp';
    }

    public function eventTypes(): array
    {
        return [SubscriptionRegistry::ALL];
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        return $this->outcome ?? throw new PermanentIntegrationException('MINIMISATION_POLICY_MISSING: the view lacks the order link. [product_sku:A-1]', $this->remedy);
    }
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->subscriptions = new SubscriptionRegistry();
    $this->deliver = function (string $remedy, ?DeliveryOutcome $outcome = null): object {
        $this->subscriptions->register(new AfinaRemedySubscriber($remedy, $outcome));
        (new OutboxPublisher($this->subscriptions, 'eu'))->publish(IntegrationEvent::fromArray([
            'event_id' => IntegrationEvent::newId(), 'event_type' => 'OrderCreated', 'schema_version' => 1, 'source' => 'shop',
            'source_entity_type' => 'order', 'source_entity_id' => '1001', 'occurred_at' => '2026-12-06T10:00:00.000Z',
            'recorded_at' => '2026-12-06T10:00:00.000Z', 'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'payload' => [],
        ]));

        return new DeliveryWorker($this->subscriptions, new EventStore(), new Backoff(3, 30, 3600, static fn (int $min, int $max) => $max), new Heartbeat(), 60, 10);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('stores a translation key verbatim, apart from the error, even when redact() would mask it', function () {
    $key = 'aDolibarr::global.error_minimisation_policy_missing';

    ($this->deliver)($key)->run();
    $row = DB::table('afina_deliveries')->first();

    expect($row->remedy)->toBe($key)
        ->and($row->last_error)->toBe('PermanentIntegrationException: MINIMISATION_POLICY_MISSING: the view lacks the order link. [product_sku:A-1]')
        ->and(Remedy::store($key))->toBe($key)
        ->and(Remedy::store('Rotate the api_key=sk_live_abcdef0123456789'))->not->toContain('sk_live_abcdef0123456789')
        ->and(Remedy::store('  '))->toBeNull();
});

it('stores and shows a long error code the subscriber named, and masks what only looks like one', function (Closure $outcome, string $error, ?string $code) {
    ($this->deliver)('', $outcome())->run();
    $row = DB::table('afina_deliveries')->first();
    $shown = (new DeliveryQueries())->list(new DeliveryFilter('erp'))[0];

    expect($row->last_error)->toBe($error)
        ->and($row->error_code)->toBe($code)
        ->and([$shown->error, $shown->errorCode])->toBe([$error, $code]);
})->with([
    'a permanent failure' => [fn () => DeliveryOutcome::permanent('SAMPLE_POLICY_CANCEL_WITH_PAYMENTS: refused for ' . str_repeat('x9Y8', 10), code: 'sample.policy.cancel_with_payments'),
        'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS: refused for ********', 'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS'],
    'a parked one' => [fn () => DeliveryOutcome::park('SAMPLE_POLICY_CANCEL_WITH_PAYMENTS', 'has payments', []), 'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS: has payments', 'SAMPLE_POLICY_CANCEL_WITH_PAYMENTS'],
    'a failure that names no code' => [fn () => DeliveryOutcome::permanent('SAMPLE_POLICY_CANCEL_WITH_PAYMENTS: refused'), '********: refused', null],
    'a retry' => [fn () => DeliveryOutcome::retry('SAMPLE_POLICY_CANCEL_WITH_PAYMENTS: refused'), '********: refused', null],
]);

it('translates a package key in the reader language, falls back to English and shows anything else as it is', function () {
    $this->app->instance('translator', afinaRemedyTranslator('de'));

    expect(Remedy::text('aDolibarr::global.error_order_source_missing'))->toBe('sCommerce installieren, dann erneut zustellen.')
        ->and(Remedy::text('aDolibarr::global.error_minimisation_policy_missing'))->toBe('Restore the aDolibarr minimisation policy, then redeliver.')
        ->and(Remedy::text('aDolibarr::global.error_unknown_key'))->toBe('aDolibarr::global.error_unknown_key')
        ->and(Remedy::text('Map the account in the connection settings.'))->toBe('Map the account in the connection settings.')
        ->and(Remedy::text(null))->toBe('');
});

it('shows a key as it is when no translator is bound', function () {
    expect(Remedy::text('aDolibarr::global.error_order_source_missing'))->toBe('aDolibarr::global.error_order_source_missing');
});

it('splits the remedy off a row written before the remedy column', function () {
    expect(Remedy::fromRow('X: broken Remedy: aDolibarr::global.error_order_source_missing', null))
        ->toBe(['error' => 'X: broken', 'remedy' => 'aDolibarr::global.error_order_source_missing'])
        ->and(Remedy::fromRow('X: broken', 'Fix it.'))->toBe(['error' => 'X: broken', 'remedy' => 'Fix it.'])
        ->and(Remedy::fromRow(null, null))->toBe(['error' => '', 'remedy' => '']);
});

it('clears the remedy when the delivery is redelivered and then succeeds', function () {
    $worker = ($this->deliver)('aDolibarr::global.error_order_source_missing');
    $worker->run();
    $this->subscriptions->unsubscribe('erp');
    $this->subscriptions->register(new class implements EventSubscriberInterface {
        public function id(): string
        {
            return 'erp';
        }

        public function eventTypes(): array
        {
            return [SubscriptionRegistry::ALL];
        }

        public function handle(IntegrationEvent $event): DeliveryOutcome
        {
            return DeliveryOutcome::succeeded();
        }
    });
    DB::table('afina_deliveries')->update(['status' => 'queued', 'attempts' => 0]);

    expect(DB::table('afina_deliveries')->value('error_code'))->toBe('MINIMISATION_POLICY_MISSING');

    $worker->run();

    expect(DB::table('afina_deliveries')->value('remedy'))->toBeNull()
        ->and(DB::table('afina_deliveries')->value('error_code'))->toBeNull();
});

it('reads the error code at the head of an error, with or without the exception class', function () {
    expect(ErrorCode::of('PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 [product_sku:A-1]'))->toBe('UNMAPPED_PRODUCT')
        ->and(ErrorCode::of('ORDER_SOURCE_MISSING: no adapter Gave up after 3 attempts.'))->toBe('ORDER_SOURCE_MISSING')
        ->and(ErrorCode::of('RetryableIntegrationException: ERP is busy'))->toBeNull()
        ->and(ErrorCode::of('The lease expired during attempt 3 of 3; the subscriber may have stopped the worker.'))->toBeNull()
        ->and(ErrorCode::of(null))->toBeNull();
});

it('lists the deliveries afina:deliver buried with the remedy translated', function () {
    $this->app->instance('translator', afinaRemedyTranslator());
    $worker = ($this->deliver)('aDolibarr::global.error_minimisation_policy_missing');

    $command = new DeliverCommand();
    $output = new BufferedOutput();
    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));
    $command->handle($worker);
    $lines = preg_split('/\R/', trim($output->fetch()));

    expect($lines[0])->toBe('[afina:deliver] claimed 1, succeeded 0, retried 0, dead 1, fenced 0.')
        ->and($lines[1])->toContain('dead ')->toContain('(erp): PermanentIntegrationException: MINIMISATION_POLICY_MISSING')
        ->and($lines[2])->toBe('  Restore the aDolibarr minimisation policy, then redeliver.')
        ->and(implode("\n", $lines))->not->toContain('aDolibarr::global');
});
