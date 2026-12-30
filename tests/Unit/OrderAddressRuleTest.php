<?php

require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../connections.php';

use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressReviews;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Addresses\OrderAddressWriter;
use Elcreator\aFina\Addresses\PaymentAddresses;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\OrderAddressRuleCommand;
use Elcreator\aFina\Documents\Issuers\AddressDuty;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Support\Facades\DB;
use Psr\Log\NullLogger;

/** A shop of its own with orders a test sets; it writes addresses as a real one would. */
final class AfinaAddressShop implements OrderProviderInterface, OrderAddressWriter
{
    /** @var array<string, OrderSnapshot> */
    public array $orders = [];
    /** @var list<array{string, array<string, string>, string}> */
    public array $written = [];

    public function source(): string
    {
        return 'scommerce';
    }

    public function get(string $localId): OrderSnapshot
    {
        return $this->orders[$localId] ?? throw new NotFoundException('gone');
    }

    public function write(string $localId, array $fields, string $actor): void
    {
        $this->get($localId);
        $this->written[] = [$localId, $fields, $actor];
    }
}

function afinaAddress(?string $country = 'SK', ?string $street = 'Hlavna 1', ?string $city = 'Kosice', ?string $postcode = '04001', ?string $text = null): PostalAddress
{
    return new PostalAddress(line1: $street, city: $city, postcode: $postcode, country: $country, countryText: $text);
}

/** The rule as a site gets it that ran before the update. */
function afinaRunningShop(array $before = ['rules' => false, 'connections' => []]): AddressRule
{
    DB::table('afina_order_address_rule')->where('id', 1)->update(['enforced_at' => null, 'enforced_by' => null, 'before' => json_encode($before)]);

    return new AddressRule();
}

function afinaAddressMigration(): object
{
    static $migration;
    DB::table('afina_order_address_rule')->delete();
    ($migration ??= require afinaPath('database/migrations/2026_12_31_000002_set_afina_order_address_rule.php'))->up();

    return DB::table('afina_order_address_rule')->first();
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow(Carbon::parse('2027-01-20 10:00:00', 'UTC'));
    DB::table('afina_order_address_rule')->update(['enforced_at' => Carbon::now()]);
    $this->rule = new AddressRule();
    $this->requests = new AddressRequests($this->rule);
    $this->shop = new AfinaAddressShop();
    $this->sources = new OrderSources();
    $this->sources->register('scommerce');
    [, $this->fakes] = afinaIssuers('fakturoid');
    $registry = $this->app->make(Elcreator\aFina\Documents\Issuers\IssuerRegistry::class);
    $this->issuers = new DocumentIssuers($registry, static fn () => AfinaIssuerRules::$rules, new Elcreator\aFina\Documents\DocumentQueries(),
        new Elcreator\aFina\Delivery\DeliveryOperations(), new Elcreator\aFina\Checkpoints\CheckpointRepository(), addressRule: $this->rule, addressRequests: $this->requests);
    $this->reviews = new AddressReviews($this->rule, $this->requests, $this->issuers, fn () => $this->shop, fn () => $this->shop, $this->sources);
});

afterEach(fn () => Carbon::setTestNow());

// ---------------------------------------------------------------- countries and the check

it('knows the ISO 3166-1 countries and no other two letters', function () {
    expect(Countries::codes())->toHaveCount(249)
        ->and(array_filter(['SK', 'GB', 'ME', 'CW', 'SS'], Countries::has(...)))->toHaveCount(5)
        ->and(array_filter(['UK', 'EU', 'AN', 'SU', 'XX', 'sk', '', null], Countries::has(...)))->toBe([])
        ->and(Countries::names('en')['SK'])->toBe('Slovakia');
});

it('turns a stored country into a code only when it is exactly one country', function (?string $stored, ?string $code) {
    expect(Countries::code($stored))->toBe($code);
})->with([
    ['sk', 'SK'], [' SK ', 'SK'], ['Slovakia', 'SK'], ['slovak  republic', 'SK'], ['Czech Republic', 'CZ'], ['UK', 'GB'], ['Turkey', 'TR'],
    ['XX', null], ['Congo', null], ['Korea', null], ['Slovakia, Kosice', null], ['Slovaki', null], ['Yugoslavia', null], ['189', null], ['703', null], ['', null], [null, null],
]);

