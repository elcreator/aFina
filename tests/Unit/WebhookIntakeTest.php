<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Facts\FactCandidate;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookController;
use Elcreator\aFina\Webhooks\WebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

const AFINA_HOOK_KEY = 'demo-whsec-0123456789abcdef';

/** HMAC over the raw body, bound to the connection's environment. */
final class AfinaHmacVerifier implements ConnectorWebhookVerifierInterface
{
    public function __construct(private string $environment = 'live')
    {
    }

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $expected = hash_hmac('sha256', $request->rawBody, AFINA_HOOK_KEY);

        if (!hash_equals($expected, (string) $request->header('X-Signature'))) {
            throw new WebhookRejectedException('Bad signature.');
        }

        $data = json_decode($request->rawBody, true) ?: [];
        $signed = isset($data['ts']) ? new DateTimeImmutable('@' . $data['ts']) : null;

        return new VerifiedWebhook($this->environment, (string) ($data['type'] ?? ''), $data['id'] ?? null, $signed, (bool) ($data['natural'] ?? false));
    }
}

/** Records a fact for `payment`, refuses everything else. */
final class AfinaFactProcessor implements ConnectorWebhookProcessorInterface
{
    public array $results = [];

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $data = json_decode($rawBody, true);

        if ($webhook->eventType !== 'payment') {
            throw new UnprocessableWebhookException('unknown_type');
        }

        $this->results[] = (new DatabaseFactRegistry())->record(new FactCandidate(
            'PaymentCaptured', 'adolibarr', $connection->provider(), $connection->accountKey(), $connection->environment(),
            $data['receipt'], new Money($data['amount'], 'EUR'), '2026-12-01T10:00:00.000Z',
        ));
    }
}

function afinaSigned(array $data, ?string $key = null): WebhookRequest
{
    $body = json_encode($data);

    return new WebhookRequest($body, ['x-signature' => hash_hmac('sha256', $body, $key ?? AFINA_HOOK_KEY)]);
}

beforeEach(function () {
    $this->app = afinaBoot();
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $this->connection = $repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active'));
    $this->registry = new WebhookRegistry();
    $this->processor = new AfinaFactProcessor();
    $this->registry->register('dolibarr', new AfinaHmacVerifier(), $this->processor);
    $receipts = new WebhookReceipts();
    [$this->repo, $this->receipts] = [$repo, $receipts];
    $this->make =fn (int $max = 262144, bool $store = false, ?WebhookHandoff $handoff = null) => new ConnectorWebhookIntake(
        $repo, $this->registry, $receipts, $handoff ?? new SynchronousWebhookHandoff($this->registry, $receipts), $max, 300, $store,
    );
    $this->intake = ($this->make)();
});

it('records a durable receipt and a fact, answering 200', function () {
    $response = $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $receipt = DB::table('afina_webhook_receipts')->first();

    expect($response->status)->toBe(200)
        ->and($receipt->state)->toBe('processed')
        ->and($receipt->body)->toBeNull()
        ->and($receipt->body_hash)->toStartWith('sha256:')
        ->and($this->processor->results[0]->status)->toBe(CanonicalFactResult::CREATED);
});

it('writes the receipt before the handoff runs', function () {
    $seen = null;
    $handoff = new class ($seen) implements WebhookHandoff {
        public function __construct(private &$seen)
        {
        }

        public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            $this->seen = DB::table('afina_webhook_receipts')->where('id', $receiptId)->value('state');
        }
    };

    $response = ($this->make)(262144, false, $handoff)->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment']));

    expect($seen)->toBe('received')->and($response->status)->toBe(200);
});

it('keeps answering 2xx through a handoff that does not report its outcome', function () {
    $handoff = new class ($this->receipts) implements WebhookHandoff {
        public int $calls = 0;

        public function __construct(private WebhookReceipts $receipts)
        {
        }

        public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            $this->calls++;
            $this->receipts->mark($receiptId, 'failed', 'legacy');
        }
    };
    $intake = ($this->make)(262144, false, $handoff);
    $body = ['id' => 'e1', 'type' => 'payment'];

    $first = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $again = $intake->handle($this->connection->publicId(), afinaSigned($body));

    expect([$first->status, $again->status])->toBe([200, 200])
        ->and($again->body)->toBe(['status' => 'duplicate'])
        ->and($handoff->calls)->toBe(2);
});

/** A handoff that leaves the receipt `received`, as a queue would until its job runs. */
function afinaIdleHandoff(): WebhookHandoff
{
    return new class implements WebhookHandoff {
        public array $bodies = [];

        public function handoff(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            $this->bodies[] = $rawBody;
        }
    };
}

/** Like AfinaHmacVerifier, but hands back the body without its `token` field for storage. */
final class AfinaSanitisingVerifier implements ConnectorWebhookVerifierInterface
{
    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $v = (new AfinaHmacVerifier())->verify($request, $connection);
        $data = json_decode($request->rawBody, true);
        unset($data['token']);

        return new VerifiedWebhook($v->environment, $v->eventType, $v->eventId, $v->signedAt, $v->naturalKey, json_encode($data));
    }
}

it('stores the body only when enabled', function () {
    ($this->make)(262144, true, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'x']));
    ($this->make)(262144, false, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned(['id' => 'e2', 'type' => 'x']));

    expect(DB::table('afina_webhook_receipts')->orderBy('dedup_key')->pluck('body')->all())->toBe(['{"id":"e1","type":"x"}', null]);
});

