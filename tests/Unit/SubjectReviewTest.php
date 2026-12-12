<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\SubjectFindCommand;
use Elcreator\aFina\Console\SubjectReviewCommand;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Paging through the rows to review, reading one and deciding it. */

function afinaQa23Receipt(string $id, string $body): void
{
    DB::table('afina_webhook_receipts')->insert(['id' => $id, 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_' . $id, 'body_hash' => 'sha256:aa',
        'stored_body_hash' => null, 'body_size' => strlen($body), 'body' => $body, 'state' => 'processed', 'received_at' => Carbon::now()]);
}

function afinaQa23Run($command, array $args, array $params = []): array
{
    $output = new BufferedOutput();
    $input = new ArrayInput($args, $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    return [$command->handle(...$params), $output->fetch()];
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-11 10:00:00');
    $this->data = new SubjectData();
    $this->jana = new SubjectSelector([['type' => 'customer', 'id' => '42']]);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('pages through the review rows of a location in key order with no gap or repeat', function () {
    for ($i = 0; $i < 203; $i++) {
        afinaQa23Receipt(afinaRowId(sprintf('o%03d', $i)), '{"buyer":"42"}');
    }
    afinaQa23Receipt(afinaRowId('t1'), '{"customer_id":"42"}');

    $seen = [];
    $pages = 0;
    $after = null;
    do {
        $page = $this->data->review($this->jana, 'webhook_receipts', $after, 100);
        $seen = [...$seen, ...array_column($page['rows'], 'id')];
        $after = $page['next'];
        $pages++;
    } while ($after !== null && $pages < 10);

    expect($pages)->toBe(3)
        ->and($seen)->toBe(array_map(static fn ($i) => afinaRowId(sprintf('o%03d', $i)), range(0, 202)))
        ->and($page['rows'][0])->toBe(['id' => afinaRowId('o200'), 'reason' => 'bare_local_id']);
});

it('keeps the cursor stable when rows are erased between pages', function () {
    for ($i = 0; $i < 9; $i++) {
        afinaQa23Receipt(afinaRowId('o' . $i), '{"buyer":"42"}');
    }

    $first = $this->data->review($this->jana, 'webhook_receipts', null, 3);
    DB::table('afina_webhook_receipts')->whereIn('id', [afinaRowId('o1'), afinaRowId('o4')])->update(['body' => null]);
    $second = $this->data->review($this->jana, 'webhook_receipts', $first['next'], 3);

    expect(array_column($first['rows'], 'id'))->toBe([afinaRowId('o0'), afinaRowId('o1'), afinaRowId('o2')])
        ->and($first['next'])->toBe(afinaRowId('o2'))
        ->and(array_column($second['rows'], 'id'))->toBe([afinaRowId('o3'), afinaRowId('o5'), afinaRowId('o6')])
        ->and($second['next'])->toBe(afinaRowId('o6'));
});

it('gives the find result a next cursor per location after its first page', function () {
    for ($i = 0; $i < SubjectData::REVIEW_LIMIT + 2; $i++) {
        afinaQa23Receipt(afinaRowId(sprintf('o%03d', $i)), '{"buyer":"42"}');
    }

    $review = $this->data->find($this->jana)['needs_review'];
    $rest = $this->data->review($this->jana, 'webhook_receipts', $review['webhook_receipts']['next'], 50);

    expect($review['webhook_receipts']['next'])->toBe(afinaRowId(sprintf('o%03d', SubjectData::REVIEW_LIMIT - 1)))
        ->and($review['facts']['next'])->toBeNull()
        ->and(array_column($rest['rows'], 'id'))->toBe([afinaRowId('o200'), afinaRowId('o201')])
        ->and($rest['next'])->toBeNull();
});

it('refuses an unknown location and a cursor that is not a key of the location', function () {
    expect(fn () => $this->data->review($this->jana, 'external_refs', null, 10))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->data->review($this->jana, 'source_journal', 'abc', 10))->toThrow(InvalidArgumentException::class);
});

it('pages through the rows to review in the console and points find at the next page', function () {
    for ($i = 0; $i < SubjectData::REVIEW_LIMIT + 1; $i++) {
        afinaQa23Receipt(afinaRowId(sprintf('o%03d', $i)), '{"buyer":"42","name":"Secret Person"}');
    }
    $args = ['--local' => ['customer:42']];

    [$code, $page] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--location' => 'webhook_receipts', '--after' => afinaRowId('o197'), '--limit' => '2'], [$this->data]);
    [, $last] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--location' => 'webhook_receipts', '--after' => afinaRowId('o199')], [$this->data]);
    [$bad] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--location' => 'nowhere'], [$this->data]);
    [, $found] = afinaQa23Run(new SubjectFindCommand(), $args, [$this->data]);

    expect($code)->toBe(0)
        ->and(preg_split('/\R/', trim($page)))->toBe([afinaRowId('o198') . ' bare_local_id', afinaRowId('o199') . ' bare_local_id', 'next: --after=' . afinaRowId('o199')])
        ->and(preg_split('/\R/', trim($last)))->toBe([afinaRowId('o200') . ' bare_local_id', 'end of list'])
        ->and($page . $last)->not->toContain('Secret Person')
        ->and($bad)->toBe(1)
        ->and($found)->toContain('+1 more, next page: afina:subject:review --location=webhook_receipts --after=' . afinaRowId('o199'));
});

it('reads one row on the review list, the payload of an event, and nothing off the list', function () {
    afinaQa23Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    // A server text column refuses text that is not valid UTF-8: only SQLite can hold it.
    $server = afinaOnServer();
    $server || afinaQa23Receipt(afinaRowId('b1'), "buyer \"42\" broken \xff");
    afinaQa23Receipt(afinaRowId('t1'), '{"customer_id":"42"}');

    expect($this->data->reviewRow($this->jana, 'webhook_receipts', afinaRowId('u1')))->toMatchArray(['id' => afinaRowId('u1'), 'reason' => 'bare_local_id', 'content' => ['body' => ['buyer' => '42', 'name' => 'Secret Person']]])
        ->and($server || $this->data->reviewRow($this->jana, 'webhook_receipts', afinaRowId('b1'))['content']['body'] === "buyer \"42\" broken ?")->toBeTrue()
        ->and($this->data->reviewRow($this->jana, 'webhook_receipts', afinaRowId('t1')))->toBeNull()
        ->and($this->data->reviewRow($this->jana, 'webhook_receipts', 'missing'))->toBeNull();
});

it('keeps every review row of an erasure, so they can be listed and read later by erasure id', function () {
    (new \Elcreator\aFina\References\ExternalReferenceRepository())->attach(new \Elcreator\aFina\References\ReferenceBinding(
        new \Elcreator\aFina\References\ReferenceQuery('stripe', 'customer', 'customer', '42'), 'cus_JANA42'));
    for ($i = 0; $i < SubjectData::REVIEW_LIMIT + 3; $i++) {
        afinaQa23Receipt(afinaRowId(sprintf('o%03d', $i)), '{"buyer":"42"}');
    }
    afinaQa23Receipt(afinaRowId('x1'), 'payer cus_JANA42 broken');

    $result = $this->data->erase($this->jana, 'dpo', 'subject request');
    $id = $result['erasure_id'];
    $stored = json_decode(DB::table('afina_erasures')->where('id', $id)->value('needs_review'), true);
    $seen = [];
    $after = null;
    do {
        $page = $this->data->review($id, 'webhook_receipts', $after, 150);
        $seen = [...$seen, ...array_column($page['rows'], 'id')];
        $after = $page['next'];
    } while ($after !== null && count($seen) < 1000);

    expect($result['needs_review']['webhook_receipts']['rows'])->toHaveCount(SubjectData::REVIEW_LIMIT)
        ->and($result['needs_review']['webhook_receipts']['overflow'])->toBe(4)
        ->and($result['needs_review']['webhook_receipts']['next'])->toBe(afinaRowId('o199'))
        ->and(afinaCanon($stored))->toBe(afinaCanon($result['needs_review']))
        ->and($seen)->toBe([...array_map(static fn ($i) => afinaRowId(sprintf('o%03d', $i)), range(0, 202)), afinaRowId('x1')])
        ->and($this->data->review($id, 'facts', null, 10))->toBe(['rows' => [], 'next' => null])
        ->and($this->data->reviewRow($id, 'webhook_receipts', afinaRowId('x1')))->toMatchArray(['id' => afinaRowId('x1'), 'reason' => 'not_json', 'content' => ['body' => 'payer cus_JANA42 broken']])
        ->and($this->data->reviewRow($id, 'webhook_receipts', 'r9'))->toBeNull()
        ->and(fn () => $this->data->review('00000000-0000-0000-0000-000000000000', 'webhook_receipts', null, 10))->toThrow(InvalidArgumentException::class);
});

it('lists the review rows of an erasure in the console by erasure id', function () {
    afinaQa23Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];

    [$code, $out] = afinaQa23Run(new SubjectReviewCommand(), ['--erasure' => $id, '--location' => 'webhook_receipts'], [$this->data]);
    [$bad] = afinaQa23Run(new SubjectReviewCommand(), ['--erasure' => 'nope', '--location' => 'webhook_receipts'], [$this->data]);

    expect($code)->toBe(0)
        ->and(preg_split('/\R/', trim($out)))->toBe([afinaRowId('u1') . ' bare_local_id', 'end of list'])
        ->and($bad)->toBe(1);
});

