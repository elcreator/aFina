<?php

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Illuminate\Container\Container;

/** A provider without webhook support whose construction is counted. */
final class AfinaFinanceBareProvider implements PaymentProviderInterface
{
    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public function manifest(): ProviderManifest
    {
        return afinaFinanceManifest();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true);
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        throw new LogicException('not used');
    }
}

function afinaFinanceManifest(array $overrides = []): ProviderManifest
{
    return new ProviderManifest(...array_merge([
        'id' => 'bare',
        'name' => 'Bare',
        'sdkVersion' => '1.2',
        'package' => 'vendor/bare',
        'version' => '1.0.0',
    ], $overrides));
}

beforeEach(function () {
    Container::setInstance(new Container());
    AfinaFinanceBareProvider::$constructed = 0;
    $this->registry = new ProviderRegistry();
});

it('registers providers without instantiating or enabling them', function () {
    $this->registry->registerProvider(afinaFinanceManifest(), AfinaFinanceBareProvider::class);
    $this->registry->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    expect(AfinaFinanceBareProvider::$constructed)->toBe(0)
        ->and($this->registry->has('bare'))->toBeTrue()
        ->and(array_map(fn ($m) => $m->id, $this->registry->all()))->toBe(['bare', 'mock'])
        ->and($this->registry->webhookProvider('bare'))->toBeNull()
        ->and($this->registry->webhookProvider('mock'))->toBeInstanceOf(MockPaymentProvider::class)
        ->and($this->registry->provider('bare'))->toBe($this->registry->provider('bare'))
        ->and(AfinaFinanceBareProvider::$constructed)->toBe(1);
});

it('refuses invalid registrations with actionable messages', function (callable $register, string $message) {
    expect(fn () => $register($this->registry))->toThrow(ProviderException::class, $message);
})->with([
    'duplicate id' => [function (ProviderRegistry $r) {
        $r->registerProvider(afinaFinanceManifest(), AfinaFinanceBareProvider::class);
        $r->registerProvider(afinaFinanceManifest(), AfinaFinanceBareProvider::class);
    }, 'already registered'],
    'unsupported SDK major' => [fn (ProviderRegistry $r) => $r->registerProvider(afinaFinanceManifest(['sdkVersion' => '2.0']), AfinaFinanceBareProvider::class), 'targets SDK 2.0'],
    'class without the contract' => [fn (ProviderRegistry $r) => $r->registerProvider(afinaFinanceManifest(), stdClass::class), 'must implement'],
    'webhooks declared but not implemented' => [fn (ProviderRegistry $r) => $r->registerProvider(afinaFinanceManifest([
        'capabilities' => ['create', 'webhooks'], 'webhookAuth' => 'signature',
    ]), AfinaFinanceBareProvider::class), 'does not implement'],
    'refunds declared but not implemented' => [fn (ProviderRegistry $r) => $r->registerProvider(afinaFinanceManifest([
        'capabilities' => ['create', 'refund'],
    ]), AfinaFinanceBareProvider::class), 'does not implement'],
    'no create capability' => [fn (ProviderRegistry $r) => $r->registerProvider(afinaFinanceManifest(['capabilities' => []]), AfinaFinanceBareProvider::class), 'create capability'],
    'unknown provider' => [fn (ProviderRegistry $r) => $r->provider('nope'), 'not available'],
]);

it('validates the manifest as plain data', function (array $overrides) {
    expect(fn () => afinaFinanceManifest($overrides))->toThrow(ProviderException::class);
})->with([
    'bad id' => [['id' => 'Bad-Id']],
    'unknown currency' => [['currencies' => ['EUR', 'XXQ']]],
    'Gate B capability' => [['capabilities' => ['create', 'capture']]],
    'partial refund without refunds' => [['limits' => ['partial_refund' => true]]],
    'webhooks without authentication' => [['capabilities' => ['create', 'webhooks']]],
    'endpoint url field' => [['configSchema' => [['key' => 'api_host', 'type' => 'url']]]],
    'callback in schema' => [['configSchema' => [['key' => 'mode', 'type' => 'string', 'label' => fn () => 'x']]]],
    'markup in schema' => [['configSchema' => [['key' => 'mode', 'type' => 'string', 'help' => '<script>x</script>']]]],
    'duplicate key' => [['configSchema' => [['key' => 'a', 'type' => 'string'], ['key' => 'a', 'type' => 'int']]]],
    'enum without options' => [['configSchema' => [['key' => 'a', 'type' => 'enum']]]],
    'http documentation' => [['documentation' => ['http://example.com']]],
]);

it('lists secret fields of the configuration schema', function () {
    expect(MockPaymentProvider::manifestDefinition()->secretKeys())->toBe(['webhook_secret']);
});
