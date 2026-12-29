<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\SubjectEraseCommand;
use Elcreator\aFina\Console\SubjectExportCommand;
use Elcreator\aFina\Console\SubjectFindCommand;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxException;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

function afinaK10Customer(string $id, string $email, string $type = 'customer', string $entityType = 'customer'): IntegrationEvent
{
    return IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => 'CustomerUpdated',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => $entityType,
        'source_entity_id' => $id,
        'occurred_at' => '2026-12-06T10:00:00.000Z',
        'recorded_at' => '2026-12-06T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => ['status' => 'active', 'amount_minor' => 100, 'currency' => 'EUR', 'email' => $email, 'customer_id' => $id],
    ]);
}

function afinaK10Run($command, array $args, array $params = []): array
{
    $output = new BufferedOutput();
    $input = new ArrayInput($args, $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    return [$command->handle(...$params), $output->fetch()];
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->subscriptions = new SubscriptionRegistry();
    $this->subscriptions->subscribe('erp', [SubscriptionRegistry::ALL]);
    $this->publisher = new OutboxPublisher($this->subscriptions, 'eu');
    $this->data = new SubjectData();

    $this->jana = afinaK10Customer('42', 'jana@example.com');
    $this->other = afinaK10Customer('420', 'petr@example.com');
    $this->publisher->publish($this->jana);
    $this->publisher->publish($this->other);

    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_JANA'));
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '420'), 'cus_PETR'));

    $now = Carbon::now();
    DB::table('afina_webhook_receipts')->insert([
        ['id' => afinaRowId('r1'), 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_1', 'body_hash' => 'sha256:aa', 'stored_body_hash' => 'sha256:cc', 'body_size' => 40,
            'body' => '{"customer":"cus_JANA","email":"jana@example.com"}', 'state' => 'processed', 'received_at' => $now],
        ['id' => afinaRowId('r2'), 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_2', 'body_hash' => 'sha256:bb', 'stored_body_hash' => null, 'body_size' => 40,
            'body' => '{"customer":"cus_PETR"}', 'state' => 'processed', 'received_at' => $now],
    ]);
    DB::table('afina_facts')->insert([
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e10', 'kind' => 'PaymentCaptured', 'producer' => 'stripe', 'provider' => 'stripe',
        'receipt_id' => 'ch_1', 'money' => '{"amount_minor":100,"currency":"EUR"}', 'occurred_at' => $now, 'state' => 'verified',
        'context' => '{"payer":"cus_JANA","name":"Jana Novakova"}',
    ]);
    DB::table('afina_deliveries')->where('event_id', $this->jana->event_id)->update(['remote_receipt' => '{"to":"jana@example.com"}', 'remedy' => 'Ask jana@example.com to confirm.']);

    $this->jana = new SubjectSelector([['type' => 'customer', 'id' => '42']]);
    $this->worker = fn (?Minimiser $m = null) => new DeliveryWorker(
        $this->subscriptions, new EventStore(), new Backoff(3, 30, 3600), new Heartbeat(), 60, 10, null, $m
    );
});

afterEach(function () {
    Carbon::setTestNow();
});

it('exports every location that holds the subject and nothing of others', function () {
    $export = $this->data->export($this->jana);

    expect($export['identifiers'])->toContain('42', 'cus_JANA')->not->toContain('420')
        ->and(array_keys($export['locations']))->toBe(SubjectData::LOCATIONS)
        ->and(array_column($export['locations']['external_refs'], 'external_id'))->toBe(['cus_JANA'])
        ->and(array_map('rtrim', array_column($export['locations']['webhook_receipts'], 'id')))->toBe([afinaRowId('r1')])
        ->and(array_column($export['locations']['facts'], 'receipt_id'))->toBe(['ch_1'])
        ->and(array_column($export['locations']['events'], 'event_id'))->toBe([$this->jana_event ?? $export['locations']['events'][0]['event_id']])
        ->and($export['locations']['events'])->toHaveCount(1)
        ->and($export['locations']['deliveries'])->toHaveCount(1)
        ->and(json_encode($export))->not->toContain('petr@example.com');
});

it('finds a subject by external id alone', function () {
    $counts = $this->data->counts(new SubjectSelector([], ['cus_JANA']));

    expect($counts['external_refs'])->toBe(1)->and($counts['events'])->toBe(1)->and($counts['webhook_receipts'])->toBe(1);
});

it('finds a subject whose value is stored in another case', function () {
    $counts = $this->data->counts(new SubjectSelector([], ['JANA@Example.COM']));

    expect($counts['webhook_receipts'])->toBe(1);
});

