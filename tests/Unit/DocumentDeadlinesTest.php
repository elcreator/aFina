<?php

require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Documents\DeadlineStore;
use Elcreator\aFina\Documents\DeadlineWatcher;
use Elcreator\aFina\Documents\DocumentContract;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentEvents;
use Elcreator\aFina\Documents\DocumentException;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Documents\WatchedDeadline;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    afinaDocumentsBoot(); // the clock stands at 2027-01-15 09:30 UTC
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A Slovak report_by deadline: its last day 2027-01-20 in Bratislava ends at 2027-01-20 23:00 UTC. */
function afinaDeadline(string $due = '2027-01-20', string $kind = DocumentDeadline::REPORT_BY, array $fulfilledBy = []): DocumentDeadline
{
    return new DocumentDeadline($kind, $due, 'Europe/Bratislava', 'SK 222/2004 § 85o', $fulfilledBy);
}

function afinaWatcher(array $warnBefore = []): DeadlineWatcher
{
    return new DeadlineWatcher(Container::getInstance()->make(EventPublisher::class), $warnBefore);
}

/** @return list<array{type: string, entity: string, occurred_at: string, payload: array<string, mixed>}> */
function afinaDeadlineEvents(): array
{
    return DB::table('afina_events')->whereIn('event_type', DocumentContract::DEADLINE_TYPES)->orderBy('stream_seq')->get()
        ->map(static fn (object $r) => ['type' => $r->event_type, 'entity' => "{$r->source}/{$r->source_entity_type}/{$r->source_entity_id}",
            'occurred_at' => $r->occurred_at, 'payload' => json_decode($r->payload, true)])->all();
}

function afinaWatched(string $documentId, string $kind = DocumentDeadline::REPORT_BY): WatchedDeadline
{
    return array_values(array_filter(afinaDocQueries()->deadlines($documentId), static fn (WatchedDeadline $w) => $w->deadline->kind === $kind))[0];
}

it('warns once within the warning time and marks the deadline missed once its last day ended in its own zone', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline()]))->document->id;
    $watcher = afinaWatcher();
    $runs = [];

    foreach (['2027-01-19 22:59:59', '2027-01-19 23:00:00', '2027-01-20 12:00:00', '2027-01-20 22:59:59.999', '2027-01-20 23:00:00', '2027-01-21 08:00:00'] as $at) {
        Carbon::setTestNow($at);
        $report = $watcher->run();
        $runs[] = [$report['warned'], $report['overdue'], afinaWatched($id)->state];
    }

    $events = afinaDeadlineEvents();
    $watched = afinaWatched($id);

    expect($runs)->toBe([
        [0, 0, 'open'], [1, 0, 'warned'], [0, 0, 'warned'], [0, 0, 'warned'], [0, 1, 'overdue'], [0, 0, 'overdue'],
    ])
        ->and(array_column($events, 'type'))->toBe([DocumentContract::DEADLINE_APPROACHING, DocumentContract::DEADLINE_MISSED])
        ->and($events[0]['entity'])->toBe("afina/legal_document/{$id}")
        ->and($events[1]['payload'])->toEqual([
            'document_id' => $id, 'provider' => 'efaktura', 'environment' => 'test', 'kind' => 'invoice', 'direction' => 'outbound',
            'format' => 'peppol_bis3', 'jurisdiction' => 'SK', 'orders' => [['commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '42']],
            'statuses' => ['lifecycle' => 'issued'], 'deadline_kind' => 'report_by', 'due' => '2027-01-20', 'time_zone' => 'Europe/Bratislava',
            'due_at' => '2027-01-20T23:00:00.000Z', 'basis' => 'SK 222/2004 § 85o',
        ])
        ->and(Carbon::parse($events[1]['occurred_at'], 'UTC')->format('Y-m-d H:i:s'))->toBe('2027-01-20 23:00:00')
        ->and($watched->dueAt)->toBe('2027-01-20T23:00:00.000Z')
        ->and($watched->warnedAt)->toBe('2027-01-19T23:00:00.000Z')
        ->and($watched->overdueAt)->toBe('2027-01-20T23:00:00.000Z')
        ->and(DB::table('afina_document_deadlines')->value('missed_event_id'))->toBe(DB::table('afina_events')
            ->where('event_type', DocumentContract::DEADLINE_MISSED)->value('event_id'));
});

