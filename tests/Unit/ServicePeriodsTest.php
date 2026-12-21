<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Console\ServicePeriodsExportCommand;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\ServicePeriods\Proration;
use Elcreator\aFina\ServicePeriods\ServicePeriod;
use Elcreator\aFina\ServicePeriods\ServicePeriodException;
use Elcreator\aFina\ServicePeriods\ServicePeriodExport;
use Elcreator\aFina\ServicePeriods\ServicePeriodGap;
use Elcreator\aFina\ServicePeriods\ServicePeriodQueries;
use Elcreator\aFina\ServicePeriods\ServicePeriodRegistry;
use Elcreator\aFina\ServicePeriods\ServicePeriodSupport;
use Elcreator\aFina\Tax\TaxComponent;
use Illuminate\Support\Facades\DB;

/** ACC-18: the time a service is supplied in, kept as its source stated it and apart from invoice and payment dates. */

/** A disk with room for that many bytes. */
final class AfinaFullDisk
{
    public static int $room = 0;
    public static bool $there = false;
    public $context;

    public function stream_open(): bool
    {
        return self::$there = true;
    }

    public function stream_write(string $data): int
    {
        $written = min(strlen($data), self::$room);
        self::$room -= $written;

        return $written;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }

    public function unlink(): bool
    {
        self::$there = false;

        return true;
    }

    public function url_stat(): array|false
    {
        return self::$there ? ['size' => 0] : false;
    }
}

/** An annual plan sold on 1 October 2026 for 120.00, midnight to midnight in Bratislava. */
function afinaAnnual(mixed ...$override): ServicePeriod
{
    return new ServicePeriod(...$override + [
        'source' => 'subscriptions', 'id' => 'period-1', 'start' => '2026-09-30T22:00:00.000Z', 'end' => '2027-09-30T22:00:00.000Z', 'endIncluded' => false,
        'timeZone' => 'Europe/Bratislava', 'subscriptionId' => 'sub-1', 'billingPeriodId' => 'bill-1', 'reason' => 'first', 'line' => 'afsub:gold',
        'amount' => new Money(12000, 'EUR'), 'amountIncludesTax' => true, 'proration' => new Proration(Proration::NONE),
    ]);
}

/** What an entry against the annual plan has in common. */
function afinaChange(string $kind, string $id, ?int $amount, mixed ...$override): ServicePeriod
{
    return afinaAnnual(...$override + ['kind' => $kind, 'id' => $id, 'original' => 'subscriptions:period-1', 'start' => '2027-01-31T23:00:00.000Z',
        'amount' => $amount === null ? null : new Money($amount, 'EUR'), 'amountIncludesTax' => $amount === null ? null : true, 'proration' => null]);
}

/** An s_orders row with one subscription line. */
function afinaPeriodRow(array $line = []): array
{
    return [
        'id' => 77, 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e77', 'user_id' => 9, 'user_info' => json_encode(['id' => 9]), 'delivery_info' => '[]',
        'products' => json_encode([$line + ['line_key' => 'afsub:gold', 'product_id' => 7, 'option_id' => 0, 'sku' => 'GOLD', 'title' => 'Gold', 'quantity' => 1,
            'priceAsFloat' => 120, 'sumAsFloat' => 120, 'requires_shipping' => false]]),
        'totals' => '[]', 'payment_info' => '[]', 'meta' => json_encode(['integration' => ['environment' => 'live']]), 'cost' => '120', 'currency' => 'eur',
        'payment_status' => 0, 'status' => 1, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00', 'deleted_at' => null,
    ];
}

function afinaPeriodOrder(string $id = '77', string $source = 'scommerce', string $type = 'order'): Subject
{
    return Subject::of(['source' => $source, 'entity_type' => $type, 'entity_id' => $id]);
}

afterEach(function () {
    Carbon::setTestNow();
});