it('recognises country names in the languages of the CMS', function () {
    expect(Countries::code('Slovensko'))->toBe('SK')->and(Countries::code('Österreich'))->toBe('AT')->and(Countries::code('Україна'))->toBe('UA');
})->skip(!class_exists(Locale::class), 'needs ext-intl');

it('reads the country number of a CMS user profile', function () {
    expect(array_map(Countries::fromProfile(...), ['189', '56', '222', '49', '237', '241', 'SK', 'Slovakia']))->toBe(['SK', 'CZ', 'GB', 'CG', 'CD', 'ME', 'SK', 'SK'])
        ->and(array_map(Countries::fromProfile(...), ['151', '236', '0', '242', '703', '999', null]))->toBe(array_fill(0, 7, null));
});

it('has the same country numbers as the CMS', function () {
    $file = dirname((string) getenv('EVO_CORE_PATH_TEST')) . '/manager/includes/lang/country/en_country.inc.php';
    is_file($file) || $this->markTestSkipped('No CMS manager files here.');
    require $file;
    $wrong = [];

    foreach ($_country_lang as $id => $name) {
        $code = Countries::fromProfile((string) $id);
        // Of 49 and 74 the CMS name is not one of ours: "Congo, Republic of the" and "France, Metropolitan".
        $code === (Countries::code($name) ?? $code) || $wrong[$id] = $name;
    }

    expect($_country_lang)->toHaveCount(241)->and($wrong)->toBe([]);
});

it('names what an address lacks', function (?PostalAddress $address, array $missing) {
    expect(AddressCheck::missing($address))->toBe($missing);
})->with([
    'complete' => [fn () => afinaAddress(), []],
    'none' => [null, ['country', 'street', 'city']],
    'country by name only' => [fn () => afinaAddress(null, text: 'Slovakia'), []],
    'a text that is no country' => [fn () => afinaAddress(null, text: 'abroad'), ['country']],
    'two letters that are no country' => [fn () => afinaAddress('XX'), ['country']],
    'no postal code in Slovakia' => [fn () => afinaAddress(postcode: null), ['postcode']],
    'no postal code in the Emirates' => [fn () => afinaAddress('AE', postcode: null), []],
    'dashes' => [fn () => afinaAddress(street: '-', city: '.', postcode: ' - '), ['street', 'city', 'postcode']],
    'other scripts' => [fn () => afinaAddress('JP', '千代田', '東京', '100-0001'), []],
]);

// ---------------------------------------------------------------- when it applies

it('applies at once in a new installation', function () {
    expect(afinaAddressMigration())->toMatchObject(['enforced_by' => 'install', 'before' => null])
        ->and((new AddressRule())->enforced())->toBeTrue()
        ->and($this->reviews->openCount())->toBe(0);
});

it('only warns on a site aFina already runs on', function (Closure $used) {
    $used($this->app);
    $row = afinaAddressMigration();

    expect($row->enforced_at)->toBeNull()
        ->and((new AddressRule())->enforced())->toBeFalse()
        ->and($this->reviews->openCount())->toBe(1);
})->with([
    'with a connection' => [fn () => (new ConnectionRepository(new Crypt(Crypt::generateKey())))->upsert(new ConnectionChange('mock', 'payment', 'live', 'acct', 'active'))],
    'with a checkpoint only' => [fn () => DB::table('afina_checkpoints')->insert(array_filter(['id' => Illuminate\Support\Str::uuid(), 'created_at' => Carbon::now()]
        + array_fill_keys(array_column(array_filter(DB::getSchemaBuilder()->getColumns('afina_checkpoints'), fn ($c) => !$c['nullable'] && $c['default'] === null && !$c['auto_increment']), 'name'), 'x')))],
    'without any data, its tables made by an earlier run' => [fn ($app) => afinaMigrationBatches($app, 1, 2)],
]);

function afinaMigrationBatches(Illuminate\Container\Container $app, int $first, int $last): void
{
    $app->instance('migration.repository', new class ($first, $last) {
        public function __construct(private int $first, private int $last)
        {
        }

        public function repositoryExists(): bool
        {
            return true;
        }

        public function getMigrationBatches(): array
        {
            return ['2026_12_06_000001_create_afina_kernel_tables' => $this->first, '2026_12_31_000001_create_afina_order_addresses' => $this->last];
        }
    });
}

