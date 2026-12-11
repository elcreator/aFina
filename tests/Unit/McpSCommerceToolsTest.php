<?php

require_once __DIR__ . '/../Support/FakeModels.php';
// The real sCommerce (autoloaded from the core under test) wins; the stubs only stand in when it is absent.
// Checked here, not in the stub file: PHP declares its classes before any code in it runs.
if (!interface_exists('Seiger\\sCommerce\\Interfaces\\PaymentMethodInterface')) {
    require_once __DIR__ . '/../Support/SCommerceStubs.php';
}
require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../mcp.php';
require_once __DIR__ . '/../manager.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Carbon\Carbon;
use Illuminate\Console\Application as Artisan;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\ToolProvider;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Seiger\sCommerce\Models\sPaymentMethod;

/** The sCommerce tools exist only while the payment bridge is wired; there they wrap PaymentMethodCatalog. */

function afinaMcpBridge($app): void
{
    Schema::create('s_payment_methods', function (Blueprint $t) {
        $t->id();
        $t->uuid('uuid')->nullable();
        $t->string('name');
        $t->string('class');
        $t->string('identifier')->default('');
        $t->boolean('active')->default(false);
        $t->unsignedInteger('position')->default(0);
        $t->text('title')->default('[]');
        $t->text('description')->default('[]');
        $t->text('settings')->default('[]');
        $t->text('credentials')->default('[]');
        $t->string('mode')->default('');
        $t->timestamps();
    });
    FakeOrder::flushEventListeners();
    FakeOrderPayment::flushEventListeners();
    FakeOrder::setEventDispatcher(new Dispatcher($app));
    FakeOrderPayment::setEventDispatcher(new Dispatcher($app));
    $app->instance('events', new Dispatcher($app));
    $app->singleton(PaymentInitiator::class);
    SCommerceBootstrap::register($app, FakeOrder::class, FakeOrderPayment::class);
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $this->app->instance('translator', new Translator(new ArrayLoader(), 'en'));
    $this->app->instance(LoggerInterface::class, new NullLogger());
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $this->live = afinaFinanceConnectionFor('live');
});

afterEach(function () {
    Carbon::setTestNow();
    // Booting registers static Artisan bootstrappers that would keep this container alive.
    Artisan::forgetBootstrappers();
});

it('leaves the sCommerce tools out without the payment bridge and refuses a direct call', function () {
    expect((new ToolProvider())->tools())->not->toContain(Tools\PaymentMethodsTool::class)
        ->and((new Tools\PaymentMethodsTool())->shouldRegister())->toBeFalse()
        ->and(afinaMcpCall(Tools\PaymentMethodsTool::class)['data']['error'])->toBe('refused')
        ->and(afinaMcpCall(Tools\PaymentMethodAddTool::class, ['connection' => $this->live->id(), 'method' => 'card', 'reason' => 'x'])['data']['error'])->toBe('refused');
});

it('adds a method idempotently from the live connection and lists it with its availability', function () {
    afinaMcpBridge($this->app);

    $added = afinaMcpCall(Tools\PaymentMethodAddTool::class, ['connection' => $this->live->id(), 'method' => 'card', 'reason' => 'owner wants cards'])['data'];
    sPaymentMethod::query()->whereKey($added['payment_method']['id'])->update(['active' => false]);
    $again = afinaMcpCall(Tools\PaymentMethodAddTool::class, ['connection' => $this->live->id(), 'method' => 'card', 'active' => true, 'reason' => 'again'])['data'];
    $listed = afinaMcpCall(Tools\PaymentMethodsTool::class);
    $test = afinaMcpCall(Tools\PaymentMethodAddTool::class, ['connection' => afinaFinanceConnectionFor('test')->id(), 'method' => 'card', 'reason' => 'x'])['data'];

    expect((new ToolProvider())->tools())->toContain(Tools\PaymentMethodsTool::class, Tools\PaymentMethodAddTool::class)
        ->and($added['payment_method'])->toMatchArray(['created' => true, 'active' => true, 'method' => 'card'])
        ->and($again['payment_method'])->toMatchArray(['created' => false, 'active' => false])
        ->and($listed['data']['payment_methods'])->toBe([[
            'id' => $added['payment_method']['id'], 'method' => 'card', 'provider' => 'mock', 'connection_id' => $this->live->id(),
            'position' => 1, 'active' => false, 'available' => false, 'reason' => 'method_disabled',
        ]])
        ->and($listed['json'])->not->toContain($this->live->publicId())
        ->and($listed['json'])->not->toContain(AFINA_FINANCE_SECRET)
        ->and($test['error'])->toBe('refused');

    sPaymentMethod::query()->whereKey($added['payment_method']['id'])->update(['active' => true]);

    expect(\Elcreator\aFina\Mcp\AfinaTool::operations()->paymentMethods([])['payment_methods'][0])->toMatchArray(['active' => true, 'available' => true, 'reason' => ''])
        ->and(\Elcreator\aFina\Mcp\AfinaTool::operations()->health([])['scommerce'])->toBe(['adapter' => true, 'payment_methods' => true]);
});

it('offers the live connection in the manager and adds its method through the same operation', function () {
    afinaMcpBridge($this->app);
    afinaManagerViews($this->app);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    afinaMcpAs(7, [Permissions::VIEW]);
    $viewer = (string) afinaManagerGet(['tab' => 'connections'])->getContent();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $offers = \Elcreator\aFina\Mcp\AfinaTool::operations()->paymentMethods([])['offers'];
    $before = (string) afinaManagerGet(['tab' => 'connections'])->getContent();
    $added = afinaManagerPost('paymentMethodAdd', ['connection' => $this->live->id(), 'method' => 'card', 'reason' => 'owner wants cards']);
    $after = (string) afinaManagerGet(['tab' => 'connections', 'notice' => 'method_added'])->getContent();

    expect($offers)->toBe([['connection_id' => $this->live->id(), 'provider' => 'mock', 'status' => 'active', 'methods' => ['card'], 'added' => []]])
        ->and($viewer)->toContain('sCommerce payment methods')->not->toContain('payment-methods/add')->not->toContain('method="post"')
        ->and($before)->toContain('Add payment method to sCommerce')->toContain('payment-methods/add')
        ->and($added->getStatusCode())->toBe(303)
        ->and((string) $added->headers->get('Location'))->toContain('notice=method_added')
        ->and(sPaymentMethod::query()->count())->toBe(1)
        ->and($after)->toContain('Payment method added to sCommerce')->not->toContain('payment-methods/add')
        ->and($after)->not->toContain(AFINA_FINANCE_SECRET)->not->toContain($this->live->publicId());
});
