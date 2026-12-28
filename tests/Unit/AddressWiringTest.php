<?php

require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../issuers.php';

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressReviews;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Console\OrderAddressRuleCommand;
use Elcreator\aFina\Documents\Issuers\AddressDuty;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Finance\FinanceServiceProvider;
use Elcreator\aFina\Finance\Payments\AddressRequiredException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Console\Application as Artisan;
use Illuminate\Support\Facades\DB;

/*
 * The container as the two service providers build it, with nothing about addresses bound by the test: the gates are
 * optional constructor arguments, so a missing binding would leave them open without an error.
 */
beforeEach(function () {
    $this->app = afinaBoot();
    $this->app->singleton(OrderProviderInterface::class, static fn () => new class implements OrderProviderInterface {
        public function source(): string
        {
            return 'scommerce';
        }

        public function get(string $localId): OrderSnapshot
        {
            return match ($localId) {
                '1' => afinaIssuerOrder('1'),
                '2' => afinaStreetless('2'),
                '3' => afinaIssuerOrder('3', null),
                default => throw new NotFoundException('gone'),
            };
        }
    });

    $this->provider = new aFinaServiceProvider($this->app);
    $this->provider->register();
    (new FinanceServiceProvider($this->app))->register();
    // The provider reads the key from the environment; the test has none.
    $this->app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $this->app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    afinaFinanceConnection('test', 'acct_demo');
    $this->app->make(IssuerRegistry::class)->register(new AfinaFakeIssuer('fakturoid'));
});

afterEach(fn () => Artisan::forgetBootstrappers());

it('refuses a payment for an order without an address in the container of the service providers', function () {
    expect(fn () => afinaFinancePay(order: '2'))->toThrow(AddressRequiredException::class)
        ->and(fn () => afinaFinancePay(order: '3'))->toThrow(AddressRequiredException::class)
        ->and(DB::table('afina_payments')->count())->toBe(0)
        ->and(afinaFinancePay(order: '1'))->toBeString()
        ->and(DB::table('afina_order_addresses')->orderBy('local_id')->pluck('missing', 'local_id')->all())->toBe(['2' => 'street,city,postcode', '3' => 'country,street,city']);
});

it('gives an order without an address to no service in the container of the service providers', function () {
    $issuers = $this->app->make(DocumentIssuers::class);

    expect($issuers->claim(afinaIssuerOrder('1'), 'fakturoid')->code)->not->toBeIn([IssuerDecision::NO_ADDRESS, IssuerDecision::NO_COUNTRY])
        ->and($issuers->claim(afinaStreetless('2'), 'fakturoid')->code)->toBe(IssuerDecision::NO_ADDRESS)
        ->and($issuers->claim(afinaIssuerOrder('3', null), 'fakturoid')->code)->toBe(IssuerDecision::NO_COUNTRY);
});

it('offers the address reviews and the command in the container of the service providers', function () {
    expect($this->app->make(ReviewSources::class)->get(AddressReviews::KEY))->toBeInstanceOf(AddressReviews::class)
        ->and($this->app->make(AddressRule::class)->enforced())->toBeTrue();

    $this->app->make(AddressRequests::class)->seen(afinaStreetless('2'));
    expect($this->app->make(ReviewSources::class)->get(AddressReviews::KEY)->open(1))->toHaveCount(1);

    [$code, $out] = afinaRunCommand(new OrderAddressRuleCommand(), [], $this->app->make(AddressRule::class), $this->app->make(AddressReviews::class));

    expect($code)->toBe(0)->and($out)->toContain('on since');
});

it('requires an address once live rules are saved in the manager', function () {
    DB::table('afina_order_address_rule')->where('id', 1)->update(['enforced_at' => null, 'enforced_by' => null, 'before' => json_encode(['rules' => false, 'connections' => []])]);
    $store = $this->app->make(IssuerRuleStore::class);

    $store->save('test', [['provider' => 'fakturoid']], 0, 'add', 'manager:5', 'why');
    expect($this->app->make(AddressDuty::class)->check())->toBeNull();

    $store->save('live', [['provider' => 'fakturoid']], 0, 'add', 'manager:5', 'why');
    expect($this->app->make(AddressDuty::class)->check())->toBe('document_issuers.rules')
        ->and($this->app->make(AddressRule::class)->enforced())->toBeTrue();
});

it('runs every setup check in the container of the service providers, and schedules them once', function () {
    afinaSchedule($this->app);
    $this->provider->boot();
    $scheduled = afinaScheduled($this->app, 'afina:setup:check');
    expect($scheduled)->toHaveCount(1)->and($scheduled[0]->command)->toEndWith('afina:setup:check --due')->and($scheduled[0]->expression)->toBe('* * * * *')
        ->and($scheduled[0]->withoutOverlapping)->toBeTrue();

    $health = $this->app->make(Elcreator\aFina\Setup\SetupHealth::class);
    $health->run('console');
    $answers = [];

    foreach ($health->rows() as $row) {
        $answers[$row->check][] = $row->status()->value;
        expect(array_column(array_map(static fn ($f) => $f->toArray(), $row->result->findings), 'code'))->not->toContain('check_failed')->not->toContain('package_failed');
    }

    // No connection here is of a package that asks for the time zone of its service.
    expect(array_values(array_diff(array_keys($this->app->make(Elcreator\aFina\Setup\SetupChecks::class)->all()), array_keys($answers))))->toBe(['time_zone'])
        ->and(array_filter($health->rows(), static fn ($row) => $row->stale !== null))->toBe([]);
});
