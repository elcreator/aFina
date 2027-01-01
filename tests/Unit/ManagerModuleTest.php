<?php

require_once __DIR__ . '/../manager.php';

use Carbon\Carbon;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Manager\ModuleController;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Transport\EventBatch;
use Elcreator\aFina\Transport\RemoteTransportInterface;
use Elcreator\aFina\Transport\TransportAcknowledgement;
use Elcreator\aFina\Transport\TransportCapabilities;
use Elcreator\aFina\Transport\TransportHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The manager module: thin pages over the shared operations. Who sees what, that nothing secret
 * or personal reaches a page, that every change goes through the same audited operations as the
 * agent tools, and that the core's CSRF check guards every change.
 */

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->connection = afinaMcpConnection();
    $this->app->make(SubscriptionRegistry::class)->subscribe('adolibarr.erp', ['OrderCreated', 'PaymentCaptured'], $this->connection->id());

    $this->event = afinaMcpEvent('813');
    $this->dead = afinaMcpDelivery($this->event, 'adolibarr.erp', [
        'status' => DeliveryStatus::DEAD, 'remedy' => 'aDolibarr::global.error_order_source_missing', 'error_code' => 'UNMAPPED_PRODUCT', 'completed_at' => Carbon::now(),
        'last_error' => 'PermanentIntegrationException: UNMAPPED_PRODUCT: SKU A-1 [product_sku:A-1] api_key=' . AFINA_MCP_MARKER,
    ]);
    $this->payment = afinaMcpPayment($this->connection, '813');
    DB::table('afina_external_refs')->insert([
        'id' => (string) Str::uuid(), 'provider' => 'dolibarr', 'connection_id' => $this->connection->id(), 'environment' => 'live', 'source' => 'scommerce',
        'entity_type' => 'order', 'local_type' => 'order', 'local_id' => '813', 'external_id' => '4711', 'role' => '',
        'metadata' => json_encode(['customer_email' => AFINA_MCP_MARKER . '@example.com']), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $this->app->make(MappingRepository::class)->put(new MappingChange('tax', 'vat20', '7', $this->connection->id(), 'live'));
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaManagerTabs(): array
{
    return [
        ['tab' => 'overview'], ['tab' => 'setup'], ['tab' => 'connections'], ['tab' => 'deliveries'], ['tab' => 'mappings'], ['tab' => 'payments'], ['tab' => 'documents'], ['tab' => 'issuers'], ['tab' => 'settings'], ['tab' => 'consumers'],
        ['tab' => 'deliveries', 'status' => 'dead', 'order' => '813'],
    ];
}

it('renders every tab for a viewer without a secret or personal data on any of them', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $pages = [];

    foreach ([...afinaManagerTabs(), ['tab' => 'deliveries', 'delivery' => $this->dead]] as $query) {
        $response = afinaManagerGet($query);
        expect($response->getStatusCode())->toBe(200, json_encode($query));
        $pages[$query['tab'] . (isset($query['delivery']) ? ':show' : '')] = (string) $response->getContent();
    }

    foreach ($pages as $tab => $html) {
        foreach ([AFINA_MCP_MARKER, 'erp.example.test', 'aFina::global.', '{{'] as $needle) {
            expect(str_contains($html, $needle))->toBeFalse("{$tab}: {$needle}");
        }
    }

    expect($pages['connections'])->toContain('dolibarr')->toContain('Present')
        ->and($pages['deliveries'])->toContain('Install sCommerce or fix the order source, then redeliver.')->toContain('UNMAPPED_PRODUCT')
        ->and($pages['deliveries:show'])->toContain('Event as observers see it')
        ->and($pages['mappings'])->toContain('product_sku')->toContain('vat20')
        ->and($pages['payments'])->toContain('49.90 EUR')->toContain('4711')->toContain('pi_demo_1')
        ->and($pages['consumers'])->toContain('adolibarr.erp')
        ->and($pages['overview'])->toContain('UNMAPPED_PRODUCT');
});

it('names the external event service on the overview only while one is enabled', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $without = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    $this->app->instance(RemoteTransportInterface::class, new class () implements RemoteTransportInterface {
        public function capabilities(): TransportCapabilities
        {
            return new TransportCapabilities(true);
        }

        public function push(EventBatch $batch): TransportAcknowledgement
        {
            return TransportAcknowledgement::inactive();
        }

        public function health(): TransportHealth
        {
            return TransportHealth::disabled();
        }
    });
    $with = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    expect($without)->toContain('Encryption key')
        ->not->toContain('external service')
        ->not->toContain('Hosted transport')
        ->and($with)->toContain('Events are also sent to an external service');
});

it('shows a viewer no action and refuses every change from them with nothing changed', function () {
    afinaMcpAs(7, [Permissions::VIEW]);

    foreach (afinaManagerTabs() as $query) {
        $html = (string) afinaManagerGet($query)->getContent();
        expect(str_contains($html, 'method="post"'))->toBeFalse($query['tab'])
            ->and($html)->toContain('Read only');
    }

    foreach ([
        ['redeliver', ['delivery' => $this->dead, 'reason' => 'retry']],
        ['ignore', ['delivery' => $this->dead, 'reason' => 'dup', 'confirm' => '1']],
        ['mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'x']],
        ['mappingDelete', ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'vat20', 'expected_revision' => '1', 'reason' => 'x', 'confirm' => '1']],
        ['consumerPause', ['consumer' => 'adolibarr.erp', 'reason' => 'x']],
        ['consumerResume', ['consumer' => 'adolibarr.erp', 'lane' => 'live', 'reason' => 'x']],
        ['paymentMethodAdd', ['connection' => $this->connection->id(), 'method' => 'card', 'reason' => 'x']],
        ['backfillStart', ['reason' => 'x', 'confirm' => '1']],
        ['backfillCancel', ['reason' => 'x']],
    ] as [$action, $fields]) {
        $response = afinaManagerPost($action, $fields);
        expect($response->getStatusCode())->toBe(403, $action)
            ->and((string) $response->getContent())->toContain('Not allowed.');
    }

    expect(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::DEAD)
        ->and(DB::table('afina_delivery_actions')->count())->toBe(0)
        ->and(DB::table('afina_mappings')->where('tombstone', false)->count())->toBe(1)
        ->and(DB::table('afina_consumer_pauses')->whereNotNull('history_paused_at')->count())->toBe(0);
});