it('round-trips every fact of a period', function () {
    $period = afinaAnnual(kind: ServicePeriod::ENDED, id: 'x', original: 'stripe:il_1:2', reason: 'upgrade', amount: new Money(-4000, 'EUR'),
        proration: new Proration(Proration::DAY, 122, 365, new Money(12000, 'EUR'), 'il_tmp_1'));
    $stored = json_decode((string) json_encode($period->toArray()), true);

    expect(ServicePeriod::fromArray($stored))->toEqual($period)
        ->and(array_keys($stored))->toBe(ServicePeriod::MEMBERS)
        ->and($period->unknowns())->toBe([])
        ->and($period->key())->toBe('subscriptions:x')
        ->and(ServicePeriod::ref('stripe:il_1:2'))->toBe(['stripe', 'il_1:2']);
});

it('refuses a period that contradicts itself', function (array $args) {
    afinaAnnual(...$args);
})->throws(InvalidArgumentException::class)->with([
    'source' => [['source' => 'Stripe']],
    'no id' => [['id' => '']],
    'kind' => [['kind' => 'refund']],
    'reason' => [['reason' => 'because']],
    'a local time' => [['start' => '2026-10-01 00:00:00']],
    'a day that does not exist' => [['start' => '2027-02-29', 'end' => '2028-02-28']],
    'a day and an instant' => [['start' => '2026-10-01']],
    'open start' => [['start' => 'open']],
    'end before start' => [['end' => '2026-09-30T21:59:59.999Z']],
    'nothing between start and end' => [['end' => '2026-09-30T22:00:00.000Z']],
    'an open end that is included' => [['end' => 'open']],
    'time zone' => [['timeZone' => 'Bratislava']],
    'itself as the original' => [['original' => 'subscriptions:period-1']],
    'an original without a source' => [['original' => 'period-0']],
    'a negative sale' => [fn () => ['amount' => new Money(-1, 'EUR')]],
    'a positive credit' => [fn () => ['kind' => ServicePeriod::CREDIT, 'amount' => new Money(1, 'EUR')]],
    'tax of no amount' => [['amount' => null]],
    'a full price in another currency' => [fn () => ['proration' => new Proration(Proration::DAY, 1, 2, new Money(1, 'CZK'))]],
]);

it('refuses a proration that contradicts itself', function (array $args) {
    new Proration(...$args);
})->throws(InvalidArgumentException::class)->with([
    'method' => [['weeks']],
    'more than the whole' => [[Proration::DAY, 366, 365]],
    'a part of a full price' => [[Proration::NONE, 1, 2]],
    'negative full price' => [fn () => [Proration::DAY, 1, 2, new Money(-1, 'EUR')]],
]);

it('names the days of the service only where the source lets it', function () {
    $night = afinaAnnual(start: '2026-12-31T23:30:00.000Z', end: '2027-12-31T23:30:00.000Z');

    // The stated instants stay; the day depends on the zone of the source, or on the one asked for.
    expect([$night->start, $night->firstDay(), $night->firstDay('UTC')])->toBe(['2026-12-31T23:30:00.000Z', '2027-01-01', '2026-12-31'])
        ->and([afinaAnnual()->firstDay(), afinaAnnual()->lastDay()])->toBe(['2026-10-01', '2027-09-30'])
        ->and(afinaAnnual(endIncluded: true)->lastDay())->toBe('2027-10-01')
        ->and(afinaAnnual(endIncluded: null)->lastDay())->toBeNull()
        ->and(afinaAnnual(timeZone: null)->firstDay())->toBeNull()
        ->and(afinaAnnual(timeZone: null)->firstDay('Europe/Bratislava'))->toBe('2026-10-01');

    $leap = afinaAnnual(start: '2028-02-29', end: '2029-02-28', timeZone: null);
    $until = afinaAnnual(start: '2027-03-01', end: '2028-03-01');

    expect([$leap->firstDay(), $leap->lastDay()])->toBe(['2028-02-29', '2029-02-27'])
        ->and($leap->firstDay('America/New_York'))->toBe('2028-02-29')
        ->and($until->lastDay())->toBe('2028-02-29')
        ->and(ServicePeriod::fromArray($leap->toArray()))->toEqual($leap);
});