it('matches non-email identifiers exactly on PostgreSQL in find and erase', function () {
    DB::table('afina_webhook_receipts')->insert(['id' => afinaRowId('r9'), 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_9', 'body_hash' => 'sha256:dd',
        'stored_body_hash' => null, 'body_size' => 30, 'body' => '{"customer":"customera"}', 'state' => 'processed', 'received_at' => Carbon::now()]);
    $subject = new SubjectSelector([], ['CustomerA']);

    expect($this->data->counts($subject)['webhook_receipts'])->toBe(0);
    $this->data->erase($subject, 'dpo', 'request');
    expect(DB::table('afina_webhook_receipts')->where('id', afinaRowId('r9'))->value('body'))->toBe('{"customer":"customera"}');
})->skip(getenv('AFINA_TEST_DB') !== 'pgsql', 'PostgreSQL only: SQLite and MySQL LIKE is case-insensitive');

it('replaces personal data with a tombstone and audits the erasure', function () {
    $result = $this->data->erase($this->jana, 'dpo', 'subject request');
    $row = DB::table('afina_events')->where('source_entity_id', '42')->first();
    $stored = (new EventStore())->find($row->event_id);

    expect($result['summary'])->toEqual(['external_refs' => 1, 'webhook_receipts' => 1, 'deliveries' => 1, 'facts' => 1, 'events' => 1, 'source_state' => 0, 'source_journal' => 0, 'documents' => 0, 'reconciliations' => 0, 'buyer_mails' => 0, 'package_mails' => 0])
        ->and($stored->event->payload)->toEqual(['status' => 'active', 'amount_minor' => 100, 'currency' => 'EUR'])
        ->and(array_column($stored->redactions, 'path'))->toContain('/email', '/customer_id')
        ->and($row->erased_at)->not->toBeNull()
        ->and($row->canonical_bytes)->not->toContain('jana@example.com')->and($row->payload)->not->toContain('jana@example.com')
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('r1'))->value('body'))->toBeNull()
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('r1'))->value('stored_body_hash'))->toBeNull()
        ->and(DB::table('afina_facts')->value('context'))->toBeNull()
        ->and(DB::table('afina_deliveries')->where('event_id', $row->event_id)->value('remote_receipt'))->toBeNull()
        ->and(DB::table('afina_deliveries')->where('event_id', $row->event_id)->value('remedy'))->toBeNull()
        ->and(DB::table('afina_external_refs')->where('local_id', '42')->count())->toBe(0)
        ->and(DB::table('afina_events')->where('source_entity_id', '420')->value('erased_at'))->toBeNull()
        ->and(DB::table('afina_external_refs')->where('local_id', '420')->count())->toBe(1);

    $audit = DB::table('afina_erasures')->first();

    expect($audit->actor_id)->toBe('dpo')->and($audit->id)->toBe($result['erasure_id'])
        ->and(json_encode($audit))->not->toContain('jana')->not->toContain('cus_JANA');
});