it('takes tables made in the same run for a new installation, and keeps what was decided', function () {
    afinaMigrationBatches($this->app, 3, 3);
    expect(afinaAddressMigration()->enforced_by)->toBe('install');

    afinaRunningShop();
    (require afinaPath('database/migrations/2026_12_31_000002_set_afina_order_address_rule.php'))->up();
    expect($this->rule->enforced())->toBeFalse();
});

it('is switched on once and never off', function () {
    $rule = afinaRunningShop();

    expect($rule->switchOn('manager:5', 'checkout checked'))->toBeTrue()
        ->and($rule->switchOn('manager:6'))->toBeFalse()
        ->and($rule->row())->toMatchObject(['enforced_by' => 'manager:5', 'reason' => 'checkout checked'])
        ->and(array_filter(get_class_methods($rule), static fn (string $m) => preg_match('/off|disable/i', $m) === 1))->toBe([]);
});

it('becomes required when the owner sets rules or connects an invoicing service, not by the update alone', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $old = $repo->upsert(new ConnectionChange('fakturoid', 'document', 'live', 'old', 'active'));
    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    $rule = afinaRunningShop(['rules' => false, 'connections' => [$old->id()]]);
    $live = [['provider' => 'fakturoid']];
    $rules = [];
    $duty = new AddressDuty($rule, $this->issuers, $repo, function () use (&$rules) { return $rules; }, new NullLogger());

    // Rules for test orders and the connection from before the update change nothing.
    $rules = ['live' => [], 'test' => $live];
    expect($duty->check())->toBeNull()->and($rule->enforced())->toBeFalse();

    $rules = ['live' => $live];
    expect($duty->check())->toBe('document_issuers.rules')->and($rule->enforced())->toBeTrue()->and($duty->check())->toBeNull();

    // Set before the update already: only warned about.
    $rule = afinaRunningShop(['rules' => true, 'connections' => [$old->id()]]);
    expect($duty->check())->toBeNull();

    $repo->upsert(new ConnectionChange('fakturoid', 'document', 'test', 'sandbox', 'active'));
    expect($duty->check())->toBeNull();

    $repo->upsert(new ConnectionChange('fakturoid', 'document', 'live', 'new', 'active'));
    expect($duty->check())->toBe('issuer:fakturoid')
        ->and($this->reviews->open(1)[0])->toMatchObject(['id' => 'rule', 'code' => 'ADDRESS_RULE_SWITCHED_ON', 'actions' => []]);

    $this->reviews->resolve('rule', 'manager:5', '');
    expect($this->reviews->openCount())->toBe(0)->and($rule->enforced())->toBeTrue();
});

// ---------------------------------------------------------------- payments

it('reads the address of the order to pay from what the source passed, else from its order source', function () {
    $payments = new PaymentAddresses($this->rule, $this->requests, fn () => $this->shop);
    $this->shop->orders['1'] = afinaIssuerOrder('1');
    $this->shop->orders['2'] = afinaIssuerOrder('2', null);
    $other = new Elcreator\aFina\Documents\Issuers\OrderIdentity('live', 'othershop', '1');

    expect($payments->missing(afinaIssuerIdentity('1')))->toBe([])
        ->and($payments->missing(afinaIssuerIdentity('2')))->toBe(['country', 'street', 'city'])
        ->and($payments->missing(afinaIssuerIdentity('3')))->toBe(['country', 'street', 'city'])
        ->and($payments->missing($other))->toBe(['country', 'street', 'city'])
        ->and($payments->missing($other, afinaAddress()))->toBe([])
        ->and(DB::table('afina_order_addresses')->orderBy('local_id')->pluck('cause', 'local_id')->all())->toBe(['1' => 'payment', '2' => 'payment', '3' => 'payment'])
        // The complete address given for the other shop's order answered its request.
        ->and(DB::table('afina_order_addresses')->orderBy('local_id')->pluck('state', 'local_id')->all())->toBe(['1' => AddressRequests::DONE, '2' => AddressRequests::OPEN, '3' => AddressRequests::OPEN]);

    afinaRunningShop();
    expect($payments->missing(afinaIssuerIdentity('2')))->toBe([]);
});