it('publishes only the miss for a deadline recorded after its last day ended', function () {
    afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-10')]));

    $report = afinaWatcher()->run();

    expect([$report['warned'], $report['overdue']])->toBe([0, 1])
        ->and(array_column(afinaDeadlineEvents(), 'type'))->toBe([DocumentContract::DEADLINE_MISSED]);
});

it('warns per deadline kind, and never warns a kind set to zero hours', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-18'), afinaDeadline('2027-01-17', DocumentDeadline::ISSUE_BY)]))->document->id;
    $watcher = afinaWatcher(['report_by' => 72, 'issue_by' => 0]);

    Carbon::setTestNow('2027-01-15 23:00:00'); // 72 h before the report_by end, 48 h before the issue_by end
    $watcher->run();
    $first = [afinaWatched($id)->state, afinaWatched($id, 'issue_by')->state];
    Carbon::setTestNow('2027-01-17 23:00:00');
    $watcher->run();

    expect($first)->toBe(['warned', 'open'])
        ->and(afinaWatched($id, 'issue_by')->state)->toBe('overdue')
        ->and($watcher->warnHours('report_by'))->toBe(72)
        ->and($watcher->warnHours('deliver_by'))->toBe(24)
        ->and(array_map(static fn (array $e) => [$e['type'], $e['payload']['deadline_kind']], afinaDeadlineEvents()))->toBe([
            [DocumentContract::DEADLINE_APPROACHING, 'report_by'], [DocumentContract::DEADLINE_MISSED, 'issue_by'],
        ])
        ->and(fn () => new DeadlineWatcher(null, ['default' => -1]))->toThrow(InvalidArgumentException::class);
});

it('takes a fulfilled deadline off the watch, idempotently, and tells a late fulfilment', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline(), afinaDeadline('2027-01-16', DocumentDeadline::ISSUE_BY)]))->document->id;

    $met = afinaDocRegistry()->fulfil($id, 'report_by', '2027-01-18T10:00:00.000Z', 'upo-1');
    $again = afinaDocRegistry()->fulfil($id, 'report_by', '2027-01-19T10:00:00.000Z', 'upo-2');
    Carbon::setTestNow('2027-01-25 00:00:00');
    afinaWatcher()->run();
    $late = afinaDocRegistry()->fulfil($id, 'issue_by');

    expect($met->state)->toBe('fulfilled')
        ->and($met->late())->toBeFalse()
        ->and([$again->fulfilledAt, $again->evidence])->toBe(['2027-01-18T10:00:00.000Z', 'upo-1'])
        ->and(afinaWatched($id)->state)->toBe('fulfilled')
        ->and($late->state)->toBe('fulfilled')
        ->and($late->late())->toBeTrue()
        ->and($late->overdueAt)->toBe('2027-01-25T00:00:00.000Z')
        ->and(array_map(static fn (array $e) => $e['payload']['deadline_kind'], afinaDeadlineEvents()))->toBe(['issue_by'])
        ->and(fn () => afinaDocRegistry()->fulfil($id, 'deliver_by'))->toThrow(DocumentException::class, 'no deliver_by deadline')
        ->and(fn () => afinaDocRegistry()->fulfil($id, 'report_by', '2027-01-18'))->toThrow(InvalidArgumentException::class);
});

