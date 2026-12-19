<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Commerce\JournalOrderStatusHistory;
use Elcreator\aFina\Commerce\OrderStatusChange;
use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\SCommerce\OrderIngest;
use Illuminate\Support\Facades\DB;

const AFINA_K88_CANCELLED = [6, 7];

beforeEach(function () {
    $this->timezone = date_default_timezone_get();
    $this->app = afinaBoot();
    $this->app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
    $this->ingest = new OrderIngest($this->app->make(EventPublisher::class));
    $this->history = new JournalOrderStatusHistory();
});

afterEach(function () {
    Carbon::setTestNow();
    date_default_timezone_set($this->timezone);
});

/** Ingests one state of an order the way the shop adapter does and returns its event. */
function afinaK88Save(OrderIngest $ingest, int $status, array $row = []): IntegrationEvent
{
    return $ingest->ingest($row + [
        'id' => 15, 'user_id' => 0, 'user_info' => '{"name":"Ann Guest","email":"ann@example.com"}', 'delivery_info' => null,
        'products' => '[]', 'cost' => '30', 'currency' => 'EUR', 'payment_status' => 0, 'status' => $status, 'meta' => null,
        'created_at' => '2026-10-19 10:00:00', 'updated_at' => '2026-10-19 10:00:00', 'deleted_at' => null,
    ])->record->event;
}

/** A journal row of a source other than the bundled adapter. */
function afinaK88Row(int $revision, ?string $before, ?string $after, array $row = []): void
{
    DB::table('afina_source_journal')->insert($row + [
        'source' => 'othershop', 'environment' => 'live', 'aggregate_key' => 'order:15', 'revision' => $revision,
        'mutation_key' => implode(':', [$row['source'] ?? 'othershop', $row['environment'] ?? 'live', $row['aggregate_key'] ?? 'order:15', $revision]),
        'event_id' => IntegrationEvent::newId(), 'before' => $before, 'after' => $after,
        'fingerprint' => 'sha256:' . str_repeat('0', 64), 'created_at' => '2026-12-01 10:00:00',
    ]);
}

function afinaK88Status(int $status): string
{
    return json_encode(['status' => $status]);
}

it('tells the event that cancelled the order from an edit after the cancellation', function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    afinaK88Save($this->ingest, 1);
    Carbon::setTestNow('2026-12-02 11:30:00');
    $cancelled = afinaK88Save($this->ingest, 6);
    Carbon::setTestNow('2026-12-09 12:00:00');
    $edited = afinaK88Save($this->ingest, 6, ['cost' => '31']);

    $now = $this->history->change($cancelled);
    $later = $this->history->change($edited);
    $last = $this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED);

    expect([$now->before, $now->after, $now->eventId, $now->environment, $now->revision])->toBe([1, 6, $cancelled->event_id, 'live', 2])
        ->and($now->at->format(DATE_ATOM))->toBe('2026-12-02T11:30:00+00:00')
        ->and($now->entered(AFINA_K88_CANCELLED))->toBeTrue()
        ->and([$later->before, $later->after, $later->revision])->toBe([6, 6, 3])
        ->and($later->entered(AFINA_K88_CANCELLED))->toBeFalse()
        ->and($last)->toEqual($now)
        ->and($this->history->lastEntered('scommerce', 'live', '15', [3]))->toBeNull()
        ->and($this->history->lastEntered('scommerce', 'live', '15', []))->toBeNull();
});

it('does not know the status before the first sight of an order', function () {
    $event = afinaK88Save($this->ingest, 6);
    $change = $this->history->change($event);

    expect([$change->before, $change->after])->toBe([null, 6])
        ->and($change->at)->not->toBeNull()
        ->and($change->entered(AFINA_K88_CANCELLED))->toBeNull()
        ->and($change->entered([1]))->toBeFalse()
        ->and($this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED))->toBeNull();
});

it('reads the journal, not the payload, of a minimised event', function () {
    afinaK88Save($this->ingest, 1);
    $event = afinaK88Save($this->ingest, 6)->withPayload([]);

    expect($this->history->change($event)->entered(AFINA_K88_CANCELLED))->toBeTrue();
});

it('gives nulls after a subject erasure', function () {
    afinaK88Save($this->ingest, 1);
    $event = afinaK88Save($this->ingest, 6);
    $this->app->make(SubjectData::class)->erase(new SubjectSelector([['type' => 'order', 'id' => '15']]), 'dpo', 'subject request');

    $change = $this->history->change($event);

    expect(DB::table('afina_source_journal')->whereNotNull('after')->count())->toBe(0)
        ->and([$change->before, $change->after, $change->entered(AFINA_K88_CANCELLED)])->toBe([null, null, null])
        ->and($change->at)->not->toBeNull()
        ->and($this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED))->toBeNull();
});

it('finds the last cancellation of an order restored and cancelled again', function () {
    afinaK88Save($this->ingest, 1);
    $first = afinaK88Save($this->ingest, 6);
    afinaK88Save($this->ingest, 1);

    // Restored: the last cancellation is still the first one.
    expect($this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED)->eventId)->toBe($first->event_id);

    $second = afinaK88Save($this->ingest, 6);
    afinaK88Save($this->ingest, 7); // From one listed status to another is no new entry.

    expect($this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED)->eventId)->toBe($second->event_id);
});

