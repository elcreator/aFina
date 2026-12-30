<?php

require_once __DIR__ . '/../mcp.php';

use AfinaTests\Mcp\SchemaRecorder;
use Carbon\Carbon;
use Illuminate\Console\Application as Artisan;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingDeleted;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Mcp\Compat;
use EvolutionCMS\eMCP\Support\CallPermissions;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Mcp\ToolProvider;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Operations\LocalAuthorization;
use Elcreator\aFina\Operations\OperationDescriptor;
use Elcreator\aFina\Operations\OperationHandlerInterface;
use Elcreator\aFina\Operations\OperationHandlers;
use Elcreator\aFina\Operations\OperationRegistry;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Attributes\Name;

/** A connector operation runner that records what it was given. */
final class AfinaMcpRefundHandler implements OperationHandlerInterface
{
    public array $calls = [];

    public function handle(OperationDescriptor $descriptor, array $arguments, LocalAuthorization $authorization): array
    {
        $this->calls[] = [$descriptor->operation, $arguments, $authorization->actorId, $authorization->reason];

        return ['refund_id' => 're_1', 'api_key' => AFINA_MCP_MARKER];
    }
}

function afinaMcpError(string $operation, array $args = []): AdminFailure
{
    try {
        afinaMcpOps()->{$operation}($args);
    } catch (AdminFailure $e) {
        return $e;
    }

    throw new RuntimeException("{$operation} did not fail.");
}

beforeEach(function () {
    $this->app = afinaMcpBoot();
    $this->connection = afinaMcpConnection();
    $this->registry = $this->app->make(SubscriptionRegistry::class);
    $this->registry->subscribe('adolibarr.erp', ['OrderCreated', 'PaymentCaptured'], $this->connection->id());
    Compat::$missing = [];
    CallPermissions::$destructive = false;
});

afterEach(function () {
    Carbon::setTestNow();
    // Booting registers static Artisan bootstrappers that would keep this container alive.
    Artisan::forgetBootstrappers();
    Compat::$missing = [];
    CallPermissions::$destructive = false;
});

const AFINA_MCP_READS = ['health', 'connections', 'deliveries', 'consumers', 'payments', 'operations'];
const AFINA_MCP_WRITES = ['consumerPause', 'consumerResume', 'redeliver', 'ignore', 'mappingSave', 'mappingDelete', 'operationRun',
    'deliveryRetryNow', 'deliveriesRetry', 'deliveriesWake'];

it('refuses every tool without a manager identity, whatever the arguments say', function () {
    afinaMcpAs(0, [Permissions::VIEW, Permissions::MANAGE]);

    foreach ([...AFINA_MCP_READS, ...AFINA_MCP_WRITES, 'deliveryShow', 'mappings'] as $operation) {
        expect(afinaMcpError($operation, ['user_id' => AFINA_MCP_MANAGER, 'reason' => 'x'])->error)->toBe('forbidden', $operation);
    }

    expect(afinaMcpCall(Tools\HealthTool::class, ['user_id' => AFINA_MCP_MANAGER])['data'])
        ->toMatchArray(['ok' => false, 'error' => 'forbidden', 'status' => 403]);
});

it('needs afina_view to read and afina_manage to change anything', function () {
    afinaMcpAs(7, []);

    foreach (AFINA_MCP_READS as $operation) {
        expect(afinaMcpError($operation)->error)->toBe('forbidden', $operation);
    }

    afinaMcpAs(7, [Permissions::VIEW]);

    foreach (AFINA_MCP_READS as $operation) {
        expect(afinaMcpOps()->{$operation}([]))->toBeArray();
    }

    foreach (AFINA_MCP_WRITES as $operation) {
        expect(afinaMcpError($operation, ['reason' => 'x', 'consumer' => 'adolibarr.erp'])->error)->toBe('forbidden', $operation);
    }
});

it('requires a reason for every change', function () {
    $event = afinaMcpEvent();
    $dead = afinaMcpDelivery($event, 'adolibarr.erp', ['status' => DeliveryStatus::DEAD]);

    foreach ([
        ['consumerPause', ['consumer' => 'adolibarr.erp']],
        ['consumerResume', ['consumer' => 'adolibarr.erp']],
        ['redeliver', ['delivery' => $dead]],
        ['ignore', ['delivery' => $dead, 'confirm' => true]],
        ['mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '17']],
        ['mappingDelete', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'expected_revision' => 1, 'confirm' => true]],
        ['operationRun', ['operation' => 'refund']],
        ['deliveryRetryNow', ['delivery' => $dead]],
        ['deliveriesRetry', ['code' => 'UNMAPPED_PRODUCT']],
        ['deliveriesWake', ['subject' => 'shop:order:1']],
    ] as [$operation, $args]) {
        $e = afinaMcpError($operation, $args + ['reason' => '   ']);
        expect($e->error)->toBe('invalid', $operation)->and($e->extra['errors'])->toHaveKey('reason');
    }

    expect(DB::table('afina_deliveries')->where('id', $dead)->value('status'))->toBe(DeliveryStatus::DEAD);
});