it('does not bring erased data back through replay, redelivery or re-import', function () {
    $eventId = DB::table('afina_events')->where('source_entity_id', '42')->value('event_id');
    $this->data->erase($this->jana, 'dpo', 'subject request');
    $seen = [];
    $erp = new class ($seen) implements \Elcreator\aFina\Delivery\EventSubscriberInterface {
        public function __construct(public array &$seen)
        {
        }

        public function id(): string
        {
            return 'erp';
        }

        public function eventTypes(): array
        {
            return ['*'];
        }

        public function handle(IntegrationEvent $event): \Elcreator\aFina\Delivery\DeliveryOutcome
        {
            $this->seen[] = $event->payload;

            return \Elcreator\aFina\Delivery\DeliveryOutcome::permanent('stop');
        }
    };
    $this->subscriptions->register($erp);

    // A full-mode consumer still only gets the tombstone, also after an operator redelivery.
    $worker = ($this->worker)(new Minimiser(['erp' => ['mode' => 'full']]));
    $worker->run();
    $delivery = DB::table('afina_deliveries')->where('event_id', $eventId)->value('id');
    (new DeliveryOperations())->redeliver($delivery, 'op', 'replay');
    $worker->run();

    expect($seen)->toHaveCount(3)
        ->and(json_encode($seen))->not->toContain('jana@example.com')->not->toContain('"42"');

    // Publishing the original content again is a conflict, not a restore.
    $original = IntegrationEvent::fromArray(array_replace(afinaK10Customer('42', 'jana@example.com')->toArray(), ['event_id' => $eventId]));
    expect(fn () => $this->publisher->publish($original))->toThrow(OutboxException::class);

    // The refs are not linked again.
    expect(fn () => (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_JANA')))
        ->toThrow(ReferenceException::class, 'erased');
    expect(DB::table('afina_external_refs')->where('local_id', '42')->count())->toBe(0);
});

it('requires an actor and a reason to erase', function () {
    expect(fn () => $this->data->erase($this->jana, '', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('afina_events')->whereNotNull('erased_at')->count())->toBe(0);
});

it('runs find, export and erase from the console', function () {
    $args = ['--local' => ['customer:42']];

    [$code, $out] = afinaK10Run(new SubjectFindCommand(), $args, [$this->data]);
    expect($code)->toBe(0)->and($out)->toContain('events            1')->and($out)->not->toContain('jana@');

    [$code, $out] = afinaK10Run(new SubjectExportCommand(), $args, [$this->data]);
    expect($code)->toBe(0)->and(json_decode($out, true)['locations']['events'])->toHaveCount(1);

    [$code] = afinaK10Run(new SubjectEraseCommand(), $args, [$this->data]);
    expect($code)->toBe(1)->and(DB::table('afina_events')->whereNotNull('erased_at')->count())->toBe(0);

    [$code, $out] = afinaK10Run(new SubjectEraseCommand(), $args + ['--force' => true, '--actor' => 'dpo', '--reason' => 'request'], [$this->data]);
    expect($code)->toBe(0)->and($out)->toContain('erasure ')
        ->and(DB::table('afina_events')->whereNotNull('erased_at')->count())->toBe(1);

    [$code] = afinaK10Run(new SubjectFindCommand(), [], [$this->data]);
    expect($code)->toBe(1);
});

it('treats an erased email as erased in any case and spacing, other identifiers exactly', function () {
    (new SubjectData())->erase(new SubjectSelector([], [' Jana@Example.com ', 'Cus_AbC123']), 'dpo', 'request');
    $erasures = new Elcreator\aFina\Privacy\Erasures();

    expect($erasures->isErased('jana@example.com'))->toBeTrue()
        ->and($erasures->isErased('JANA@EXAMPLE.COM'))->toBeTrue()
        ->and($erasures->isErased('Cus_AbC123'))->toBeTrue()
        ->and($erasures->isErased('cus_abc123'))->toBeFalse();
});

function afinaQa02Ref(string $provider, string $entityType, string $localType, string $localId, string $externalId): void
{
    DB::table('afina_external_refs')->insert(['id' => (string) Illuminate\Support\Str::uuid(), 'provider' => $provider, 'connection_id' => 'c1', 'environment' => 'live',
        'source' => 'shop', 'entity_type' => $entityType, 'local_type' => $localType, 'local_id' => $localId, 'external_id' => $externalId, 'role' => '',
        'created_at' => '2026-12-06 10:00:00', 'updated_at' => '2026-12-06 10:00:00']);
}

it('erases only the refs of the subject, not those of another type sharing an id', function () {
    afinaQa02Ref('stripe', 'invoice', 'order', '42', 'in_ORDER42');
    afinaQa02Ref('erp', 'product', 'product', '7', '42');
    // The same customer under another provider and an alias of its external id still belong to it.
    afinaQa02Ref('crm', 'contact', 'customer', '42', 'crm_JANA');
    afinaQa02Ref('crm', 'customer', 'contact', '9', 'cus_JANA');

    $result = $this->data->erase($this->jana, 'dpo', 'subject request');

    expect($result['summary']['external_refs'])->toBe(3)
        ->and(DB::table('afina_external_refs')->where('external_id', 'in_ORDER42')->count())->toBe(1)
        ->and(DB::table('afina_external_refs')->where('external_id', '42')->count())->toBe(1)
        ->and(DB::table('afina_external_refs')->whereIn('external_id', ['cus_JANA', 'crm_JANA'])->count())->toBe(0);
});

it('follows the local identity of an external-only subject to its other refs, typed', function () {
    afinaQa02Ref('stripe', 'invoice', 'order', '42', 'in_ORDER42');
    afinaQa02Ref('crm', 'contact', 'customer', '42', 'crm_JANA');

    $refs = array_column($this->data->find(new SubjectSelector([], ['cus_JANA']))['rows']['external_refs'], 'external_id');

    expect($refs)->toEqualCanonicalizing(['cus_JANA', 'crm_JANA']);
});

function afinaQa02State(string $type, string $id, string $snapshot): void
{
    DB::table('afina_source_state')->insert(['source' => 'shop', 'environment' => 'live', 'local_type' => $type, 'local_id' => $id, 'revision' => 1,
        'last_fingerprint' => 'sha256:' . str_repeat('0', 64), 'last_snapshot' => $snapshot, 'created_at' => '2026-12-06 10:00:00', 'updated_at' => '2026-12-06 10:00:00']);
}

it('erases the source state of the subject, not that of another type sharing its id', function () {
    afinaQa02State('customer', '42', '{"name":"Jana"}');
    afinaQa02State('order', '42', '{"total":"9.00"}');

    $result = $this->data->erase($this->jana, 'dpo', 'subject request');

    expect($result['summary']['source_state'])->toBe(1)
        ->and(DB::table('afina_source_state')->where('local_type', 'customer')->value('last_snapshot'))->toBeNull()
        ->and(DB::table('afina_source_state')->where('local_type', 'order')->value('last_snapshot'))->json()->toBe(['total' => '9.00']);
});

function afinaQa02Event(string $type, string $id, array $payload): IntegrationEvent
{
    return IntegrationEvent::fromArray(array_replace(afinaK10Customer($id, 'x@example.com', $type, $type)->toArray(),
        ['event_id' => IntegrationEvent::newId(), 'event_type' => 'Updated', 'payload' => $payload]));
}

function afinaQa02Journal(string $aggregate, ?string $eventId, string $after): void
{
    DB::table('afina_source_journal')->insert(['source' => 'shop', 'environment' => 'live', 'aggregate_key' => $aggregate, 'revision' => 1,
        'mutation_key' => 'shop:live:' . $aggregate . ':1', 'event_id' => $eventId, 'before' => null, 'after' => $after,
        'fingerprint' => 'sha256:' . str_repeat('0', 64), 'created_at' => '2026-12-06 10:00:00']);
}

it('does not take a short id of the subject for any equal string value in the stored bytes', function () {
    $own = afinaQa02Event('customer', '1', ['status' => 'active', 'note' => 'hello']);
    $line = afinaQa02Event('product', '9', ['status' => 'active', 'quantity' => '1']);
    $order = afinaQa02Event('order', '1', ['status' => 'paid']);
    foreach ([$own, $line, $order] as $event) {
        $this->publisher->publish($event);
    }

    $this->data->erase(new SubjectSelector([['type' => 'customer', 'id' => '1']]), 'dpo', 'subject request');
    $erased = DB::table('afina_events')->whereNotNull('erased_at')->pluck('event_id')->all();

    expect($erased)->toBe([$own->event_id]);
});

it('keeps the order, its state and its journal when a customer with the same id is erased', function () {
    $order = afinaQa02Event('order', '42', ['status' => 'paid', 'order_id' => '42', 'amount_minor' => 900, 'currency' => 'EUR']);
    $this->publisher->publish($order);
    // An order of the customer names it by a typed key and stays findable.
    $placed = afinaQa02Event('order', '77', ['status' => 'paid', 'customer_id' => '42']);
    $this->publisher->publish($placed);
    afinaQa02State('order', '42', '{"id":"42","total":"9.00"}');
    afinaQa02Journal('order:42', $order->event_id, '{"id":"42","total":"9.00"}');
    afinaQa02Journal('customer:42', null, '{"id":"42","name":"Jana"}');

    $found = $this->data->find($this->jana)['rows'];
    $this->data->erase($this->jana, 'dpo', 'subject request');

    expect(array_column($found['events'], 'source_entity_id'))->toEqualCanonicalizing(['42', '77'])
        ->and(array_column($found['events'], 'source_entity_type'))->toEqualCanonicalizing(['customer', 'order'])
        ->and(DB::table('afina_events')->where('event_id', $order->event_id)->value('erased_at'))->toBeNull()
        ->and(DB::table('afina_source_state')->where('local_type', 'order')->value('last_snapshot'))->not->toBeNull()
        ->and(DB::table('afina_source_journal')->where('aggregate_key', 'order:42')->value('after'))->not->toBeNull()
        ->and(DB::table('afina_source_journal')->where('aggregate_key', 'customer:42')->value('after'))->toBeNull();
});

it('finds nothing in the stored bytes for a subject named only by a short external id', function () {
    afinaQa02State('order', '42', '{"total":"9.00"}');

    $counts = $this->data->counts(new SubjectSelector([], ['42']));

    expect($counts['source_state'])->toBe(0)->and($counts['facts'])->toBe(0)->and($counts['webhook_receipts'])->toBe(0);
});

it('finds the orders of an Evolution user in source state and journal as the order snapshot names it', function () {
    $snapshot = json_encode(['source' => 'scommerce', 'local_id' => '77', 'customer_id' => '42', 'guest_identity' => null], JSON_THROW_ON_ERROR);
    afinaQa02State('order', '77', $snapshot);
    // A MySQL JSON column returns its text with a space after each colon.
    afinaQa02Journal('order:77', null, '{"local_id": "77", "customer_id": "42"}');
    afinaQa02State('order', '78', json_encode(['local_id' => '78', 'customer_id' => '420'], JSON_THROW_ON_ERROR));

    $rows = $this->data->find(new SubjectSelector([['type' => 'evo_user', 'id' => '42']]))['rows'];

    expect(array_column($rows['source_state'], 'local_id'))->toBe(['77'])
        ->and(array_column($rows['source_journal'], 'aggregate_key'))->toBe(['order:77']);
});

it('finds a local id behind any valid JSON whitespace around the key and value', function () {
    $now = Carbon::now();
    foreach (['w1' => "{\"customer_id\" : \"42\"}", 'w2' => "{\"customer_id\":\n  \"42\"}", 'w3' => "{\"customer_id\"\t:\"420\"}"] as $id => $body) {
        DB::table('afina_webhook_receipts')->insert(['id' => afinaRowId($id), 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_' . $id, 'body_hash' => 'sha256:aa',
            'stored_body_hash' => null, 'body_size' => 40, 'body' => $body, 'state' => 'processed', 'received_at' => $now]);
    }

    $ids = array_column($this->data->find($this->jana)['rows']['webhook_receipts'], 'id');

    expect($ids)->toContain(afinaRowId('w1'), afinaRowId('w2'))->and($ids)->not->toContain(afinaRowId('w3'));
});

it('does not match an untyped external id to the source entity id of any entity type', function () {
    $rows = $this->data->find(new SubjectSelector([], ['42']))['rows'];

    expect($rows['events'])->toBe([]);
});

it('does not match a bare local id to receipt dedup keys or fact references', function () {
    $now = Carbon::now();
    DB::table('afina_webhook_receipts')->insert(['id' => afinaRowId('d42'), 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => '42', 'body_hash' => 'sha256:aa',
        'stored_body_hash' => null, 'body_size' => 2, 'body' => '{}', 'state' => 'processed', 'received_at' => $now]);
    DB::table('afina_facts')->insert(['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e11', 'kind' => 'PaymentCaptured', 'producer' => 'stripe', 'provider' => 'stripe',
        'receipt_id' => '42', 'evidence_ref' => '42', 'money' => '{"amount_minor":100,"currency":"EUR"}', 'occurred_at' => $now, 'state' => 'verified', 'context' => '{}']);

    $rows = $this->data->find($this->jana)['rows'];

    expect(array_column($rows['webhook_receipts'], 'id'))->not->toContain(afinaRowId('d42'))
        ->and(array_column($rows['facts'], 'receipt_id'))->not->toContain('42');
});

function afinaQa02Receipt(string $id, string $body): void
{
    DB::table('afina_webhook_receipts')->insert(['id' => $id, 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_' . $id, 'body_hash' => 'sha256:aa',
        'stored_body_hash' => null, 'body_size' => strlen($body), 'body' => $body, 'state' => 'processed', 'received_at' => Carbon::now()]);
}

it('keeps whitespace inside a JSON string value when matching a typed local id', function () {
    afinaQa02Receipt(afinaRowId('s1'), '{"customer_id":"4 2"}');
    afinaQa02Receipt(afinaRowId('s2'), '{"order": {"customer_id" : "4 2"}}');

    $jana = array_column($this->data->find($this->jana)['rows']['webhook_receipts'], 'id');
    $spaced = array_column($this->data->find(new SubjectSelector([['type' => 'customer', 'id' => '4 2']]))['rows']['webhook_receipts'], 'id');

    expect($jana)->not->toContain(afinaRowId('s1'))->and($jana)->not->toContain(afinaRowId('s2'))
        ->and($spaced)->toEqualCanonicalizing([afinaRowId('s1'), afinaRowId('s2')]);
});

it('finds a typed local id spelled with JSON unicode escapes in a foreign body', function () {
    afinaQa02Receipt(afinaRowId('u1'), '{"customer_id":"\u0034\u0032"}');
    afinaQa02Receipt(afinaRowId('u2'), '{"\u0063ustomer_id":"42"}');
    afinaQa02Receipt(afinaRowId('u3'), '{"customer_id":"\u0034\u0033"}');

    $ids = array_column($this->data->find(new SubjectSelector([['type' => 'customer', 'id' => '42']]))['rows']['webhook_receipts'], 'id');

    expect($ids)->toContain(afinaRowId('u1'))->and($ids)->toContain(afinaRowId('u2'))->and($ids)->not->toContain(afinaRowId('u3'));
});

it('skips text that is not valid JSON for typed local ids but still matches whole external values in it', function () {
    afinaQa02Receipt(afinaRowId('b1'), '"customer_id":"42" broken');
    afinaQa02Receipt(afinaRowId('b2'), 'to="jana@example.com" "customer_id":"42"');

    $ids = array_column($this->data->find(new SubjectSelector([['type' => 'customer', 'id' => '42']], ['jana@example.com']))['rows']['webhook_receipts'], 'id');

    expect($ids)->not->toContain(afinaRowId('b1'))->and($ids)->toContain(afinaRowId('b2'));
});

it('finds the payment and document events that name an order of the subject by order_local_id', function () {
    $payment = afinaQa02Event('payment', 'pay_1', ['status' => 'captured',
        'allocations' => [['allocation_id' => 'a1', 'commerce_source' => 'shop', 'order_local_id' => '77', 'amount_minor' => 900]]]);
    $document = afinaQa02Event('document', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e21', ['status' => 'issued',
        'orders' => [['commerce_source' => 'shop', 'order_local_type' => 'order', 'order_local_id' => '77']]]);
    $otherType = afinaQa02Event('document', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e22', ['status' => 'issued',
        'orders' => [['commerce_source' => 'shop', 'order_local_type' => 'quote', 'order_local_id' => '77']]]);
    $otherOrder = afinaQa02Event('payment', 'pay_2', ['status' => 'captured',
        'allocations' => [['allocation_id' => 'a2', 'commerce_source' => 'shop', 'order_local_id' => '78', 'amount_minor' => 100]]]);
    foreach ([$payment, $document, $otherType, $otherOrder] as $event) {
        $this->publisher->publish($event);
    }
    DB::table('afina_facts')->insert(['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e23', 'kind' => 'PaymentCaptured', 'producer' => 'stripe', 'provider' => 'stripe',
        'receipt_id' => 'ch_77', 'money' => '{"amount_minor":900,"currency":"EUR"}', 'occurred_at' => Carbon::now(), 'state' => 'verified',
        'canonical_event_id' => $payment->event_id]);

    $rows = $this->data->find(new SubjectSelector([['type' => 'order', 'id' => '77']]))['rows'];

    expect(array_column($rows['events'], 'event_id'))->toEqualCanonicalizing([$payment->event_id, $document->event_id])
        ->and(array_column($rows['facts'], 'fact_id'))->toBe(['0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e23'])
        ->and(array_column($rows['events'], 'event_id'))->not->toContain($otherType->event_id)
        ->and(SubjectData::namesLocal(['orders' => [['order_local_type' => 'quote', 'order_local_id' => '77']]], [['quote', '77']]))->toBeTrue();
});

it('covers every local id member of the event and document contracts', function () {
    $root = dirname(__DIR__, 2) . '/src/';
    $contracts = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        if (str_ends_with($file->getFilename(), 'Contract.php')) {
            $contracts[] = 'Elcreator\\aFina\\' . str_replace(['/', '.php'], ['\\', ''], substr(str_replace('\\', '/', $file->getPathname()), strlen($root)));
        }
    }
    $members = [];
    foreach ($contracts as $class) {
        $constants = (new ReflectionClass($class))->getConstants();
        array_walk_recursive($constants, function ($v) use (&$ids) {
            if (is_string($v) && preg_match('/^[a-z][a-z0-9_]*(_id|_ref|local[a-z_]*)$/D', $v)) {
                $ids[] = $v;
            }
        });
    }
    // Contract ids that name no local identity: provider and aFina ids, the untyped `local_ref` (see CHANGELOG), and a
    // capture treatment's `movement_ref`, the internal source's id of a money movement like `provider_ref`.
    $notLocal = ['fact_id', 'parent_fact_id', 'payment_id', 'transaction_id', 'refund_id', 'provider_ref', 'parent_provider_ref', 'allocation_id',
        'subscription_id', 'invoice_id', 'invoice_ref', 'plan_ref', 'price_ref', 'document_id', 'local_ref', 'order_local_type', 'movement_ref'];
    $members = array_values(array_diff(array_unique($ids ?? []), $notLocal));

    expect($contracts)->not->toBe([])->and(array_diff($contracts, SubjectData::CONTRACTS))->toBe([])->and($members)->toContain('order_local_id');
    expect(array_filter($members, fn ($m) => !str_ends_with($m, '_local_id')))->toBe([]);
    foreach (array_unique($members) as $member) {
        $type = substr($member, 0, -strlen('_local_id'));
        expect(SubjectData::namesLocal([[$member => 'v1']], [[$type, 'v1']]))->toBeTrue($member);
    }
});