it('fulfils a deadline when a status it names becomes current, never on a late report, and at insert when reached before', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [
        afinaDeadline(fulfilledBy: [DocumentStatus::REPORTING => [DocumentStatus::REPORTED]]),
        afinaDeadline('2027-01-29', DocumentDeadline::DELIVER_BY, [DocumentStatus::DELIVERY => [DocumentStatus::DELIVERED, DocumentStatus::SENT]]),
    ]))->document->id;

    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::PENDING, '2027-01-16T08:00:00.000Z'));
    $pending = afinaWatched($id)->state;
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::FAILED, '2027-01-16T09:00:00.000Z'));
    // Older than the current delivery status: history only, so it meets nothing.
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::DELIVERY, DocumentStatus::SENT, '2027-01-16T07:00:00.000Z'));
    $afterLate = afinaWatched($id, 'deliver_by')->state;
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::REPORTED, '2027-01-17T08:00:00.000Z', evidence: 'upo-77'));

    // Recorded after the document was reported: met at once, as of the report.
    afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-31', 'archive_by', [DocumentStatus::REPORTING => [DocumentStatus::REPORTED]])]);

    expect($pending)->toBe('open')
        ->and($afterLate)->toBe('open')
        ->and(afinaWatched($id)->state)->toBe('fulfilled')
        ->and(afinaWatched($id)->fulfilledAt)->toBe('2027-01-17T08:00:00.000Z')
        ->and(afinaWatched($id)->fulfilledStatus)->toBe('reporting:reported')
        ->and(afinaWatched($id)->evidence)->toBe('upo-77')
        ->and(afinaWatched($id, 'archive_by')->state)->toBe('fulfilled')
        ->and(afinaWatched($id, 'archive_by')->fulfilledAt)->toBe('2027-01-17T08:00:00.000Z')
        ->and(afinaDocQueries()->find($id)->deadlines[0]->fulfilledBy)->toBe([DocumentStatus::REPORTING => [DocumentStatus::REPORTED]])
        ->and(afinaDocQueries()->find($id)->deadlines[1]->fulfilledBy)->toBe([DocumentStatus::DELIVERY => [DocumentStatus::SENT, DocumentStatus::DELIVERED]])
        ->and(fn () => afinaDeadline(fulfilledBy: [DocumentStatus::REPORTING => ['delivered']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaDeadline(fulfilledBy: ['payment' => ['paid']]))->toThrow(InvalidArgumentException::class);
});

it('keeps the watch state on a replayed deadline, reopens a moved one and never reopens a fulfilled one', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-16'), afinaDeadline('2027-01-16', DocumentDeadline::ISSUE_BY)]))->document->id;
    Carbon::setTestNow('2027-01-16 12:00:00');
    afinaWatcher()->run();

    $replay = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-16')]));
    $replayed = afinaWatched($id)->state;
    afinaDocRegistry()->fulfil($id, 'issue_by');
    afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-17'), afinaDeadline('2027-01-30', DocumentDeadline::ISSUE_BY)]);
    $moved = afinaWatched($id);

    Carbon::setTestNow('2027-01-17 23:00:00');
    afinaWatcher()->run();

    expect($replay->changed)->toBeFalse()
        ->and($replayed)->toBe('warned')
        ->and([$moved->state, $moved->warnedAt, $moved->deadline->due])->toBe(['open', null, '2027-01-17'])
        ->and(afinaWatched($id, 'issue_by')->state)->toBe('fulfilled')
        ->and(afinaWatched($id, 'issue_by')->deadline->due)->toBe('2027-01-30')
        ->and(afinaWatched($id)->state)->toBe('overdue')
        ->and(array_map(static fn (array $e) => [$e['type'], $e['payload']['due']], array_values(array_filter(afinaDeadlineEvents(),
            static fn (array $e) => $e['payload']['deadline_kind'] === 'report_by'))))->toBe([
                [DocumentContract::DEADLINE_APPROACHING, '2027-01-16'], [DocumentContract::DEADLINE_MISSED, '2027-01-17'],
            ]);
});