it('lets nobody without afina_view or without a manager session in', function () {
    afinaMcpAs(7, ['afina_refund']);
    $denied = afinaManagerGet(['tab' => 'deliveries']);

    afinaMcpAs(0, [Permissions::VIEW, Permissions::MANAGE]);
    $anonymous = afinaManagerGet();
    $post = afinaManagerPost('redeliver', ['delivery' => $this->dead, 'reason' => 'x', 'user_id' => AFINA_MCP_MANAGER]);

    expect($denied->getStatusCode())->toBe(403)
        ->and((string) $denied->getContent())->toContain('View aFina')->not->toContain('UNMAPPED_PRODUCT')
        ->and($anonymous->getStatusCode())->toBe(403)
        ->and($post->getStatusCode())->toBe(403)
        ->and(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::DEAD);
});

it('shows the reason of the last status change and a live throttle window on the connections tab, read only', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    $repository = $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class);
    $repository->transitionStatus($this->connection->id(), 'needs_reauth', 'invalid_grant', ['active']);
    $repository->throttle($this->connection->id(), new DateTimeImmutable('2026-12-07 11:00:00', new DateTimeZone('UTC')));

    afinaMcpAs(7, [Permissions::VIEW]);
    $html = (string) afinaManagerGet(['tab' => 'connections'])->getContent();

    expect($html)->toContain('Reason: invalid_grant')
        ->toContain('Since 2026-12-07 10:00:00 UTC')
        ->toContain('Rate-limited until 2026-12-07 11:00:00 UTC')
        ->and(str_contains($html, 'method="post"'))->toBeFalse();

    Carbon::setTestNow(Carbon::parse('2026-12-07 11:00:01', 'UTC'));

    expect((string) afinaManagerGet(['tab' => 'connections'])->getContent())->toContain('Reason: invalid_grant')->not->toContain('Rate-limited until');

    afinaMcpAs(7, ['afina_refund']);

    expect(afinaManagerGet(['tab' => 'connections'])->getStatusCode())->toBe(403);
});

it('returns the connector check details redacted and bounded, and shows them on the edit panel', function () {
    $repository = $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class);
    $admin = fn () => new \Elcreator\aFina\Admin\ConnectionAdmin($this->app, new \Elcreator\aFina\Admin\Access(7), null);
    $id = $this->connection->id();

    // An old record without checks gives an empty map.
    $repository->recordCheck($id, ['status' => 'active', 'checked' => true, 'message' => 'ok'], null);
    expect($admin()->view($repository->get($id))['last_check']['checks'])->toBe([]);

    $many = [];
    for ($i = 0; $i < 30; $i++) {
        $many['z' . $i] = $i;
    }
    $repository->recordCheck($id, ['status' => 'active', 'checked' => true, 'message' => 'ok', 'checks' => [
        'webhook_url' => 'https://shop.example.test/webhooks/kofi', 'intake' => 'missing', 'flag' => true, 'none' => null,
        'long' => str_repeat('x', 900), 'nested' => ['a'], 0 => 'skipped',
    ] + $many], null);

    $checks = $admin()->view($repository->get($id))['last_check']['checks'];

    expect($checks)->toHaveCount(20)
        ->and($checks['webhook_url'])->toBe('https://shop.example.test/webhooks/kofi')
        ->and($checks['flag'])->toBeTrue()
        ->and($checks['none'])->toBeNull()
        ->and(strlen($checks['long']))->toBeLessThanOrEqual(500)
        ->and($checks)->not->toHaveKey('nested');

    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE]);
    $html = (string) afinaManagerGet(['tab' => 'connections', 'edit' => $id])->getContent();

    expect($html)->toContain('Check details')->toContain('webhook_url')->toContain('https://shop.example.test/webhooks/kofi');

    $repository->recordCheck($id, ['status' => 'active', 'checked' => true, 'message' => 'ok'], null);

    expect((string) afinaManagerGet(['tab' => 'connections', 'edit' => $id])->getContent())->not->toContain('Check details');
});

it('answers the check details with a saved connection', function () {
    afinaMcpAs(7, [Permissions::MANAGE]);
    $admin = new \Elcreator\aFina\Admin\ConnectionAdmin($this->app, new \Elcreator\aFina\Admin\Access(7), null);
    $answer = new ReflectionMethod($admin, 'answer');
    $check = new \Elcreator\aFina\Connections\ConnectionCheck('active', 'ok', ['webhook_url' => 'https://x.test/h', 'k' => 'Bearer abcdefghijklmnopqrstuvwxyz0123456789']);
    $out = $answer->invoke($admin, new \Elcreator\aFina\Connections\ConnectionSaved($this->connection, $check, []));

    expect($out['check']['checks']['webhook_url'])->toBe('https://x.test/h')
        ->and($out['check']['checks']['k'])->not->toContain('abcdefghijklmnopqrstuvwxyz0123456789');
});

it('masks values under secret-like check keys but keeps status words and flags', function () {
    afinaMcpAs(7, [Permissions::MANAGE]);
    $admin = new \Elcreator\aFina\Admin\ConnectionAdmin($this->app, new \Elcreator\aFina\Admin\Access(7), null);
    $answer = new ReflectionMethod($admin, 'answer');
    $check = new \Elcreator\aFina\Connections\ConnectionCheck('active', 'ok', [
        'api_key' => 'sk_live_short1', 'Token' => 'abc123', 'client_secret' => 'hunter2', 'pin_password' => 4242,
        'token' => 'missing', 'signature' => 'Invalid', 'auth' => 'needs_reauth', 'credentials' => true, 'access_key' => null,
        'webhook_url' => 'https://x.test/h', 'empty_secret' => '',
    ]);
    $checks = $answer->invoke($admin, new \Elcreator\aFina\Connections\ConnectionSaved($this->connection, $check, []))['check']['checks'];

    expect($checks['api_key'])->toBe(SecretMask::MASK)
        ->and($checks['Token'])->toBe(SecretMask::MASK)
        ->and($checks['client_secret'])->toBe(SecretMask::MASK)
        ->and($checks['pin_password'])->toBe(SecretMask::MASK)
        ->and($checks['token'])->toBe('missing')
        ->and($checks['signature'])->toBe('Invalid')
        ->and($checks['auth'])->toBe('needs_reauth')
        ->and($checks['credentials'])->toBeTrue()
        ->and($checks['access_key'])->toBeNull()
        ->and($checks['empty_secret'])->toBe('')
        ->and($checks['webhook_url'])->toBe('https://x.test/h');
});