it('does not take an order of another shop with the same local id', function () {
    $own = afinaQa02Event('payment', 'pay_a', ['status' => 'captured',
        'allocations' => [['allocation_id' => 'a1', 'commerce_source' => 'shop_a', 'order_local_id' => '77', 'amount_minor' => 900]]]);
    $other = afinaQa02Event('payment', 'pay_b', ['status' => 'captured',
        'allocations' => [['allocation_id' => 'a2', 'commerce_source' => 'shop_b', 'order_local_id' => '77', 'amount_minor' => 900]]]);
    $this->publisher->publish($own);
    $this->publisher->publish($other);

    $scoped = $this->data->find(new SubjectSelector([['type' => 'order', 'id' => '77', 'source' => 'shop_a']]))['rows']['events'];
    $any = $this->data->find(new SubjectSelector([['type' => 'order', 'id' => '77']]))['rows']['events'];

    expect(array_column($scoped, 'event_id'))->toBe([$own->event_id])
        ->and(array_column($any, 'event_id'))->toEqualCanonicalizing([$own->event_id, $other->event_id]);
});

it('lists a row naming the bare local id under an unknown key for review and does not erase it', function () {
    afinaQa02Receipt(afinaRowId('u1'), '{"buyer":"42","note":"Jana Novakova"}');
    afinaQa02Receipt(afinaRowId('u2'), '{"ref":{"who":42}}');
    afinaQa02Receipt(afinaRowId('u3'), '{"buyer":"420","qty":4200}');
    afinaQa02Receipt(afinaRowId('t1'), '{"customer_id":"42"}');

    $found = $this->data->find($this->jana);
    $review = $found['needs_review'];

    expect(array_column($found['rows']['webhook_receipts'], 'id'))->toContain(afinaRowId('t1'))->not->toContain(afinaRowId('u1'))
        ->and($review['webhook_receipts']['rows'])->toEqualCanonicalizing([['id' => afinaRowId('u1'), 'reason' => 'bare_local_id'], ['id' => afinaRowId('u2'), 'reason' => 'bare_local_id']])
        ->and($review['webhook_receipts']['overflow'])->toBe(0);

    $this->data->erase($this->jana, 'dpo', 'subject request');

    expect(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toBe('{"buyer":"42","note":"Jana Novakova"}')
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('t1'))->value('body'))->toBeNull();
});