// ---------------------------------------------------------------- documents

it('offers the decisions of a waiting document also when the address was asked for earlier', function () {
    $this->requests->ask(afinaIssuerIdentity(), ['country', 'street', 'city'], AddressRequests::ORDER);
    $this->issuers->claim(afinaIssuerOrder(country: null), 'fakturoid');
    expect(DB::table('afina_order_addresses')->pluck('cause')->all())->toBe([AddressRequests::DOCUMENT]);

    $this->requests->ask(afinaIssuerIdentity(), ['street'], AddressRequests::PAYMENT);
    expect(DB::table('afina_order_addresses')->get(['cause', 'missing'])->map(static fn ($row) => (array) $row)->all())->toBe([['cause' => AddressRequests::DOCUMENT, 'missing' => 'street']]);
});

it('gives no first document to an order without a country, also with one service and the rule off', function () {
    afinaRunningShop();
    $decision = $this->issuers->claim(afinaIssuerOrder(country: null), 'fakturoid');

    expect($decision)->toMatchObject(['status' => 'unresolved', 'code' => IssuerDecision::NO_COUNTRY])
        ->and($decision->outcome()?->kind ?? $decision->outcome())->not->toBeNull()
        ->and($this->issuers->preview(afinaIssuerOrder(country: null), 'fakturoid')->code)->toBe(IssuerDecision::NO_COUNTRY)
        ->and($this->issuers->assignment(afinaIssuerIdentity()))->toBeNull()
        ->and($this->reviews->open(1, ['code' => AddressReviews::MISSING])[0])->toMatchObject(['subject' => 'order:42', 'code' => 'ORDER_ADDRESS_MISSING'])
        // Only the country is demanded while the rule is off.
        ->and($this->issuers->claim(afinaStreetless('43'), 'fakturoid')->isMine())->toBeTrue();
});

it('gives no first document to an order without the complete address while every order needs one', function () {
    $decision = $this->issuers->claim(afinaStreetless('42'), 'fakturoid');

    expect($decision)->toMatchObject(['code' => IssuerDecision::NO_ADDRESS, 'country' => 'SK'])
        ->and($decision->message)->toContain('street, city, postcode');

    // An operator's choice of the service does not replace the address.
    $this->issuers->assign(afinaIssuerIdentity(), 'fakturoid', 'manager:5', '');
    expect($this->issuers->claim(afinaStreetless('42'), 'fakturoid')->code)->toBe(IssuerDecision::NO_ADDRESS)
        ->and($this->issuers->claim(afinaIssuerOrder('42'), 'fakturoid')->isMine())->toBeTrue();
});

it('lets a service go on with the documents of an order it already documented', function () {
    $this->fakes['fakturoid']->holdings['42'] = IssuerHolding::document('conn-1');

    expect($this->issuers->claim(afinaIssuerOrder(country: null), 'fakturoid')->isMine())->toBeTrue()
        ->and(DB::table('afina_order_addresses')->count())->toBe(0);
});

it('asks for no address where no service will issue', function () {
    $this->issuers->assign(afinaIssuerIdentity(), IssuerDecision::NOBODY, 'manager:5', '');
    expect($this->issuers->claim(afinaIssuerOrder(country: null), 'fakturoid')->status)->toBe('other');

    $this->fakes['fakturoid']->issues = false;
    expect($this->issuers->claim(afinaIssuerOrder('43', null), 'fakturoid')->code)->toBe(IssuerDecision::NONE)
        ->and(DB::table('afina_order_addresses')->count())->toBe(0);
});

// ---------------------------------------------------------------- orders that wait for a person