it('tells an unknown end from an open one and from a service that nobody described', function () {
    $open = afinaAnnual(end: ServicePeriod::OPEN, endIncluded: null);
    $bare = new ServicePeriod('subscriptions', 'p');

    expect($open->unknowns())->toBe([])->and($open->lastDay())->toBeNull()
        ->and($bare->unknowns())->toBe(['start', 'end', 'time_zone', 'amount', 'amount_includes_tax'])
        ->and($bare->toArray()['end'])->toBeNull()
        ->and(afinaAnnual(endIncluded: null, amountIncludesTax: null)->unknowns())->toBe(['end_included', 'amount_includes_tax'])
        ->and(afinaChange(ServicePeriod::CREDIT, 'c', null, original: null)->unknowns())->toBe(['original', 'amount', 'amount_includes_tax'])
        ->and(ServicePeriod::unknown('subscriptions', 'p')->unknowns())->toContain('kind', 'start');
});

it('reads the stored periods of an order line and makes none up', function () {
    $line = static fn (array $extra) => (new OrderMapper())->snapshot(afinaPeriodRow($extra))->lines[0];
    $broken = ['end' => '2025-01-01T00:00:00.000Z'] + afinaAnnual()->toArray();
    $other = afinaAnnual(id: 'b', amount: new Money(1, 'CZK'))->toArray();
    $read = $line(['service_periods' => [afinaAnnual(id: 'a')->toArray(), afinaAnnual(id: 'a')->toArray(), $broken, $other, 'x', ['source' => 'subscriptions', 'id' => 5]]])->servicePeriods;

    // Other keys of the line and the dates of the order say nothing about the service.
    expect($line(['period_start' => '2026-10-01T00:00:00.000Z', 'period_end' => '2027-10-01T00:00:00.000Z'])->servicePeriods)->toBeNull()
        ->and($line([])->toArray())->not->toHaveKey('service_periods')
        ->and($line(['service_periods' => []])->servicePeriods)->toBe([])
        ->and($read)->toHaveCount(5)
        ->and($read[0])->toEqual(afinaAnnual(id: 'a'))
        ->and(array_map(static fn (ServicePeriod $p) => $p->kind, array_slice($read, 1)))->toBe(array_fill(0, 4, ServicePeriod::UNKNOWN))
        ->and([$read[1]->key(), $read[2]->key()])->toBe(['subscriptions:period-1', 'subscriptions:b'])
        ->and($line(['service_periods' => 'x'])->servicePeriods[0]->key())->toBe($read[3]->key());
});

it('publishes an order once when service periods first appear, and nothing for a repeat', function () {
    $app = afinaDocumentsBoot();
    $ingest = new OrderIngest($app->make(EventPublisher::class));
    $with = afinaPeriodRow(['service_periods' => [afinaAnnual()->toArray()]]);
    $snapshot = static fn (array $row) => (new OrderMapper())->snapshot($row);

    $ingest->ingest(afinaPeriodRow());
    expect($ingest->ingest(afinaPeriodRow()))->toBeNull()
        ->and($ingest->ingest($with)?->record->event->event_type)->toBe('OrderUpdated')
        ->and($ingest->ingest($with))->toBeNull()
        ->and($snapshot($with)->priorFingerprints())->toBe([])
        ->and($snapshot($with)->olderFingerprints())->toBe($snapshot(afinaPeriodRow())->olderFingerprints());

    $journal = json_decode(DB::table('afina_source_journal')->where('revision', 2)->value('after'), true);
    expect(ServicePeriod::read($journal['lines'][0]['service_periods'], 'EUR'))->toEqual([afinaAnnual()]);
});