it('lists text that is not valid JSON and holds the quoted local id for review', function () {
    afinaQa02Receipt(afinaRowId('b1'), '"customer_id":"42" broken');
    afinaQa02Receipt(afinaRowId('b3'), 'order 420 broken');

    $review = $this->data->find($this->jana)['needs_review']['webhook_receipts']['rows'];

    expect($review)->toContain(['id' => afinaRowId('b1'), 'reason' => 'not_json'])
        ->and(array_column($review, 'id'))->not->toContain(afinaRowId('b3'));
});

it('scans invalid JSON for long external ids and emails of the subject', function () {
    afinaQa02Receipt(afinaRowId('l1'), 'customer cus_123456 broken');
    afinaQa02Receipt(afinaRowId('l2'), 'customer cus_1234567 broken');
    afinaQa02Receipt(afinaRowId('l3'), 'mail jana@example.test broken');

    $ids = fn (array $e) => array_column($this->data->find(new SubjectSelector([], $e))['needs_review']['webhook_receipts']['rows'], 'id');

    expect($ids(['cus_123456']))->toBe([afinaRowId('l1')])
        ->and($ids(['jana@example.test']))->toBe([afinaRowId('l3')]);
});

it('lists a numeric id decoded as an integral float for review, but not other floats', function () {
    afinaQa02Receipt(afinaRowId('f1'), '{"buyer":42.0}');
    afinaQa02Receipt(afinaRowId('f2'), '{"buyer":42.5}');
    afinaQa02Receipt(afinaRowId('f3'), '{"buyer":420.0}');

    $review = $this->data->find($this->jana)['needs_review']['webhook_receipts']['rows'];

    expect($review)->toBe([['id' => afinaRowId('f1'), 'reason' => 'bare_local_id']]);
});

