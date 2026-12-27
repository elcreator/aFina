<?php

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../finance.php';

use AfinaTests\Fake\FakeOrder;
use AfinaTests\Fake\FakeOrderPayment;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Commerce\OrderQuery;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentObservation;
use Elcreator\aFina\Documents\ObservedBy;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Events\RefundRequestEvents;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Obligations\DeadlineObligations;
use Elcreator\aFina\Obligations\ObligationScope;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Payments\RefundRequestRecord;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\SCommerce\SCommerceBootstrap;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

const AFINA_REQUEST_ZONE_MIGRATION = 'database/migrations/2027_01_21_000001_add_afina_finance_refund_request_seconds.php';

afterEach(fn () => afinaSiteZone(null));

dataset('websites', ['Europe/Bratislava', 'America/New_York', 'Pacific/Auckland']);

dataset('moves', [
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland'],
    'Bratislava to New York' => ['Europe/Bratislava', 'America/New_York'],
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava'],
]);

dataset('second pass', [
    ['Europe/Bratislava', '2026-10-25T01:15:00.000Z'],
    ['America/New_York', '2026-11-01T06:15:00.000Z'],
    ['Pacific/Auckland', '2027-04-03T14:15:00.000Z'],
]);

describe('a refund request', function () {
    beforeEach(function () {
        $app = afinaFinanceBoot();
        $app->singleton(PaymentRefunder::class);
        $app->singleton(RefundRequests::class);
        AfinaTestCore::$loginUserId = 7;
        AfinaTestCore::$permissions = ['afina_refund', 'afina_view'];
        $payment = afinaFinancePay('test', 12500);
        afinaFinanceDeliver(afinaFinanceBody('evt_cap_' . $payment, 'payment.captured', $payment));
        $this->requests = $app->make(RefundRequests::class);
        $this->create = fn (string $key = 'k1', int $amount = 1000): RefundRequestRecord => $this->requests->create($payment, $amount, 'withdrawal', 'customer', 'afina-subscriptions', $key);
        $this->row = static fn (): object => DB::table('afina_refund_requests')->orderBy('id')->first();
        $this->occurred = static fn (string $type): string => (new EventStore())->find((string) DB::table('afina_events')->where('event_type', $type)->value('event_id'))->event->occurred_at;
        $this->admin = static fn (): array => (new Operations($app, new Access(7)))->refundRequests([]);
        $this->at = static function (string $utc, string $zone): void {
            Carbon::setTestNow(Carbon::parse($utc));
            afinaSiteZone($zone);
        };
    });

    it('keeps its moments and the zone of the request when the website moves', function (string $from, string $to) {
        ($this->at)('2026-12-31T23:30:00.000Z', $from);
        $id = ($this->create)()->id;
        afinaSiteZone($to);
        afinaAdvance(3600);
        $this->requests->reject($id, '7', 'no');
        afinaSiteZone($from);
        $record = $this->requests->find($id);
        $shown = ($this->admin)()['refund_requests'][0];

        expect(($this->row)())->toMatchObject(['day_zone' => $from, 'day_zone_from' => 'recorded'])
            ->and((int) ($this->row)()->created_ts)->toBe(1798759800)
            ->and((int) ($this->row)()->decided_ts)->toBe(1798763400)
            ->and($record->createdAt)->toBe('2026-12-31T23:30:00.000Z')
            ->and($record->decidedAt)->toBe('2027-01-01T00:30:00.000Z')
            ->and([$shown['created_at'], $shown['decided_at']])->toBe([$record->createdAt, $record->decidedAt])
            ->and(($this->occurred)('RefundRequested'))->toBe('2026-12-31T23:30:00.000Z')
            ->and(($this->occurred)('RefundRequestDecided'))->toBe('2027-01-01T00:30:00.000Z');
    })->with('moves');

    it('tells both passes of the repeated hour apart', function (string $zone, string $second) {
        afinaSiteZone($zone);
        $id = ($this->create)()->id;
        $second = new DateTimeImmutable($second);
        $payment = DB::table('afina_payments')->first();
        // Written here: a mocked clock of PHP cannot be set to each pass.
        $told = static function (DateTimeImmutable $at) use ($id, $payment): array {
            DB::table('afina_refund_requests')->update(['decided_by' => '7'] + EventTime::columns('created_at', $at, EventTime::EARLIER) + EventTime::columns('decided_at', $at, EventTime::EARLIER));
            $row = DB::table('afina_refund_requests')->first();
            $record = \Illuminate\Container\Container::getInstance()->make(RefundRequests::class)->find($id);

            return [RefundRequestEvents::requested($row, $payment)->occurred_at, RefundRequestEvents::decided($row, $payment, 'rejected')->occurred_at, $record->createdAt, $record->decidedAt];
        };

        foreach ([$second->modify('-1 hour'), $second] as $at) {
            expect($told($at))->toBe(array_fill(0, 4, Timestamp::format($at)));
        }
    })->with('second pass');

    it('counts its age from the moment, not from the local time', function () {
        ($this->at)('2027-01-01T00:00:00Z', 'America/New_York');
        ($this->create)();
        afinaSiteZone('Pacific/Auckland');
        // Seven days less an hour: by the local time of New York it would look 18 hours older.
        afinaAdvance(7 * 86400 - 3600);
        $young = ($this->admin)();
        afinaAdvance(3602);
        $old = ($this->admin)();

        expect([$young['waiting']['old'], $young['refund_requests'][0]['old'], $young['refund_requests'][0]['age_seconds']])->toBe([0, false, 7 * 86400 - 3600])
            ->and([$old['waiting']['old'], $old['refund_requests'][0]['old']])->toBe([1, true]);
    });

    it('counts an old request as its age is shown, across a change of the clocks', function (string $site, ?int $seconds) {
        ($this->at)('2026-10-25T00:15:00Z', 'Europe/Bratislava');
        ($this->create)();
        // Without seconds: as the migration leaves a request of the repeated hour.
        DB::table('afina_refund_requests')->update(['created_at' => '2026-10-25 02:15:00', 'created_ts' => $seconds, 'day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'assumed']);
        // The clock of a website tells the time in its own zone.
        ($this->at)('2026-10-31T23:15:00Z', $site);
        Carbon::setTestNow(Carbon::now()->setTimezone($site));
        $young = ($this->admin)();
        ($this->at)('2026-11-01T00:15:02Z', $site);
        Carbon::setTestNow(Carbon::now()->setTimezone($site));
        $old = ($this->admin)();

        expect([$young['waiting']['old'], $young['refund_requests'][0]['old'], $young['refund_requests'][0]['age_seconds']])->toBe([0, false, 7 * 86400 - 3600])
            ->and([$old['waiting']['old'], $old['refund_requests'][0]['old']])->toBe([1, true]);
    })->with('websites')->with(['without seconds' => [null], 'with seconds' => [1792887300]]);

    it('works before the migration ran, and the migration fills its rows once', function () {
        $migration = require afinaPath(AFINA_REQUEST_ZONE_MIGRATION);
        $log = new class extends AbstractLogger {
            public array $seen = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->seen[] = $context['ids'] ?? [];
            }
        };
        $migration->down();

        try {
            ($this->at)('2026-12-31T23:30:00.000Z', 'Europe/Bratislava');
            $id = ($this->create)()->id;
            $this->requests->reject($id, '7', 'no');
            expect(($this->occurred)('RefundRequested'))->toBe('2026-12-31T23:30:00.000Z')
                ->and(($this->admin)()['refund_requests'][0]['created_at'])->toBe('2026-12-31T23:30:00.000Z');
            ($this->create)('k2');
            DB::table('afina_refund_requests')->where('request_key', 'k2')->update(['created_at' => '2026-10-25 02:15:00']);
        } finally {
            $this->app = \Illuminate\Container\Container::getInstance();
            $this->app->instance(LoggerInterface::class, $log);
            $migration->up();
        }

        $rows = static fn (): array => DB::table('afina_refund_requests')->orderBy('id')->get()->map(static fn (object $r) => [
            $r->created_ts === null ? null : (int) $r->created_ts, $r->decided_ts === null ? null : (int) $r->decided_ts, $r->day_zone, $r->day_zone_from])->all();
        $filled = $rows();
        $unclear = (int) DB::table('afina_refund_requests')->where('request_key', 'k2')->value('id');
        // Later, with another zone: nothing is read anew in it.
        afinaSiteZone('Pacific/Auckland');
        $migration->up();

        expect($filled)->toBe([[1798759800, 1798759800, 'Europe/Bratislava', 'assumed'], [null, null, 'Europe/Bratislava', 'assumed']])
            ->and($rows())->toBe($filled)
            ->and($log->seen)->toBe([[$unclear], [$unclear]])
            ->and($this->requests->find($id)->createdAt)->toBe('2026-12-31T23:30:00.000Z')
            ->and($this->requests->findByKey('afina-subscriptions', 'k2')->createdAt)->toBe('2026-10-25T00:15:00.000Z');
    });
});

it('empties a told time with its older column', function () {
    expect(EventTime::told((object) ['decided_at' => null, 'decided_ts' => 1798759800], 'decided_at'))->toBeNull();
});

describe('the record of a document', function () {
    beforeEach(function () {
        afinaDocumentsBoot();
        Carbon::setTestNow(Carbon::parse('2026-12-31T23:30:00.000Z'));
    });

    it('tells when aFina wrote it, whatever the zone of the website', function (string $zone) {
        afinaSiteZone($zone);
        $pdf = afinaDocFiles()->put(AFINA_DOC_PDF, DocumentFile::VISUAL, 'application/pdf');
        $id = afinaDocRegistry()->record(afinaDocInvoice(files: [$pdf], deadlines: [new DocumentDeadline(DocumentDeadline::ISSUE_BY, '2027-01-30', 'Europe/Bratislava')]))->document->id;
        afinaAdvance(60);
        afinaDocRegistry()->observe($id, DocumentObservation::voided(new ObservedBy('test.poll', '2026-12-31T23:31:00.000Z')));
        afinaDocRegistry()->waive($id, DocumentDeadline::ISSUE_BY, 'exempt', 'manager:7');
        afinaAdvance(60);
        (new SubjectData())->erase(new SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
        $document = afinaDocQueries()->find($id);
        $duty = (new DeadlineObligations())->page(new ObligationScope(), 1)->items[0];

        expect($document->createdAt)->toBe('2026-12-31T23:30:00.000Z')
            ->and($document->updatedAt)->toBe('2026-12-31T23:32:00.000Z')
            ->and($document->restrictedAt)->toBe('2026-12-31T23:32:00.000Z')
            ->and($document->filesOf(DocumentFile::VISUAL)[0]->erasedAt)->toBe('2026-12-31T23:32:00.000Z')
            ->and(afinaDocQueries()->deadlines($id)[0]->waivedAt)->toBe('2026-12-31T23:31:00.000Z')
            ->and($duty->details['waived_at'])->toBe('2026-12-31T23:31:00.000Z')
            ->and(afinaDocQueries()->observations($id)[0]->recordedAt)->toBe('2026-12-31T23:31:00.000Z')
            ->and(afinaDocQueries()->observations($id)[0]->seenAt)->toBe('2026-12-31T23:31:00.000Z');
    })->with('websites');
});

describe('an order of the shop', function () {
    beforeEach(function () {
        $this->app = afinaBoot();
        Schema::create('s_orders', static function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->unsignedBigInteger('user_id')->default(0);

            foreach (['user_info', 'delivery_info', 'payment_info', 'products', 'totals'] as $json) {
                $t->text($json)->nullable();
            }

            $t->decimal('cost', 12, 5)->default(0);
            $t->char('currency', 3)->default('EUR');
            $t->integer('payment_status')->default(0);
            $t->integer('status')->default(1);
            $t->json('meta')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->softDeletes();
        });
        FakeOrder::flushEventListeners();
        FakeOrderPayment::flushEventListeners();
        $this->app->instance('events', new Dispatcher($this->app));
        $this->app->instance(EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'local'));
        SCommerceBootstrap::register($this->app, FakeOrder::class, FakeOrderPayment::class);
        $this->adapter = $this->app->make(SCommerceAdapter::class);
        $this->ingest = $this->app->make(OrderIngest::class);
        $this->order = static function (int $id, string $local): void {
            DB::table('s_orders')->insert(['id' => $id, 'user_info' => '{"email":"ann@example.com"}', 'cost' => '30.00000', 'created_at' => $local, 'updated_at' => $local]);
        };
        $this->ids = fn (OrderQuery $query): array => array_map(static fn (OrderSnapshot $s) => $s->localId, $this->adapter->list($query)->items);
    });

    it('keeps the creation time it was first recorded with when the website moves', function (string $from, string $to) {
        Carbon::setTestNow(Carbon::parse('2027-01-02T12:00:00Z'));
        afinaSiteZone($from);
        ($this->order)(15, '2027-01-01 00:30:00');
        $this->ingest->ingest($this->adapter->row('15'));
        $first = Timestamp::format(new DateTimeImmutable('2027-01-01 00:30:00', new DateTimeZone($from)));
        afinaSiteZone($to);

        expect($this->ingest->ingest($this->adapter->row('15')))->toBeNull()
            ->and($this->adapter->get('15')->createdAt)->toBe($first)
            ->and($this->adapter->get('15')->revision)->toBe(1)
            ->and($this->adapter->list(new OrderQuery())->items[0]->createdAt)->toBe($first)
            ->and($this->adapter->list(new OrderQuery())->items[0]->revision)->toBe(1);

        DB::table('s_orders')->update(['status' => 3]);
        $event = $this->ingest->ingest($this->adapter->row('15'))->record->event;

        expect($event->event_type)->toBe('OrderUpdated')
            ->and($event->payload['created_at'])->toBe($first)
            ->and(DB::table('afina_events')->count())->toBe(2);
    })->with('moves');

    it('takes a creation time edited in the shop as a change of the order, also after the website moved', function (?string $moved, string $edited) {
        afinaSiteZone('Europe/Bratislava');
        ($this->order)(15, '2027-01-10 12:00:00');
        $this->ingest->ingest($this->adapter->row('15'));
        afinaSiteZone($moved ?? 'Europe/Bratislava');
        DB::table('s_orders')->update(['created_at' => $edited]);
        $told = Timestamp::format(new DateTimeImmutable($edited, new DateTimeZone($moved ?? 'Europe/Bratislava')));

        expect($this->adapter->get('15')->createdAt)->toBe($told)
            ->and($this->ingest->ingest($this->adapter->row('15'))->record->event->payload['created_at'])->toBe($told)
            ->and($this->ingest->ingest($this->adapter->row('15')))->toBeNull()
            ->and($this->adapter->get('15'))->toMatchObject(['createdAt' => $told, 'revision' => 2]);
    })->with([[null, '2027-01-10 13:00:00'], [null, '2027-01-09 12:00:00'], ['America/New_York', '2027-01-10 07:00:00'], ['America/New_York', '2027-01-20 12:00:00']]);

    it('keeps the creation time when the website moves across the whole globe', function () {
        afinaSiteZone('Etc/GMT+12');
        ($this->order)(15, '2027-01-10 12:00:00');
        $this->ingest->ingest($this->adapter->row('15'));
        afinaSiteZone('Pacific/Kiritimati');
        $kept = new DateTimeImmutable('2027-01-11T00:00:00Z');

        expect($this->adapter->get('15')->createdAt)->toBe('2027-01-11T00:00:00.000Z')
            ->and(($this->ids)(new OrderQuery(createdFrom: $kept, createdBefore: $kept->modify('+1 second'))))->toBe(['15'])
            ->and(($this->ids)(new OrderQuery(createdBefore: $kept)))->toBe([]);
    });

    it('remembers the time of the shop once its migration ran', function () {
        $migration = require afinaPath('database/migrations/2027_01_21_000002_add_afina_source_state_local_created_at.php');
        $migration->down();
        afinaSiteZone('Europe/Bratislava');
        ($this->order)(15, '2027-01-10 12:00:00');
        $this->ingest->ingest($this->adapter->row('15'));
        $before = $this->adapter->get('15')->revision;
        $migration->up();
        $migration->up();
        $unchanged = $this->ingest->ingest($this->adapter->row('15'));

        expect([$before, $unchanged])->toBe([1, null])
            ->and(DB::table('afina_source_state')->value('local_created_at'))->toBe('2027-01-10 12:00:00');
    });

    it('reads the creation time of an order it never recorded, or whose snapshot was erased', function () {
        afinaSiteZone('Europe/Bratislava');
        ($this->order)(15, '2027-01-01 00:30:00');
        ($this->order)(16, '2027-01-01 00:30:00');
        $this->ingest->ingest($this->adapter->row('15'));
        DB::table('afina_source_state')->update(['last_snapshot' => null]);

        expect($this->adapter->get('15'))->toMatchObject(['createdAt' => '2026-12-31T23:30:00.000Z', 'revision' => 1])
            ->and($this->adapter->get('16'))->toMatchObject(['createdAt' => '2026-12-31T23:30:00.000Z', 'revision' => 0])
            ->and($this->ingest->ingest($this->adapter->row('15')))->toBeNull();
    });

    it('is in one of two adjoining periods at least when they meet in the repeated hour', function (string $zone, string $second) {
        afinaSiteZone($zone);
        $second = new DateTimeImmutable($second);
        $hour = $second->setTimezone(new DateTimeZone($zone))->format('Y-m-d H');
        $before = (new DateTimeImmutable($hour . ':59:00'))->modify('-1 hour')->format('Y-m-d H:i:s');
        $after = (new DateTimeImmutable($hour . ':00:00', new DateTimeZone('UTC')))->modify('+1 hour')->format('Y-m-d H:i:s');

        foreach ([$before, "{$hour}:05:00", "{$hour}:55:00", $after] as $i => $local) {
            ($this->order)($i + 1, $local);
        }

        // The same local time in the first and in the second pass.
        $first = $second->modify('-1 hour');

        expect(($this->ids)(new OrderQuery(createdFrom: $first)))->toBe(['2', '3', '4'])
            ->and(($this->ids)(new OrderQuery(createdBefore: $first)))->toBe(['1', '2'])
            ->and(($this->ids)(new OrderQuery(createdFrom: $second)))->toBe(['3', '4'])
            ->and(($this->ids)(new OrderQuery(createdBefore: $second)))->toBe(['1', '2', '3']);
    })->with('second pass');

    it('is found by the creation time it keeps when the website moved, on complete pages', function (string $from, string $to) {
        Carbon::setTestNow(Carbon::parse('2027-01-20T12:00:00Z'));
        [$start, $end] = [new DateTimeImmutable('2027-01-10T12:00:00Z'), new DateTimeImmutable('2027-01-11T12:00:00Z')];
        $local = static fn (DateTimeImmutable $at, string $zone): string => $at->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s');
        afinaSiteZone($from);
        // Outside and inside by turns, so that a page has to read on.
        $created = [1 => $start->modify('-1 second'), 2 => $start, 3 => $end, 4 => $start->modify('+30 minutes'), 5 => $start->modify('-30 minutes'),
            6 => $end->modify('+30 minutes'), 7 => $end->modify('-1 second'), 8 => $end->modify('+13 hours')];

        foreach ($created as $id => $at) {
            ($this->order)($id, $local($at, $from));
            $this->ingest->ingest($this->adapter->row((string) $id));
        }

        afinaSiteZone($to);
        // Never recorded: read in the zone of now.
        ($this->order)(9, $local($start, $to));
        ($this->order)(10, $local($end, $to));

        foreach (['list', 'openOrders'] as $method) {
            foreach ([1, 2, 3, 50] as $limit) {
                [$pages, $cursor] = [[], null];

                do {
                    $page = $this->adapter->{$method}(new OrderQuery(createdFrom: $start, createdBefore: $end, cursor: $cursor, limit: $limit));
                    $pages[] = array_map(static fn (OrderSnapshot $s) => $s->localId, $page->items);

                    foreach ($page->items as $order) {
                        expect(Timestamp::parse($order->createdAt) >= $start && Timestamp::parse($order->createdAt) < $end)->toBeTrue();
                    }
                } while (($cursor = $page->nextCursor) !== null);

                expect($pages)->toBe(array_chunk(['2', '4', '7', '9'], $limit));
            }
        }

        expect(($this->ids)(new OrderQuery(createdBefore: $start)))->toBe(['1', '5'])
            ->and(($this->ids)(new OrderQuery(createdFrom: $end)))->toBe(['3', '6', '8', '10']);
    })->with('moves');

    it('is found by the local time of the shop when that was edited by days', function () {
        afinaSiteZone('Europe/Bratislava');
        ($this->order)(1, '2027-01-01 10:00:00');
        $this->ingest->ingest($this->adapter->row('1'));
        DB::table('s_orders')->update(['created_at' => '2027-01-05 10:00:00']);
        $between = new DateTimeImmutable('2027-01-03T00:00:00Z');

        expect(($this->ids)(new OrderQuery(createdFrom: $between)))->toBe(['1'])
            ->and(($this->ids)(new OrderQuery(createdBefore: $between)))->toBe([]);
    });

    it('is found by the edited time also when that is one day away', function (string $zone, string $edited, ?string $moved) {
        afinaSiteZone($zone);
        ($this->order)(1, '2027-01-10 12:00:00');
        $this->ingest->ingest($this->adapter->row('1'));
        DB::table('s_orders')->update(['created_at' => $edited]);
        afinaSiteZone($moved ?? $zone);
        $day = new DateTimeImmutable(substr($edited, 0, 10) . ' 00:00:00', new DateTimeZone($moved ?? $zone));

        expect(($this->ids)(new OrderQuery(createdFrom: $day, createdBefore: $day->modify('+1 day'))))->toBe(['1']);
    })->with([
        'back, east of UTC' => ['Europe/Bratislava', '2027-01-09 12:00:00', null],
        'on, west of UTC' => ['America/New_York', '2027-01-11 12:00:00', null],
        'back, far east' => ['Pacific/Auckland', '2027-01-09 12:00:00', null],
        'on, far west' => ['Pacific/Honolulu', '2027-01-11 12:00:00', null],
        'back, and the website moved' => ['Europe/Bratislava', '2027-01-09 12:00:00', 'America/New_York'],
    ]);

    it('keeps an exact period outside the repeated hour', function () {
        afinaSiteZone('Europe/Bratislava');
        ($this->order)(1, '2026-12-31 23:59:59');
        ($this->order)(2, '2027-01-01 00:00:00');
        $year = new DateTimeImmutable('2026-12-31T23:00:00Z');

        expect(($this->ids)(new OrderQuery(createdFrom: $year)))->toBe(['2'])
            ->and(($this->ids)(new OrderQuery(createdBefore: $year)))->toBe(['1']);
    });
});