it('gives the Administrator role the actions without an explicit grant, never refund or capture', function () {
    afinaMcpAs(9, [], 1);
    $html = (string) afinaManagerGet(['tab' => 'deliveries'])->getContent();

    expect($html)->toContain('deliveries/redeliver')->toContain('deliveries/ignore')
        ->and($html)->not->toMatch('/refund|capture/i');
});

it('redelivers through the shared operations, audited as manager:<id>, and returns to the filtered tab', function () {
    $response = afinaManagerPost('redeliver', ['delivery' => $this->dead, 'reason' => 'mapping fixed', 'return' => 'status=dead&consumer=adolibarr.erp&evil=1']);
    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($response->getStatusCode())->toBe(303)
        ->and(parse_url($location, PHP_URL_PATH))->toBe('/modules/' . md5('aFina'))
        ->and($query)->toBe(['tab' => 'deliveries', 'consumer' => 'adolibarr.erp', 'status' => 'dead', 'notice' => 'redelivered'])
        ->and(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::QUEUED)
        ->and((array) DB::table('afina_delivery_actions')->first(['action', 'actor_id', 'reason']))
        ->toBe(['action' => 'redeliver', 'actor_id' => 'manager:5', 'reason' => 'mapping fixed'])
        ->and((string) afinaManagerGet($query)->getContent())->toContain('The delivery is queued again.');
});

it('closes a delivery without delivery only after confirmation, with translated refusals', function () {
    $unconfirmed = afinaManagerPost('ignore', ['delivery' => $this->dead, 'reason' => 'duplicate order']);
    $noReason = afinaManagerPost('ignore', ['delivery' => $this->dead, 'reason' => ' ', 'confirm' => '1']);

    expect($unconfirmed->getStatusCode())->toBe(422)
        ->and((string) $unconfirmed->getContent())->toContain('Tick the confirmation: this cannot be undone.')->not->toContain('confirm=true')
        ->and((string) $noReason->getContent())->toContain('Enter a reason; it is kept in the audit trail.')
        ->and(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::DEAD);

    $done = afinaManagerPost('ignore', ['delivery' => $this->dead, 'reason' => 'duplicate order', 'confirm' => '1']);

    expect($done->getStatusCode())->toBe(303)
        ->and(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::IGNORED)
        ->and(DB::table('afina_delivery_actions')->value('actor_id'))->toBe('manager:5');
});

it('saves and deletes mappings by revision, audited as manager:<id>', function () {
    $saved = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => '17', 'reason' => 'ERP product 17']);
    $location = (string) $saved->headers->get('Location');
    $repository = $this->app->make(MappingRepository::class);
    $row = DB::table('afina_mappings')->where('domain', 'product_sku')->first();

    expect($saved->getStatusCode())->toBe(303)
        ->and($location)->toContain('tab=mappings')->toContain('notice=mapping_saved')
        ->and(json_decode((string) $row->metadata, true))->toMatchArray(['saved_by' => 'manager:5', 'reason' => 'ERP product 17']);

    // Replacing needs the revision the page showed; a stale one is a conflict.
    $stale = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'vat20', 'value' => '8', 'reason' => 'x', 'expected_revision' => '9']);
    $blind = afinaManagerPost('mappingSave', ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'vat20', 'value' => '8', 'reason' => 'x']);
    $unconfirmed = afinaManagerPost('mappingDelete', ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'vat20', 'expected_revision' => '1', 'reason' => 'wrong']);
    $deleted = afinaManagerPost('mappingDelete', ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'vat20', 'expected_revision' => '1', 'reason' => 'wrong', 'confirm' => '1']);

    expect($stale->getStatusCode())->toBe(409)
        ->and((string) $stale->getContent())->toContain('This changed in the meantime.')->toContain('now revision 1')->not->toContain('call again')
        ->and($blind->getStatusCode())->toBe(409)
        ->and($unconfirmed->getStatusCode())->toBe(422)
        ->and($deleted->getStatusCode())->toBe(303)
        ->and((array) DB::table('afina_mapping_actions')->first(['action', 'actor_id', 'reason']))->toBe(['action' => 'delete', 'actor_id' => 'manager:5', 'reason' => 'wrong'])
        ->and($repository->list($this->connection->id(), 'live'))->toHaveCount(1);
});

it('pauses and resumes the history lane and resumes live, audited as manager:<id>', function () {
    $paused = afinaManagerPost('consumerPause', ['consumer' => 'adolibarr.erp', 'reason' => 'month end', 'lane' => 'live']);

    expect($paused->getStatusCode())->toBe(303)
        ->and(DB::table('afina_consumer_pauses')->where('consumer_id', 'adolibarr.erp')->value('history_paused_at'))->not->toBeNull();

    afinaAdvance(1);
    $resumed = afinaManagerPost('consumerResume', ['consumer' => 'adolibarr.erp', 'lane' => 'history', 'reason' => 'done']);
    $actions = DB::table('afina_delivery_actions')->orderBy('created_at')->get(['actor_id', 'reason'])->map(fn ($r) => (array) $r)->all();
    $html = (string) afinaManagerGet(['tab' => 'consumers'])->getContent();

    expect($resumed->getStatusCode())->toBe(303)
        ->and($actions)->toBe([['actor_id' => 'manager:5', 'reason' => 'month end'], ['actor_id' => 'manager:5', 'reason' => 'done']])
        ->and($html)->toContain('month end')->toContain('manager:5');
});