it('lists a long numeric id written as a whole-number decimal for review', function () {
    afinaQa02Receipt(afinaRowId('g1'), '{"buyer":1234567890123456.0}');
    afinaQa02Receipt(afinaRowId('g2'), '{"buyer":1234567890123457.0}');

    $review = $this->data->find(new SubjectSelector([['type' => 'customer', 'id' => '1234567890123456']]))['needs_review']['webhook_receipts']['rows'];

    expect($review)->toBe([['id' => afinaRowId('g1'), 'reason' => 'bare_local_id']]);
});

it('lists foreign JSON that spells a bare local id with unicode escapes for review', function () {
    afinaQa02Receipt(afinaRowId('e1'), '{"buyer":"\\u0034\\u0032"}');
    afinaQa02Receipt(afinaRowId('e2'), '{"buyer":"\\u0034\\u0033"}');

    $review = $this->data->find($this->jana)['needs_review']['webhook_receipts']['rows'];

    expect($review)->toBe([['id' => afinaRowId('e1'), 'reason' => 'bare_local_id']]);
});

it('lists a whole JSON value equal to a short external id of the subject for review', function () {
    afinaQa02Receipt(afinaRowId('x1'), '{"payer":"cus_J"}');
    afinaQa02Receipt(afinaRowId('x2'), '{"payer":"cus_JX"}');

    $review = $this->data->find(new SubjectSelector([], ['cus_J']))['needs_review']['webhook_receipts']['rows'];

    expect($review)->toBe([['id' => afinaRowId('x1'), 'reason' => 'short_external_id']]);
});