it('erases one decided review row of an erasure through the erase path and leaves the others', function () {
    afinaQa23Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    afinaQa23Receipt(afinaRowId('u2'), '{"buyer":"42","name":"Kept Person"}');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    Carbon::setTestNow('2026-12-12 09:00:00');

    $decided = $this->data->decide($id, 'webhook_receipts', afinaRowId('u1'), 'erase', 'dpo', 'the buyer is the subject', $this->data->reviewRow($id, 'webhook_receipts', afinaRowId('u1'))['version']);
    $entry = DB::table('afina_erasure_review')->where('erasure_id', $id)->where('row_id', afinaRowId('u1'))->first();

    expect($decided)->toMatchArray(['erasure_id' => $id, 'location' => 'webhook_receipts', 'id' => afinaRowId('u1'), 'decision' => 'erase'])
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toBeNull()
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body_hash'))->toBe(\Elcreator\aFina\Webhooks\WebhookReceipts::erasedHash(afinaRowId('u1')))
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u2'))->value('body'))->toContain('Kept Person')
        ->and([$entry->decision, $entry->decided_by, $entry->decision_reason])->toBe(['erase', 'dpo', 'the buyer is the subject'])
        ->and(Carbon::parse($entry->decided_at)->toDateTimeString())->toBe('2026-12-12 09:00:00')
        ->and(array_column($this->data->review($id, 'webhook_receipts')['rows'], 'id'))->toBe([afinaRowId('u2')])
        ->and($this->data->reviewRow($id, 'webhook_receipts', afinaRowId('u1')))->toBeNull()
        ->and(fn () => $this->data->decide($id, 'webhook_receipts', afinaRowId('u1'), 'keep', 'dpo', 'again'))->toThrow(InvalidArgumentException::class);
});