it('asks for the address of an order made since the rule is on, however it was made', function () {
    $made = fn (string $at, ?string $country = null, bool $deleted = false) => new OrderSnapshot('scommerce', '42', null, 1, 'live', null, null, [], [], 1, 2, $at, $at, 'EUR',
        new Elcreator\aFina\Events\Money(100, 'EUR'), [], $deleted, billingAddress: $country === null ? null : afinaAddress($country));
    $open = fn () => DB::table('afina_order_addresses')->where('state', 'open')->count();

    $this->requests->seen($made('2027-01-20T09:59:59.000Z'));
    expect($open())->toBe(0);

    $this->requests->seen($made('2027-01-20T10:00:00.000Z'));
    expect($open())->toBe(1);

    $this->requests->seen($made('2027-01-20T10:00:00.000Z', 'SK'));
    expect($open())->toBe(0)->and(DB::table('afina_order_addresses')->value('state'))->toBe('done');

    $this->requests->seen($made('2027-01-20T10:00:00.000Z'));
    $this->requests->seen($made('2027-01-20T10:00:00.000Z', deleted: true));
    expect($open())->toBe(0);
});

it('opens a dismissed request again only for a payment or a document', function () {
    $order = afinaIssuerIdentity();
    $this->requests->ask($order, ['country'], AddressRequests::ORDER);
    $this->reviews->dismiss($this->reviews->open(1)[0]->id, 'manager:5', 'cancelled');
    $this->requests->ask($order, ['country'], AddressRequests::ORDER);
    expect($this->reviews->openCount())->toBe(0);

    $this->requests->ask($order, ['country'], AddressRequests::PAYMENT);
    expect($this->reviews->openCount())->toBe(1);
});

it('lets an operator write the address, and has the invoice asked for again', function () {
    $this->shop->orders['42'] = afinaStreetless('42');
    $this->issuers->claim($this->shop->orders['42'], 'fakturoid');
    $review = $this->reviews->open(1)[0];

    expect(array_column($review->actions[0]->inputs, 'required', 'key'))->toBe(['street' => true, 'city' => true, 'postcode' => true])
        ->and(fn () => $this->reviews->resolve($review->id, 'manager:5', ''))->toThrow(ReviewException::class, 'still lacks')
        ->and(fn () => $this->reviews->resolveWithInputs($review->id, 'complete', 'manager:5', '', ['street' => 'Hlavna 1', 'city' => 'Kosice', 'postcode' => '-']))
            ->toThrow(ReviewException::class, 'postcode');

    $this->reviews->resolveWithInputs($review->id, 'complete', 'manager:5', '', ['street' => 'Hlavna 1', 'city' => 'Kosice', 'postcode' => '04001']);

    expect($this->shop->written)->toBe([['42', ['street' => 'Hlavna 1', 'city' => 'Kosice', 'postcode' => '04001'], 'manager:5']])
        ->and(DB::table('afina_order_addresses')->first())->toMatchObject(['state' => 'done', 'closed_by' => 'manager:5'])
        ->and(json_encode(DB::table('afina_order_addresses')->get()))->not->toContain('Hlavna');
});

it('asks for the postal code only where the country has one', function () {
    $this->requests->ask(afinaIssuerIdentity(), ['country', 'street', 'city'], AddressRequests::PAYMENT);
    $this->shop->orders['42'] = afinaIssuerOrder('42', null);
    $review = $this->reviews->open(1)[0];
    $complete = fn (array $inputs) => $this->reviews->resolveWithInputs($review->id, 'complete', 'manager:5', '', $inputs + ['street' => 'Main 1', 'city' => 'Dubai']);

    expect(array_column($review->actions[0]->inputs, 'required', 'key'))->toBe(['country' => true, 'street' => true, 'city' => true, 'postcode' => false])
        ->and(array_column($review->actions[0]->inputs, 'type', 'key')['country'])->toBe('country')
        ->and($review->actions)->toHaveCount(1)
        ->and(fn () => $complete(['country' => 'somewhere']))->toThrow(ReviewException::class, 'two-letter code')
        ->and(fn () => $complete(['country' => 'Slovakia']))->toThrow(ReviewException::class, 'postcode');

    $complete(['country' => 'ae']);
    expect($this->shop->written[0][1])->toBe(['country' => 'AE', 'street' => 'Main 1', 'city' => 'Dubai']);
});

it('lets an operator decide that an order without an address gets no invoice', function () {
    $this->issuers->claim(afinaIssuerOrder(country: null), 'fakturoid');
    $this->reviews->resolveWith($this->reviews->open(1)[0]->id, 'nobody', 'manager:5', 'cancelled');

    expect($this->issuers->claim(afinaIssuerOrder(country: null), 'fakturoid')->owner)->toBe('nobody')
        ->and($this->reviews->openCount())->toBe(0);
});