it('records a receipt without a body that is not valid UTF-8 and answers 2xx', function () {
    $raw = "\xff{\"id\":\"bin1\",\"type\":\"x\"}";
    $request = new WebhookRequest($raw, ['x-signature' => hash_hmac('sha256', $raw, AFINA_HOOK_KEY)]);
    $intake = ($this->make)(262144, true, afinaIdleHandoff());

    $first = $intake->handle($this->connection->publicId(), $request);
    $again = $intake->handle($this->connection->publicId(), $request);
    $row = DB::table('afina_webhook_receipts')->first();

    expect($first->status)->toBe(200)->and($again->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(1)
        ->and($row->body)->toBeNull()->and($row->stored_body_hash)->toBeNull()
        ->and($row->body_hash)->toBe('sha256:' . hash('sha256', $raw))->and((int) $row->body_size)->toBe(strlen($raw));
});

it('drops a stored body once the receipt is processed or quarantined, keeping its hash and size', function () {
    $intake = ($this->make)(262144, true);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e2', 'type' => 'unknown']));
    $rows = DB::table('afina_webhook_receipts')->orderBy('dedup_key')->get();

    expect($rows->pluck('state')->all())->toBe(['processed', 'quarantined'])
        ->and($rows->pluck('body')->all())->toBe([null, null])
        ->and($rows[0]->body_hash)->toBe('sha256:' . hash('sha256', '{"id":"e1","type":"payment","receipt":"r1","amount":500}'))
        ->and((int) $rows[0]->body_size)->toBe(56);
});

it('keeps the body of a failed receipt for its retry', function () {
    afinaFlakyProcessor($this, 1);
    ($this->make)(262144, true)->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));

    expect(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'failed', 'body' => '{"id":"e1","type":"payment","receipt":"r1","amount":500}']);
});

it('purges unsettled bodies past body_retention_hours with afina:webhooks:purge-bodies', function () {
    $this->app['config']->set('cms.settings.aFina.webhooks.body_retention_hours', 24);
    $intake = ($this->make)(262144, true, afinaIdleHandoff());
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'old', 'type' => 'x']));
    Carbon\Carbon::setTestNow('2026-12-07 09:00:00');
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'new', 'type' => 'x']));
    DB::table('afina_webhook_receipts')->where('dedup_key', 'old')->update(['state' => 'failed']);
    Carbon\Carbon::setTestNow('2026-12-07 10:30:00');

    $command = new Elcreator\aFina\Console\WebhookBodiesPurgeCommand();
    $command->setLaravel($this->app);
    $command->setInput(new Symfony\Component\Console\Input\ArrayInput(['--limit' => 1], $command->getDefinition()));
    $command->setOutput(new Illuminate\Console\OutputStyle(new Symfony\Component\Console\Input\ArrayInput([]), $out = new Symfony\Component\Console\Output\BufferedOutput()));
    $code = $command->handle($this->receipts);
    Carbon\Carbon::setTestNow();
    $rows = DB::table('afina_webhook_receipts')->orderBy('dedup_key')->get()->keyBy('dedup_key');

    expect($code)->toBe(0)->and($out->fetch())->toContain('cleared 1 bodies')
        ->and($rows['old']->body)->toBeNull()->and($rows['old']->state)->toBe('failed')->and($rows['old']->body_hash)->toStartWith('sha256:')
        ->and($rows['new']->body)->toBe('{"id":"new","type":"x"}');
});

it('schedules afina:webhooks:purge-bodies hourly', function () {
    afinaSchedule($this->app);
    $provider = new Elcreator\aFina\aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    Illuminate\Console\Application::forgetBootstrappers();
    $events = afinaScheduled($this->app, 'afina:webhooks:purge-bodies');

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('0 * * * *');
});

it('stores and processes the sanitised body a verifier hands back, deduplicating on the raw bytes', function () {
    $this->registry->register('dolibarr', new AfinaSanitisingVerifier(), $this->processor);
    $handoff = afinaIdleHandoff();
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'token' => 'kofi-verification-secret'];
    $raw = json_encode($body);

    ($this->make)(262144, true, $handoff)->handle($this->connection->publicId(), afinaSigned($body));
    $conflict = ($this->make)(262144, true, $handoff)->handle($this->connection->publicId(), afinaSigned(['token' => 'other'] + $body));
    $row = DB::table('afina_webhook_receipts')->first();

    expect($row->body)->toBe('{"id":"e1","type":"payment","receipt":"r1","amount":500}')
        ->and($row->body_hash)->toBe('sha256:' . hash('sha256', $raw))
        ->and((int) $row->body_size)->toBe(strlen($raw))
        ->and($row->stored_body_hash)->toBe('sha256:' . hash('sha256', $row->body))
        ->and($handoff->bodies)->toBe([$row->body])
        ->and($conflict->status)->toBe(409);
});

it('keeps the raw body and its hash without a sanitiser', function () {
    ($this->make)(262144, true, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'x', 'token' => 't']));
    $row = DB::table('afina_webhook_receipts')->first();

    expect($row->body)->toBe('{"id":"e1","type":"x","token":"t"}')->and($row->stored_body_hash)->toBe($row->body_hash);
});

it('answers 4xx and writes no receipt for a bad signature', function () {
    $response = $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment'], 'wrong-key'));

    expect($response->status)->toBe(401)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(0)
        ->and($this->processor->results)->toBe([]);
});

it('answers 404 for unknown connections, unusable states and unregistered providers', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $paused = $repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'paused-acct', 'paused'));
    $other = $repo->upsert(new ConnectionChange('nobody', 'erp', 'live', 'x', 'active'));
    $request = afinaSigned(['id' => 'e1']);

    expect($this->intake->handle('00000000-0000-4000-8000-000000000000', $request)->status)->toBe(404)
        ->and($this->intake->handle($paused->publicId(), $request)->status)->toBe(404)
        ->and($this->intake->handle($other->publicId(), $request)->status)->toBe(404)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(0);
});

it('rejects an oversized body before any processing', function () {
    $intake = ($this->make)(64);
    $response = $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'pad' => str_repeat('x', 100)]));

    expect($response->status)->toBe(413)->and(DB::table('afina_webhook_receipts')->count())->toBe(0);
});

it('rejects a stale signed timestamp and a wrong environment', function () {
    $stale = $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'ts' => time() - 3600]));

    $this->registry->register('dolibarr', new AfinaHmacVerifier('sandbox'), $this->processor);
    $wrongEnv = $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e2']));

    expect($stale->status)->toBe(400)->and($wrongEnv->status)->toBe(401)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(0);
});