it('keeps the periods a document states, whatever its own dates are', function () {
    afinaDocumentsBoot();
    $periods = [afinaAnnual(), afinaChange(ServicePeriod::CREDIT, 'c', -500)];
    $registry = afinaDocRegistry();
    $id = $registry->record(afinaDocInvoice(servicePeriods: $periods))->document->id;
    $document = afinaDocQueries()->find($id);

    expect($document->servicePeriods)->toEqual($periods)
        ->and($document->toArray()['service_periods'])->toBe(ServicePeriod::arrays($periods))
        ->and($document->dates->supply)->toBe('2027-01-14')
        ->and($registry->record(afinaDocInvoice(servicePeriods: $periods))->changed)->toBeFalse()
        ->and(afinaDocInvoice()->content())->not->toHaveKey('service_periods')
        ->and(fn () => $registry->record(afinaDocInvoice(servicePeriods: [afinaAnnual(reason: 'renewal')])))
        ->toThrow(fn (DocumentConflictException $e) => expect($e->fields)->toBe(['service_periods']))
        ->and(fn () => afinaDocInvoice(servicePeriods: [afinaAnnual(), afinaAnnual()]))->toThrow(InvalidArgumentException::class, 'twice')
        ->and(fn () => afinaDocInvoice(servicePeriods: [afinaAnnual(amount: new Money(1, 'CZK'), proration: null)]))->toThrow(InvalidArgumentException::class, 'currency');

    $draft = ['externalId' => 'ef-3', 'number' => null, 'lifecycle' => DocumentStatus::DRAFT];
    $registry->record(afinaDocInvoice(...$draft, servicePeriods: $periods));
    expect($registry->record(afinaDocInvoice(...$draft, servicePeriods: []))->document->servicePeriods)->toBe([])
        ->and($registry->record(afinaDocInvoice(...$draft))->document->servicePeriods)->toBeNull();
});

it('takes a repeated report that only begins or ceases to send periods, also together with the tax detail', function (bool $taxFirst, bool $periodsFirst) {
    afinaDocumentsBoot();
    $registry = afinaDocRegistry();
    $plain = afinaDocInvoice()->totals;
    $taxed = $plain->withTaxDetailOf(new DocumentTotals($plain->total, taxComponents: [TaxComponent::unknown('V23')]));
    $report = static fn (bool $tax, bool $periods, array $more = []) => afinaDocInvoice(...$more + ['totals' => $tax ? $taxed : $plain,
        'servicePeriods' => $periods ? [afinaAnnual()] : null]);

    $registry->record($report($taxFirst, $periodsFirst));

    foreach ([[!$taxFirst, !$periodsFirst], [$taxFirst, !$periodsFirst], [!$taxFirst, $periodsFirst]] as [$tax, $periods]) {
        $again = $registry->record($report($tax, $periods));
        expect($again->changed)->toBeFalse()
            ->and($again->document->servicePeriods)->toEqual($periodsFirst ? [afinaAnnual()] : null)
            ->and($again->document->totals->hasTaxDetail())->toBe($taxFirst);
    }

    expect(fn () => $registry->record($report(!$taxFirst, !$periodsFirst, ['number' => 'FA-9'])))->toThrow(DocumentConflictException::class);
})->with([[false, false], [false, true], [true, false], [true, true]]);

it('records documents and finds no periods before its migration has run', function () {
    afinaDocumentsBoot();
    DB::getSchemaBuilder()->drop('afina_service_periods');
    DB::getSchemaBuilder()->table('afina_documents', static fn ($table) => $table->dropColumn('service_periods'));
    $draft = ['lifecycle' => DocumentStatus::DRAFT];
    afinaDocRegistry()->record(afinaDocInvoice(...$draft));
    $queries = new ServicePeriodQueries();

    expect(afinaDocRegistry()->record(afinaDocInvoice(...$draft, number: 'FA-2'))->document->servicePeriods)->toBeNull()
        ->and($queries->find('live', 'subscriptions:period-1'))->toBeNull()
        ->and(iterator_to_array($queries->between('live')))->toBe([]);

    (require afinaPath('database/migrations/2026_12_31_000018_create_afina_service_periods.php'))->up();
    expect(DB::getSchemaBuilder()->hasColumn('afina_documents', 'service_periods'))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasTable(ServicePeriodQueries::TABLE))->toBeTrue();
});