it('announces an end once when a stale replay brings it back after the package moved it', function () {
    $first = afinaDocInvoice(deadlines: [afinaDeadline('2027-01-15')]);
    $id = afinaDocRegistry()->record($first)->document->id;
    afinaWatcher()->run(); // warned for 2027-01-15
    $warnedAt = afinaWatched($id)->warnedAt;

    afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-25')]);
    $moved = afinaWatched($id)->state;
    afinaDocRegistry()->record($first); // a redelivery of the first report
    $back = afinaWatched($id);
    afinaWatcher()->run();
    Carbon::setTestNow('2027-01-16 00:00:00');
    afinaWatcher()->run();

    expect($moved)->toBe('open')
        ->and([$back->state, $back->warnedAt, $back->deadline->due])->toBe(['warned', $warnedAt, '2027-01-15'])
        ->and(array_map(static fn (array $e) => [$e['type'], $e['payload']['due']], afinaDeadlineEvents()))->toBe([
            [DocumentContract::DEADLINE_APPROACHING, '2027-01-15'], [DocumentContract::DEADLINE_MISSED, '2027-01-15'],
        ]);
});

it('delivers deadline events only to their subscribers, and an erasure treats them as the status events of the document', function () {
    $registry = Container::getInstance()->make(Elcreator\aFina\Events\SubscriptionRegistry::class);
    $registry->subscribe('tests/alerts', DocumentContract::DEADLINE_TYPES, '', Elcreator\aFina\Events\SubscriptionRegistry::ALL);
    $registry->subscribe('tests/status', DocumentContract::TYPES, '', Elcreator\aFina\Events\SubscriptionRegistry::ALL);
    afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14'), afinaDeadline('2027-01-15', DocumentDeadline::ISSUE_BY)]));
    afinaWatcher()->run();

    $delivered = DB::table('afina_deliveries')->join('afina_events', 'afina_events.event_id', '=', 'afina_deliveries.event_id')->orderBy('stream_seq')
        ->get(['consumer_id', 'event_type'])->map(static fn (object $r) => "{$r->consumer_id} {$r->event_type}")->all();
    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $after = DB::table('afina_events')->where('source_entity_type', 'legal_document')->orderBy('stream_seq')->get()
        ->map(static fn (object $r) => [$r->event_type, json_decode($r->payload, true)])->all();
    $kept = static fn (string $type) => array_map(static fn (array $e) => array_key_exists('redactions', $e[1]), array_values(array_filter($after, static fn ($e) => $e[0] === $type)));

    expect($delivered)->toBe(['tests/status DocumentIssued', 'tests/alerts DocumentDeadlineMissed', 'tests/alerts DocumentDeadlineApproaching'])
        ->and(array_unique([...$kept(DocumentContract::DEADLINE_MISSED), ...$kept(DocumentContract::DEADLINE_APPROACHING)]))->toBe($kept(DocumentContract::ISSUED))
        ->and(json_encode($after, JSON_UNESCAPED_UNICODE))->not->toContain('Odberateľ');
});

it('publishes each event once when two workers race over the same deadlines', function () {
    afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14'), afinaDeadline('2027-01-15', DocumentDeadline::ISSUE_BY)]));
    $first = afinaWatcher();
    $second = afinaWatcher();
    $raced = false;
    $results = [];

    // The second worker runs completely between the first one's read of the due deadlines and its updates.
    DB::listen(function ($query) use (&$raced, &$results, $second) {
        if (!$raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'afina_document_deadlines') && str_contains($query->sql, 'due_at')) {
            $raced = true;
            $results['second'] = $second->run();
        }
    });
    $results['first'] = $first->run();

    expect($raced)->toBeTrue()
        ->and([$results['second']['warned'], $results['second']['overdue']])->toBe([1, 1])
        ->and([$results['first']['warned'], $results['first']['overdue'], $results['first']['failed']])->toBe([0, 0, 0])
        ->and(array_column(afinaDeadlineEvents(), 'type'))->toBe([DocumentContract::DEADLINE_MISSED, DocumentContract::DEADLINE_APPROACHING]);
});