it('shows a live lane that retries after errors as retrying, not as running or paused', function () {
    $lane = static fn () => afinaMcpOps()->consumers([])['consumers'][0];
    $before = [$lane()['live_retrying'], (string) afinaManagerGet(['tab' => 'consumers'])->getContent()];
    afinaMcpDelivery(afinaMcpEvent('814'), 'adolibarr.erp', ['status' => DeliveryStatus::RETRY, 'attempts' => 3,
        'last_error' => 'RetryableIntegrationException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.']);
    afinaMcpDelivery(afinaMcpEvent('815'), 'adolibarr.erp', ['status' => DeliveryStatus::RETRY, 'lane' => 'history']);
    $html = (string) afinaManagerGet(['tab' => 'consumers'])->getContent();

    expect($before[0])->toBe(0)
        ->and($before[1])->toContain('Pauses by itself when the service reports that it is down.')->not->toContain('Retrying')
        ->and([$lane()['live_retrying'], $lane()['paused']])->toBe([1, false])
        ->and($html)->toContain('Retrying')->toContain('1 waiting to retry with backoff');
});

it('shows a refused filter as a notice instead of failing the page', function () {
    $response = afinaManagerGet(['tab' => 'deliveries', 'status' => 'bogus']);
    $unknown = afinaManagerGet(['tab' => 'mappings', 'connection' => 'nope']);
    $show = afinaManagerGet(['tab' => 'deliveries', 'delivery' => 'not-a-uuid']);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Unknown status.')
        ->and($unknown->getStatusCode())->toBe(200)
        ->and((string) $unknown->getContent())->toContain('Not found.')
        ->and((string) $show->getContent())->toContain('Unknown delivery.')->toContain('UNMAPPED_PRODUCT');
});

it('tells the owner how to start the workers until both report in', function () {
    $hint = (string) afinaManagerGet()->getContent();

    $this->app->make(Heartbeat::class)->beat(DeliveryWorker::WORKER);
    $jobsMissing = (string) afinaManagerGet()->getContent();
    $this->app->make(Heartbeat::class)->beat(JobWorker::WORKER);
    $fine = (string) afinaManagerGet()->getContent();
    afinaAdvance(3600);
    $stale = afinaMcpOps()->health([]);

    expect($hint)->toContain('php artisan afina:deliver')->toContain('php artisan schedule:run')->toContain('Never ran')
        ->and($jobsMissing)->not->toContain('php artisan afina:deliver')->toContain('php artisan schedule:run')
        ->and($fine)->not->toContain('Background work is not running')
        ->and($stale['worker_state'])->toBe(['deliver' => 'stale', 'jobs' => 'stale'])
        ->and($stale['workers'][0]['stale'])->toBeTrue();
});

it('warns on Overview and in health while no encryption key is configured, and names only its source', function () {
    $file = Crypt::defaultFile();
    $key = trim((string) file_get_contents($file));
    $fine = (string) afinaManagerGet()->getContent();
    rename($file, $file . '.aside');

    try {
        $missing = (string) afinaManagerGet()->getContent();
        $health = afinaMcpOps()->health([]);
        file_put_contents($file, 'short');
        $invalid = (string) afinaManagerGet()->getContent();
    } finally {
        unlink($file);
        rename($file . '.aside', $file);
    }

    expect($fine)->toContain('Set (core/custom/afina.secret)')->not->toContain('No encryption key is configured')->not->toContain($key)
        ->and($missing)->toContain('No encryption key is configured')->toContain('php artisan afina:secret:create')
        ->and($health['secret'])->toBe('missing')
        ->and($invalid)->toContain('The encryption key is not valid.')->not->toContain('short')
        ->and(afinaMcpOps()->health([])['secret'])->toBe('file');
});

it('puts the CSRF token in every change form and lets the core refuse a change without it', function () {
    $pages = implode('', array_map(static fn (array $q) => (string) afinaManagerGet($q)->getContent(), afinaManagerTabs()));
    preg_match_all('#<form[^>]*method="post"[^>]*>(.*?)</form>#s', $pages, $forms);

    expect(count($forms[1]))->toBeGreaterThan(5);

    foreach ($forms[1] as $form) {
        expect($form)->toContain('name="_token" value="' . AFINA_MANAGER_TOKEN . '"');
    }

    $missing = afinaManagerRoute('POST', '/deliveries/redeliver', ['delivery' => $this->dead, 'reason' => 'x']);
    $wrong = afinaManagerRoute('POST', '/deliveries/redeliver', ['delivery' => $this->dead, 'reason' => 'x', '_token' => 'forged']);
    $page = afinaManagerRoute('GET', '/', ['tab' => 'overview']);

    expect($missing->getStatusCode())->toBe(403)
        ->and((string) $missing->getContent())->toContain('Security token expired')
        ->and($wrong->getStatusCode())->toBe(403)
        ->and($page->getStatusCode())->toBe(200)
        ->and(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::DEAD);

    $ok = afinaManagerRoute('POST', '/deliveries/redeliver', ['delivery' => $this->dead, 'reason' => 'x', '_token' => AFINA_MANAGER_TOKEN]);

    expect($ok->getStatusCode())->toBe(303)
        ->and(DB::table('afina_deliveries')->where('id', $this->dead)->value('status'))->toBe(DeliveryStatus::QUEUED);
});