it('lists deliveries of an order with error code and translated remedy, 50 at most per page', function () {
    $event = afinaMcpEvent('813');
    afinaMcpDelivery($event, 'adolibarr.erp', ['status' => DeliveryStatus::DEAD, 'remedy' => 'aDolibarr::global.error_order_source_missing',
        'last_error' => 'PermanentIntegrationException: ORDER_SOURCE_MISSING: no sCommerce adapter. api_key=' . AFINA_MCP_MARKER]);
    $unknown = afinaMcpEvent('814');
    afinaMcpDelivery($unknown, 'adolibarr.erp', ['status' => DeliveryStatus::DEAD, 'remedy' => 'aDolibarr::global.error_not_there',
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 [product_sku:A-1]', 'error_code' => 'UNMAPPED_PRODUCT']);

    for ($i = 0; $i < 58; $i++) {
        afinaMcpEvent((string) (1000 + $i));
    }

    $order = afinaMcpCall(Tools\DeliveriesTool::class, ['order' => '813'])['data'];
    $byCode = afinaMcpOps()->deliveries(['code' => 'unmapped_product']);
    $page = afinaMcpOps()->deliveries(['limit' => 500]);
    $second = afinaMcpOps()->deliveries(['limit' => 50, 'page' => 2]);

    expect($order['total'])->toBe(1)
        ->and($order['deliveries'][0])->toMatchArray(['status' => 'dead', 'consumer' => 'adolibarr.erp', 'error_code' => 'ORDER_SOURCE_MISSING',
            'remedy' => 'Install sCommerce or fix the order source, then redeliver.', 'remedy_key' => 'aDolibarr::global.error_order_source_missing'])
        ->and($order['deliveries'][0]['event'])->toMatchArray(['type' => 'OrderCreated', 'entity' => 'order:813'])
        ->and($byCode['deliveries'][0]['remedy'])->toBe('aDolibarr::global.error_not_there')
        ->and($byCode['total'])->toBe(1)
        ->and(count($page['deliveries']))->toBe(Operations::PAGE_LIMIT)
        ->and($page)->toMatchArray(['total' => 60, 'limit' => 50, 'has_more' => true])
        ->and(count($second['deliveries']))->toBe(10)
        ->and($second['has_more'])->toBeFalse()
        ->and(afinaMcpError('deliveries', ['status' => 'lost'])->error)->toBe('invalid');
});

it('finds the capture of an order through its payment, as in "paid but not in the ERP"', function () {
    $payment = afinaMcpPayment($this->connection, '813');
    $capture = afinaMcpEvent('813', 'PaymentCaptured', 'payment', $payment);
    afinaMcpDelivery($capture, 'adolibarr.erp', ['status' => DeliveryStatus::DEAD,
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 [product_sku:A-1]']);
    afinaMcpEvent('813');
    afinaMcpEvent('900', 'PaymentCaptured', 'payment', afinaMcpPayment($this->connection, '900'));

    $found = afinaMcpOps()->deliveries(['order' => '813', 'event' => 'PaymentCaptured']);
    $all = afinaMcpOps()->deliveries(['order' => '813']);

    expect($found['total'])->toBe(1)
        ->and($found['deliveries'][0])->toMatchArray(['status' => 'dead', 'error_code' => 'UNMAPPED_PRODUCT'])
        ->and($found['deliveries'][0]['event'])->toMatchArray(['id' => $capture, 'entity' => 'payment:' . $payment])
        ->and($all['total'])->toBe(2);
});

it('shows one delivery with its actions and only the observe view of the event', function () {
    $event = afinaMcpEvent();
    $id = afinaMcpDelivery($event, 'adolibarr.erp', ['status' => DeliveryStatus::DEAD, 'remote_receipt' => json_encode(['secret' => AFINA_MCP_MARKER])]);
    // The consumer's own policy is `full`; the tool still shows the observe view.
    $this->app['config']->set('cms.settings.aFina.minimisation.recipients', ['adolibarr.erp' => ['mode' => 'full']]);
    $this->app->make(DeliveryOperations::class)->redeliver($id, 'mcp:5', 'first try');

    $show = afinaMcpCall(Tools\DeliveryShowTool::class, ['delivery' => $id])['data']['delivery'];

    expect($show['event']['view'])->toBe(['id' => $event, 'status' => 'paid', 'amount_minor' => 4990, 'currency' => 'EUR',
        'occurred_at' => '2026-12-06T09:00:00.000Z', 'environment' => 'live'])
        ->and($show['actions'][0])->toMatchArray(['action' => 'redeliver', 'from_status' => 'dead', 'actor' => 'mcp:5', 'reason' => 'first try'])
        ->and(afinaMcpError('deliveryShow', ['delivery' => '00000000-0000-4000-8000-000000000000'])->error)->toBe('not_found')
        ->and(afinaMcpError('deliveryShow', ['delivery' => 'nope'])->error)->toBe('invalid');
});

it('never puts a secret, raw payload, payment context or customer data into any answer', function () {
    CallPermissions::$destructive = true;
    $event = afinaMcpEvent('813');
    $dead = afinaMcpDelivery($event, 'adolibarr.erp', ['status' => DeliveryStatus::DEAD,
        'last_error' => 'RuntimeException: UNMAPPED_PRODUCT: token=' . AFINA_MCP_MARKER . ' [product_sku:A-1]',
        'remote_receipt' => json_encode(['password' => AFINA_MCP_MARKER])]);
    afinaMcpPayment($this->connection, '813');
    $this->app->make(MappingRepository::class)->put(new MappingChange('account', 'sales', ['code' => '701', 'api_token' => AFINA_MCP_MARKER],
        $this->connection->id(), 'live'));
    $this->app->make(OperationRegistry::class)->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $this->app->make(OperationHandlers::class)->register('mock', 'refund', new AfinaMcpRefundHandler());
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::REFUND]);

    $answers = [
        afinaMcpCall(Tools\HealthTool::class),
        afinaMcpCall(Tools\ConnectionsTool::class),
        afinaMcpCall(Tools\DeliveriesTool::class),
        afinaMcpCall(Tools\DeliveriesTool::class, ['order' => '813']),
        afinaMcpCall(Tools\DeliveryShowTool::class, ['delivery' => $dead]),
        afinaMcpCall(Tools\ConsumersTool::class),
        afinaMcpCall(Tools\MappingsTool::class, ['connection' => $this->connection->id()]),
        afinaMcpCall(Tools\PaymentsTool::class, ['order' => '813']),
        afinaMcpCall(Tools\OperationsTool::class),
        afinaMcpCall(Tools\OperationRunTool::class, ['connector' => 'mock', 'operation' => 'refund', 'reason' => 'customer asked', 'arguments' => ['amount_minor' => 100], 'confirm' => true]),
        afinaMcpCall(Tools\OperationRunTool::class, ['connector' => 'mock', 'operation' => 'refund', 'reason' => 'customer asked', 'arguments' => ['amount_minor' => 100, 'api_key' => AFINA_MCP_MARKER]]),
        afinaMcpCall(Tools\MappingsTool::class, ['connection' => 'missing']),
        afinaMcpCall(Tools\RetryTool::class, ['delivery' => $dead, 'reason' => 'mapping fixed']),
    ];

    expect($answers[2]['ok'])->toBeTrue()
        ->and($answers[1]['data']['connections'][0])->toMatchArray(['provider' => 'dolibarr', 'has_credentials' => true])
        ->and($answers[7]['data']['payments'][0])->toMatchArray(['status' => 'captured', 'captured_minor' => 4990, 'order' => ['source' => 'scommerce', 'type' => 'order', 'id' => '813']])
        ->and($answers[9]['data']['result']['refund_id'])->toBe('re_1')
        ->and($answers[10]['data']['error'])->toBe('invalid')
        ->and($answers[11]['data']['error'])->toBe('not_found');

    foreach ($answers as $i => $answer) {
        // toContain() takes needles only: a message there would be a second needle and hide the failure.
        expect(str_contains($answer['json'], AFINA_MCP_MARKER))->toBeFalse("answer {$i}")
            ->and(str_contains($answer['json'], 'evo-web-user'))->toBeFalse("answer {$i}")
            ->and(str_contains($answer['json'], $this->connection->publicId()))->toBeFalse("answer {$i}");
    }
});

it('lists the reason of the last status change and a live throttle window, never a passed one', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    $repository = $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class);
    $repository->transitionStatus($this->connection->id(), 'needs_reauth', 'invalid_grant', ['active']);
    $repository->throttle($this->connection->id(), new DateTimeImmutable('2026-12-07 11:00:00.500', new DateTimeZone('UTC')));
    afinaMcpAs(7, [Permissions::VIEW]);

    $live = afinaMcpCall(Tools\ConnectionsTool::class, ['status' => 'needs_reauth']);
    Carbon::setTestNow(Carbon::parse('2026-12-07 11:00:01', 'UTC'));
    $passed = afinaMcpCall(Tools\ConnectionsTool::class);

    expect($live['data']['connections'][0])->toMatchArray([
        'status' => 'needs_reauth',
        'status_reason' => 'invalid_grant',
        'status_changed_at' => '2026-12-07T10:00:00.000Z',
        'throttled_until' => '2026-12-07T11:00:00.500Z',
    ])
        ->and($passed['data']['connections'][0]['throttled_until'])->toBeNull()
        ->and($passed['data']['connections'][0]['status_reason'])->toBe('invalid_grant');
});

