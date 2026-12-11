<?php

use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Contracts\NeedsPayerContact;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\RecoversCreate;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\PayerContact;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\InitiatedPayment;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\Recovery;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../finance.php';

/** Records what create() and recovery() receive; does not ask for a payer contact. */
class AfinaPayerPlainProvider implements PaymentProviderInterface, RecoversCreate
{
    public const ID = 'payerplain';

    /** @var list<?PayerContact> */
    public array $payers = [];
    /** @var list<?PayerContact> */
    public array $recoveryPayers = [];
    /** @var list<array<string, mixed>> */
    public array $requests = [];
    public bool $lose = false;
    /** @var array<string, array<string, mixed>> */
    private array $remote = [];

    public static function manifestDefinition(): ProviderManifest
    {
        return new ProviderManifest(id: static::ID, name: static::ID, sdkVersion: '1.0', package: 'tests', version: '0.0.0', paymentMethods: ['card', 'blik']);
    }

    public function manifest(): ProviderManifest
    {
        return static::manifestDefinition();
    }

    public function health(ConnectionInterface $connection): ProviderHealth
    {
        return new ProviderHealth(true, $connection->environment(), $connection->accountKey());
    }

    public function create(PaymentRequest $request): PaymentResult
    {
        $this->payers[] = $request->payer;
        $this->requests[] = $request->toArray();

        if ($request->payer !== null && $request->payer->email === null && $this instanceof NeedsPayerContact
            && in_array(PayerContact::EMAIL, $this->payerContactFields($request->methodCode), true)) {
            return new PaymentResult(OutcomeStatus::REJECTED, errorCode: 'payer_contact_missing');
        }

        $opened = new PaymentResult(OutcomeStatus::PENDING, 'rp_' . substr(hash('sha256', $request->idempotencyKey), 0, 12), 'https://pay.example.test/x');
        $this->remote[$request->idempotencyKey] = $opened->toArray();

        return $this->lose ? new PaymentResult(OutcomeStatus::UNKNOWN) : $opened;
    }

    public function recovery(PaymentRequest $request): \Closure
    {
        $this->recoveryPayers[] = $request->payer;

        return fn (OperationContext $op): Recovery => isset($this->remote[$op->idempotencyKey]) ? Recovery::found($this->remote[$op->idempotencyKey]) : Recovery::absent();
    }
}

/** Like Przelewy24: needs the payer's email for card, nothing for blik. */
final class AfinaPayerContactProvider extends AfinaPayerPlainProvider implements NeedsPayerContact
{
    public const ID = 'payercontact';

    public function payerContactFields(string $methodCode): array
    {
        return $methodCode === 'card' ? [PayerContact::EMAIL, 'iban'] : [];
    }
}

function afinaPayerProvider(string $id): AfinaPayerPlainProvider
{
    return Container::getInstance()->make(ProviderRegistry::class)->provider($id);
}

function afinaPayerPay(string $provider, ?PayerContact $payer, string $method = 'card', string $order = '900'): InitiatedPayment
{
    $connection = array_values(Container::getInstance()->make(ConnectionRepository::class)->list($provider))[0];

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        new ExecutionContext('test', $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION, null),
        new Money(4990, 'EUR'), 'scommerce', 'order', $order, 'checkout:' . $order, 'final', $method, ['order_ref' => 'ref-' . $order], $payer,
    ));
}

/** Every row of every table, as one string, to prove personal data was not written anywhere. */
function afinaPayerAllRows(): string
{
    $out = '';

    foreach (DB::select("select name from sqlite_master where type = 'table'") as $table) {
        $out .= json_encode(DB::table($table->name)->get()->all());
    }

    return $out;
}

beforeEach(function () {
    $this->app = afinaFinanceBoot();
    $repo = $this->app->make(ConnectionRepository::class);

    foreach ([AfinaPayerPlainProvider::class, AfinaPayerContactProvider::class] as $class) {
        $this->app->make(ProviderRegistry::class)->registerProvider($class::manifestDefinition(), $class);
        $connection = $repo->upsert(new ConnectionChange($class::ID, 'payment', 'test', 'acct_' . $class::ID, 'active'));
        $repo->replaceCredentials($connection->id(), 0, ['api_key' => 'demo_fixture']);
    }

    $this->payer = new PayerContact(' ann@example.com ', 'Ann Buyer', '+420 777 000 111');
});