it('records a period once however often a webhook repeats, with and without a shop order', function (Subject $order) {
    afinaBoot();
    $registry = new ServicePeriodRegistry();
    $queries = new ServicePeriodQueries();

    Carbon::setTestNow('2026-10-01 08:00:00');
    [$first] = $registry->record('live', [afinaAnnual()], $order);
    Carbon::setTestNow('2026-10-02 08:00:00');
    [$again] = $registry->record('live', [afinaAnnual()], $order);
    [$bare] = $registry->record('live', [afinaAnnual()]);

    expect($again)->toEqual($first)->and($bare)->toEqual($first)
        ->and($first->period)->toEqual(afinaAnnual())
        ->and([$first->recordedAt, $first->completedAt])->toBe(['2026-10-01T08:00:00.000Z', null])
        ->and(DB::table(ServicePeriodQueries::TABLE)->count())->toBe(1)
        ->and($queries->forOrder('live', $order))->toEqual([$first])
        ->and($queries->forOrder('test', $order))->toBe([])
        ->and($queries->forSubscription('live', 'subscriptions', 'sub-1'))->toEqual([$first])
        ->and($queries->find('live', 'subscriptions:period-1'))->toEqual($first)
        // Nothing but the period itself: no event, no posting and no money.
        ->and(DB::table('afina_events')->count())->toBe(0);
})->with([
    'sCommerce order' => [fn () => afinaPeriodOrder()],
    'the record of the period without a shop' => [fn () => afinaPeriodOrder('0197-ab', 'subscriptions', 'subscription_period')],
]);

it('fills in what was unknown and refuses what contradicts the record', function () {
    afinaBoot();
    $registry = new ServicePeriodRegistry();
    $queries = new ServicePeriodQueries();
    $registry->record('live', [new ServicePeriod('subscriptions', 'period-1', start: '2026-09-30T22:00:00.000Z', proration: new Proration(Proration::DAY, whole: 365))]);
    [$filled] = $registry->record('live', [afinaAnnual(proration: new Proration(Proration::DAY, 365))], afinaPeriodOrder());

    expect($filled->period)->toEqual(afinaAnnual(proration: new Proration(Proration::DAY, 365, 365)))
        ->and($filled->completedAt)->not->toBeNull()
        ->and($filled->order->entityId)->toBe('77')
        ->and(DB::table(ServicePeriodQueries::TABLE)->value('ends_on'))->toStartWith('2027-09-30');

    // A report that leaves facts out takes none away.
    expect($registry->record('live', [ServicePeriod::unknown('subscriptions', 'period-1')])[0])->toEqual($filled);

    $refused = static function (ServicePeriod $period, array $fields, ?Subject $order = null) use ($registry, $queries, $filled) {
        expect(fn () => $registry->record('live', [afinaAnnual(id: 'new'), $period], $order))
            ->toThrow(fn (ServicePeriodException $e) => expect([$e->key, $e->fields])->toBe(['subscriptions:period-1', $fields]))
            ->and($queries->find('live', 'subscriptions:period-1'))->toEqual($filled)
            ->and($queries->find('live', 'subscriptions:new'))->toBeNull();
    };
    $refused(afinaAnnual(end: '2027-01-31T23:00:00.000Z', proration: null), ['end']);
    $refused(afinaAnnual(amount: new Money(8000, 'EUR'), proration: new Proration(Proration::DAY, 1)), ['amount', 'proration']);
    $refused(afinaAnnual(proration: null), ['order'], afinaPeriodOrder('78'));
});