it('answers 2xx and quarantines a verified but unprocessable event', function () {
    $response = $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'mystery']));
    $receipt = DB::table('afina_webhook_receipts')->first();

    expect($response->status)->toBe(200)
        ->and($receipt->state)->toBe('quarantined')
        ->and($receipt->reason)->toBe('unknown_type');
});

it('quarantines when no processor is registered', function () {
    $this->registry->register('dolibarr', new AfinaHmacVerifier());
    $response = $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment']));

    expect($response->status)->toBe(200)->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('quarantined');
});

/** Registers a processor that crashes on its first $failures calls, then records like AfinaFactProcessor. */
function afinaFlakyProcessor(object $test, int $failures): void
{
    $test->registry->register('dolibarr', new AfinaHmacVerifier(), new class ($failures, $test->processor) implements ConnectorWebhookProcessorInterface {
        public int $calls = 0;

        public function __construct(private int $failures, private AfinaFactProcessor $inner)
        {
        }

        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            if (++$this->calls <= $this->failures) {
                throw new RuntimeException('db down');
            }

            $this->inner->process($connection, $webhook, $rawBody);
        }
    });
}

it('answers 503 when synchronous processing crashes, and processes the redelivery once', function () {
    afinaFlakyProcessor($this, 2);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];

    $first = $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    $failed = DB::table('afina_webhook_receipts')->first();
    $second = $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    $third = $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    $settled = $this->intake->handle($this->connection->publicId(), afinaSigned($body));

    expect($first->status)->toBe(503)
        ->and($first->body)->toBe(['error' => 'processing_failed'])
        ->and($failed->state)->toBe('failed')
        ->and($failed->reason)->toBe(RuntimeException::class)
        ->and($second->status)->toBe(503)
        ->and($third->status)->toBe(200)
        ->and($third->body)->toBe(['status' => 'duplicate'])
        ->and($settled->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1)
        ->and(DB::table('afina_facts')->count())->toBe(1);
});

/** The same signed bytes, arriving $seconds later than now. */
function afinaLater(WebhookRequest $request, int $seconds): WebhookRequest
{
    return new WebhookRequest($request->rawBody, $request->headers, new DateTimeImmutable('@' . (time() + $seconds)));
}

it('retries a failed receipt on a redelivery that arrives after the replay window', function () {
    afinaFlakyProcessor($this, 1);
    $request = afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'ts' => time()]);

    $first = $this->intake->handle($this->connection->publicId(), $request);
    $late = $this->intake->handle($this->connection->publicId(), afinaLater($request, 3600));
    $settled = $this->intake->handle($this->connection->publicId(), afinaLater($request, 7200));

    expect($first->status)->toBe(503)
        ->and($late->status)->toBe(200)
        ->and($late->body)->toBe(['status' => 'duplicate'])
        ->and($settled->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('still refuses a stale event it has not seen, and stale changed bytes under a known id', function () {
    afinaFlakyProcessor($this, 1);
    $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'ts' => time()]));
    $changed = afinaLater(afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 900, 'ts' => time()]), 3600);
    $unseen = afinaLater(afinaSigned(['id' => 'e2', 'type' => 'payment', 'receipt' => 'r2', 'amount' => 500, 'ts' => time()]), 3600);

    expect($this->intake->handle($this->connection->publicId(), $changed)->status)->toBe(409)
        ->and($this->intake->handle($this->connection->publicId(), $unseen)->status)->toBe(400)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('failed')
        ->and($this->processor->results)->toBe([]);
});

it('passes the 503 of a failed processing through the webhook route', function () {
    afinaFlakyProcessor($this, 1);
    $controller = new WebhookController($this->intake, 0);
    $request = afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]);
    $send = fn () => $controller->receive(Request::create('/afina/webhooks/x', 'POST', [], [], [], ['HTTP_X_SIGNATURE' => $request->header('X-Signature')], $request->rawBody), $this->connection->publicId());

    expect($send()->getStatusCode())->toBe(503)
        ->and($send()->getStatusCode())->toBe(200)
        ->and($this->processor->results)->toHaveCount(1);
});

it('acknowledges a redelivery without processing twice, and refuses changed bytes', function () {
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    $again = $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    $changed = $this->intake->handle($this->connection->publicId(), afinaSigned(array_replace($body, ['amount' => 999])));

    expect($again->status)->toBe(200)->and($again->body['status'])->toBe('duplicate')
        ->and($this->processor->results)->toHaveCount(1)
        ->and($changed->status)->toBe(409)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(1);
});

it('acknowledges a re-signed retry under a natural key as a redelivery', function () {
    $body = ['id' => 'payment|r1', 'natural' => true, 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'attempt' => 1];
    $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    $retry = $this->intake->handle($this->connection->publicId(), afinaSigned(array_replace($body, ['attempt' => 2])));

    expect($retry->status)->toBe(200)->and($retry->body['status'])->toBe('duplicate')
        ->and($this->processor->results)->toHaveCount(1)
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(1);
});

it('sends the same receipt id with a different amount to quarantine through a webhook', function () {
    $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e2', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 501]));

    expect($this->processor->results[1]->status)->toBe(CanonicalFactResult::QUARANTINED);
});

it('serves the controller with JSON and refuses a declared oversize body', function () {
    $controller = new WebhookController(($this->make)(64), 0);
    $big = Request::create('/x', 'POST', [], [], [], ['CONTENT_LENGTH' => '500'], 'x');
    $ok = Request::create('/x', 'POST', [], [], [], [], json_encode(['id' => 'e1', 'type' => 'mystery']));
    $ok->headers->set('X-Signature', hash_hmac('sha256', $ok->getContent(), AFINA_HOOK_KEY));

    expect($controller->receive($big, $this->connection->publicId())->getStatusCode())->toBe(413)
        ->and($controller->receive($ok, $this->connection->publicId())->getStatusCode())->toBe(200);
});