it('keeps a decided review row only with a reason and lists it no more', function () {
    afinaQa23Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Other Person"}');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];

    expect(fn () => $this->data->decide($id, 'webhook_receipts', afinaRowId('u1'), 'keep', 'dpo', '  '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->data->decide($id, 'webhook_receipts', afinaRowId('u1'), 'drop', 'dpo', 'why'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->data->decide($id, 'webhook_receipts', 'nope', 'keep', 'dpo', 'why'))->toThrow(InvalidArgumentException::class);

    $this->data->decide($id, 'webhook_receipts', afinaRowId('u1'), 'keep', 'dpo', '42 is a quantity here');

    expect(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toContain('Other Person')
        ->and($this->data->review($id, 'webhook_receipts')['rows'])->toBe([])
        ->and(DB::table('afina_erasure_review')->where('row_id', afinaRowId('u1'))->value('decision_reason'))->toBe('42 is a quantity here');
});

it('tombstones a decided event and no longer lists it for the subject, though the tombstone keeps an amount equal to the id', function () {
    $registry = new \Elcreator\aFina\Events\SubscriptionRegistry();
    $registry->subscribe('erp', [\Elcreator\aFina\Events\SubscriptionRegistry::ALL]);
    $event = \Elcreator\aFina\Events\IntegrationEvent::fromArray([
        'event_id' => \Elcreator\aFina\Events\IntegrationEvent::newId(), 'event_type' => 'OrderNoted', 'schema_version' => 1, 'source' => 'shop',
        'source_entity_type' => 'note', 'source_entity_id' => 'n1', 'occurred_at' => '2026-12-06T10:00:00.000Z', 'recorded_at' => '2026-12-06T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'payload' => ['amount_minor' => 42, 'buyer' => '42', 'name' => 'Secret Person'],
    ]);
    (new \Elcreator\aFina\Outbox\OutboxPublisher($registry, 'eu'))->publish($event);
    DB::table('afina_deliveries')->where('event_id', $event->event_id)->update(['remedy' => 'Ask Secret Person']);
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];

    expect(array_column($this->data->review($id, 'events')['rows'], 'id'))->toBe([$event->event_id]);

    $this->data->decide($id, 'events', $event->event_id, 'erase', 'dpo', 'the buyer is the subject', $this->data->reviewRow($id, 'events', $event->event_id)['version']);

    expect(DB::table('afina_events')->where('event_id', $event->event_id)->value('payload'))->not->toContain('Secret Person')
        ->and(DB::table('afina_events')->where('event_id', $event->event_id)->value('erased_at'))->not->toBeNull()
        ->and(DB::table('afina_deliveries')->where('event_id', $event->event_id)->value('remedy'))->toBeNull()
        ->and($this->data->review($this->jana, 'events')['rows'])->toBe([]);
});

it('records decisions from the console: keep with a reason, erase only with --force', function () {
    afinaQa23Receipt(afinaRowId('u1'), '{"buyer":"42","name":"Secret Person"}');
    afinaQa23Receipt(afinaRowId('u2'), '{"buyer":"42","name":"Other Person"}');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    $args = ['--erasure' => $id, '--location' => 'webhook_receipts', '--actor' => 'dpo'];

    [$noReason] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--keep' => afinaRowId('u2')], [$this->data]);
    [$kept] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--keep' => afinaRowId('u2'), '--reason' => 'a quantity'], [$this->data]);
    [$dry, $dryOut] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--erase' => afinaRowId('u1'), '--reason' => 'the subject'], [$this->data]);
    $before = DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body');
    [$noVersion] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--erase' => afinaRowId('u1'), '--reason' => 'the subject', '--force' => true], [$this->data]);
    [$shown, $shownOut] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--show' => afinaRowId('u1')], [$this->data]);
    $version = json_decode($shownOut, true)['version'];
    [$erased] = afinaQa23Run(new SubjectReviewCommand(), $args + ['--erase' => afinaRowId('u1'), '--row-version' => $version, '--reason' => 'the subject', '--force' => true], [$this->data]);

    expect([$noReason, $kept, $dry, $noVersion, $shown, $erased])->toBe([1, 0, 1, 1, 0, 0])
        ->and($shownOut)->toContain('Secret Person')
        ->and($dryOut)->toContain('--force')
        ->and($before)->toContain('Secret Person')
        ->and(DB::table('afina_webhook_receipts')->where('id', afinaRowId('u1'))->value('body'))->toBeNull()
        ->and(DB::table('afina_erasure_review')->where('erasure_id', $id)->orderBy('row_id')->pluck('decision')->all())->toBe(['erase', 'keep']);
});

it('continues an erasure\'s review list from its next cursor in numeric key order', function () {
    $rows = [];
    for ($i = 1; $i <= SubjectData::REVIEW_LIMIT + 3; $i++) {
        $rows[] = ['source' => 'shop', 'environment' => 'live', 'aggregate_key' => 'cart:' . $i, 'mutation_key' => 'm' . $i, 'revision' => 1, 'after' => '{"buyer":"42"}',
            'fingerprint' => 'sha256:' . str_repeat('0', 64), 'created_at' => Carbon::now()];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('afina_source_journal')->insert($chunk);
    }

    $result = $this->data->erase($this->jana, 'dpo', 'subject request');
    $next = $result['needs_review']['source_journal']['next'];
    $rest = $this->data->review($result['erasure_id'], 'source_journal', $next, 50);
    $first = $this->data->review($result['erasure_id'], 'source_journal', null, 10);

    expect($next)->toBe('200')
        ->and(array_column($rest['rows'], 'id'))->toBe(['201', '202', '203'])
        ->and($rest['next'])->toBeNull()
        ->and(array_column($first['rows'], 'id'))->toBe(array_map('strval', range(1, 10)))
        ->and($first['next'])->toBe('10')
        ->and(array_column($this->data->review($result['erasure_id'], 'source_journal', '10', 2)['rows'], 'id'))->toBe(['11', '12']);
});

it('lists a source copy for review again once it holds the id anew after an erase decision', function () {
    DB::table('afina_source_state')->insert(['source' => 'shop', 'environment' => 'live', 'local_type' => 'cart', 'local_id' => '9', 'revision' => 1,
        'last_snapshot' => '{"buyer":"42"}', 'last_fingerprint' => 'sha256:' . str_repeat('0', 64), 'updated_at' => Carbon::now()]);
    $stateId = (string) DB::table('afina_source_state')->value('id');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    $this->data->decide($id, 'source_state', $stateId, 'erase', 'dpo', 'the buyer is the subject', $this->data->reviewRow($id, 'source_state', $stateId)['version']);
    DB::table('afina_source_state')->where('id', $stateId)->update(['last_snapshot' => '{"buyer":"42"}']);

    expect(array_column($this->data->review($this->jana, 'source_state')['rows'], 'id'))->toBe([$stateId]);
});

it('points the erasure output at the erasure\'s review list for the next page', function () {
    for ($i = 0; $i < SubjectData::REVIEW_LIMIT + 1; $i++) {
        afinaQa23Receipt(afinaRowId(sprintf('o%03d', $i)), '{"buyer":"42"}');
    }

    [, $out] = afinaQa23Run(new \Elcreator\aFina\Console\SubjectEraseCommand(), ['--local' => ['customer:42'], '--force' => true, '--actor' => 'dpo', '--reason' => 'request'], [$this->data]);
    $id = DB::table('afina_erasures')->value('id');

    expect($out)->toContain("next page: afina:subject:review --erasure={$id} --location=webhook_receipts --after=" . afinaRowId('o199'));
});

it('refuses an erase decision without the version or with one of a row that changed since it was read, and erases with the current one', function () {
    DB::table('afina_source_state')->insert(['source' => 'shop', 'environment' => 'live', 'local_type' => 'cart', 'local_id' => '9', 'revision' => 1,
        'last_snapshot' => '{"buyer":"42"}', 'last_fingerprint' => 'sha256:' . str_repeat('0', 64), 'updated_at' => Carbon::now()]);
    $stateId = (string) DB::table('afina_source_state')->value('id');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    $read = $this->data->reviewRow($id, 'source_state', $stateId);
    DB::table('afina_source_state')->where('id', $stateId)->update(['last_snapshot' => '{"buyer":"42","name":"Another Customer"}']);

    expect(fn () => $this->data->decide($id, 'source_state', $stateId, 'erase', 'dpo', 'the subject'))->toThrow(InvalidArgumentException::class, 'version')
        ->and(fn () => $this->data->decide($id, 'source_state', $stateId, 'erase', 'dpo', 'the subject', $read['version']))->toThrow(InvalidArgumentException::class, 'changed since it was read')
        ->and(fn () => $this->data->decide($id, 'source_state', $stateId, 'keep', 'dpo', 'not hers', $read['version']))->toThrow(InvalidArgumentException::class, 'changed since it was read')
        ->and(DB::table('afina_source_state')->where('id', $stateId)->value('last_snapshot'))->toContain('Another Customer')
        ->and(DB::table('afina_erasure_review')->where('row_id', $stateId)->value('decision'))->toBeNull()
        ->and($read['version'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(json_encode($read['version']))->not->toContain('buyer');

    $this->data->decide($id, 'source_state', $stateId, 'erase', 'dpo', 'the subject', $this->data->reviewRow($id, 'source_state', $stateId)['version']);

    expect(DB::table('afina_source_state')->where('id', $stateId)->value('last_snapshot'))->toBeNull();
});

it('copies the stored review rows of an erasure made before the review table into it once', function () {
    afinaQa23Receipt(afinaRowId('u1'), '{"buyer":"42"}');
    afinaQa23Receipt(afinaRowId('u2'), '{"buyer":"42"}');
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    $decided = $this->data->erase(new SubjectSelector([['type' => 'customer', 'id' => '7']]), 'dpo', 'another request')['erasure_id'];
    DB::table('afina_erasure_review')->where('erasure_id', $id)->delete();
    DB::table('afina_erasure_review')->insert(['erasure_id' => $decided, 'location' => 'facts', 'row_id' => '1', 'reason' => 'bare_local_id', 'decision' => 'keep']);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_25_000001_create_afina_erasure_review.php';

    $migration->up();
    $once = DB::table('afina_erasure_review')->count();
    $migration->up();

    expect(array_column($this->data->review($id, 'webhook_receipts')['rows'], 'id'))->toBe([afinaRowId('u1'), afinaRowId('u2')])
        ->and(DB::table('afina_erasure_review')->count())->toBe($once)
        ->and(DB::table('afina_erasure_review')->where('erasure_id', $decided)->count())->toBe(1);
});

it('refuses an erase when a column or dependent row the erase would clear changed since the row was read', function () {
    $now = Carbon::now();
    DB::table('afina_facts')->insert(['fact_id' => $factId = (string) \Illuminate\Support\Str::uuid(), 'kind' => 'payment.captured', 'producer' => 'test',
        'provider' => 'stripe', 'account_key' => 'acct', 'environment' => 'live', 'receipt_id' => 'r1', 'evidence_ref' => 'ev_1', 'context' => '{"buyer":"42"}',
        'money' => '{"amount_minor":100,"currency":"EUR"}', 'occurred_at' => $now, 'state' => 'verified', 'created_at' => $now, 'updated_at' => $now]);
    $registry = new \Elcreator\aFina\Events\SubscriptionRegistry();
    $registry->subscribe('erp', [\Elcreator\aFina\Events\SubscriptionRegistry::ALL]);
    $event = \Elcreator\aFina\Events\IntegrationEvent::fromArray([
        'event_id' => \Elcreator\aFina\Events\IntegrationEvent::newId(), 'event_type' => 'OrderNoted', 'schema_version' => 1, 'source' => 'shop',
        'source_entity_type' => 'note', 'source_entity_id' => 'n1', 'occurred_at' => '2026-12-06T10:00:00.000Z', 'recorded_at' => '2026-12-06T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'payload' => ['buyer' => '42'],
    ]);
    (new \Elcreator\aFina\Outbox\OutboxPublisher($registry, 'eu'))->publish($event);
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    $fact = $this->data->reviewRow($id, 'facts', $factId);
    $listed = $this->data->reviewRow($id, 'events', $event->event_id);
    DB::table('afina_facts')->where('fact_id', $factId)->update(['evidence_ref' => 'ev_2']);
    DB::table('afina_deliveries')->where('event_id', $event->event_id)->update(['remedy' => 'Call Another Customer']);

    expect($fact)->not->toBeNull()
        ->and(fn () => $this->data->decide($id, 'facts', $factId, 'erase', 'dpo', 'the subject', $fact['version']))->toThrow(InvalidArgumentException::class, 'changed since it was read')
        ->and(fn () => $this->data->decide($id, 'events', $event->event_id, 'erase', 'dpo', 'the subject', $listed['version']))->toThrow(InvalidArgumentException::class, 'changed since it was read')
        ->and(DB::table('afina_facts')->where('fact_id', $factId)->value('evidence_ref'))->toBe('ev_2')
        ->and(DB::table('afina_deliveries')->where('event_id', $event->event_id)->value('remedy'))->toBe('Call Another Customer');

    $this->data->decide($id, 'facts', $factId, 'erase', 'dpo', 'the subject', $this->data->reviewRow($id, 'facts', $factId)['version']);

    expect(DB::table('afina_facts')->where('fact_id', $factId)->value('evidence_ref'))->toBe('');
});

it('erases only the dependent rows the version covered: a delivery inserted after the check survives the erase', function () {
    $registry = new \Elcreator\aFina\Events\SubscriptionRegistry();
    $registry->subscribe('erp', [\Elcreator\aFina\Events\SubscriptionRegistry::ALL]);
    $event = \Elcreator\aFina\Events\IntegrationEvent::fromArray([
        'event_id' => \Elcreator\aFina\Events\IntegrationEvent::newId(), 'event_type' => 'OrderNoted', 'schema_version' => 1, 'source' => 'shop',
        'source_entity_type' => 'note', 'source_entity_id' => 'n1', 'occurred_at' => '2026-12-06T10:00:00.000Z', 'recorded_at' => '2026-12-06T10:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'payload' => ['buyer' => '42'],
    ]);
    (new \Elcreator\aFina\Outbox\OutboxPublisher($registry, 'eu'))->publish($event);
    $id = $this->data->erase($this->jana, 'dpo', 'subject request')['erasure_id'];
    DB::table('afina_deliveries')->where('event_id', $event->event_id)->update(['remedy' => 'Reviewed Remedy']);
    $version = $this->data->reviewRow($id, 'events', $event->event_id)['version'];
    $reviewed = DB::table('afina_deliveries')->where('event_id', $event->event_id)->value('id');
    $late = (string) \Illuminate\Support\Str::uuid();
    $inserted = false;
    // Stands in for a concurrent insert that lands after the version check, before the erase.
    DB::listen(function ($query) use (&$inserted, $late, $reviewed) {
        if (!$inserted && str_contains($query->sql, 'afina_deliveries') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $inserted = true;
            $row = (array) DB::table('afina_deliveries')->where('id', $reviewed)->first();
            DB::table('afina_deliveries')->insert(['id' => $late, 'consumer_id' => 'late', 'remedy' => 'Unreviewed Remedy'] + $row);
        }
    });

    $this->data->decide($id, 'events', $event->event_id, 'erase', 'dpo', 'the subject', $version);

    expect($inserted)->toBeTrue()
        ->and(DB::table('afina_deliveries')->where('id', $reviewed)->value('remedy'))->toBeNull()
        ->and(DB::table('afina_deliveries')->where('id', $late)->value('remedy'))->toBe('Unreviewed Remedy');
});