/**
 * Runs $then once, when the watcher has read its due deadlines and reads the document of the first one to move:
 * on SQLite, without row locks, as a change committed just before the watcher's lock.
 */
function afinaAfterWatcherRead(Closure $then): void
{
    $done = false;

    DB::listen(function ($query) use (&$done, $then) {
        if (!$done && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'select') && str_contains(afinaPlainSql($query->sql), 'from afina_documents where id')) {
            $done = true;
            $then();
        }
    });
}

it('publishes the declaration the package amended after the watcher read the deadline', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14')]))->document->id;
    afinaAfterWatcherRead(static fn () => afinaDocRegistry()->amend($id,
        deadlines: [new DocumentDeadline(DocumentDeadline::REPORT_BY, '2027-01-14', 'Europe/Bratislava', 'SK 222/2004 § 85o(9)')]));

    afinaWatcher()->run();

    expect(array_map(static fn (array $e) => $e['payload']['basis'], afinaDeadlineEvents()))->toBe(['SK 222/2004 § 85o(9)']);
});

it('keeps what another run announced while the package moved the end away and back', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-15')]))->document->id;
    // Between this run's read and its update: moved to 2027-01-16, warned there by another run, moved back.
    afinaAfterWatcherRead(static function () use ($id) {
        afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-16')]);
        afinaWatcher(['default' => 72])->run();
        afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-15')]);
    });
    afinaWatcher(['default' => 72])->run();

    afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-16')]);
    afinaWatcher(['default' => 72])->run();

    expect(afinaWatched($id)->state)->toBe('warned')
        ->and(array_map(static fn (array $e) => [$e['type'], $e['payload']['due']], afinaDeadlineEvents()))->toBe([
            [DocumentContract::DEADLINE_APPROACHING, '2027-01-16'], [DocumentContract::DEADLINE_APPROACHING, '2027-01-15'],
        ]);
});

it('moves later deadlines past ones whose events keep failing', function () {
    afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-12'), afinaDeadline('2027-01-13', DocumentDeadline::ISSUE_BY),
        afinaDeadline('2027-01-15', DocumentDeadline::DELIVER_BY)]));
    $real = Container::getInstance()->make(EventPublisher::class);
    $failing = new class ($real) implements EventPublisher {
        public function __construct(private EventPublisher $real)
        {
        }

        public function publish(Elcreator\aFina\Events\IntegrationEvent $event): Elcreator\aFina\Events\PublishResult
        {
            if (($event->payload['deadline_kind'] ?? null) === 'report_by') {
                throw new RuntimeException('subscriber store unavailable');
            }

            return $this->real->publish($event);
        }
    };
    $watcher = new DeadlineWatcher($failing);

    $first = $watcher->run(1);
    $second = $watcher->run(1);

    expect([$first['failed'], $first['overdue'], $first['warned']])->toBe([1, 1, 0])
        ->and([$second['failed'], $second['overdue'], $second['warned']])->toBe([1, 0, 1])
        ->and(array_map(static fn (array $e) => $e['payload']['deadline_kind'], afinaDeadlineEvents()))->toBe(['issue_by', 'deliver_by']);
});

it('publishes no miss for a deadline the package fulfilled after the watcher read it', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14')]))->document->id;
    $fulfilled = false;

    DB::listen(function ($query) use (&$fulfilled, $id) {
        if (!$fulfilled && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'afina_document_deadlines') && str_contains($query->sql, 'due_at')) {
            $fulfilled = true;
            afinaDocRegistry()->fulfil($id, 'report_by', '2027-01-14T12:00:00.000Z');
        }
    });
    $report = afinaWatcher()->run();

    expect($fulfilled)->toBeTrue()
        ->and($report['overdue'])->toBe(0)
        ->and(afinaWatched($id)->state)->toBe('fulfilled')
        ->and(afinaDeadlineEvents())->toBe([]);
});