it('declares the webhook route with a CSRF exemption for that route only', function () {
    $router = new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher($this->app), $this->app);
    $this->app->instance('router', $router);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('router');

    require afinaPath('routes/webhooks.php');
    $router->getRoutes()->refreshNameLookups();
    $route = $router->getRoutes()->getByName('afina.webhooks.receive');

    expect($route->uri())->toBe('afina/webhooks/{publicId}')
        ->and($route->methods())->toContain('POST')
        ->and($route->excludedMiddleware())->toContain('EvolutionCMS\\Middleware\\VerifyCsrfToken')
        ->and($route->uri())->not->toContain('mgr');
});

/** The intake with the queued handoff and a worker that drains it. */
function afinaQueuedIntake(object $test, bool $storeBody = true): array
{
    $jobs = new Elcreator\aFina\Jobs\JobHandlerRegistry();
    $jobs->register(Elcreator\aFina\Webhooks\WebhookJobHandler::TYPE, new Elcreator\aFina\Webhooks\WebhookJobHandler($test->registry, $test->receipts, $test->repo));
    $handoff = new Elcreator\aFina\Webhooks\QueuedWebhookHandoff(new Elcreator\aFina\Jobs\DatabaseTaskQueue($jobs), true);

    return [($test->make)(262144, $storeBody, $handoff), new Elcreator\aFina\Jobs\JobWorker($jobs, new Elcreator\aFina\Delivery\Heartbeat())];
}

it('refuses to build the queued handoff without store_body', function () {
    expect(fn () => new Elcreator\aFina\Webhooks\QueuedWebhookHandoff(new Elcreator\aFina\Jobs\DatabaseTaskQueue(new Elcreator\aFina\Jobs\JobHandlerRegistry()), false))
        ->toThrow(LogicException::class, 'store_body');
});

it('processes a queued webhook once, after the drain', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'ts' => time()];

    $first = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $again = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $before = DB::table('afina_webhook_receipts')->value('state');
    $report = $worker->run();

    expect($first->status)->toBe(200)->and($again->body['status'])->toBe('duplicate')
        ->and($before)->toBe('received')
        ->and(DB::table('afina_jobs')->count())->toBe(1)
        ->and($report->succeeded)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1)
        ->and($this->processor->results[0]->status)->toBe(CanonicalFactResult::CREATED)
        ->and(DB::table('afina_jobs')->value('status'))->toBe('succeeded')
        ->and($worker->run()->claimed)->toBe(0);
});

it('retries a queued webhook whose processing crashed', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    $calls = 0;
    $this->registry->register('dolibarr', new AfinaHmacVerifier(), new class ($calls, $this->processor) implements ConnectorWebhookProcessorInterface {
        public function __construct(private int &$calls, private AfinaFactProcessor $inner)
        {
        }

        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            if (++$this->calls === 1) {
                throw new RuntimeException('db down');
            }

            $this->inner->process($connection, $webhook, $rawBody);
        }
    });
    [$intake, $worker] = afinaQueuedIntake($this);

    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $first = $worker->run();
    $failed = DB::table('afina_webhook_receipts')->value('state');
    afinaAdvance(30);
    $second = $worker->run();
    Carbon\Carbon::setTestNow();

    expect($first->retried)->toBe(1)->and($failed)->toBe('failed')
        ->and($second->succeeded)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('answers 2xx to a redelivery of a failed queued webhook and keeps one job', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    afinaFlakyProcessor($this, 1);
    [$intake, $worker] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];

    $first = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $crashed = $worker->run();
    $redelivery = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $jobs = DB::table('afina_jobs')->count();
    afinaAdvance(30);
    $worker->run();
    $worker->run();
    Carbon\Carbon::setTestNow();

    expect($first->status)->toBe(200)
        ->and($crashed->retried)->toBe(1)
        ->and($redelivery->status)->toBe(200)
        ->and($redelivery->body)->toBe(['status' => 'duplicate'])
        ->and($jobs)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('folds a stale redelivery of a failed queued webhook into its job', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    afinaFlakyProcessor($this, 1);
    [$intake, $worker] = afinaQueuedIntake($this);
    $request = afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'ts' => time()]);

    $intake->handle($this->connection->publicId(), $request);
    $worker->run();
    $late = $intake->handle($this->connection->publicId(), afinaLater($request, 3600));
    $jobs = DB::table('afina_jobs')->count();
    afinaAdvance(30);
    $worker->run();
    Carbon\Carbon::setTestNow();

    expect($late->status)->toBe(200)
        ->and($jobs)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('leaves a queued webhook whose receipt holds no body failed, not settled', function () {
    [$intake, $worker] = afinaQueuedIntake($this, false);

    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));

    expect($worker->run()->dead)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('failed')
        ->and(DB::table('afina_webhook_receipts')->value('reason'))->toBe('body_unavailable')
        ->and(DB::table('afina_jobs')->value('last_error'))->toContain('no body')
        ->and(DB::table('afina_jobs')->value('remedy'))->toContain('store_body')
        ->and($this->processor->results)->toBe([]);
});

it('processes the sanitised body on the queue, checked against its own hash, and drops it after', function () {
    $this->registry->register('dolibarr', new AfinaSanitisingVerifier(), $seen = new class ($this->processor) implements ConnectorWebhookProcessorInterface {
        public array $bodies = [];

        public function __construct(private AfinaFactProcessor $inner)
        {
        }

        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            $this->bodies[] = $rawBody;
            $this->inner->process($connection, $webhook, $rawBody);
        }
    });
    [$intake, $worker] = afinaQueuedIntake($this);

    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'token' => 'secret']));
    $report = $worker->run();

    expect($report->succeeded)->toBe(1)
        ->and($seen->bodies)->toBe(['{"id":"e1","type":"payment","receipt":"r1","amount":500}'])
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'body' => null])
        ->and($this->processor->results)->toHaveCount(1);
});

it('checks a body stored before stored_body_hash existed against body_hash', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    DB::table('afina_webhook_receipts')->update(['stored_body_hash' => null]);

    expect($worker->run()->succeeded)->toBe(1)->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed');
});