it('declares reads as GET and every change as POST but the OAuth callback, all inside the module group', function () {
    $routes = (string) file_get_contents(afinaPath('routes/manager.php'));
    preg_match_all('/Route::(\w+)\(\'([^\']+)\', \[ModuleController::class, \'(\w+)\'\]/', $routes, $m, PREG_SET_ORDER);
    $declared = [];

    foreach ($m as [, $verb, $path, $method]) {
        $declared[$method] = $verb;
        expect(method_exists(ModuleController::class, $method))->toBeTrue($method);
    }

    expect($declared)->toBe([
        'index' => 'get', 'documentFile' => 'get', 'redeliver' => 'post', 'ignore' => 'post', 'retryNow' => 'post', 'retryCode' => 'post', 'wake' => 'post',
        'mappingSave' => 'post', 'mappingDelete' => 'post',
        'consumerPause' => 'post', 'consumerResume' => 'post', 'paymentMethodAdd' => 'post', 'backfillStart' => 'post', 'backfillRetryFailed' => 'post', 'backfillCancel' => 'post', 'connectionSave' => 'post', 'connectionTest' => 'post',
        'refundRequestApprove' => 'post', 'paymentCancel' => 'post', 'paymentLookUp' => 'post', 'paymentCheck' => 'post', 'externalMoneyReport' => 'post', 'refundRequestReject' => 'post', 'deadlineWaive' => 'post', 'correctionSettle' => 'post', 'correctionRecord' => 'post', 'correctionAbandon' => 'post', 'correctionMove' => 'post', 'correctionRelease' => 'post', 'adviceRecord' => 'post',
        'questionsDraft' => 'post', 'questionsEdit' => 'post', 'questionsShare' => 'post', 'questionsRevoke' => 'post', 'questionsPrint' => 'post', 'questionsOffline' => 'post',
        'questionsAccept' => 'post', 'questionsReject' => 'post', 'questionsUndo' => 'post', 'questionsDisagree' => 'post',
        'obligationFulfil' => 'post', 'obligationReopen' => 'post',
        'reviewResolve' => 'post',
        'reviewDismiss' => 'post',
        'reviewAct' => 'post', 'ledgerOpen' => 'post', 'ledgerWithdraw' => 'post', 'ledgerRecheck' => 'post', 'captureConfirm' => 'post', 'reviewPreview' => 'post', 'reviewPersonal' => 'post',
        'setupCheck' => 'post', 'issuerRules' => 'post', 'emailPreview' => 'post', 'emailTest' => 'post', 'emailResend' => 'post', 'emailWasSent' => 'post', 'settingPreview' => 'post', 'settingConfirm' => 'post', 'settingCancel' => 'post', 'issuerPlanCancel' => 'post', 'issuerAssign' => 'post',
        'oauthConnect' => 'post', 'oauthCallback' => 'get', 'oauthDone' => 'get', 'reload' => 'get',
    ])->and($routes)->not->toContain('withoutMiddleware')->not->toContain('prefix(');
});

it('opens the tab when the address of a form is reloaded, for every form', function () {
    preg_match_all('/Route::post\(\'([^\']+)\'/', (string) file_get_contents(afinaPath('routes/manager.php')), $m);
    $root = ModuleController::moduleUrl(Illuminate\Http\Request::create('/'));

    foreach ($m[1] as $path) {
        $answer = afinaManagerRoute('GET', $path);
        parse_str((string) parse_url((string) $answer->headers->get('Location'), PHP_URL_QUERY), $query);

        expect($answer->getStatusCode())->toBe(303, $path)
            ->and((string) $answer->headers->get('Location'))->toStartWith($root)
            ->and($query['tab'] ?? '')->toBeIn(ModuleController::TABS, $path);
    }

    expect($m[1])->toContain('/connections/save')
        // The pages themselves are not taken over.
        ->and((string) afinaManagerRoute('GET', '/oauth/done')->headers->get('Location'))->not->toContain('tab=oauth');
});

it('reads English for a manager language without its own file', function () {
    afinaManagerBoot('de');
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);

    expect((string) afinaManagerGet(['tab' => 'consumers'])->getContent())->toContain('Consumers receive the site')->toContain('lang="de"');
});

it('has an English string for every key the module uses', function () {
    $lang = require afinaPath('lang/en/global.php');
    $sources = '';

    foreach ([...glob(afinaPath('views/manager/*.blade.php')), ...glob(afinaPath('views/manager/*/*.blade.php')), ...glob(afinaPath('src/Manager/*.php'))] as $file) {
        $sources .= file_get_contents($file);
    }

    // Literal keys only: not array fields such as ['error_code'], not prefixes of dynamic keys.
    preg_match_all("/(?<!\[)'((?:ui|tab|notice|error|invalid|status|availability)_[a-z_]*[a-z])'/", $sources, $m);
    $dynamic = [
        ...array_map(static fn ($t) => 'tab_' . $t, ModuleController::TABS),
        ...array_map(static fn ($n) => 'notice_' . $n, ModuleController::NOTICES),
        ...array_map(static fn ($e) => 'error_' . $e, ['forbidden', 'not_found', 'invalid', 'refused', 'conflict', 'failed']),
        ...array_map(static fn ($s) => 'status_' . $s, ['queued', 'running', 'retry', 'succeeded', 'dead', 'ignored', 'cancelled']),
        ...array_map(static fn ($s) => 'ui_worker_' . $s, ['running', 'stale', 'never']),
        ...array_map(static fn ($s) => 'ui_secret_' . $s, ['env', 'file', 'missing', 'unreadable', 'invalid']),
        ...array_map(static fn ($s) => 'ui_secret_' . $s . '_title', ['missing', 'unreadable', 'invalid']),
        ...array_map(static fn ($s) => 'ui_secret_' . $s . '_hint', ['missing', 'unreadable', 'invalid']),
        ...array_map(static fn ($s) => 'ui_queue_' . $s, ['queued', 'retry', 'running', 'dead', 'history_pending']),
        ...array_map(static fn ($s) => 'ui_stage_' . $s, ['awaiting_customer', 'processing']),
        ...array_map(static fn ($d) => 'ui_document_dimension_' . $d, \Elcreator\aFina\Documents\DocumentStatus::DIMENSIONS),
        ...array_map(static fn ($k) => 'ui_observed_' . $k, \Elcreator\aFina\Documents\RecordedObservation::KINDS),
        ...array_map(static fn ($r) => 'ui_document_followed_' . $r, \Elcreator\aFina\Documents\DocumentLink::RELATIONS['document']),
        ...array_map(static fn ($s) => 'ui_document_file_' . $s, ['missing', 'unknown']),
    ];
    // The OAuth parameter names the callback bounce passes on are no strings of the module.
    $missing = array_values(array_diff(array_unique([...array_diff($m[1], \Elcreator\aFina\Manager\OAuthCallback::PARAMS), ...$dynamic]), array_keys($lang)));

    expect($missing)->toBe([])->and(count($m[1]))->toBeGreaterThan(100);
});