it('retries and ignores for the manager, recorded with the identity and reason', function () {
    $dead = afinaMcpDelivery(afinaMcpEvent('813'), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD]);
    $queued = afinaMcpDelivery(afinaMcpEvent('814'), 'adolibarr.erp', ['status' => DeliveryStatus::QUEUED]);

    $retried = afinaMcpCall(Tools\RetryTool::class, ['delivery' => $dead, 'reason' => 'mapping fixed'])['data'];
    $again = afinaMcpCall(Tools\RetryTool::class, ['delivery' => $dead, 'reason' => 'again'])['data'];
    $unconfirmed = afinaMcpError('ignore', ['delivery' => $queued, 'reason' => 'duplicate order']);
    $ignored = afinaMcpCall(Tools\IgnoreTool::class, ['delivery' => $queued, 'reason' => 'duplicate order', 'confirm' => true])['data'];

    expect($retried)->toBe(['delivery' => $dead, 'changed' => true, 'status' => 'queued'])
        ->and($again)->toBe(['delivery' => $dead, 'changed' => false, 'status' => 'queued'])
        ->and($unconfirmed->extra['errors'])->toHaveKey('confirm')
        ->and($ignored['status'])->toBe('ignored')
        ->and(DB::table('afina_delivery_actions')->orderBy('reason')->get(['action', 'actor_id', 'reason'])->map(fn ($r) => (array) $r)->all())->toBe([
            ['action' => 'retry_now', 'actor_id' => 'mcp:5', 'reason' => 'again'],
            ['action' => 'ignore', 'actor_id' => 'mcp:5', 'reason' => 'duplicate order'],
            ['action' => 'retry_now', 'actor_id' => 'mcp:5', 'reason' => 'mapping fixed'],
        ]);
});

it('pauses and resumes the history lane, resumes a live outage pause, and refuses a manual live pause', function () {
    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'adolibarr.erp', 'waits' => 5, 'deferred' => 0, 'reason' => 'inactive',
        'paused_at' => Carbon::now(), 'probe_at' => Carbon::now()->addMinutes(5)]);

    $consumers = afinaMcpCall(Tools\ConsumersTool::class)['data']['consumers'];
    $live = afinaMcpError('consumerPause', ['consumer' => 'adolibarr.erp', 'lane' => 'live', 'reason' => 'gateway down']);
    $paused = afinaMcpOps()->consumerPause(['consumer' => 'adolibarr.erp', 'reason' => 'catch-up slows the ERP']);
    $twice = afinaMcpError('consumerPause', ['consumer' => 'adolibarr.erp', 'reason' => 'again']);
    $history = afinaMcpOps()->consumerResume(['consumer' => 'adolibarr.erp', 'lane' => 'history', 'reason' => 'night']);
    $resumed = afinaMcpOps()->consumerResume(['consumer' => 'adolibarr.erp', 'reason' => 'service is back']);

    expect($consumers[0])->toMatchArray(['consumer' => 'adolibarr.erp', 'subscribed' => true, 'paused' => true, 'pause_reason' => 'inactive',
        'connection_id' => $this->connection->id(), 'next_probe_at' => '2026-12-06T10:05:00.000Z'])
        ->and($live->error)->toBe('refused')
        ->and($paused)->toMatchArray(['lane' => 'history', 'paused' => true])
        ->and($twice->error)->toBe('afina.conflict')
        ->and($history['lane'])->toBe('history')
        ->and($resumed['lane'])->toBe('live')
        ->and(DB::table('afina_consumer_pauses')->value('paused_at'))->toBeNull()
        ->and(afinaMcpOps()->consumers([])['consumers'][0]['recent_actions'][0]['actor'])->toBe('mcp:5');
});