it('restores an expired body on a redelivery so the queued job can still run', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    afinaFlakyProcessor($this, 1);
    [$intake, $worker] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];

    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $worker->run();
    $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    $purged = DB::table('afina_webhook_receipts')->value('body');
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    afinaAdvance(30);
    $worker->run();
    Carbon\Carbon::setTestNow();

    expect($purged)->toBeNull()
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'body' => null])
        ->and($this->processor->results)->toHaveCount(1);
});

it('does not restore a body erased for a data subject on a natural-key redelivery', function () {
    $intake = ($this->make)(262144, true, afinaIdleHandoff());
    $body = ['id' => 'e1', 'type' => 'x', 'natural' => true, 'email' => 'jana@example.com'];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $erased = (new Elcreator\aFina\Privacy\SubjectData())->erase(new Elcreator\aFina\Privacy\SubjectSelector([], ['jana@example.com']), 'dpo', 'request');

    $again = $intake->handle($this->connection->publicId(), afinaSigned($body));

    expect(json_encode($erased))->toContain('"webhook_receipts":1')
        ->and($again->status)->toBe(200)->and(DB::table('afina_webhook_receipts')->value('body'))->toBeNull();
});

it('runs a queued webhook whose body expired before the worker once the sender redelivers it', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    [$intake, $worker] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];

    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    $stalled = $worker->run();
    $state = DB::table('afina_webhook_receipts')->value('state');
    $again = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $worker->run();
    Carbon\Carbon::setTestNow();

    expect($stalled->dead)->toBe(1)->and($state)->toBe('failed')->and($again->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'body' => null])
        ->and($this->processor->results)->toHaveCount(1);
});

it('runs a redelivery that restores the body while the worker fails the bodiless receipt', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    $jobs = new Elcreator\aFina\Jobs\JobHandlerRegistry();
    $inner = new Elcreator\aFina\Webhooks\WebhookJobHandler($this->registry, $this->receipts, $this->repo);
    $intake = null;
    $redeliver = function () use (&$intake, $body) {
        return $intake->handle($this->connection->publicId(), afinaSigned($body));
    };
    // The redelivery lands after the handler read no body, before the worker records its permanent failure.
    $jobs->register(Elcreator\aFina\Webhooks\WebhookJobHandler::TYPE, new class ($inner, $redeliver) implements Elcreator\aFina\Jobs\JobHandlerInterface {
        public ?object $answer = null;

        public function __construct(private object $inner, private Closure $redeliver)
        {
        }

        public function execute(Elcreator\aFina\Jobs\JobRequest $request, Elcreator\aFina\Jobs\JobRuntime $runtime): Elcreator\aFina\Jobs\JobOutcome
        {
            $outcome = $this->inner->execute($request, $runtime);
            $this->answer ??= ($this->redeliver)();

            return $outcome;
        }
    });
    $intake = ($this->make)(262144, true, new Elcreator\aFina\Webhooks\QueuedWebhookHandoff(new Elcreator\aFina\Jobs\DatabaseTaskQueue($jobs), true));
    $worker = new Elcreator\aFina\Jobs\JobWorker($jobs, new Elcreator\aFina\Delivery\Heartbeat());

    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    $raced = $worker->run();
    $worker->run();
    Carbon\Carbon::setTestNow();

    expect($raced->dead)->toBe(1)->and($raced->requeued)->toBe(1)
        ->and(DB::table('afina_jobs')->count())->toBe(1)
        ->and(DB::table('afina_jobs')->value('status'))->toBe('succeeded')
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'body' => null])
        ->and($this->processor->results)->toHaveCount(1);
});

it('processes a queued webhook whose body a redelivery restored between its first read and its claim', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $stored = DB::table('afina_webhook_receipts')->first(['body', 'stored_body_hash']);
    $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    $restored = false;
    // The handler has already read the bodiless row; the body comes back right as it claims.
    DB::listen(function ($query) use (&$restored, $stored) {
        if (!$restored && str_contains($query->sql, 'update') && str_contains($query->sql, 'claim_token')) {
            $restored = true;
            DB::table('afina_webhook_receipts')->update(['body' => $stored->body, 'stored_body_hash' => $stored->stored_body_hash]);
        }
    });

    $report = $worker->run();

    expect($restored)->toBeTrue()
        ->and($report->succeeded)->toBe(1)->and($report->dead)->toBe(0)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('does not extend the claim lease of a processing receipt when purging its body', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    [$intake] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $this->receipts->claim(DB::table('afina_webhook_receipts')->value('id'));
    afinaAdvance(Elcreator\aFina\Webhooks\WebhookReceipts::CLAIM_LEASE_SECONDS - 10);

    $purged = $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    afinaAdvance(20);
    $taken = $this->receipts->claim(DB::table('afina_webhook_receipts')->value('id'));
    Carbon\Carbon::setTestNow();

    expect($purged)->toBe(1)
        ->and($taken)->not->toBeNull();
});

it('quarantines a queued webhook whose stored body no longer matches its hash', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    DB::table('afina_webhook_receipts')->update(['body' => '{"id":"e1","type":"payment","receipt":"r1","amount":9}']);

    expect($worker->run()->dead)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'quarantined', 'reason' => 'body_mismatch'])
        ->and($this->processor->results)->toBe([]);
});

it('does not process a redelivery naming a subject erased after its unsettled body was purged', function () {
    afinaFlakyProcessor($this, 1);
    $intake = ($this->make)(262144, true);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'customer' => ['email' => 'jana@example.com']];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    $erased = (new Elcreator\aFina\Privacy\SubjectData())->erase(new Elcreator\aFina\Privacy\SubjectSelector([], ['jana@example.com']), 'dpo', 'request');

    $again = $intake->handle($this->connection->publicId(), afinaSigned($body));
    $receipt = DB::table('afina_webhook_receipts')->first();

    expect(json_encode($erased))->toContain('"webhook_receipts":0')
        ->and($again->status)->toBe(200)->and($again->body)->toBe(['status' => 'duplicate'])
        ->and($receipt)->toMatchObject(['state' => 'quarantined', 'reason' => 'erased', 'body' => null, 'body_hash' => WebhookReceipts::erasedHash($receipt->id)])
        ->and($this->processor->results)->toBe([]);
});