it('keeps environments and sources with the same order id apart', function () {
    afinaK88Save($this->ingest, 1);
    $event = afinaK88Save($this->ingest, 6);
    afinaK88Row(1, afinaK88Status(2), afinaK88Status(3), ['source' => 'scommerce', 'environment' => 'test']);
    afinaK88Row(1, afinaK88Status(1), afinaK88Status(7));
    $foreign = new IntegrationEvent($event->event_id, 'OrderUpdated', 1, 'othershop', 'order', '15', null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, []);

    expect($this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED)->eventId)->toBe($event->event_id)
        ->and($this->history->lastEntered('scommerce', 'test', '15', AFINA_K88_CANCELLED))->toBeNull()
        ->and($this->history->lastEntered('scommerce', 'test', '15', [3])->environment)->toBe('test')
        ->and($this->history->lastEntered('othershop', 'live', '15', AFINA_K88_CANCELLED)->after)->toBe(7)
        ->and($this->history->lastEntered('unknown', 'live', '15', AFINA_K88_CANCELLED))->toBeNull()
        ->and($this->history->change($foreign))->toEqual(new OrderStatusChange());
});

it('gives nulls for an event without a recorded change and for one not about an order', function () {
    $event = afinaK88Save($this->ingest, 1);
    $make = static fn (string $id, string $type) => new IntegrationEvent($id, 'SomethingHappened', 1, 'scommerce', $type, '15', null,
        $event->occurred_at, $event->recorded_at, $event->correlation_id, null, []);

    expect($this->history->change($make(IntegrationEvent::newId(), 'order')))->toEqual(new OrderStatusChange())
        ->and($this->history->change($make($event->event_id, 'payment')))->toEqual(new OrderStatusChange());
});

it('does not pass an older cancellation for the last one when a later change is unknown', function (?string $before, ?string $after, bool $found) {
    afinaK88Row(1, afinaK88Status(1), afinaK88Status(6));
    afinaK88Row(2, $before, $after);

    expect($this->history->lastEntered('othershop', 'live', '15', AFINA_K88_CANCELLED)?->revision)->toBe($found ? 1 : null);
})->with([
    'emptied' => [null, null, false],
    'before unknown, now cancelled' => [null, '{"status":6}', false],
    'before unknown, now open' => [null, '{"status":1}', true],
    'cancelled before, after unknown' => ['{"status":6}', null, true],
    'not an object' => ['"x"', '5', false],
    'a status that is no code' => ['{"status":"1"}', '{"status":[]}', false],
]);

it('pages through a long history up to its limit', function () {
    afinaK88Row(1, afinaK88Status(1), afinaK88Status(6));

    foreach (range(2, 130) as $revision) {
        afinaK88Row($revision, afinaK88Status(6), afinaK88Status(6));
    }

    expect($this->history->lastEntered('othershop', 'live', '15', AFINA_K88_CANCELLED)->revision)->toBe(1);

    foreach (range(131, JournalOrderStatusHistory::MAX_CHANGES + 1) as $revision) {
        afinaK88Row($revision, afinaK88Status(6), afinaK88Status(6));
    }

    expect($this->history->lastEntered('othershop', 'live', '15', AFINA_K88_CANCELLED))->toBeNull();
});

it('gives the time in UTC on a site in another timezone', function () {
    date_default_timezone_set('Europe/Bratislava');
    Carbon::setTestNow(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
    $at = $this->history->change(afinaK88Save($this->ingest, 1))->at;

    expect($at->format(DATE_ATOM))->toBe('2026-12-31T23:30:00+00:00')->and($at->getTimezone()->getName())->toBe('UTC');
});

it('keeps the exact time in the repeated hour and after the site changes its timezone', function () {
    date_default_timezone_set('Europe/Bratislava');
    Carbon::setTestNow(Carbon::parse('2026-10-25 00:30:00', 'UTC')); // 02:30 summer time
    $first = afinaK88Save($this->ingest, 1);
    Carbon::setTestNow(Carbon::parse('2026-10-25 01:30:00', 'UTC')); // 02:30 again, winter time
    $second = afinaK88Save($this->ingest, 6);
    $times = fn () => array_map(fn ($event) => $this->history->change($event)->at->format(DATE_ATOM), [$first, $second]);
    $expected = ['2026-10-25T00:30:00+00:00', '2026-10-25T01:30:00+00:00'];

    expect($times())->toBe($expected);
    date_default_timezone_set('Pacific/Kiritimati');
    expect($times())->toBe($expected)
        ->and($this->history->lastEntered('scommerce', 'live', '15', AFINA_K88_CANCELLED)->at->format(DATE_ATOM))->toBe($expected[1]);
});

it('reads the time of an entry from before the UTC column in the timezone of the site', function () {
    date_default_timezone_set('Europe/Bratislava');
    afinaK88Row(1, afinaK88Status(1), afinaK88Status(6));

    expect($this->history->lastEntered('othershop', 'live', '15', AFINA_K88_CANCELLED)->at->format(DATE_ATOM))->toBe('2026-12-01T09:00:00+00:00');
});

it('resolves on a site without a shop and keeps an implementation bound before it', function () {
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(OrderStatusHistoryInterface::class))->toBeInstanceOf(JournalOrderStatusHistory::class);

    $own = new JournalOrderStatusHistory();
    $this->app->instance(OrderStatusHistoryInterface::class, $own);
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(OrderStatusHistoryInterface::class))->toBe($own);
});