it('shows the keys deliveries failed on and requeues them when the mapping is saved', function () {
    $dead = afinaMcpDelivery(afinaMcpEvent('813'), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD,
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 is not mapped. [product_sku:A-1]']);
    // What aDolibarr's requeueOnMapping does.
    $this->app->make(MappingRepository::class)->onSaved(function (MappingSaved $saved) use ($dead) {
        if (DB::table('afina_deliveries')->where('id', $dead)->value('status') === DeliveryStatus::DEAD) {
            $this->app->make(DeliveryOperations::class)->redeliver($dead, 'adolibarr', "Mapping {$saved->domain}:{$saved->sourceKey} saved.");
        }
    });

    $before = afinaMcpCall(Tools\MappingsTool::class, ['connection' => $this->connection->id()])['data'];
    $saved = afinaMcpCall(Tools\MappingSaveTool::class, ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1',
        'value' => '{"id": 17}', 'json' => true, 'reason' => 'owner gave the ERP id'])['data'];
    $replace = afinaMcpError('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '18', 'reason' => 'x']);
    $replaced = afinaMcpOps()->mappingSave(['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '18',
        'expected_revision' => 1, 'reason' => 'x']);

    expect($before['missing'])->toBe([['domain' => 'product_sku', 'key' => 'A-1', 'error_code' => 'UNMAPPED_PRODUCT', 'deliveries' => 1,
        'sample' => [$dead], 'mapped_now' => false]])
        ->and($saved)->toBe(['mapping' => ['domain' => 'product_sku', 'key' => 'A-1', 'source' => '', 'revision' => 1], 'requeued' => 1, 'still_dead' => 0])
        ->and($replace->error)->toBe('afina.conflict')
        ->and($replace->extra['current_revision'])->toBe(1)
        ->and($replaced['mapping']['revision'])->toBe(2)
        ->and(afinaMcpOps()->mappings(['connection' => $this->connection->id()])['mappings'][0]['value'])->toBe('18');
});

it('deletes a mapping only when confirmed, with a reason and the current revision, audited for the manager', function () {
    $repository = $this->app->make(MappingRepository::class);
    $repository->put(new MappingChange('product_sku', 'A-1', 17, $this->connection->id(), 'live'));
    $repository->put(new MappingChange('product_sku', 'A-1', 18, $this->connection->id(), 'live', expectedRevision: 1));
    $deleted = [];
    $repository->onDeleted(function (MappingDeleted $e) use (&$deleted) {
        $deleted[] = $e->actorId;
    });
    $args = ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'reason' => 'wrong ERP product'];

    $unconfirmed = afinaMcpError('mappingDelete', $args + ['expected_revision' => 2]);
    $noRevision = afinaMcpError('mappingDelete', $args + ['confirm' => true]);
    $stale = afinaMcpCall(Tools\MappingDeleteTool::class, $args + ['expected_revision' => 1, 'confirm' => true])['data'];
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);
    $viewer = afinaMcpError('mappingDelete', $args + ['expected_revision' => 2, 'confirm' => true]);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $done = afinaMcpCall(Tools\MappingDeleteTool::class, $args + ['expected_revision' => 2, 'confirm' => true])['data'];
    $again = afinaMcpError('mappingDelete', $args + ['expected_revision' => 3, 'confirm' => true]);

    expect($unconfirmed->extra['errors'])->toHaveKey('confirm')
        ->and($noRevision->extra['errors'])->toHaveKey('expected_revision')
        ->and($stale)->toMatchArray(['error' => 'afina.conflict', 'current_revision' => 2])
        ->and($viewer->error)->toBe('forbidden')
        ->and($done)->toBe(['mapping' => ['domain' => 'product_sku', 'key' => 'A-1', 'source' => '', 'revision' => 3, 'deleted' => true]])
        ->and($again->error)->toBe('not_found')
        ->and(afinaMcpOps()->mappings(['connection' => $this->connection->id()])['mappings'])->toBe([])
        ->and($deleted)->toBe(['mcp:5'])
        ->and(DB::table('afina_mapping_actions')->get(['action', 'actor_id', 'reason', 'revision'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['action' => 'delete', 'actor_id' => 'mcp:5', 'reason' => 'wrong ERP product', 'revision' => 3]]);

    Compat::$missing = ['DestructiveSite'];
    expect(afinaMcpError('mappingDelete', $args + ['expected_revision' => 3, 'confirm' => true])->error)->toBe('refused');
});

it('says the mapping was deleted when a delete listener fails after the commit', function () {
    $repository = $this->app->make(MappingRepository::class);
    $repository->put(new MappingChange('product_sku', 'A-1', 17, $this->connection->id(), 'live'));
    $repository->onDeleted(static fn () => throw new RuntimeException('listener down'));

    $e = afinaMcpError('mappingDelete', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1',
        'expected_revision' => 1, 'reason' => 'wrong id', 'confirm' => true]);

    expect($e->error)->toBe('afina.listener_failed')
        ->and($e->getMessage())->toContain('revision 2')
        ->and(DB::table('afina_mapping_actions')->count())->toBe(1);
});

it('lets the Administrator role through the view and manage checks like the eMCP gate, but not the money keys', function () {
    $this->app->make(OperationRegistry::class)->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $this->app->make(OperationHandlers::class)->register('mock', 'refund', new AfinaMcpRefundHandler());
    $dead = afinaMcpDelivery(afinaMcpEvent(), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD]);

    afinaMcpAs(9, [], 1);
    $health = afinaMcpCall(Tools\HealthTool::class);
    $retry = afinaMcpCall(Tools\RetryTool::class, ['delivery' => $dead, 'reason' => 'admin retry']);
    $refund = afinaMcpCall(Tools\OperationRunTool::class, ['connector' => 'mock', 'operation' => 'refund', 'reason' => 'x'])['data'];
    $listed = collect(afinaMcpOps()->operations([])['operations'])->keyBy('operation');
    afinaMcpAs(9, [], 2);
    $otherRole = afinaMcpCall(Tools\HealthTool::class)['data'];
    afinaMcpAs(0, [], 1);
    $nobody = afinaMcpCall(Tools\HealthTool::class)['data'];

    expect($health['ok'])->toBeTrue()
        ->and($retry['data'])->toBe(['delivery' => $dead, 'changed' => true, 'status' => 'queued'])
        ->and($refund['error'])->toBe('forbidden')
        ->and($listed['refund']['allowed_for_you'])->toBeFalse()
        ->and($otherRole['error'])->toBe('forbidden')
        ->and($nobody['error'])->toBe('forbidden');
});