it('settles a queued receipt erased for a data subject without processing it', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'email' => 'jana@example.com']));
    (new Elcreator\aFina\Privacy\SubjectData())->erase(new Elcreator\aFina\Privacy\SubjectSelector([], ['jana@example.com']), 'dpo', 'request');

    expect($worker->run()->succeeded)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'quarantined', 'reason' => 'erased'])
        ->and($this->processor->results)->toBe([]);
});

it('still processes a redelivery of a purged receipt that names no erased identifier', function () {
    afinaFlakyProcessor($this, 1);
    $intake = ($this->make)(262144, true);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'note' => "say \"hi\" \\ bye"];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $this->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    (new Elcreator\aFina\Privacy\SubjectData())->erase(new Elcreator\aFina\Privacy\SubjectSelector([], ['jana@example.com']), 'dpo', 'request');

    expect($intake->handle($this->connection->publicId(), afinaSigned($body))->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('restores a purged body of a processing receipt without touching its claim', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $claimedAt = Carbon\Carbon::now()->subSeconds(10)->startOfSecond();
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'claim_token' => 'other', 'body' => null, 'updated_at' => $claimedAt]);

    $status = $intake->handle($this->connection->publicId(), afinaSigned($body))->status;
    $receipt = DB::table('afina_webhook_receipts')->first();

    expect($status)->toBe(200)
        ->and($receipt->body)->not->toBeNull()
        ->and($receipt->claim_token)->toBe('other')
        ->and(Carbon\Carbon::parse($receipt->updated_at)->equalTo($claimedAt))->toBeTrue();

    // Once the claim is abandoned, the job reclaims the receipt and finds its body.
    DB::table('afina_webhook_receipts')->update(['updated_at' => Carbon\Carbon::now()->subHour()]);
    $worker->run();

    expect(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('never restores the body of an erased processing receipt', function () {
    [$intake] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    $id = DB::table('afina_webhook_receipts')->value('id');
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'claim_token' => 'other', 'body' => null, 'body_hash' => WebhookReceipts::erasedHash($id)]);

    $this->receipts->restoreBody($id, new VerifiedWebhook('live', 'payment', 'e1'), json_encode($body));

    expect(DB::table('afina_webhook_receipts')->value('body'))->toBeNull();
});

it('gives a body restored by a redelivery a fresh retention window', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    [$intake, $worker] = afinaQueuedIntake($this);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    Carbon\Carbon::setTestNow('2026-12-07 11:00:00');
    $this->receipts->purgeBodies(Carbon\Carbon::now()->subHours(24));
    $worker->run();
    Carbon\Carbon::setTestNow('2026-12-07 11:30:00');
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    Carbon\Carbon::setTestNow('2026-12-07 12:00:00');
    $cleared = $this->receipts->purgeBodies(Carbon\Carbon::now()->subHours(24));
    $kept = DB::table('afina_webhook_receipts')->value('body');
    $worker->run();
    Carbon\Carbon::setTestNow();

    expect($cleared)->toBe(0)->and($kept)->not->toBeNull()
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('counts a body stored before body_stored_at existed from received_at', function () {
    Carbon\Carbon::setTestNow('2026-12-06 10:00:00');
    ($this->make)(262144, true, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'x']));
    DB::table('afina_webhook_receipts')->update(['body_stored_at' => null]);
    Carbon\Carbon::setTestNow();

    expect($this->receipts->purgeBodies(Carbon\Carbon::parse('2026-12-06 10:00:01')))->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('body'))->toBeNull();
});

/** Delivers $body once, purges its unsettled body, erases $subject and redelivers the same bytes. */
function afinaRedeliverAfterErasure(object $t, array $body, Elcreator\aFina\Privacy\SubjectSelector $subject): object
{
    afinaFlakyProcessor($t, 1);
    $intake = ($t->make)(262144, true);
    $intake->handle($t->connection->publicId(), afinaSigned($body));
    $t->receipts->purgeBodies(Carbon\Carbon::now()->addSecond());
    (new Elcreator\aFina\Privacy\SubjectData())->erase($subject, 'dpo', 'request');
    $intake->handle($t->connection->publicId(), afinaSigned($body));

    return DB::table('afina_webhook_receipts')->first();
}

function afinaExternalRef(string $connectionId, string $externalId, string $localType = 'evo_user', string $localId = '7'): void
{
    DB::table('afina_external_refs')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(), 'provider' => 'dolibarr', 'connection_id' => $connectionId, 'entity_type' => 'customer',
        'local_type' => $localType, 'local_id' => $localId, 'external_id' => $externalId, 'created_at' => Carbon\Carbon::now(), 'updated_at' => Carbon\Carbon::now(),
    ]);
}

it('processes a redelivery whose short string equals an erased local id', function () {
    $receipt = afinaRedeliverAfterErasure($this, ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'order' => '42'],
        new Elcreator\aFina\Privacy\SubjectSelector([['type' => 'evo_user', 'id' => '42']]));

    expect($receipt->state)->toBe('processed')->and($this->processor->results)->toHaveCount(1);
});

it('refuses a redelivery naming an erased email in another case', function (string $inBody, string $erased) {
    $receipt = afinaRedeliverAfterErasure($this, ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'email' => $inBody],
        new Elcreator\aFina\Privacy\SubjectSelector([], [$erased]));

    expect($receipt)->toMatchObject(['state' => 'quarantined', 'reason' => 'erased'])->and($this->processor->results)->toBe([]);
})->with([
    'body in mixed case' => ['Jana@Example.COM', 'jana@example.com'],
    'erased in mixed case' => ['jana@example.com', ' Jana@Example.com '],
]);