it('warns with what the newest orders lack until the owner switches the rule on', function () {
    afinaRunningShop();

    foreach (['1' => afinaIssuerOrder('1'), '3' => afinaIssuerOrder('3', null), '2' => afinaStreetless('2')] as $id => $order) {
        // Order 3 is the newest, though order 2 was read in last.
        $snapshot = ['created_at' => "2027-01-1{$id}T09:00:00.000Z"] + $order->toArray();
        DB::table('afina_source_state')->insert(['source' => 'scommerce', 'environment' => 'test', 'local_type' => 'order', 'local_id' => $id, 'revision' => 1,
            'last_fingerprint' => $order->fingerprint(), 'last_snapshot' => json_encode($snapshot)]);
    }

    // Read in before the update: complete, with the country as the shop stored it.
    foreach (['8' => ['Slovakia', null], '9' => ['189', null], '10' => ['uk', 'UK']] as $id => [$text, $code]) {
        $old = afinaIssuerOrder((string) $id)->toArray();
        $old['billing_address'] = ['country' => $code, 'country_text' => $text] + $old['billing_address'];
        DB::table('afina_source_state')->insert(['source' => 'scommerce', 'environment' => 'test', 'local_type' => 'order', 'local_id' => $id, 'revision' => 1,
            'last_fingerprint' => str_repeat('0', 71), 'last_snapshot' => json_encode(['created_at' => '2027-01-01T09:00:00.000Z'] + $old)]);
    }

    $review = $this->reviews->open(1)[0];

    expect($review)->toMatchObject(['id' => 'rule', 'code' => 'ADDRESS_RULE_OFF', 'closableBy' => 'actions_only'])
        ->and($review->details)->toBe(['newest_orders' => 6, 'without_address' => 2, 'without_country' => 1, 'without_street' => 2, 'without_city' => 2, 'without_postcode' => 1,
            'last_without_address' => 'order 3, 2027-01-13T09:00:00.000Z'])
        ->and($review->actions[0]->needsConfirm)->toBeTrue()
        ->and(fn () => $this->reviews->dismiss('rule', 'manager:5', ''))->toThrow(ReviewException::class);

    $this->reviews->resolveWith('rule', 'switch_on', 'manager:5', 'checked');
    expect($this->rule->enforced())->toBeTrue()->and($this->reviews->openCount())->toBe(0);
});

it('does not warn a site without a shop', function () {
    afinaRunningShop();
    $reviews = new AddressReviews($this->rule, $this->requests, $this->issuers, fn () => null, fn () => null, new OrderSources());

    expect($reviews->openCount())->toBe(0)->and($reviews->open(1))->toBe([])->and($reviews->find('rule'))->toBeNull();
});

it('lists the warning first and pages the orders after it', function () {
    afinaRunningShop();

    foreach (range(1, 51) as $id) {
        afinaAdvance(1);
        $this->requests->ask(afinaIssuerIdentity((string) $id), ['country'], AddressRequests::PAYMENT);
    }

    $first = $this->reviews->open(1);
    $second = $this->reviews->open(2);

    expect($this->reviews->openCount())->toBe(52)
        ->and($first)->toHaveCount(50)->and($first[0]->id)->toBe('rule')->and($first[49]->subject)->toBe('order:49')
        ->and(array_column($second, 'subject'))->toBe(['order:50', 'order:51'])
        ->and($this->reviews->open(1, ['code' => AddressReviews::NOT_ENFORCED]))->toHaveCount(1)
        ->and($this->reviews->openCount(Carbon::now()))->toBe(1);
});

it('shows and switches the rule from the console', function () {
    afinaRunningShop();
    $run = fn (array $options = []) => afinaRunCommand(new OrderAddressRuleCommand(), $options, $this->rule, $this->reviews);

    expect($run()[1])->toContain('off: orders without an address are still taken')
        ->and($run(['--on' => true])[0])->toBe(1)
        ->and($this->rule->enforced())->toBeFalse()
        ->and($run(['--on' => true, '--actor' => 'console'])[1])->toContain('on since')->toContain('by console');
});