it('filters deliveries by the stored error code and parses the code of older rows only for display', function () {
    afinaMcpDelivery(afinaMcpEvent('813'), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD,
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 [product_sku:A-1]', 'error_code' => 'UNMAPPED_PRODUCT']);
    $legacy = afinaMcpDelivery(afinaMcpEvent('814'), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD,
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU B-2 [product_sku:B-2] Remedy: map it']);

    $byCode = afinaMcpOps()->deliveries(['code' => 'UNMAPPED_PRODUCT']);
    $old = collect(afinaMcpOps()->deliveries([])['deliveries'])->firstWhere('id', $legacy);

    expect($byCode['total'])->toBe(1)
        ->and($byCode['deliveries'][0]['event']['entity'])->toBe('order:813')
        ->and($old)->toMatchArray(['error_code' => 'UNMAPPED_PRODUCT', 'remedy' => 'map it'])
        ->and(afinaMcpOps()->deliveries(['code' => 'ORDER_SOURCE_MISSING'])['total'])->toBe(0)
        ->and(afinaMcpError('deliveries', ['code' => 'NOT A CODE'])->error)->toBe('invalid');
});

it('runs an operation only within the class the manager may start and with the money key it needs', function () {
    CallPermissions::$destructive = true;
    $registry = $this->app->make(OperationRegistry::class);
    $registry->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $registry->register(new OperationDescriptor('payout', 'FINANCIAL_WRITE', 'payments.payout', 1, 'mock'));
    $registry->register(new OperationDescriptor('settle', 'FINANCIAL_WRITE', 'payments.settle', 1, 'mock', 'capture'));
    $registry->register(new OperationDescriptor('refund_by_name', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock'));
    $registry->register(new OperationDescriptor('close_books', 'IRREVERSIBLE', 'ledger.close', 1, 'mock'));
    $registry->register(new OperationDescriptor('sync', 'NORMAL_WRITE', 'customers.sync', 1, 'mock'));
    $registry->register(new OperationDescriptor('tag', 'NORMAL_WRITE', 'customers.tag', 1, 'mock'));
    $handler = new AfinaMcpRefundHandler();
    $this->app->make(OperationHandlers::class)->register('mock', 'refund', $handler);
    $this->app->make(OperationHandlers::class)->register('mock', 'payout', $handler);
    $this->app->make(OperationHandlers::class)->register('mock', 'close_books', $handler);
    $this->app->make(OperationHandlers::class)->register('mock', 'settle', $handler);
    $this->app->make(OperationHandlers::class)->register('mock', 'tag', $handler);
    $this->app->make(OperationHandlers::class)->register('mock', 'refund_by_name', $handler);
    $run = static fn (string $op, array $more = ['confirm' => true]) => afinaMcpCall(Tools\OperationRunTool::class, ['connector' => 'mock', 'operation' => $op, 'reason' => 'owner asked'] + $more)['data'];

    $withoutKey = $run('refund');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::REFUND, Permissions::CAPTURE]);
    $unconfirmed = $run('refund', ['arguments' => ['amount_minor' => 1250, 'card_token' => 'tok_secret_1'], 'confirm' => false]);
    $callsBeforeConfirm = count($handler->calls);
    $refund = $run('refund');
    $tag = $run('tag', []);
    $payout = $run('payout');
    $settle = $run('settle');
    $byName = $run('refund_by_name');
    $irreversible = $run('close_books');
    $noRunner = $run('sync');
    $unknown = $run('teleport');
    $listed = collect(afinaMcpOps()->operations([])['operations'])->keyBy('operation');

    expect($withoutKey)->toMatchArray(['error' => 'forbidden'])
        ->and($unconfirmed['error'])->toBe('invalid')
        ->and($unconfirmed['errors'])->toHaveKey('confirm')
        ->and($unconfirmed['message'])->toContain('mock:refund')->toContain('payments.refund')->toContain('refund')
        ->and($unconfirmed['message'])->toContain('"amount_minor":1250')->not->toContain('tok_secret_1')
        ->and($callsBeforeConfirm)->toBe(0)
        ->and($tag['result']['refund_id'])->toBe('re_1')
        ->and($refund['result'])->toBe(['refund_id' => 're_1', 'api_key' => '********'])
        ->and($handler->calls)->toBe([['refund', [], 'mcp:5', 'owner asked'], ['tag', [], 'mcp:5', 'owner asked'], ['settle', [], 'mcp:5', 'owner asked']])
        ->and($payout['error'])->toBe('refused')
        ->and($payout['message'])->toContain('does not declare')
        ->and($settle['result']['refund_id'])->toBe('re_1')
        ->and($byName['error'])->toBe('refused')
        ->and($irreversible['error'])->toBe('refused')
        ->and($noRunner['error'])->toBe('refused')
        ->and($unknown['error'])->toBe('not_found')
        ->and(count($unknown['candidates']))->toBe(7)
        ->and($listed['refund'])->toMatchArray(['permission' => 'afina_refund', 'runnable' => true, 'allowed_for_you' => true])
        ->and($listed['settle'])->toMatchArray(['permission' => 'afina_capture', 'runnable' => true])
        ->and($listed['refund_by_name'])->toMatchArray(['permission' => null, 'runnable' => false])
        ->and($listed['close_books'])->toMatchArray(['permission' => null, 'runnable' => false])
        ->and($listed['sync'])->toMatchArray(['permission' => 'afina_manage', 'runnable' => false]);
});

it('shows every argument of a money operation before confirm and refuses arguments too long to show whole', function () {
    CallPermissions::$destructive = true;
    $this->app->make(OperationRegistry::class)->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $handler = new AfinaMcpRefundHandler();
    $this->app->make(OperationHandlers::class)->register('mock', 'refund', $handler);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::REFUND]);
    $run = static fn (array $arguments, bool $confirm) => afinaMcpCall(Tools\OperationRunTool::class,
        ['connector' => 'mock', 'operation' => 'refund', 'reason' => 'owner asked', 'arguments' => $arguments, 'confirm' => $confirm])['data'];
    $note = trim(str_repeat('refund to the second account of the customer ', 6)) . ' end';
    $cyrillic = str_repeat('возврат ', 40) . 'конец';

    $shown = $run(['note' => $note, 'label' => $cyrillic, 'amount_minor' => 1250], false);
    $tooLong = $run(['note' => str_repeat('pad ', 300), 'amount_minor' => 1250, 'currency' => 'EUR'], true);

    expect(strlen($note))->toBeGreaterThan(100)
        ->and($shown['errors'])->toHaveKey('confirm')
        ->and($shown['message'])->toContain($note)->toContain(trim($cyrillic))->toContain('"amount_minor":1250')
        ->and($tooLong['error'])->toBe('refused')
        ->and($tooLong['message'])->toContain('too long')
        ->and($handler->calls)->toBe([]);
});