it('still reads an email mark written before emails were normalized', function () {
    afinaFlakyProcessor($this, 1);
    $intake = ($this->make)(262144, true);
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'email' => 'Jana@Example.COM'];
    $intake->handle($this->connection->publicId(), afinaSigned($body));
    DB::table('afina_erasure_marks')->insert(['identifier_hash' => (new Elcreator\aFina\Privacy\Erasures())->hash('Jana@Example.COM'), 'keyed' => true, 'erasure_id' => (string) Illuminate\Support\Str::uuid()]);
    $intake->handle($this->connection->publicId(), afinaSigned($body));

    expect(DB::table('afina_webhook_receipts')->value('reason'))->toBe('erased')->and($this->processor->results)->toBe([]);
});

it('matches an erased external id only within its own connection', function (bool $sameConnection, string $state) {
    afinaExternalRef($sameConnection ? $this->connection->id() : (string) Illuminate\Support\Str::uuid(), 'cus_ABC123');
    $receipt = afinaRedeliverAfterErasure($this, ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'customer' => 'cus_ABC123'],
        new Elcreator\aFina\Privacy\SubjectSelector([], ['cus_ABC123']));

    expect($receipt->state)->toBe($state);
})->with([
    'same connection' => [true, 'quarantined'],
    'other connection' => [false, 'processed'],
]);

it('marks the external ids bound to an erased local identity, not those of another entity with the same id', function (string $type, string $state) {
    afinaExternalRef($this->connection->id(), 'REF-000042', $type, '42');
    $receipt = afinaRedeliverAfterErasure($this, ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'ref' => 'REF-000042'],
        new Elcreator\aFina\Privacy\SubjectSelector([['type' => 'evo_user', 'id' => '42']]));

    expect($receipt->state)->toBe($state);
})->with([
    'bound to the subject' => ['evo_user', 'quarantined'],
    'an order with the same id' => ['order', 'processed'],
]);

/** A verifier that throws $e, after a valid signature. */
function afinaThrowingVerifier(Throwable $e): ConnectorWebhookVerifierInterface
{
    return new class ($e) implements ConnectorWebhookVerifierInterface {
        public function __construct(private Throwable $e)
        {
        }

        public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
        {
            throw $this->e;
        }
    };
}

final class AfinaMemoryLogger extends Psr\Log\AbstractLogger
{
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}

it('answers 400 to a body the verifier reports as malformed', function () {
    $this->registry->register('dolibarr', afinaThrowingVerifier(new Elcreator\aFina\Webhooks\MalformedWebhookException('not json')), $this->processor);
    $logger = new AfinaMemoryLogger();
    $intake = new ConnectorWebhookIntake($this->repo, $this->registry, $this->receipts, new SynchronousWebhookHandoff($this->registry, $this->receipts), 262144, 300, false, $logger);

    $response = $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1']));

    expect($response->status)->toBe(400)->and($response->body)->toBe(['error' => 'bad_request'])
        ->and($logger->records)->toBe([])
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(0);
});

it('logs a verifier crash without the payload and answers 503 so the sender retries', function () {
    $this->registry->register('dolibarr', afinaThrowingVerifier(new RuntimeException('SQLSTATE: gone, body {"card":"4111"}')), $this->processor);
    $logger = new AfinaMemoryLogger();
    $intake = new ConnectorWebhookIntake($this->repo, $this->registry, $this->receipts, new SynchronousWebhookHandoff($this->registry, $this->receipts), 262144, 300, false, $logger);

    $response = $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'card' => '4111']));

    expect($response->status)->toBe(503)->and($response->body)->toBe(['error' => 'verification_failed'])
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0][0])->toBe('error')
        ->and($logger->records[0][2])->toBe(['provider' => 'dolibarr', 'exception' => RuntimeException::class])
        ->and(json_encode($logger->records))->not->toContain('4111')
        ->and(DB::table('afina_webhook_receipts')->count())->toBe(0);
});

it('does not run the processor for a concurrent delivery of a receipt being processed', function () {
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    $concurrent = null;
    $calls = 0;
    // The second delivery arrives while the first is still inside its processor.
    $this->registry->register('dolibarr', new AfinaHmacVerifier(), new class ($this->processor, function () use (&$concurrent, $body) {
        $concurrent ??= $this->intake->handle($this->connection->publicId(), afinaSigned($body));
    }, $calls) implements ConnectorWebhookProcessorInterface {
        public function __construct(private AfinaFactProcessor $inner, private Closure $during, private int &$calls)
        {
        }

        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            if (++$this->calls === 1) {
                ($this->during)();
            }

            $this->inner->process($connection, $webhook, $rawBody);
        }
    });

    $first = $this->intake->handle($this->connection->publicId(), afinaSigned($body));

    expect($calls)->toBe(1)
        ->and($concurrent->status)->toBe(503)
        ->and($first->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('does not let a late failed mark overwrite a processed receipt', function () {
    $this->intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $id = DB::table('afina_webhook_receipts')->value('id');

    $this->receipts->mark($id, 'failed', RuntimeException::class);

    expect(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'reason' => null]);
});

it('reclaims a receipt left processing past the claim lease by a redelivery', function (int $age, int $status, string $state, int $facts) {
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500];
    ($this->make)(262144, false, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned($body));
    // A process that died mid-processing leaves the claim behind.
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'updated_at' => Carbon\Carbon::now()->subSeconds($age)]);

    $response = $this->intake->handle($this->connection->publicId(), afinaSigned($body));

    expect($response->status)->toBe($status)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe($state)
        ->and($this->processor->results)->toHaveCount($facts);
})->with([
    'in flight' => [10, 503, 'processing', 0],
    'abandoned' => [3600, 200, 'processed', 1],
]);

it('leaves a queued webhook claimed by another worker to it, and reclaims an abandoned claim', function (int $age, int $retried, string $state, int $facts) {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'updated_at' => Carbon\Carbon::now()->subSeconds($age)]);

    $report = $worker->run();

    expect($report->retried)->toBe($retried)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe($state)
        ->and($this->processor->results)->toHaveCount($facts);
})->with([
    'in flight' => [10, 1, 'processing', 0],
    'abandoned' => [3600, 0, 'processed', 1],
]);