it('reads only the payload of an event for review, not its envelope', function () {
    $this->publisher->publish(afinaQa02Event('product', '9', ['status' => 'active', 'quantity' => 1]));
    $this->publisher->publish(afinaQa02Event('product', '8', ['status' => 'active', 'note' => 'none']));

    $rows = $this->data->find(new SubjectSelector([['type' => 'customer', 'id' => '1']]))['needs_review']['events']['rows'];

    expect($rows)->toHaveCount(1)->and($rows[0]['reason'])->toBe('bare_local_id');
});

it('bounds the review list per location and counts the rest', function () {
    for ($i = 0; $i < SubjectData::REVIEW_LIMIT + 3; $i++) {
        afinaQa02Receipt(afinaRowId('o' . $i), '{"buyer":"42"}');
    }

    $review = $this->data->find($this->jana)['needs_review']['webhook_receipts'];

    expect($review['rows'])->toHaveCount(SubjectData::REVIEW_LIMIT)->and($review['overflow'])->toBe(3);
});

it('never puts row content into the review list', function () {
    afinaQa02Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');

    $review = $this->data->find($this->jana)['needs_review'];

    expect(json_encode($review))->not->toContain('Secret Person')->not->toContain('buyer')
        ->and(array_keys($review))->toBe(['events', 'webhook_receipts', 'facts', 'source_state', 'source_journal', 'documents'])
        ->and(array_keys($review['webhook_receipts']['rows'][0]))->toBe(['id', 'reason']);
});