it('shows non-secret money operation arguments exactly as the handler receives them', function () {
    CallPermissions::$destructive = true;
    $this->app->make(OperationRegistry::class)->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $handler = new AfinaMcpRefundHandler();
    $this->app->make(OperationHandlers::class)->register('mock', 'refund', $handler);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::REFUND]);
    $run = static fn (array $arguments, bool $confirm) => afinaMcpCall(Tools\OperationRunTool::class,
        ['connector' => 'mock', 'operation' => 'refund', 'reason' => 'owner asked', 'arguments' => $arguments, 'confirm' => $confirm])['data'];
    $arguments = [
        'account_ref' => 'AB12CD34EF56GH78IJ90KL12MN34OP56QR78',
        'note' => "line one\n  indented\tcolumn   end ",
        'beneficiary' => ['iban_ref' => 'ZZ9988776655443322110099887766554433', 'name' => 'Jana  Novak'],
        'card_token' => 'tok_secret_1',
        'amount_minor' => 1250,
    ];
    $expected = json_encode(array_replace($arguments, ['card_token' => '********']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $shown = $run($arguments, false);
    $run($arguments, true);
    $received = $handler->calls[0][1];
    unset($received['card_token']);
    $visible = $arguments;
    unset($visible['card_token']);

    expect($shown['errors'])->toHaveKey('confirm')
        ->and($shown['message'])->toContain('with arguments ' . $expected . '.')->not->toContain('tok_secret_1')
        ->and($received)->toBe($visible)
        ->and($handler->calls[0][1]['card_token'])->toBe('tok_secret_1');
});

it('runs a money operation only through the destructive gate and leaves normal writes on the write gate', function () {
    $registry = $this->app->make(OperationRegistry::class);
    $registry->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $registry->register(new OperationDescriptor('tag', 'NORMAL_WRITE', 'customers.tag', 1, 'mock'));
    $handler = new AfinaMcpRefundHandler();
    $this->app->make(OperationHandlers::class)->register('mock', 'refund', $handler);
    $this->app->make(OperationHandlers::class)->register('mock', 'tag', $handler);
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE, Permissions::REFUND]);
    $run = static fn (string $op) => afinaMcpCall(Tools\OperationRunTool::class, ['connector' => 'mock', 'operation' => $op, 'reason' => 'owner asked', 'confirm' => true])['data'];

    $ungated = $run('refund');
    $tagUngated = $run('tag');
    Compat::$missing = ['DestructiveSite'];
    $oldEmcp = $run('refund');
    $tagOldEmcp = $run('tag');
    Compat::$missing = [];
    $callsBefore = count($handler->calls);
    CallPermissions::$destructive = true;
    $refund = $run('refund');

    expect($ungated['error'])->toBe('refused')
        ->and($ungated['message'])->toContain('mcp:destructive')
        ->and($oldEmcp['error'])->toBe('refused')
        ->and($oldEmcp['message'])->toContain('too old')
        ->and($tagUngated['result']['refund_id'])->toBe('re_1')
        ->and($tagOldEmcp['result']['refund_id'])->toBe('re_1')
        ->and($callsBefore)->toBe(2)
        ->and($refund['result']['refund_id'])->toBe('re_1')
        ->and(array_column($handler->calls, 0))->toBe(['tag', 'tag', 'refund']);
});

it('tells eMCP which calls spend money: a refund, not a capture or a normal write', function () {
    $registry = $this->app->make(OperationRegistry::class);
    $registry->register(new OperationDescriptor('refund', 'FINANCIAL_WRITE', 'payments.refund', 1, 'mock', 'refund'));
    $registry->register(new OperationDescriptor('capture', 'FINANCIAL_WRITE', 'payments.capture', 1, 'mock', 'capture'));
    $registry->register(new OperationDescriptor('move', 'FINANCIAL_WRITE', 'payments.move', 1, 'mock'));
    $registry->register(new OperationDescriptor('tag', 'NORMAL_WRITE', 'customers.tag', 1, 'mock'));
    $registry->register(new OperationDescriptor('mixed', 'NORMAL_WRITE', 'orders.mixed', 1, 'mock'));
    $registry->register(new OperationDescriptor('mixed', 'FINANCIAL_WRITE', 'payments.mixed', 1, 'mock', 'refund'));
    $spends = static fn (mixed $operation, mixed $connector = 'mock', array $more = []) => Tools\OperationRunTool::spends(['connector' => $connector, 'operation' => $operation] + $more);

    expect($spends('refund'))->toBeTrue()
        ->and($spends(' refund ', ' mock '))->toBeTrue()
        ->and($spends('move'))->toBeTrue()
        ->and($spends('mixed', 'mock', ['scope' => 'orders.mixed']))->toBeTrue()
        ->and($spends('capture'))->toBeFalse()
        ->and($spends('tag'))->toBeFalse()
        ->and($spends('refund', 'other'))->toBeFalse()
        ->and($spends(['refund']))->toBeFalse()
        ->and(Tools\OperationRunTool::spends([]))->toBeFalse();

    $marked = array_values(array_filter((new Elcreator\aFina\Mcp\ToolProvider())->tools(), static fn (string $class) => is_subclass_of($class, EvolutionCMS\eMCP\Contracts\SpendsMoney::class)));
    sort($marked);
    expect($marked)->toBe([Tools\OperationRunTool::class, Tools\RefundRequestApproveTool::class]);
});