it('waives only a watched deadline, and keeps no reason after an erasure', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14'), afinaDeadline('2027-01-30', DocumentDeadline::ISSUE_BY),
        afinaDeadline('2027-01-30', DocumentDeadline::DELIVER_BY)]))->document->id;
    afinaDocRegistry()->fulfil($id, 'deliver_by');

    $waived = afinaDocRegistry()->waive($id, 'report_by', 'Jana Nováková said the buyer is exempt', 'manager:7');
    $again = afinaDocRegistry()->waive($id, 'report_by', 'other', 'manager:8');
    $report = afinaWatcher()->run();

    expect($waived->state)->toBe('waived')
        ->and([$again->waiveReason, $again->waivedBy])->toBe(['Jana Nováková said the buyer is exempt', 'manager:7'])
        ->and($report['overdue'])->toBe(0)
        ->and(fn () => afinaDocRegistry()->waive($id, 'deliver_by', 'no', 'manager:7'))->toThrow(DocumentException::class, 'fulfilled already')
        ->and(fn () => afinaDocRegistry()->waive($id, 'issue_by', ' ', 'manager:7'))->toThrow(InvalidArgumentException::class);

    (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $after = afinaDocRegistry()->waive($id, 'issue_by', 'Asked by Jana Nováková', 'manager:7');

    expect([afinaWatched($id)->waiveReason, afinaWatched($id)->waivedBy])->toBe([null, 'manager:7'])
        ->and(afinaWatched($id)->state)->toBe('waived')
        ->and([$after->state, $after->waiveReason, $after->waivedBy])->toBe(['waived', null, 'manager:7'])
        ->and(json_encode(DB::table('afina_document_deadlines')->get()->all(), JSON_UNESCAPED_UNICODE))->not->toContain('Nováková');
});

it('takes a deadline off that no longer applies, as neither met nor waived, for good', function () {
    $reported = [DocumentStatus::REPORTING => ['reported']];
    $deadlines = [afinaDeadline('2027-01-14', fulfilledBy: $reported), afinaDeadline('2027-01-30', DocumentDeadline::ISSUE_BY), afinaDeadline('2027-01-14', DocumentDeadline::DELIVER_BY)];
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: $deadlines))->document->id;
    afinaDocRegistry()->fulfil($id, 'deliver_by', '2027-01-10T09:00:00.000Z', 'receipt-1');

    $off = afinaDocRegistry()->noLongerApplies($id, 'report_by', 'INVOICE_CANCELLED', 'doc-2');
    $at = $off->notApplicableAt;
    Carbon::setTestNow(Carbon::now()->addHour());
    $again = afinaDocRegistry()->noLongerApplies($id, 'report_by', 'SENT_BY_EMAIL');
    $met = afinaDocRegistry()->noLongerApplies($id, 'deliver_by', 'INVOICE_CANCELLED');
    afinaDocRegistry()->fulfil($id, 'report_by', evidence: 'receipt-2');
    afinaDocRegistry()->amend($id, deadlines: [afinaDeadline('2027-01-13', fulfilledBy: $reported)]);
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::REPORTING, 'reported'));
    $report = afinaWatcher()->run();

    expect($off)->toMatchObject(['state' => 'not_applicable', 'notApplicableCode' => 'INVOICE_CANCELLED', 'evidence' => 'doc-2', 'fulfilledAt' => null, 'waivedAt' => null])
        ->and($at)->not->toBeNull()
        ->and($again)->toMatchObject(['notApplicableCode' => 'INVOICE_CANCELLED', 'notApplicableAt' => $at, 'evidence' => 'doc-2'])
        ->and($met)->toMatchObject(['state' => 'fulfilled', 'evidence' => 'receipt-1', 'notApplicableCode' => null])
        ->and(afinaWatched($id, 'report_by'))->toMatchObject(['state' => 'not_applicable', 'evidence' => 'doc-2', 'fulfilledAt' => null])
        ->and(afinaWatched($id, 'report_by')->toArray())->toMatchArray(['not_applicable_at' => $at, 'not_applicable_code' => 'INVOICE_CANCELLED'])
        ->and($report['overdue'])->toBe(0)
        ->and(afinaDeadlineEvents())->toBe([])
        ->and(fn () => afinaDocRegistry()->waive($id, 'report_by', 'x', 'manager:7'))->toThrow(DocumentException::class, 'no longer applies already')
        ->and(fn () => afinaDocRegistry()->noLongerApplies($id, 'issue_by', 'Jana Nováková asked'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaDocRegistry()->noLongerApplies($id, 'issue_by', 'INVOICE_CANCELLED', ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaDocRegistry()->noLongerApplies($id, 'other_by', 'INVOICE_CANCELLED'))->toThrow(DocumentException::class, 'has no other_by deadline')
        ->and(afinaWatched($id, 'issue_by')->state)->toBe('open');
});