it('returns the review list with the export and the erasure and keeps it with the erasure record', function () {
    afinaQa02Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');

    $export = $this->data->export($this->jana);
    $result = $this->data->erase($this->jana, 'dpo', 'subject request');
    $stored = DB::table('afina_erasures')->where('id', $result['erasure_id'])->value('needs_review');

    expect($export['needs_review']['webhook_receipts']['rows'])->toBe([['id' => afinaRowId('u1'), 'reason' => 'bare_local_id']])
        ->and($result['needs_review']['webhook_receipts']['rows'])->toBe([['id' => afinaRowId('u1'), 'reason' => 'bare_local_id']])
        ->and(afinaCanon(json_decode($stored, true)))->toBe(afinaCanon($result['needs_review']))
        ->and($stored)->not->toContain('Secret Person')
        ->and(DB::table('afina_erasures')->where('id', $result['erasure_id'])->value('summary'))->not->toContain('needs_review');
});

it('prints the rows to review from find, the erase dry run and the erasure, without their content', function () {
    afinaQa02Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    $args = ['--local' => ['customer:42']];

    [, $found] = afinaK10Run(new SubjectFindCommand(), $args, [$this->data]);
    [, $dry] = afinaK10Run(new SubjectEraseCommand(), $args, [$this->data]);
    [, $erased] = afinaK10Run(new SubjectEraseCommand(), $args + ['--force' => true, '--actor' => 'dpo', '--reason' => 'request'], [$this->data]);

    foreach ([$found, $dry, $erased] as $out) {
        expect($out)->toContain('needs_review      1')->toContain('webhook_receipts  ' . afinaRowId('u1') . ' bare_local_id')->not->toContain('Secret Person');
    }
    expect($erased)->toContain('not erased');
});

it('lists text that is not valid UTF-8 and holds the quoted local id for review', function () {
    afinaQa02Receipt(afinaRowId('b4'), "\"customer_id\":\"42\" \xff");

    expect($this->data->find($this->jana)['needs_review']['webhook_receipts']['rows'])->toContain(['id' => afinaRowId('b4'), 'reason' => 'not_json']);
})->skip(afinaOnServer(), 'a server text column refuses text that is not valid UTF-8');

it('does not take an order of another shop named under a plain order_id key', function () {
    afinaQa02Receipt(afinaRowId('o1'), '{"commerce_source":"shop_a","order_id":"77"}');
    afinaQa02Receipt(afinaRowId('o2'), '{"commerce_source":"shop_b","order_id":"77"}');

    $ids = array_column($this->data->find(new SubjectSelector([['type' => 'order', 'id' => '77', 'source' => 'shop_a']]))['rows']['webhook_receipts'], 'id');

    expect($ids)->toContain(afinaRowId('o1'))->and($ids)->not->toContain(afinaRowId('o2'))
        ->and(SubjectData::namesLocal(['commerce_source' => 'shop_b', 'order_id' => '77'], [['order', '77', 'shop_a']]))->toBeFalse();
});

it('exports and erases a detached reference of the subject like a live one', function () {
    $refs = new ExternalReferenceRepository();
    $refs->detach(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'unlinked');
    $refs->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_JANA2'));

    $export = $this->data->export($this->jana);
    $byId = array_column($export['locations']['external_refs'], 'detach_reason', 'external_id');

    expect($byId)->toEqual(['cus_JANA' => 'unlinked', 'cus_JANA2' => null])
        ->and($this->data->counts(new SubjectSelector([], ['cus_JANA']))['external_refs'])->toBe(2)
        ->and($this->data->erase($this->jana, 'dpo', 'subject request')['summary']['external_refs'])->toBe(2)
        ->and(DB::table('afina_external_refs')->whereIn('external_id', ['cus_JANA', 'cus_JANA2'])->count())->toBe(0)
        ->and(DB::table('afina_external_refs')->where('external_id', 'cus_PETR')->count())->toBe(1);
});
