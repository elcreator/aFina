<?php

use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\Issuers\AddressDuty;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRuleSetting;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingImpacts;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingRecorder;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Illuminate\Container\Container;
use Psr\Log\NullLogger;

/** Document issuer wiring, required by the issuer test files. Demo values only. */

/** A package that issues documents, with answers a test can change. */
class AfinaFakeIssuer implements DocumentIssuer
{
    public bool $issues = true;
    public ?IssuerAnswer $answer = null;
    /** @var array<string, IssuerHolding> by order id */
    public array $holdings = [];
    /** Runs inside holds(), between the claim's read and its write. */
    public ?Closure $meanwhile = null;

    public function __construct(private string $provider)
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function label(): string
    {
        return ucfirst($this->provider);
    }

    public function issuesIn(string $environment): bool
    {
        return $this->issues;
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        return $this->answer ?? IssuerAnswer::yes();
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        $meanwhile !== null && $meanwhile();

        return $this->holdings[$order->localId] ?? null;
    }
}

/** @return list<array<string, mixed>> a rule for each of 100 countries and 99 delivery countries: too many combinations for IssuerRuleCheck */
function afinaManyIssuerRules(string $provider): array
{
    $code = static fn (int $i) => Countries::codes()[$i];

    return [
        ...array_map(static fn (int $i) => ['match' => ['country' => $code($i)], 'provider' => $provider], range(0, 99)),
        ...array_map(static fn (int $i) => ['match' => ['delivery_country' => $code($i), 'buyer' => 'business', 'currency' => 'EUR'], 'provider' => $provider], range(0, 98)),
    ];
}

/** The rules of both environments in the config file, changed by a test as a site changes its config. */
final class AfinaIssuerRules
{
    public static mixed $rules = [];

    public static function test(array ...$rules): void
    {
        self::$rules = ['test' => $rules];
    }
}

/** @return array{0: DocumentIssuers, 1: array<string, AfinaFakeIssuer>} the service with these packages installed */
function afinaIssuers(string ...$providers): array
{
    AfinaIssuerRules::$rules = [];
    $registry = new IssuerRegistry();
    $fakes = [];

    foreach ($providers as $provider) {
        $registry->register($fakes[$provider] = new AfinaFakeIssuer($provider));
    }

    $app = Container::getInstance();
    $app->instance(IssuerRegistry::class, $registry);
    afinaIssuerSettingsWiring($app);
    $app->instance(DocumentIssuers::class, $issuers = afinaIssuersOn(null));

    return [$issuers, $fakes];
}

/** The service on another database connection, as a second worker has it. */
function afinaIssuersOn(?string $connection): DocumentIssuers
{
    $rules = afinaIssuerSetting($connection);

    return new DocumentIssuers(Container::getInstance()->make(IssuerRegistry::class), static fn (string $environment, ?DateTimeInterface $at = null, bool $record = false) => $rules->inForce($environment, $at, $record), new DocumentQueries($connection),
        new DeliveryOperations($connection), new CheckpointRepository($connection), connection: $connection);
}

/** The rules of the site: AfinaIssuerRules stands for its config file. */
function afinaIssuerStore(?string $connection = null): IssuerRuleStore
{
    $app = Container::getInstance();

    return new IssuerRuleStore($app->make(IssuerRegistry::class), static fn () => AfinaIssuerRules::$rules, connection: $connection,
        recorder: $app->bound(SettingRecorder::class) ? $app->make(SettingRecorder::class) : null);
}

/** The rules as a versioned setting, as the service provider wires it. */
function afinaIssuerSetting(?string $connection = null): IssuerRuleSetting
{
    $app = Container::getInstance();

    return new IssuerRuleSetting(afinaIssuerStore($connection), $app->make(SettingHistory::class), $app->make(SettingRecorder::class), static fn () => $app->make(SettingChanges::class));
}

/** The settings history with the issuer rules as one of its kinds and impact sources. */
function afinaIssuerSettingsWiring(Container $app): void
{
    $app->singleton(SettingHistory::class);
    $app->singleton(SettingRecorder::class, static fn ($app) => new SettingRecorder($app->make(SettingHistory::class)));
    $app->singleton(SettingKinds::class, static function () {
        $kinds = new SettingKinds();
        $kinds->add(afinaIssuerSetting());

        return $kinds;
    });
    $app->singleton(SettingImpacts::class, static function ($app) {
        $impacts = new SettingImpacts($app->make(SubscriptionRegistry::class), new NullLogger());
        $impacts->add(afinaIssuerSetting());

        return $impacts;
    });
    $app->singleton(SettingChanges::class, static fn ($app) => new SettingChanges($app->make(SettingKinds::class), $app->make(SettingHistory::class),
        $app->make(SettingRecorder::class), $app->make(SettingImpacts::class), new NullLogger()));
    $app->singleton(IssuerRuleSetting::class, static fn () => afinaIssuerSetting());
}

/** A paid test order with the payer's address; `country` is the payer's and null leaves the address out. */
function afinaIssuerOrder(string $id = '42', ?string $country = 'SK', string $buyer = OrderCustomer::PERSON, array $shipping = [],
    ?bool $delivery = null, string $currency = 'EUR', ?string $domain = null, ?string $countryText = null, string $environment = 'test', array $lines = []): OrderSnapshot
{
    // Placed now: the rules in force when the test asks are those of its order.
    return new OrderSnapshot('scommerce', $id, null, 1, $environment, null, null, [], $shipping, 1, 2, Carbon\Carbon::now()->format('Y-m-d\\TH:i:s.v\\Z'),
        '2027-01-15T09:00:00.000Z', $currency, new Money(12300, $currency), $lines, false,
        customer: new OrderCustomer($buyer),
        billingAddress: $country === null && $countryText === null ? null : new PostalAddress(line1: 'Hlavna 1', city: 'Kosice', postcode: '04001', country: $country, countryText: $countryText ?? $country),
        deliveryRequired: $delivery, domain: $domain);
}

/** The same order with only the payer's country. */
function afinaStreetless(string $id): OrderSnapshot
{
    $order = (new ReflectionClass(OrderSnapshot::class))->getConstructor()->getParameters();
    $from = afinaIssuerOrder($id);

    return new OrderSnapshot(...array_map(static fn ($p) => $p->getName() === 'billingAddress' ? new PostalAddress(country: 'SK') : $from->{$p->getName()}, $order));
}

function afinaIssuerIdentity(string $id = '42', string $environment = 'test'): OrderIdentity
{
    return new OrderIdentity($environment, 'scommerce', $id);
}

function afinaAddressDuty(DocumentIssuers $issuers): AddressDuty
{
    return new AddressDuty(new AddressRule(), $issuers, new ConnectionRepository(new Crypt(Crypt::generateKey())), static fn () => AfinaIssuerRules::$rules, new NullLogger());
}