it('keeps a miss announced before the deadline stopped applying', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14')]))->document->id;
    afinaWatcher()->run();
    $missed = afinaDeadlineEvents();

    expect($missed)->toHaveCount(1)
        ->and(afinaDocRegistry()->noLongerApplies($id, 'report_by', 'INVOICE_CANCELLED'))->toMatchObject(['state' => 'not_applicable'])
        ->and(afinaWatched($id)->overdueAt)->not->toBeNull()
        ->and(afinaWatcher()->run()['overdue'])->toBe(0)
        ->and(afinaDeadlineEvents())->toBe($missed);
});

it('reads deadlines before the migration of the new state, and adds its columns once', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-30')]))->document->id;
    Schema::table('afina_document_deadlines', fn ($table) => $table->dropColumn(['not_applicable_at', 'not_applicable_code']));

    expect(fn () => afinaDocRegistry()->noLongerApplies($id, 'report_by', 'INVOICE_CANCELLED'))->toThrow(DocumentException::class, 'migrations')
        ->and(afinaWatched($id)->state)->toBe('open');

    $migration = require afinaPath('database/migrations/2026_12_31_000089_add_afina_deadline_not_applicable.php');
    $migration->up();
    $migration->up();

    expect(afinaDocRegistry()->noLongerApplies($id, 'report_by', 'INVOICE_CANCELLED')->state)->toBe('not_applicable');
});

it('carries no personal data in the deadline events', function () {
    afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-14'), afinaDeadline('2027-01-15', DocumentDeadline::ISSUE_BY)]));

    afinaWatcher()->run();
    $stored = json_encode(DB::table('afina_events')->whereIn('event_type', DocumentContract::DEADLINE_TYPES)->get()->all(), JSON_UNESCAPED_UNICODE);

    expect(afinaDeadlineEvents())->toHaveCount(2)
        ->and($stored)->not->toContain('Odberateľ')
        ->and($stored)->not->toContain('2021234567')
        ->and($stored)->not->toContain('FA-2027-0001');
});

