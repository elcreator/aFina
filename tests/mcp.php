<?php

require_once __DIR__ . '/Support/McpStubs.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Operations\OperationHandlers;
use Elcreator\aFina\Operations\OperationRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * MCP test wiring, required by the MCP test files. Loads the eMCP and Laravel MCP stand-ins, so
 * the real tool classes run. The marker below is planted in every place a secret or personal
 * data could hide; no tool answer may contain it.
 */

const AFINA_MCP_MARKER = 'zzmarker7secret';
const AFINA_MCP_MANAGER = 5;

final class AfinaMcpLog extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}

function afinaMcpBoot(): Container
{
    $app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');

    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    foreach ([ConnectionRepository::class, SubscriptionRegistry::class, ConnectorRegistry::class, OperationRegistry::class, OperationHandlers::class,
        MappingRepository::class, DeliveryOperations::class] as $class) {
        $app->singleton($class);
    }
    $app->instance(LoggerInterface::class, new AfinaMcpLog());

    $loader = new ArrayLoader();
    $loader->addMessages('en', 'global', ['error_order_source_missing' => 'Install sCommerce or fix the order source, then redeliver.'], 'aDolibarr');
    $app->instance('translator', new Translator($loader, 'en'));

    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);

    return $app;
}

/** The manager eMCP runs the call as, with that manager's permissions and role (1 is Administrator). */
function afinaMcpAs(int $userId, array $permissions = [], int $role = 2): void
{
    AfinaTestCore::$loginUserId = $userId;
    AfinaTestCore::$permissions = $permissions;
    $_SESSION['mgrRole'] = $role;
}

/**
 * Runs a tool class as eMCP would: handle() with the arguments.
 *
 * @return array{ok: bool, data: array<string, mixed>, json: string}
 */
function afinaMcpCall(string $class, array $args = []): array
{
    $response = (new $class())->handle(new Request($args));

    if ($response instanceof ResponseFactory) {
        return ['ok' => true, 'data' => $response->getStructuredContent(), 'json' => $response->responses()[0]->text];
    }

    expect($response->isError())->toBeTrue();

    return ['ok' => false, 'data' => json_decode($response->text, true), 'json' => $response->text];
}

function afinaMcpOps(): Operations
{
    return \Elcreator\aFina\Mcp\AfinaTool::operations();
}

function afinaMcpLog(): AfinaMcpLog
{
    return Container::getInstance()->make(LoggerInterface::class);
}

/** A live connection whose credentials and config carry the marker. */
function afinaMcpConnection(string $provider = 'dolibarr', string $environment = 'live'): Connection
{
    $repository = Container::getInstance()->make(ConnectionRepository::class);
    $connection = $repository->upsert(new ConnectionChange($provider, 'erp', $environment, 'acct_' . $provider, 'active',
        config: ['base_url' => 'https://erp.example.test', 'note' => AFINA_MCP_MARKER]));

    return $repository->replaceCredentials($connection->id(), 0, ['api_key' => AFINA_MCP_MARKER, 'webhook_secret' => AFINA_MCP_MARKER]);
}

/** Publishes an order event whose payload carries the marker as personal data; returns the event id. */
function afinaMcpEvent(string $orderId = '813', string $type = 'OrderCreated', string $entityType = 'order', string $entityId = ''): string
{
    $registry = Container::getInstance()->make(SubscriptionRegistry::class);
    $personal = ['customer' => ['email' => AFINA_MCP_MARKER . '@example.com', 'name' => 'Ann ' . AFINA_MCP_MARKER], 'token' => AFINA_MCP_MARKER];
    // A payment event meets the payment event contract; the personal data then sits in extras.
    $payload = $type === 'PaymentCaptured'
        ? ['amount_minor' => 4990, 'currency' => 'EUR', 'ledger_kind' => 'final', 'provider' => 'mock', 'provider_ref' => 'cap_' . $orderId,
            'environment' => 'live', 'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => $orderId]], 'fees' => [], 'extras' => $personal]
        : ['status' => 'paid', 'amount_minor' => 4990, 'currency' => 'EUR', 'environment' => 'live'] + $personal;

    return (new OutboxPublisher($registry, 'eu'))->publish(IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => $type,
        'schema_version' => 1,
        'source' => 'scommerce',
        'source_entity_type' => $entityType,
        'source_entity_id' => $entityId === '' ? $orderId : $entityId,
        'occurred_at' => '2026-12-06T09:00:00.000Z',
        'recorded_at' => '2026-12-06T09:00:00.000Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => $payload,
    ]))->record->event->event_id;
}

/** The delivery of an event to a consumer, moved to a state. */
function afinaMcpDelivery(string $eventId, string $consumer, array $values = []): string
{
    $query = DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', $consumer);
    $query->update($values + ['updated_at' => Carbon::now()]);

    return (string) DB::table('afina_deliveries')->where('event_id', $eventId)->where('consumer_id', $consumer)->value('id');
}

/** A payment of an order whose context, remote receipt fields and fact metadata carry the marker. */
function afinaMcpPayment(Connection $connection, string $orderId = '813'): string
{
    $uuid = (string) \Illuminate\Support\Str::uuid();
    $id = DB::table('afina_payments')->insertGetId([
        'uuid' => $uuid, 'connection_id' => $connection->id(), 'provider' => 'mock', 'account_key' => 'acct_demo', 'environment' => 'live',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => $orderId,
        'context' => json_encode(['environment' => 'live', 'actor' => 'evo-web-user:42', 'email' => AFINA_MCP_MARKER . '@example.com']),
        'amount_minor' => 4990, 'currency' => 'EUR', 'ledger_kind' => 'final', 'method_code' => 'card', 'status' => 'captured',
        'captured_minor' => 4990, 'remote_payment_id' => 'pi_demo_1', 'create_operation_key' => 'checkout:' . $uuid,
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    DB::table('afina_transactions')->insert([
        'uuid' => (string) \Illuminate\Support\Str::uuid(), 'fact_id' => (string) \Illuminate\Support\Str::uuid(), 'payment_id' => $id,
        'connection_id' => $connection->id(), 'provider' => 'mock', 'account_key' => 'acct_demo', 'environment' => 'live', 'type' => 'capture',
        'amount_minor' => 4990, 'currency' => 'EUR', 'provider_fact_id' => 'cap_' . $uuid, 'effect_code' => 'captured',
        'occurred_at' => Carbon::now(), 'recorded_at' => Carbon::now(), 'evidence_hash' => 'sha256:' . str_repeat('a', 64),
        'metadata' => json_encode(['card_holder' => AFINA_MCP_MARKER]), 'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
    ]);

    return $uuid;
}
