<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Finance\Webhooks\WebhookResponse;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Container\Container;

/**
 * Finance test wiring, required by the Finance test files. Demo values only:
 * the webhook secret below is a fixture, not a real credential.
 */

const AFINA_FINANCE_SECRET = 'whsec_demo_fixture';
const AFINA_FINANCE_CORRELATION = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02';

/** Boots the database (see afinaBoot() for $file) and Finance services with the mock provider and a test and a live connection. */
function afinaFinanceBoot(?string $file = null): Container
{
    $app = afinaBoot($file);
    Carbon::setTestNow('2026-12-06 10:00:00');

    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $app->singleton(ConnectionRepository::class);
    $app->singleton(SubscriptionRegistry::class);
    $app->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $app->singleton(OperationRunner::class, static fn () => new DatabaseOperationRunner(60));
    $app->singleton(ProviderRegistry::class);
    $app->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    afinaFinanceConnection('test', 'acct_demo');
    afinaFinanceConnection('live', 'acct_demo');

    return $app;
}

function afinaFinanceConnection(string $environment, string $account): Connection
{
    $repo = Container::getInstance()->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', $environment, $account, 'active'));

    return $repo->replaceCredentials($connection->id(), 0, ['webhook_secret' => AFINA_FINANCE_SECRET . '_' . $environment]);
}

function afinaFinanceConnectionFor(string $environment): Connection
{
    $list = Container::getInstance()->make(ConnectionRepository::class)->list(MockPaymentProvider::ID);

    // The fixture one: a connection a test creates with a provisional key may sort first (same second, ties break on a random id).
    return array_values(array_filter($list, static fn (Connection $c) => $c->environment() === $environment
        && !str_starts_with($c->accountKey(), Connection::PROVISIONAL_ACCOUNT_PREFIX)))[0];
}

function afinaFinanceMock(): MockPaymentProvider
{
    return Container::getInstance()->make(ProviderRegistry::class)->provider(MockPaymentProvider::ID);
}

/** Opens a payment for order 813 through the real initiator; returns the payment uuid. */
function afinaFinancePay(string $environment = 'test', int $amount = 12500, string $order = '813'): string
{
    $connection = afinaFinanceConnectionFor($environment);
    $context = new ExecutionContext($environment, $connection->id(), $connection->accountKey(), AFINA_FINANCE_CORRELATION, 'evo-web-user:42');

    return Container::getInstance()->make(PaymentInitiator::class)->initiate(new PaymentInitiation(
        $context,
        new Money($amount, 'EUR'),
        'scommerce',
        'order',
        $order,
        'checkout:' . $order . ':1',
        'final',
        'card',
    ))->paymentId;
}

function afinaFinancePayment(string $uuid): object
{
    return \Illuminate\Support\Facades\DB::table('afina_payments')->where('uuid', $uuid)->first();
}

/** A mock notification body. */
function afinaFinanceBody(string $eventId, string $type, string $paymentUuid, array $data = [], bool $livemode = false): string
{
    $payment = afinaFinancePayment($paymentUuid);

    return json_encode([
        'id' => $eventId,
        'type' => $type,
        'livemode' => $livemode,
        'account' => 'acct_demo',
        'data' => $data + [
            'payment_id' => $payment->remote_payment_id,
            'payment_ref' => $paymentUuid,
            'capture_id' => 'cap_1',
            'amount_minor' => (int) $payment->amount_minor,
            'currency' => 'EUR',
            'method' => 'card',
            'occurred_at' => '2026-12-06T09:59:00.000Z',
        ],
    ], JSON_UNESCAPED_SLASHES);
}

/** Posts a body to the Finance webhook of a connection, signed with that connection's secret unless overridden. */
function afinaFinanceDeliver(string $body, string $environment = 'test', ?array $headers = null): WebhookResponse
{
    $connection = afinaFinanceConnectionFor($environment);
    $headers ??= ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFINA_FINANCE_SECRET . '_' . $environment, Carbon::now()->getTimestamp())];

    return Container::getInstance()->make(WebhookReceiver::class)->receive($connection->publicId(), $body, $headers);
}

/** Collects log records: [level, message, context]. */
final class AfinaFinanceLog extends Psr\Log\AbstractLogger
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

final class AfinaFinanceThrowingLog extends Psr\Log\AbstractLogger
{
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        throw new RuntimeException('log destination unavailable');
    }
}