it('refuses writes on an eMCP that cannot gate them', function () {
    $dead = afinaMcpDelivery(afinaMcpEvent(), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD]);

    Compat::$missing = ['DestructiveSite'];
    expect(afinaMcpError('ignore', ['delivery' => $dead, 'reason' => 'x', 'confirm' => true])->error)->toBe('refused')
        ->and(afinaMcpOps()->redeliver(['delivery' => $dead, 'reason' => 'x'])['status'])->toBe('queued');

    Compat::$missing = ['WritesSite'];
    expect(afinaMcpError('redeliver', ['delivery' => $dead, 'reason' => 'x'])->error)->toBe('refused');
});

it('reports health: workers, queue, lag, pauses, recent errors and optional parts', function () {
    afinaMcpDelivery(afinaMcpEvent(), 'adolibarr.erp', ['status' => DeliveryStatus::DEAD, 'completed_at' => Carbon::now(),
        'last_error' => 'PermanentIntegrationException: ORDER_SOURCE_MISSING: no adapter']);
    afinaMcpEvent('814');
    DB::table('afina_heartbeats')->insert(['worker' => 'afina:deliver', 'host' => 'web-1', 'pid' => 10, 'beat_at' => Carbon::now()->subSeconds(30),
        'stats' => json_encode(['claimed' => 2, 'note' => 'x'])]);
    afinaAdvance(60);

    $health = afinaMcpCall(Tools\HealthTool::class)['data'];

    expect($health['queue'])->toMatchArray(['queued' => 1, 'dead' => 1])
        ->and($health['lag_seconds'])->toBe(60)
        ->and($health['workers'])->toBe([['worker' => 'afina:deliver', 'beat_at' => '2026-12-06T09:59:30.000Z', 'age_seconds' => 90, 'stale' => false, 'stats' => ['claimed' => 2]]])
        // The real worker names are 'deliver' and 'jobs'; this row is another worker's.
        ->and($health['worker_state'])->toBe(['deliver' => 'never', 'jobs' => 'never'])
        ->and($health['errors'])->toMatchArray(['dead' => 1, 'by_code' => ['ORDER_SOURCE_MISSING' => 1], 'by_consumer' => ['adolibarr.erp' => 1]])
        ->and($health['scommerce'])->toBe(['adapter' => false, 'payment_methods' => false])
        ->and($health['finance'])->toBeTrue()
        ->and($health['version'])->toBeString()
        ->and($health['remote_transport'])->toBeFalse()
        ->and($health['secret'])->toBe('file');
});

// ---------------------------------------------------------------------------
// Registration and the protocol contract, against the eMCP / Laravel MCP stand-ins.
// ---------------------------------------------------------------------------

/** @return array<class-string, ReflectionClass> every tool class under src/Mcp/Tools */
function afinaMcpToolClasses(): array
{
    $out = [];

    foreach (glob(afinaPath('src/Mcp/Tools/*.php')) as $file) {
        $class = 'Elcreator\\aFina\\Mcp\\Tools\\' . basename($file, '.php');
        $out[$class] = new ReflectionClass($class);
    }

    return $out;
}

it('registers the provider with eMCP on boot, sCommerce and personal data tools only when active', function () {
    $this->app->singleton(ToolRegistry::class);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $tools = $this->app->make(ToolRegistry::class)->toolsFor('content');
    $all = array_keys(afinaMcpToolClasses());

    expect($tools)->toBe(ToolProvider::CORE)
        ->and($this->app->make(ToolRegistry::class)->rejected)->toBe([])
        ->and(array_values(array_diff($all, [...ToolProvider::CORE, ...ToolProvider::SCOMMERCE, ...ToolProvider::SCOMMERCE_ORDERS, ...ToolProvider::SUBJECT])))->toBe([]);

    $this->app['config']->set('cms.settings.aFina.mcp.subject_tools', true);
    $this->app['config']->set('cms.settings.aFina.mcp.server', 'shop');

    expect((new ToolProvider())->tools())->toBe([...ToolProvider::CORE, ...ToolProvider::SUBJECT])
        ->and((new ToolProvider())->server())->toBe('shop');
});

it('stays off when the site turns MCP off', function () {
    $this->app['config']->set('cms.settings.aFina.mcp.enabled', false);
    $this->app->singleton(ToolRegistry::class);
    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->make(ToolRegistry::class)->tools)->toBe([]);
});

it('loads no MCP class on a site without eMCP', function () {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(afinaPath('tests/Support/no-emcp.php')) . ' 2>&1', $out, $code);

    expect($code)->toBe(0)
        ->and(implode("\n", $out))->toBe('[]');
});

it('loads the tools on an eMCP without the extension contracts, but would refuse writes there', function () {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(afinaPath('tests/Support/old-emcp.php')) . ' 2>&1', $out, $code);

    expect($code)->toBe(0)
        ->and(json_decode(implode("\n", $out), true))->toBe([
            'missing' => ['WritesSite', 'DestructiveSite', 'RequiresPermission', 'HasDefinitionRevision', 'SpendsMoney'],
            'declared' => true,
            'writes' => false,
            'destructive' => false,
        ]);
});