it('keeps the periods of environments and connections apart and takes an id as it is written', function () {
    afinaBoot();
    $registry = new ServicePeriodRegistry();
    $queries = new ServicePeriodQueries();
    $registry->record('live', [afinaAnnual()]);
    $registry->record('test', [afinaAnnual(reason: 'renewal')]);
    $registry->record('live', [afinaAnnual(reason: 'other'), afinaAnnual(id: 'PERIOD-1')], connectionId: 'c-2');

    expect($queries->find('live', 'subscriptions:period-1')->period->reason)->toBe('first')
        ->and($queries->find('test', 'subscriptions:period-1')->period->reason)->toBe('renewal')
        ->and($queries->find('live', 'subscriptions:period-1', 'c-2')->period->reason)->toBe('other')
        ->and($queries->find('live', 'subscriptions:PERIOD-1'))->toBeNull()
        ->and($queries->find('live', 'nothing'))->toBeNull()
        ->and($queries->forSubscription('live', 'subscriptions', 'sub-1', 'c-2'))->toHaveCount(2)
        ->and(fn () => $registry->record('demo', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $registry->record('live', [afinaAnnual(), afinaAnnual()]))->toThrow(InvalidArgumentException::class);
});

it('keeps an upgrade, a cancellation and a credit against the original period, in any order of arrival', function () {
    afinaBoot();
    $registry = new ServicePeriodRegistry();
    $queries = new ServicePeriodQueries();
    $ended = afinaChange(ServicePeriod::ENDED, 'ended', -7956, reason: 'upgrade', proration: new Proration(Proration::DAY, 242, 365, new Money(12000, 'EUR'), 'il_9'));
    $registry->record('live', [$ended, afinaChange(ServicePeriod::SERVICE, 'period-2', 19890, reason: 'upgrade')], afinaPeriodOrder('78'));

    $early = $queries->history('live', 'subscriptions:period-1');
    expect($early->original)->toBeNull()->and($early->changes)->toHaveCount(2)->and($early->remaining())->toBeNull();

    $registry->record('live', [afinaAnnual()], afinaPeriodOrder());
    $history = $queries->history('live', 'subscriptions:period-1');

    expect($history->original->period)->toEqual(afinaAnnual()) // as sold, not shortened
        ->and($history->original->order->entityId)->toBe('77')
        ->and($history->changes[0]->period)->toEqual($ended)
        ->and($history->remaining())->toEqual(new Money(4044, 'EUR'));

    // A partial refund of which nobody knows the interval.
    $registry->record('live', [afinaChange(ServicePeriod::CREDIT, 'refund-1', -1000, start: null, end: null, endIncluded: null, reason: 'refund')]);
    expect($queries->history('live', 'subscriptions:period-1')->remaining())->toEqual(new Money(3044, 'EUR'));

    $registry->record('live', [afinaChange(ServicePeriod::CREDIT, 'refund-2', null, reason: 'refund')]);
    expect($queries->history('live', 'subscriptions:period-1')->remaining())->toBeNull();
});

it('does not sum amounts with and without tax', function () {
    afinaBoot();
    $registry = new ServicePeriodRegistry();
    $registry->record('live', [afinaAnnual(), afinaChange(ServicePeriod::CREDIT, 'c', -1000, amountIncludesTax: false)]);

    expect((new ServicePeriodQueries())->history('live', 'subscriptions:period-1')->remaining())->toBeNull();
});

it('exports an annual plan across the year end with its upgrade, cancellation and credit, and spreads nothing', function () {
    (new aFinaServiceProvider(afinaDocumentsBoot()))->register();
    $registry = new ServicePeriodRegistry();
    afinaDocRegistry()->record(afinaDocInvoice(environment: 'live', links: [DocumentLink::order('scommerce', '77')]));
    afinaDocRegistry()->record(afinaDocInvoice(environment: 'live', kind: LegalDocument::CREDIT_NOTE, externalId: 'ef-2', number: null, lifecycle: DocumentStatus::DRAFT,
        links: [DocumentLink::order('scommerce', '77')]));

    foreach ([1, 2] as $webhook) {
        $registry->record('live', [afinaAnnual()], afinaPeriodOrder());
        $registry->record('live', [afinaChange(ServicePeriod::ENDED, 'ended-1', -7956, reason: 'upgrade', proration: new Proration(Proration::DAY, 242, 365, new Money(12000, 'EUR'), 'il_9')),
            afinaChange(ServicePeriod::SERVICE, 'period-2', 19890, reason: 'upgrade')], afinaPeriodOrder('78'));
        $registry->record('live', [afinaChange(ServicePeriod::ENDED, 'ended-2', 0, original: 'subscriptions:period-2', start: '2027-05-31T22:00:00.000Z', reason: 'cancellation')]);
        $registry->record('live', [afinaChange(ServicePeriod::CREDIT, '=refund', -1000, original: null, start: null, end: null, endIncluded: null, timeZone: null)]);
        $registry->record('live', [afinaAnnual(id: 'old', start: '2024-02-29', end: '2025-02-28')]);
        $registry->record('test', [afinaAnnual(id: 'demo')]);
    }

    $export = \Illuminate\Container\Container::getInstance()->make(ServicePeriodExport::class);
    $rows = array_column(iterator_to_array($export->rows('live', '2026-01-01', '2026-12-31'), false), null, 'period');

    // The year 2026: the plan with what changed it later, and what nobody can date. Not the year 2024, not the test order.
    expect(array_keys($rows))->toBe(['subscriptions:period-1', 'subscriptions:ended-1', 'subscriptions:period-2', 'subscriptions:=refund'])
        ->and(array_intersect_key($rows['subscriptions:period-1'], array_flip(['order', 'first_day', 'last_day', 'amount', 'currency', 'amount_includes_tax', 'proration', 'documents'])))
        ->toBe(['order' => 'scommerce:order:77', 'first_day' => '2026-10-01', 'last_day' => '2027-09-30', 'amount' => '120.00', 'currency' => 'EUR',
            'amount_includes_tax' => 'yes', 'proration' => 'none', 'documents' => 'invoice:FA-2027-0001 credit_note:unknown'])
        ->and(array_intersect_key($rows['subscriptions:ended-1'], array_flip(['kind', 'reason', 'original', 'amount', 'proration', 'part', 'whole', 'full_price', 'proof'])))
        ->toBe(['kind' => 'ended', 'reason' => 'upgrade', 'original' => 'subscriptions:period-1', 'amount' => '-79.56', 'proration' => 'day', 'part' => '242',
            'whole' => '365', 'full_price' => '120.00', 'proof' => 'il_9'])
        ->and(array_intersect_key($rows['subscriptions:=refund'], array_flip(['original', 'start', 'end', 'end_included', 'time_zone', 'first_day', 'last_day', 'proration'])))
        ->toBe(['original' => 'unknown', 'start' => 'unknown', 'end' => 'unknown', 'end_included' => 'unknown', 'time_zone' => 'unknown', 'first_day' => 'unknown',
            'last_day' => 'unknown', 'proration' => 'unknown'])
        ->and(iterator_to_array($export->rows('live'), false))->toHaveCount(6)
        ->and(array_column(iterator_to_array($export->rows('live', '2027-06-01'), false), 'period'))->toContain('subscriptions:ended-2')
        // No entry that nobody reported, and none in a ledger.
        ->and(DB::table('afina_postings')->count())->toBe(0);
});

it('writes the export to a new file only', function () {
    (new aFinaServiceProvider(afinaDocumentsBoot()))->register();
    (new ServicePeriodRegistry())->record('live', [afinaAnnual(line: '=1+1'), afinaChange(ServicePeriod::CREDIT, 'z', -1000, subscriptionId: '@x')]);
    $file = AFINA_TEST_ROOT . '/periods-' . bin2hex(random_bytes(4)) . '.csv';
    $run = static fn (array $options) => afinaRunCommand(new ServicePeriodsExportCommand(), $options,
        \Illuminate\Container\Container::getInstance()->make(ServicePeriodExport::class));

    expect($run(['file' => $file, '--from' => '2026-13-01'])[1])->toContain('calendar dates')
        ->and(is_file($file))->toBeFalse()
        ->and($run(['file' => $file, '--environment' => 'demo'])[0])->toBe(1)
        ->and($run(['file' => $file])[1])->toContain('2 entries written');

    $lines = array_map(static fn (string $line) => str_getcsv($line, ',', '"', ''), file($file, FILE_IGNORE_NEW_LINES));
    $row = static fn (int $i) => array_combine($lines[0], $lines[$i]);
    expect($lines[0])->toBe(ServicePeriodExport::COLUMNS)
        ->and($row(1)['line'])->toBe("'=1+1")
        ->and([$row(2)['subscription'], $row(2)['amount']])->toBe(["'@x", '-10.00'])
        ->and($run(['file' => $file])[1])->toContain('exists already');
});

it('fails and leaves no file when a line cannot be written in full', function (int $room) {
    (new aFinaServiceProvider(afinaDocumentsBoot()))->register();
    (new ServicePeriodRegistry())->record('live', [afinaAnnual()]);
    $export = \Illuminate\Container\Container::getInstance()->make(ServicePeriodExport::class);
    AfinaFullDisk::$room = $room;
    in_array('afina-full', stream_get_wrappers(), true) || stream_wrapper_register('afina-full', AfinaFullDisk::class);
    $run = static fn () => afinaRunCommand(new ServicePeriodsExportCommand(), ['file' => 'afina-full://disk/periods.csv'], $export);

    expect($run)->toThrow(RuntimeException::class, 'could not be written in full')
        ->and(AfinaFullDisk::$there)->toBeFalse();
})->with(['nothing' => [0], 'a part of the header' => [20], 'the header and a part of the entry' => [400]]);

it('names every period a connector cannot pass on, with the manual route', function () {
    $support = new ServicePeriodSupport('aDemo::global.remedy_period');
    $codes = static fn (array $periods, ?ServicePeriodSupport $s = null) => array_map(static fn (ServicePeriodGap $g) => $g->fact ?? $g->code, ($s ?? $support)->gaps($periods));
    $ended = afinaChange(ServicePeriod::ENDED, 'ended', null);

    expect($support->gaps([afinaAnnual()]))->toBe([])
        ->and($codes([]))->toBe([])
        ->and($codes([afinaAnnual(end: 'open', endIncluded: null)]))->toBe([ServicePeriodGap::OPEN_END])
        ->and($codes([$ended, afinaAnnual()]))->toBe([ServicePeriodGap::KIND, ServicePeriodGap::SEVERAL])
        ->and($codes([ServicePeriod::unknown('subscriptions', 'x')]))->toBe(['kind', 'start', 'end', 'time_zone'])
        ->and($codes([$ended], new ServicePeriodSupport('By hand.', [ServicePeriod::ENDED], openEnd: true, requires: ['amount'])))->toBe(['amount'])
        ->and($codes([$ended], new ServicePeriodSupport('By hand.', [ServicePeriod::ENDED], requires: ['amount_includes_tax'])))->toBe(['amount_includes_tax'])
        ->and($support->gaps([afinaAnnual(end: null, endIncluded: null)])[0]->message())
        ->toBe('Service period subscriptions:period-1 (2026-09-30T22:00:00.000Z to end unknown) cannot be passed on: its end is unknown.')
        ->and($support->gaps([$ended])[0]->manualRoute)->toBe('aDemo::global.remedy_period')
        ->and(fn () => new ServicePeriodSupport(' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ServicePeriodSupport('x', [ServicePeriod::UNKNOWN]))->toThrow(InvalidArgumentException::class);
});

it('shows the periods of a document in the manager and marks what is unknown', function () {
    afinaDocumentsWire(afinaManagerBoot());
    afinaDocRegistry()->record(afinaDocInvoice(servicePeriods: [afinaAnnual(end: 'open', endIncluded: null, timeZone: null),
        afinaChange(ServicePeriod::CREDIT, 'c', null, original: null, reason: 'refund')]));
    $page = (string) afinaManagerGet(['tab' => 'documents', 'order' => '42'])->getContent();

    expect($page)->toContain('Service sold')->toContain('no agreed end')->toContain('time zone not known')->toContain('120.00 EUR')
        ->toContain('Money credited')->toContain('(refund)')->toContain('not known')->not->toContain('ui_service');

    $lang = require afinaPath('lang/en/global.php');

    foreach ([...array_map(static fn ($k) => "kind_{$k}", ServicePeriod::KINDS), ...array_map(static fn ($r) => "reason_{$r}", ServicePeriod::REASONS)] as $key) {
        expect($lang)->toHaveKey("ui_service_{$key}");
    }
});