it('normalizes blank fields, keeps only named ones and hides values from dumps', function () {
    $contact = new PayerContact('  ', ' Ann ', null);

    ob_start();
    var_dump($this->payer);
    $dump = ob_get_clean() . print_r($this->payer, true);

    expect([$contact->email, $contact->name, $contact->phone])->toBe([null, 'Ann', null])
        ->and($contact->isEmpty())->toBeFalse()
        ->and((new PayerContact())->isEmpty())->toBeTrue()
        ->and($this->payer->only(['phone', 'unknown']))->toEqual(new PayerContact(null, null, '+420 777 000 111'))
        ->and($dump)->toContain('[redacted]')->not->toContain('ann@')->not->toContain('Ann Buyer')->not->toContain('777');
});

it('hands a declaring provider only the fields it asks for, and stores none of them', function () {
    $initiated = afinaPayerPay(AfinaPayerContactProvider::ID, $this->payer);
    $provider = afinaPayerProvider(AfinaPayerContactProvider::ID);

    expect($initiated->operation->succeeded())->toBeTrue()
        ->and($provider->payers)->toHaveCount(1)
        ->and($provider->payers[0])->toEqual(new PayerContact('ann@example.com'))
        ->and(json_encode($provider->requests))->not->toContain('ann@')
        ->and(afinaPayerAllRows())->not->toContain('ann@example.com')->not->toContain('Ann Buyer')->not->toContain('777 000');
});

it('gives no payer to a provider without the contract or for a method that needs none', function () {
    afinaPayerPay(AfinaPayerPlainProvider::ID, $this->payer);
    afinaPayerPay(AfinaPayerContactProvider::ID, $this->payer, 'blik');

    expect(afinaPayerProvider(AfinaPayerPlainProvider::ID)->payers)->toBe([null])
        ->and(afinaPayerProvider(AfinaPayerContactProvider::ID)->payers)->toBe([null]);
});

it('gives a declaring provider an empty contact when the caller has none, so it can refuse', function () {
    $initiated = afinaPayerPay(AfinaPayerContactProvider::ID, null);

    expect(afinaPayerProvider(AfinaPayerContactProvider::ID)->payers)->toEqual([new PayerContact()])
        ->and($initiated->status)->toBe('failed')
        ->and(DB::table('afina_payments')->where('uuid', $initiated->paymentId)->value('failure_code'))->toBe('payer_contact_missing');
});

it('lets the provider refuse a payment whose order has no email', function () {
    $initiated = afinaPayerPay(AfinaPayerContactProvider::ID, new PayerContact(null, 'Ann Buyer'));

    expect($initiated->status)->toBe('failed')
        ->and(DB::table('afina_payments')->where('uuid', $initiated->paymentId)->value('failure_code'))->toBe('payer_contact_missing');
});

it('keeps the same payment when the contact changes between retries of an intent', function () {
    $first = afinaPayerPay(AfinaPayerContactProvider::ID, $this->payer);
    $again = afinaPayerPay(AfinaPayerContactProvider::ID, new PayerContact('other@example.com'));

    expect($again->paymentId)->toBe($first->paymentId)
        ->and($again->operation->succeeded())->toBeTrue()
        ->and(afinaPayerProvider(AfinaPayerContactProvider::ID)->payers)->toHaveCount(1)
        ->and(DB::table('afina_payments')->count())->toBe(1);
});

it('passes the payer to recovery of an unknown create, and adopts the remote payment', function () {
    $provider = afinaPayerProvider(AfinaPayerContactProvider::ID);
    $provider->lose = true;
    $lost = afinaPayerPay(AfinaPayerContactProvider::ID, $this->payer);
    $provider->lose = false;
    $recovered = afinaPayerPay(AfinaPayerContactProvider::ID, $this->payer);

    expect($lost->status)->toBe('unknown')
        ->and($recovered->paymentId)->toBe($lost->paymentId)
        ->and($recovered->status)->toBe('pending')
        ->and($provider->payers)->toHaveCount(1)
        ->and($provider->recoveryPayers)->not->toBeEmpty()
        ->and(end($provider->recoveryPayers))->toEqual(new PayerContact('ann@example.com'));
});