it('does not let a queued crash overwrite a receipt settled meanwhile', function () {
    $this->registry->register('dolibarr', new AfinaHmacVerifier(), new class () implements ConnectorWebhookProcessorInterface {
        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            // Another party settles the receipt while this run is still going, then this run crashes.
            DB::table('afina_webhook_receipts')->update(['state' => 'processed']);

            throw new RuntimeException('late crash');
        }
    });
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));

    $worker->run();

    expect(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'reason' => null]);
});

it('does not process an abandoned claim whose redelivery names an erased subject', function () {
    $body = ['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500, 'customer' => ['email' => 'jana@example.com']];
    ($this->make)(262144, false, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned($body));
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'updated_at' => Carbon\Carbon::now()->subHour()]);
    (new Elcreator\aFina\Privacy\SubjectData())->erase(new Elcreator\aFina\Privacy\SubjectSelector([], ['jana@example.com']), 'dpo', 'request');

    $again = $this->intake->handle($this->connection->publicId(), afinaSigned($body));

    expect($again->status)->toBe(200)
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'quarantined', 'reason' => 'erased'])
        ->and($this->processor->results)->toBe([]);
});

it('lets only the claim that holds a receipt settle it after a takeover', function () {
    ($this->make)(262144, false, afinaIdleHandoff())->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    $id = DB::table('afina_webhook_receipts')->value('id');
    $old = $this->receipts->claim($id);
    // The first owner outlives the lease; a redelivery takes the receipt over.
    Carbon\Carbon::setTestNow(Carbon\Carbon::now()->addSeconds(WebhookReceipts::CLAIM_LEASE_SECONDS + 1));
    $new = $this->receipts->claim($id);

    try {
        $staleFailed = $this->receipts->mark($id, 'failed', RuntimeException::class, $old);
        $thirdClaim = $this->receipts->claim($id);
        $staleProcessed = $this->receipts->processClaimed($id, $old, null, $this->connection, new VerifiedWebhook('live', 'payment', 'e1'), '{}');
        $state = DB::table('afina_webhook_receipts')->value('state');
        $owned = $this->receipts->mark($id, 'processed', null, $new);
    } finally {
        Carbon\Carbon::setTestNow();
    }

    expect($old)->toBeString()->and($new)->toBeString()->not->toBe($old)
        ->and($staleFailed)->toBeFalse()
        ->and($thirdClaim)->toBeNull()
        ->and($staleProcessed)->toBe(['processing', null])
        ->and($state)->toBe('processing')
        ->and($owned)->toBeTrue()
        ->and(DB::table('afina_webhook_receipts')->first())->toMatchObject(['state' => 'processed', 'claim_token' => null]);
});

it('waits out another claim on the last attempt of a queued webhook instead of dying', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    // The previous attempt lost its job lease while a claim taken 10 s ago is still live; this run is the last one.
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'claim_token' => 'other', 'updated_at' => Carbon\Carbon::now()->subSeconds(10)]);
    DB::table('afina_jobs')->update(['attempts' => DB::table('afina_jobs')->value('max_attempts') - 1]);
    $start = Carbon\Carbon::now();

    try {
        $waiting = $worker->run();
        $job = DB::table('afina_jobs')->first();
        Carbon\Carbon::setTestNow($start->copy()->addSeconds(WebhookReceipts::CLAIM_LEASE_SECONDS));
        $resumed = $worker->run();
    } finally {
        Carbon\Carbon::setTestNow();
    }

    expect($waiting->retried)->toBe(1)->and($waiting->dead)->toBe(0)
        ->and($job->status)->toBe('retry')
        ->and((int) $job->attempts)->toBe((int) $job->max_attempts - 1)
        ->and(Carbon\Carbon::parse($job->available_at)->diffInSeconds($start, true))->toBeGreaterThanOrEqual(WebhookReceipts::CLAIM_LEASE_SECONDS - 10)
        ->and($resumed->succeeded)->toBe(1)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('processed')
        ->and($this->processor->results)->toHaveCount(1);
});

it('retries a queued webhook whose receipt the holder marks failed right after this run lost the claim', function () {
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));
    DB::table('afina_webhook_receipts')->update(['state' => 'processing', 'claim_token' => 'other', 'updated_at' => Carbon\Carbon::now()->subSeconds(10)]);
    $flipped = false;
    // The holder crashes and records `failed` between the refused claim and the state lookup.
    DB::listen(function ($query) use (&$flipped) {
        if (!$flipped && str_contains($query->sql, 'update') && str_contains($query->sql, 'claim_token')) {
            $flipped = true;
            DB::table('afina_webhook_receipts')->update(['state' => 'failed', 'claim_token' => null]);
        }
    });

    $report = $worker->run();
    $job = DB::table('afina_jobs')->first();

    expect($flipped)->toBeTrue()
        ->and($report->succeeded)->toBe(0)->and($report->retried)->toBe(1)
        ->and($job->status)->toBe('retry')
        ->and((int) $job->attempts)->toBe(0)
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('failed');
});

it('retries a queued webhook whose claim was taken over and then failed while it ran', function () {
    $this->registry->register('dolibarr', new AfinaHmacVerifier(), new class () implements ConnectorWebhookProcessorInterface {
        public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
        {
            // Another owner takes the claim over and fails while this run is still going.
            DB::table('afina_webhook_receipts')->update(['state' => 'failed', 'claim_token' => null]);
        }
    });
    [$intake, $worker] = afinaQueuedIntake($this);
    $intake->handle($this->connection->publicId(), afinaSigned(['id' => 'e1', 'type' => 'payment', 'receipt' => 'r1', 'amount' => 500]));

    $report = $worker->run();

    expect($report->succeeded)->toBe(0)->and($report->retried)->toBe(1)
        ->and(DB::table('afina_jobs')->value('status'))->toBe('retry')
        ->and(DB::table('afina_webhook_receipts')->value('state'))->toBe('failed');
});