it('lists what services hold for an order with a payment, never the binding metadata', function () {
    $payment = afinaMcpOps()->payments(['order' => '813'])['payments'][0];

    expect($payment['references'])->toBe([[
        'provider' => 'dolibarr', 'connection_id' => $this->connection->id(), 'environment' => 'live', 'entity_type' => 'order', 'external_id' => '4711', 'role' => '',
    ]])->and(json_encode(afinaMcpOps()->payments([])))->not->toContain(AFINA_MCP_MARKER);
});

it('leaves a detached binding out of what services hold for an order', function () {
    (new Elcreator\aFina\References\ExternalReferenceRepository())->detach(new Elcreator\aFina\References\ReferenceQuery(
        'dolibarr', 'order', 'order', '813', $this->connection->id(), 'live', 'scommerce'), 'unlinked');

    expect(afinaMcpOps()->payments(['order' => '813'])['payments'][0]['references'])->toBe([]);
});

it('shows a failed payment with its reason to the agent tools and on the payments tab', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $refused = afinaMcpPayment($this->connection, '815');
    $failed = afinaMcpPayment($this->connection, '814');
    DB::table('afina_payments')->where('uuid', $failed)->update(['status' => 'failed', 'captured_minor' => 0, 'failure_code' => 'insufficient_funds',
        'failure_fact_id' => 'failure:pi_demo_1', 'failed_at' => '2026-12-06 09:59:00.000']);
    DB::table('afina_payments')->where('uuid', $refused)->update(['status' => 'failed', 'captured_minor' => 0, 'failure_code' => 'invalid_return_url',
        'failed_at' => '2026-12-06 10:00:00.000']);

    $byOrder = static fn (string $order) => afinaMcpOps()->payments(['order' => $order])['payments'][0];
    $html = (string) afinaManagerGet(['tab' => 'payments', 'status' => 'failed'])->getContent();

    expect($byOrder('814')['failure'])->toBe(['reason' => 'insufficient_funds', 'source' => 'fact', 'at' => '2026-12-06T09:59:00.000Z'])
        ->and($byOrder('815')['failure'])->toBe(['reason' => 'invalid_return_url', 'source' => 'create', 'at' => '2026-12-06T10:00:00.000Z'])
        ->and($byOrder('813')['failure'])->toBeNull()
        ->and(DB::table('afina_payments')->where('order_local_id', '813')->update(['failure_code' => 'expired']) && $byOrder('813')['failure'] === null)->toBeTrue()
        ->and(afinaMcpOps()->payments(['status' => 'failed'])['total'])->toBe(2)
        ->and($html)->toContain('insufficient_funds')->toContain('invalid_return_url')->toContain('af-badge is-bad');
});

it('shows where a pending payment stands to the agent tools and on the payments tab, and nothing once it moved on', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $opened = afinaMcpPayment($this->connection, '816');
    $submitted = afinaMcpPayment($this->connection, '817');
    $legacy = afinaMcpPayment($this->connection, '818');
    DB::table('afina_payments')->where('uuid', $opened)->update(['status' => 'pending', 'pending_stage' => 'awaiting_customer']);
    DB::table('afina_payments')->where('uuid', $submitted)->update(['status' => 'pending', 'pending_stage' => 'processing']);
    DB::table('afina_payments')->where('uuid', $legacy)->update(['status' => 'pending']);
    DB::table('afina_payments')->where('order_local_id', '813')->update(['pending_stage' => 'processing']);

    $stage = static fn (string $order) => afinaMcpOps()->payments(['order' => $order])['payments'][0]['pending_stage'];
    $html = (string) afinaManagerGet(['tab' => 'payments', 'status' => 'pending'])->getContent();

    expect([$stage('816'), $stage('817'), $stage('818'), $stage('813')])->toBe(['awaiting_customer', 'processing', null, null])
        ->and($html)->toContain('awaiting customer')->toContain('>processing<');
});

it('marks a late capture and the status lookups of a pending payment on the payments tab', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $late = afinaMcpPayment($this->connection, '816');
    $polled = afinaMcpPayment($this->connection, '817');
    DB::table('afina_payments')->where('uuid', $late)->update(['status' => 'captured', 'failure_outcome' => 'expired', 'late_captured_at' => '2026-12-06 10:00:00.000']);
    DB::table('afina_payments')->where('uuid', $polled)->update(['status' => 'pending', 'poll_attempts' => 3, 'poll_next_at' => '2026-12-06 10:08:00.000']);

    $open = (string) afinaManagerGet(['tab' => 'payments', 'order' => '816'])->getContent();
    DB::table('afina_payments')->where('uuid', $late)->update(['late_capture_reviewed_at' => '2026-12-06 10:05:00.000', 'late_capture_review' => 'resolved',
        'late_capture_reviewed_by' => '7', 'late_capture_review_reason' => 'Refunded the second payment.']);
    $reviewed = (string) afinaManagerGet(['tab' => 'payments', 'order' => '816'])->getContent();
    $poll = (string) afinaManagerGet(['tab' => 'payments', 'order' => '817'])->getContent();

    expect($open)->toContain('captured after it failed')->toContain('source=late_capture')
        ->and($reviewed)->toContain('resolved by 7')->toContain('Refunded the second payment.')->not->toContain('source=late_capture')
        ->and($poll)->toContain('Status lookups without change: 3');
});