it('names every tool afina.*, gates it by permission and marks writes and destructive calls', function () {
    $writes = ['ConsumerPauseTool', 'ConsumerResumeTool', 'MappingSaveTool', 'OperationRunTool', 'PaymentMethodAddTool', 'IgnoreTool', 'SubjectEraseTool', 'SubjectReviewKeepTool', 'SubjectReviewEraseTool',
        'MappingDeleteTool', 'RetryTool', 'RetryCodeTool', 'WakeTool', 'ScommerceBackfillTool', 'ConnectionSaveTool', 'ConnectionTestTool',
        'RefundRequestApproveTool', 'RefundRequestRejectTool', 'ReviewActTool', 'ReviewProposeTool', 'BuyerMailProposeTool', 'PaymentCancelTool', 'ExternalMoneyReportTool',
        'SettingApplyTool', 'SettingPlanTool', 'SettingCancelTool', 'SettingRevertTool', 'ObligationFulfilTool', 'ObligationReopenTool', 'AdviceRecordTool', 'AdviceAskTool', 'AdviceReviewTool'];
    $destructive = ['IgnoreTool', 'SubjectEraseTool', 'SubjectReviewEraseTool', 'MappingDeleteTool', 'ScommerceBackfillTool', 'RefundRequestApproveTool', 'RefundRequestRejectTool', 'ReviewActTool',
        'PaymentCancelTool', 'ExternalMoneyReportTool'];
    $refund = ['RefundRequestApproveTool', 'RefundRequestRejectTool'];
    $capture = ['ExternalMoneyReportTool'];
    $additive = ['ConsumerPauseTool', 'ConsumerResumeTool', 'PaymentMethodAddTool', 'RetryTool', 'RetryCodeTool', 'WakeTool', 'ConnectionTestTool', 'ObligationFulfilTool', 'ObligationReopenTool', 'AdviceRecordTool', 'AdviceAskTool'];
    $manage = [...array_diff($writes, $refund, $capture), 'SubjectFindTool', 'SubjectExportTool', 'SubjectReviewTool', 'SubjectReviewRowTool', 'ConnectionChoicesTool', 'SettingPreviewTool', 'SettingHistoryTool', 'ProfileListTool', 'AdviceAnswersTool'];
    $names = [];

    foreach (afinaMcpToolClasses() as $class => $reflection) {
        $short = $reflection->getShortName();
        $tool = new $class();
        $name = $reflection->getAttributes(Name::class)[0]->newInstance()->value;
        $names[] = $name;
        $annotations = $tool->annotations();

        expect($name)->toMatch('/^afina\.(health|([a-z_]+\.)+(list|list_choices|get|find|export|add|save|delete|erase|keep|test|run|pause|resume|retry|retry_by_code|wake|ignore|approve|reject|cancel|act|propose|preview|apply|plan|revert|history|fulfil|reopen|record|report|ask|answers|review))$/')
            ->and(array_intersect(explode('.', $name), ['connections', 'consumers', 'deliveries', 'documents', 'mappings', 'operations', 'payments', 'refund_requests', 'reviews', 'obligations']))->toBe([], $name)
            ->and($tool)->toBeInstanceOf(AfinaTool::class)
            ->and($class::permission())->toBe(in_array($short, $refund, true) ? Permissions::REFUND : (in_array($short, $capture, true) ? Permissions::CAPTURE
                : (in_array($short, $manage, true) ? Permissions::MANAGE : Permissions::VIEW)), $short)
            ->and($tool instanceof WritesSite)->toBe(in_array($short, $writes, true), $short)
            ->and($tool instanceof DestructiveSite)->toBe(in_array($short, $destructive, true), $short)
            ->and($tool->definitionRevision())->toBe(Operations::revision());

        if (in_array($short, $destructive, true)) {
            expect($class::reversible())->toBeFalse();
        }

        if (!in_array($short, $writes, true)) {
            expect($annotations)->toBe(['readOnlyHint' => true], $short);
        } elseif (in_array($short, $additive, true)) {
            expect($annotations['destructiveHint'] ?? null)->toBeFalse($short);
        } else {
            expect($annotations)->not->toHaveKey('destructiveHint');
        }

        foreach ($tool->schema(new SchemaRecorder()) as $field => $spec) {
            expect($spec->spec['description'] ?? '')->not->toBe('', "{$short}.{$field}")
                ->and($field)->not->toBeIn(['user', 'user_id', 'owner_id', 'actor', 'actor_id']);
        }
    }

    expect(count(array_unique($names)))->toBe(58)
        ->and(Operations::revision())->toStartWith('afina-');
});

it('documents confirm on the operation run tool as an optional flag for money operations', function () {
    $confirm = (new Tools\OperationRunTool())->schema(new SchemaRecorder())['confirm']->spec;

    expect($confirm)->toMatchArray(['type' => 'boolean', 'required' => false])
        ->and($confirm['description'])->toContain('money');
});

it('answers a refusal as a ToolError result an agent can branch on', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);

    $result = afinaMcpCall(Tools\RetryTool::class, ['delivery' => '00000000-0000-4000-8000-000000000000', 'reason' => 'x']);
    $missing = afinaMcpCall(Tools\MappingsTool::class, ['connection' => 'nope']);

    expect($result['ok'])->toBeFalse()
        ->and($result['data'])->toBe(['ok' => false, 'error' => 'forbidden', 'message' => 'The manager lacks the permission afina_manage.', 'status' => 403])
        ->and($missing['data']['candidates'])->toBe([['id' => $this->connection->id(), 'title' => 'dolibarr live acct_dolibarr']]);
});

it('lists queued jobs of types without a handler in health', function () {
    $registry = new \Elcreator\aFina\Jobs\JobHandlerRegistry();
    $registry->register('test.sync', new class implements \Elcreator\aFina\Jobs\JobHandlerInterface {
        public function execute(\Elcreator\aFina\Jobs\JobRequest $request, \Elcreator\aFina\Jobs\JobRuntime $runtime): \Elcreator\aFina\Jobs\JobOutcome
        {
            return \Elcreator\aFina\Jobs\JobOutcome::succeeded();
        }
    });
    (new \Elcreator\aFina\Jobs\DatabaseTaskQueue($registry))->enqueue(new \Elcreator\aFina\Jobs\JobRequest(
        'test.sync', 1, ['v' => 1], new \Elcreator\aFina\Jobs\ExecutionContext('shop', '', 'live'), 'k', '', new \Elcreator\aFina\Jobs\RetryPolicy(3, 10, 100),
    ));

    // The app registry does not know the type: its package is off.
    expect(afinaMcpOps()->health([])['jobs_unhandled'])->toBe(['test.sync' => 1]);

    // A job stuck running on an expired lease counts too; a live lease does not.
    $table = \Illuminate\Support\Facades\DB::table('afina_jobs');
    $table->update(['status' => 'running', 'lease_until' => \Carbon\Carbon::now()->addMinutes(5)]);
    expect(afinaMcpOps()->health([])['jobs_unhandled'])->toBe([]);
    $table->update(['lease_until' => \Carbon\Carbon::now()->subMinute()]);
    expect(afinaMcpOps()->health([])['jobs_unhandled'])->toBe(['test.sync' => 1]);
    $table->update(['status' => 'queued', 'lease_until' => null]);

    Container::getInstance()->instance(\Elcreator\aFina\Jobs\JobHandlerRegistry::class, $registry);

    expect(afinaMcpOps()->health([])['jobs_unhandled'])->toBe([]);
});