it('checks deadline events against the contract and keeps them apart from the status event types', function () {
    $document = afinaDocRegistry()->record(afinaDocInvoice())->document;
    $payload = DocumentEvents::deadlinePayload($document, afinaDeadline());
    $publisher = Container::getInstance()->make(EventPublisher::class);
    $broken = DocumentEvents::deadlineMissed($document, afinaDeadline(), Elcreator\aFina\Events\IntegrationEvent::newId());

    expect(DocumentContract::errors(DocumentContract::DEADLINE_MISSED, $payload))->toBe([])
        ->and(DocumentContract::errors(DocumentContract::DEADLINE_APPROACHING, ['due_at' => 'tomorrow', 'deadline_kind' => 'Report'] + $payload))
            ->toMatchArray(['/due_at' => 'must be an RFC 3339 UTC time with milliseconds', '/deadline_kind' => 'must be a lowercase deadline kind'])
        ->and(DocumentContract::errors(DocumentContract::DEADLINE_MISSED, array_diff_key($payload, ['due' => true])))->toHaveKey('/due')
        ->and(DocumentContract::errors(DocumentContract::DEADLINE_MISSED, $payload + ['dimension' => 'lifecycle']))->toHaveKey('/dimension')
        ->and(DocumentContract::TYPES)->not->toContain(DocumentContract::DEADLINE_MISSED)
        ->and(DocumentContract::applies(DocumentContract::DEADLINE_APPROACHING))->toBeTrue()
        ->and(fn () => $publisher->publish(new Elcreator\aFina\Events\IntegrationEvent($broken->event_id, $broken->event_type, 1, $broken->source,
            $broken->source_entity_type, $broken->source_entity_id, $broken->connection_id, $broken->occurred_at, $broken->recorded_at,
            $broken->correlation_id, null, ['basis' => ''] + $broken->payload)))->toThrow(InvalidEventException::class, '/payload/basis');
});

it('copies an older deadline the document already met as fulfilled, as of the status, without an event', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [
        afinaDeadline('2027-01-14', fulfilledBy: [DocumentStatus::REPORTING => [DocumentStatus::REPORTED]]),
        afinaDeadline('2027-01-15', DocumentDeadline::ISSUE_BY, [DocumentStatus::DELIVERY => [DocumentStatus::DELIVERED]]),
    ]))->document->id;
    DB::connection()->getSchemaBuilder()->drop('afina_document_deadlines');
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::REPORTED, '2027-01-13T10:00:00.000Z', evidence: 'upo-5'));

    (require afinaPath('database/migrations/2026_12_16_000001_create_afina_document_deadlines.php'))->up();
    $report = afinaWatcher()->run();

    expect([afinaWatched($id)->state, afinaWatched($id)->fulfilledAt, afinaWatched($id)->evidence])->toBe(['fulfilled', '2027-01-13T10:00:00.000Z', 'upo-5'])
        ->and(afinaWatched($id)->overdueAt)->toBeNull()
        ->and(afinaWatched($id, 'issue_by')->state)->toBe('warned')
        ->and([$report['overdue'], $report['warned']])->toBe([0, 1])
        ->and(array_column(afinaDeadlineEvents(), 'type'))->toBe([DocumentContract::DEADLINE_APPROACHING]);
});

it('copies deadlines recorded before the watch table, a past one as overdue without an event', function () {
    $id = afinaDocRegistry()->record(afinaDocInvoice(deadlines: [afinaDeadline('2027-01-10'), afinaDeadline('2027-02-10', DocumentDeadline::ISSUE_BY)]))->document->id;
    DB::connection()->getSchemaBuilder()->drop('afina_document_deadlines');

    // Without the table the registry still records and reports.
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::REPORTING, DocumentStatus::REPORTED));
    expect(afinaDocQueries()->deadlines($id))->toBe([])
        ->and(afinaWatcher()->run())->toBe(['warned' => 0, 'overdue' => 0, 'failed' => 0, 'errors' => []]);

    $migration = require afinaPath('database/migrations/2026_12_16_000001_create_afina_document_deadlines.php');
    $migration->up();
    $migration->up(); // re-runnable

    expect(afinaWatched($id)->state)->toBe('overdue')
        ->and(afinaWatched($id)->overdueAt)->toBe('2027-01-15T09:30:00.000Z')
        ->and(afinaWatched($id, 'issue_by')->state)->toBe('open')
        ->and(DB::table(DeadlineStore::TABLE)->count())->toBe(2)
        ->and(afinaWatcher()->run()['overdue'])->toBe(0)
        ->and(afinaDeadlineEvents())->toBe([]);
});