it('shows the agent tools and the payments tab when an unsettled refund is looked up again, never for a final one', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $payment = DB::table('afina_payments')->where('order_local_id', '813')->value('id');
    $row = static fn (string $uuid, string $status, ?string $next) => ['uuid' => $uuid, 'payment_id' => $payment, 'parent_fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e90',
        'amount_minor' => 100, 'currency' => 'EUR', 'status' => $status, 'reason' => '', 'idempotency_key' => 'afina.payment.refund:' . $uuid,
        'recover_attempts' => $next === null ? 0 : 3, 'recover_next_at' => $next, 'created_at' => '2026-12-06 10:00:00.000', 'updated_at' => '2026-12-06 10:00:00.000'];
    DB::table('afina_refunds')->insert([
        $row('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e91', 'unknown', '2026-12-06 10:04:00.000'),
        $row('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e92', 'failed', '2026-12-06 10:08:00.000'),
        $row('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e93', 'requested', null),
    ]);

    $refunds = afinaMcpOps()->payments(['order' => '813'])['payments'][0]['refunds'];
    $html = (string) afinaManagerGet(['tab' => 'payments', 'order' => '813'])->getContent();

    expect(array_column($refunds, 'next_check_at'))->toBe(['2026-12-06T10:04:00.000Z', null, null])
        ->and($html)->toContain('next check with the provider 2026-12-06 10:04:00 UTC')
        ->and(substr_count($html, 'next check with the provider'))->toBe(1);
});

it('explains on the payments tab a refund whose provider answer was recorded as another refund', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $payment = DB::table('afina_payments')->where('order_local_id', '813')->value('id');
    DB::table('afina_refunds')->insert(['uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e94', 'payment_id' => $payment,
        'parent_fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e90', 'amount_minor' => 100, 'currency' => 'EUR', 'status' => 'unknown', 'reason' => '',
        'idempotency_key' => 'afina.payment.refund:k50', 'error_code' => 'refund_recorded_elsewhere',
        'created_at' => '2026-12-06 10:00:00.000', 'updated_at' => '2026-12-06 10:00:00.000']);

    $html = (string) afinaManagerGet(['tab' => 'payments', 'order' => '813'])->getContent();

    expect(afinaMcpOps()->payments(['order' => '813'])['payments'][0]['refunds'][0]['error'])->toBe('refund_recorded_elsewhere')
        ->and($html)->toContain('refund_recorded_elsewhere')
        ->toContain('the provider named a refund recorded as another refund of this payment');

    DB::table('afina_refunds')->update(['idempotency_key' => null, 'error_code' => 'provider_pending_expired']);

    expect((string) afinaManagerGet(['tab' => 'payments', 'order' => '813'])->getContent())
        ->toContain('pending at the provider for too long; check it there, the amount stays reserved');
});

it('picks the banknote icon the installed Tabler set has, else Font Awesome', function (array $svgs, string $icon) {
    $dir = sys_get_temp_dir() . '/afina-tabler-' . bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($svgs as $svg) {
        file_put_contents($dir . '/' . $svg . '.svg', '<svg/>');
    }
    $provider = new class(new Illuminate\Container\Container(), $dir) extends Elcreator\aFina\aFinaServiceProvider {
        public function __construct($app, private string $dir)
        {
            parent::__construct($app);
        }

        public function icon(): string
        {
            return $this->moduleIcon();
        }

        protected function tablerSvgDir(): ?string
        {
            return $this->dir;
        }
    };

    try {
        expect($provider->icon())->toBe($icon);
    } finally {
        array_map('unlink', glob($dir . '/*.svg') ?: []);
        rmdir($dir);
    }
})->with([
    'blade-tabler-icons 3.54+' => [['cash-banknote-code', 'cash-banknote'], 'tabler-cash-banknote-code'],
    'older Tabler set' => [['cash-banknote'], 'tabler-cash-banknote'],
    'no Tabler SVG' => [[], 'fa fa-money-bill'],
]);

it('registers the module under Modules where the core offers routing modules, unless turned off', function () {
    $app = new class extends Illuminate\Container\Container {
        public array $modules = [];

        public function registerRoutingModule($name, $file, $icon = 'fa fa-cube', $hidden = false)
        {
            $this->modules[] = [$name, realpath($file), $icon];

            return md5($name);
        }
    };
    $app->instance('config', new Illuminate\Config\Repository([]));
    $register = new ReflectionMethod(Elcreator\aFina\aFinaServiceProvider::class, 'registerManagerModule');
    $provider = new Elcreator\aFina\aFinaServiceProvider($app);
    $icon = (new ReflectionMethod($provider, 'moduleIcon'))->invoke($provider);
    $register->invoke($provider);

    expect($app->modules)->toBe([['aFina', realpath(afinaPath('routes/manager.php')), $icon]])
        ->and(Elcreator\aFina\aFinaServiceProvider::MODULE_ICONS)->toContain($icon);

    // The form on sCommerce's order page comes with the module, once however often the provider boots. Its route
    // needs a manager session, not access to the module.
    $app->instance('events', new Illuminate\Events\Dispatcher($app));
    $router = new Illuminate\Routing\Router($app['events'], $app);
    $facades = Illuminate\Support\Facades\Facade::getFacadeApplication();
    $app->instance('router', $router);
    Illuminate\Support\Facades\Facade::clearResolvedInstances();
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);

    try {
        $register->invoke($provider);
        $register->invoke($provider);
    } finally {
        Illuminate\Support\Facades\Facade::clearResolvedInstances();
        Illuminate\Support\Facades\Facade::setFacadeApplication($facades);
    }

    $routes = $router->getRoutes()->getRoutes();
    expect($app['events']->getListeners('evolution.sCommerceManagerAddTabEvent'))->toHaveCount(1)
        ->and(array_map(fn ($r) => [$r->methods(), $r->uri(), $r->gatherMiddleware()], $routes))->toBe([[['POST'], 'modules/' . md5('aFina') . '/scommerce/receipts', ['mgr']]]);

    $app->modules = [];
    $app['config']->set('cms.settings.aFina.manager.enabled', false);
    $register->invoke(new Elcreator\aFina\aFinaServiceProvider($app));

    expect($app->modules)->toBe([]);
});

