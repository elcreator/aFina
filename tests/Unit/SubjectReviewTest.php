<?php

use Carbon\Carbon;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Support\Facades\DB;

/** Paging through the rows to review, reading one and deciding it. */

function afinaQa23Receipt(string $id, string $body): void
{
    DB::table('afina_webhook_receipts')->insert(['id' => $id, 'connection_id' => 'c1', 'provider' => 'stripe', 'dedup_key' => 'evt_' . $id, 'body_hash' => 'sha256:aa',
        'stored_body_hash' => null, 'body_size' => strlen($body), 'body' => $body, 'state' => 'processed', 'received_at' => Carbon::now()]);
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
        afinaQa23Receipt(sprintf('o%03d', $i), '{"buyer":"42"}');
    }
    afinaQa23Receipt('t1', '{"customer_id":"42"}');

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
        ->and($seen)->toBe(array_map(static fn ($i) => sprintf('o%03d', $i), range(0, 202)))
        ->and($page['rows'][0])->toBe(['id' => 'o200', 'reason' => 'bare_local_id']);
});

it('keeps the cursor stable when rows are erased between pages', function () {
    for ($i = 0; $i < 9; $i++) {
        afinaQa23Receipt('o' . $i, '{"buyer":"42"}');
    }

    $first = $this->data->review($this->jana, 'webhook_receipts', null, 3);
    DB::table('afina_webhook_receipts')->whereIn('id', ['o1', 'o4'])->update(['body' => null]);
    $second = $this->data->review($this->jana, 'webhook_receipts', $first['next'], 3);

    expect(array_column($first['rows'], 'id'))->toBe(['o0', 'o1', 'o2'])
        ->and($first['next'])->toBe('o2')
        ->and(array_column($second['rows'], 'id'))->toBe(['o3', 'o5', 'o6'])
        ->and($second['next'])->toBe('o6');
});

it('gives the find result a next cursor per location after its first page', function () {
    for ($i = 0; $i < SubjectData::REVIEW_LIMIT + 2; $i++) {
        afinaQa23Receipt(sprintf('o%03d', $i), '{"buyer":"42"}');
    }

    $review = $this->data->find($this->jana)['needs_review'];
    $rest = $this->data->review($this->jana, 'webhook_receipts', $review['webhook_receipts']['next'], 50);

    expect($review['webhook_receipts']['next'])->toBe(sprintf('o%03d', SubjectData::REVIEW_LIMIT - 1))
        ->and($review['facts']['next'])->toBeNull()
        ->and(array_column($rest['rows'], 'id'))->toBe(['o200', 'o201'])
        ->and($rest['next'])->toBeNull();
});

it('refuses an unknown location and a cursor that is not a key of the location', function () {
    expect(fn () => $this->data->review($this->jana, 'external_refs', null, 10))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->data->review($this->jana, 'source_journal', 'abc', 10))->toThrow(InvalidArgumentException::class);
});