it('shows payment notifications in quarantine by their metadata, with a badge, to a viewer', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $receipt = static fn (string $event, string $status, ?string $code, array $extra = []) => (int) DB::table('afina_finance_webhook_receipts')->insertGetId($extra + [
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e55', 'provider' => 'stripe', 'account_key' => 'acct_1', 'environment' => 'live',
        'provider_event_id' => $event, 'event_type' => 'charge.refunded', 'body_hash' => 'sha256:' . str_repeat('0', 64),
        'payload' => 'encrypted-' . AFINA_MCP_MARKER, 'status' => $status, 'last_error_code' => $code, 'attempts' => 1,
        'created_at' => '2026-12-06 09:00:00.000', 'updated_at' => '2026-12-06 09:30:00.000', 'received_at' => '2026-12-06 09:00:00.000',
    ]);
    $none = (string) afinaManagerGet(['tab' => 'payments'])->getContent();
    $held = $receipt('evt_held', 'quarantined', 'dashboard_refund_held', ['quarantined_at' => '2026-12-06 09:10:00.000']);
    $old = $receipt('evt_old', 'quarantined', 'unknown_payment'); // quarantined before the time was kept
    $receipt('evt_done', 'done', null);
    $dismissed = $receipt('evt_gone', 'dismissed', 'unknown_payment', ['dismissed_at' => '2026-12-06 09:40:00.000', 'dismissed_by' => 'console', 'dismiss_reason' => 'not ours']);

    $list = afinaMcpOps()->financeReceipts([]);
    $html = (string) afinaManagerGet(['tab' => 'payments'])->getContent();
    $overview = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    expect($none)->not->toContain('Payment notifications in quarantine')
        ->and($list['total'])->toBe(2)
        ->and(array_column($list['receipts'], 'id'))->toBe([$old, $held])
        ->and($list['receipts'][1])->toBe([
            'id' => $held, 'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e55', 'provider' => 'stripe', 'environment' => 'live',
            'event_type' => 'charge.refunded', 'provider_event_id' => 'evt_held', 'status' => 'quarantined', 'code' => 'dashboard_refund_held',
            'attempts' => 1, 'replays' => 0, 'received_at' => '2026-12-06T09:00:00.000Z', 'quarantined_at' => '2026-12-06T09:10:00.000Z',
            'replayed' => null, 'dismissed' => null, 'zone' => null, 'zone_from' => null,
        ])
        ->and($list['receipts'][0]['quarantined_at'])->toBe('2026-12-06T09:30:00.000Z')
        ->and(afinaMcpOps()->financeReceipts(['status' => 'dismissed'])['receipts'][0])->toMatchArray(['id' => $dismissed,
            'dismissed' => ['at' => '2026-12-06T09:40:00.000Z', 'by' => 'console', 'reason' => 'not ours']])
        ->and(fn () => afinaMcpOps()->financeReceipts(['status' => 'done']))->toThrow(\Elcreator\aFina\Admin\AdminFailure::class)
        ->and(afinaMcpOps()->financeReceiptCount())->toBe(2)
        ->and($html)->toContain('Payment notifications in quarantine')->toContain('dashboard_refund_held')->toContain('evt_held')
        ->toContain('afina:finance-receipts --replay=&lt;id&gt;')->not->toContain('evt_done')->not->toContain('evt_gone')
        ->and($html . $overview . json_encode($list))->not->toContain(AFINA_MCP_MARKER)
        ->and($overview)->toContain('title="Payment notifications in quarantine: 2"');
});

it('tells how many quarantined notifications the payments tab leaves out and how to list them all', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $rows = [];

    for ($i = 1; $i <= 60; $i++) {
        $rows[] = ['connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e55', 'provider' => 'stripe', 'account_key' => 'acct_1', 'environment' => 'live',
            'provider_event_id' => 'evt_q_' . $i, 'event_type' => 'charge.refunded', 'body_hash' => 'sha256:' . str_repeat('0', 64), 'payload' => 'x',
            'status' => 'quarantined', 'last_error_code' => 'unknown_payment', 'attempts' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()];
    }

    DB::table('afina_finance_webhook_receipts')->insert($rows);
    $html = (string) afinaManagerGet(['tab' => 'payments'])->getContent();

    expect($html)->toContain('Showing the newest 50 of 60.')->toContain('php artisan afina:finance-receipts --list')
        ->toContain('evt_q_60')->not->toContain('evt_q_10<');
});

it('shows the same twenty check details whatever order the database returns the keys in', function () {
    $repository = $this->app->make(\Elcreator\aFina\Connections\ConnectionRepository::class);
    $admin = fn () => new \Elcreator\aFina\Admin\ConnectionAdmin($this->app, new \Elcreator\aFina\Admin\Access(7), null);
    $id = $this->connection->id();
    $checks = [];
    for ($i = 0; $i < 30; $i++) {
        $checks['check_' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)] = $i;
    }
    $shown = function (array $map) use ($repository, $admin, $id) {
        $repository->recordCheck($id, ['status' => 'active', 'checked' => true, 'message' => 'ok', 'checks' => $map], null);

        return $admin()->view($repository->get($id))['last_check']['checks'];
    };
    $original = $shown($checks);
    // A reverse stands in for any storage reordering, such as MySQL's shorter-keys-first JSON.
    $reordered = $shown(array_reverse($checks, true));

    expect(array_keys($reordered))->toBe(array_keys($original))->and(array_key_first($original))->toBe('check_00');
});

it('shows the advice notice where settings are decided, and reading it changes nothing', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $before = [DB::table('afina_connections')->count(), DB::table('afina_events')->count()];

    foreach (['connections', 'mappings', 'reviews'] as $tab) {
        $html = (string) afinaManagerGet(['tab' => $tab])->getContent();
        expect($html)->toContain('id="afina-advice-notice"')->toContain('data-advice-version="1"')
            ->toContain('Confirm your settings with a qualified accountant or tax lawyer')
            ->toContain('<details>')->toContain('not legal, tax or accounting advice');
    }

    expect(afinaManagerGet(['tab' => 'deliveries'])->getContent())->not->toContain('afina-advice-notice')
        ->and([DB::table('afina_connections')->count(), DB::table('afina_events')->count()])->toBe($before);
});
