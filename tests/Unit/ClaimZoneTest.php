<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';
require_once __DIR__ . '/../finance.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionBusyException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Finance\Webhooks\ReceiptProcessor;
use Elcreator\aFina\Finance\Webhooks\ReceiptQuarantine;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

const AFINA_CLAIM_ZONE_MIGRATION = 'database/migrations/2027_01_20_000001_add_afina_claim_and_poll_lease_seconds.php';
const AFINA_RECEIPT_ZONE_MIGRATION = 'database/migrations/2027_01_20_000002_add_afina_finance_receipt_lease_seconds.php';

afterEach(fn () => afinaSiteZone(null));

dataset('moves east', [
    'Bratislava to Auckland' => ['Europe/Bratislava', 'Pacific/Auckland'],
    'New York to Bratislava' => ['America/New_York', 'Europe/Bratislava'],
]);

dataset('second pass of the repeated hour', [
    ['Europe/Bratislava', '2026-10-25T01:50:00Z'],
    ['America/New_York', '2026-11-01T06:50:00Z'],
    ['Pacific/Auckland', '2027-04-03T14:50:00Z'],
]);

describe('the claim of a document service', function () {
    beforeEach(function () {
        afinaDocumentsBoot();
        Carbon::setTestNow('2026-12-31T23:30:00Z');
        [$this->issuers] = afinaIssuers('fakturoid', 'zoho');
        AfinaIssuerRules::test(['provider' => 'fakturoid']);
        $this->assign = fn () => $this->issuers->assign(afinaIssuerIdentity(), 'zoho', 'manager:5', 'why')->provider;
        $this->row = static fn (): object => DB::table('afina_document_issuers')->first();
    });

    it('keeps the order busy when the website moves east, for the first claim and a repeated one', function (string $from, string $to, bool $again) {
        afinaSiteZone($from);
        $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');

        if ($again) {
            afinaAdvance(3600);
            $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');
        }

        $claimed = Carbon::now()->getTimestamp();
        $row = ($this->row)();
        afinaSiteZone($to);
        afinaAdvance(30);

        expect((int) $row->claimed_ts)->toBe($claimed)
            ->and(Carbon::parse($row->claimed_at, $from)->getTimestamp())->toBe($claimed)
            ->and($this->assign)->toThrow(IssuerException::class, 'may be issuing for this order right now');
    })->with('moves east')->with(['first' => [false], 'repeated' => [true]]);

    it('ends after its time and is emptied by a decision', function () {
        afinaSiteZone('Europe/Bratislava');
        $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');

        // The end is told in the website's time.
        expect($this->assign)->toThrow(IssuerException::class, 'try again after 2027-01-01 00:45:00');
        afinaAdvance(DocumentIssuers::MIN_CLAIM_SECONDS);

        expect(($this->assign)())->toBe('zoho')
            ->and(($this->row)())->toMatchObject(['claimed_at' => null, 'claimed_ts' => null]);
    });

    it('lasts its whole time in the repeated hour', function (string $zone, string $utc) {
        afinaSiteZone($zone);
        $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');
        $at = new DateTimeImmutable($utc);
        DB::table('afina_document_issuers')->update(EventTime::columns('claimed_at', $at, EventTime::LATER));
        Carbon::setTestNow(Carbon::instance($at->modify('+10 minutes'))->setTimezone($zone));

        expect($this->assign)->toThrow(IssuerException::class, 'right now');
        // Without the seconds the later of the two moments counts.
        DB::table('afina_document_issuers')->update(['claimed_ts' => null]);
        expect($this->assign)->toThrow(IssuerException::class, 'right now');
        afinaAdvance(301);
        expect(($this->assign)())->toBe('zoho');
    })->with('second pass of the repeated hour');

    it('takes the later time when only one of the columns was written', function (array $change) {
        afinaSiteZone('Europe/Bratislava');
        $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');
        afinaAdvance(3600);
        DB::table('afina_document_issuers')->update(array_map(static fn (string $v) => $v === 'now' ? Carbon::now() : ($v === 'ts' ? Carbon::now()->getTimestamp() : null), $change));

        expect($this->assign)->toThrow(IssuerException::class, 'right now');
    })->with([
        'an older worker claimed again' => [['claimed_at' => 'now']],
        'only the older column' => [['claimed_at' => 'now', 'claimed_ts' => 'none']],
        'only the seconds' => [['claimed_at' => 'none', 'claimed_ts' => 'ts']],
    ]);

    it('lets nobody issue before the migration ran', function () {
        $migration = require afinaPath(AFINA_CLAIM_ZONE_MIGRATION);
        $migration->down();

        try {
            expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['status' => 'unresolved', 'code' => 'ISSUER_NOT_READY'])
                ->and($this->assign)->toThrow(IssuerException::class, 'Run the aFina migrations first.')
                ->and(DB::table('afina_document_issuers')->count())->toBe(0);
        } finally {
            $migration->up();
        }

        // The same worker goes on afterwards.
        expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid')->owner)->toBe('fakturoid');
    });
});

describe('the lease of a webhook receipt', function () {
    beforeEach(function () {
        $this->processor = afinaFinanceBoot()->make(ReceiptProcessor::class);
        Carbon::setTestNow('2026-12-31T23:30:00Z');
        $this->receipt = static fn (array $columns): int => (int) DB::table(ReceiptProcessor::TABLE)->insertGetId($columns + [
            'connection_id' => afinaFinanceConnectionFor('test')->id(), 'provider' => 'mock', 'account_key' => 'acct_demo', 'environment' => 'test',
            'provider_event_id' => 'evt_zone', 'event_type' => 'payment.captured', 'body_hash' => 'sha256:' . str_repeat('0', 64), 'payload' => 'not-encrypted',
            'status' => ReceiptProcessor::PROCESSING, 'lease_token' => 'held', 'attempts' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $this->row = static fn (): object => DB::table(ReceiptProcessor::TABLE)->first();
    });

    it('stays with its worker when the website moves east, and is taken over once it ended', function (string $from, string $to) {
        afinaSiteZone($from);
        $id = ($this->receipt)(EventTime::columns('lease_until', Carbon::now()->addSeconds(120), EventTime::LATER));
        afinaSiteZone($to);
        afinaAdvance(30);

        expect($this->processor->processDue())->toBe(0)
            ->and($this->processor->process($id))->toBeNull()
            ->and(($this->row)())->toMatchObject(['status' => 'processing', 'lease_token' => 'held']);

        afinaAdvance(91);

        // The unreadable payload is retried, and the lease emptied.
        expect($this->processor->processDue())->toBe(1)
            ->and(($this->row)())->toMatchObject(['status' => 'retry', 'lease_token' => null, 'lease_until' => null, 'lease_until_ts' => null]);
    })->with('moves east');

    it('stays with an older worker that wrote only the older column', function (?int $seconds) {
        afinaSiteZone('Europe/Bratislava');
        $id = ($this->receipt)(['lease_until' => Carbon::now()->addSeconds(60), 'lease_until_ts' => $seconds]);

        expect($this->processor->processDue())->toBe(0)
            ->and($this->processor->process($id))->toBeNull()
            ->and(($this->row)()->lease_token)->toBe('held');
    })->with(['stale seconds' => [1798750000], 'no seconds' => [null]]);

    it('does not hold up later receipts when it still runs by one of the columns', function () {
        afinaSiteZone('Europe/Bratislava');
        $held = array_map(fn (int $n) => ($this->receipt)(['provider_event_id' => 'evt_held_' . $n, 'lease_until' => Carbon::now()->addSeconds(60),
            'lease_until_ts' => 1798750000]), [1, 2, 3]);
        $due = array_map(fn (int $n) => ($this->receipt)(['provider_event_id' => 'evt_due_' . $n, 'status' => ReceiptProcessor::RECEIVED,
            'lease_token' => null, 'attempts' => 0, 'next_at' => Carbon::now()]), [1, 2, 3]);
        $attempts = static fn (array $ids): array => DB::table(ReceiptProcessor::TABLE)->whereIn('id', $ids)->orderBy('id')->pluck('attempts')
            ->map(static fn ($n) => (int) $n)->all();

        expect($this->processor->processDue(2))->toBe(2)
            ->and($attempts($due))->toBe([1, 1, 0])
            ->and($this->processor->processDue(2))->toBe(1)
            ->and($attempts($due))->toBe([1, 1, 1])
            ->and($attempts($held))->toBe([1, 1, 1])
            ->and(DB::table(ReceiptProcessor::TABLE)->where('lease_token', 'held')->count())->toBe(3);
    });

    it('lasts its whole time across the repeated hour', function () {
        // Only here: in the other zones a mocked clock is an hour late in the first pass. EventTimeTest reads all three.
        [$zone, $utc] = ['America/New_York', '2026-11-01T05:58:00Z'];
        afinaSiteZone($zone);
        // The lease ends at an earlier local time than it began.
        $at = new DateTimeImmutable($utc);
        Carbon::setTestNow(Carbon::instance($at)->setTimezone($zone));
        ($this->receipt)(EventTime::columns('lease_until', $at->modify('+300 seconds'), EventTime::LATER));
        DB::table('afina_checkpoints')->insert(['id' => '00000000-0000-4000-8000-000000000001', 'connection_id' => 'c', 'consumer_id' => 'poll',
            'cursor_type' => 'updated_at', 'lease_token' => 'held'] + EventTime::columns('lease_until', $at->modify('+300 seconds'), EventTime::LATER));
        $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));

        expect($this->processor->processDue())->toBe(0)
            ->and($repo->hasLivePollLease('c'))->toBeTrue();
    });

    it('keeps a delivered webhook for later when the migration has not run', function () {
        $payment = afinaFinancePay();
        $migration = require afinaPath(AFINA_RECEIPT_ZONE_MIGRATION);
        $migration->down();

        try {
            expect(afinaFinanceDeliver(afinaFinanceBody('evt_early', 'payment.captured', $payment))->status)->toBe(200)
                ->and(($this->row)()->status)->toBe('received');
        } finally {
            $migration->up();
        }

        expect($this->processor->processDue())->toBe(1)
            ->and(($this->row)()->status)->toBe('done');
    });

    it('quarantines a retry with another body when the migration has not run, and an operator can close it', function (string $decision) {
        $payment = afinaFinancePay();
        $migration = require afinaPath(AFINA_RECEIPT_ZONE_MIGRATION);
        $migration->down();

        try {
            expect(afinaFinanceDeliver(afinaFinanceBody('evt_early', 'payment.captured', $payment))->status)->toBe(200)
                ->and(afinaFinanceDeliver(afinaFinanceBody('evt_early', 'payment.captured', $payment, ['amount_minor' => 1])))
                ->toMatchObject(['status' => 200, 'outcome' => 'quarantined'])
                ->and(($this->row)())->toMatchObject(['status' => 'quarantined', 'last_error_code' => 'body_hash_mismatch', 'lease_token' => null, 'lease_until' => null]);

            $quarantine = Container::getInstance()->make(ReceiptQuarantine::class);
            $decision === 'dismissed' ? $quarantine->dismiss((int) ($this->row)()->id, 'operator', 'Sent twice') : $quarantine->replay((int) ($this->row)()->id, 'operator');

            expect(($this->row)()->status)->toBe($decision);
        } finally {
            $migration->up();
        }
    })->with(['dismissed', 'retry']);

    it('writes both columns when it claims', function () {
        afinaSiteZone('Europe/Bratislava');
        $id = ($this->receipt)(['status' => ReceiptProcessor::RECEIVED, 'lease_token' => null, 'next_at' => Carbon::now()]);
        $claimed = null;
        DB::listen(function ($query) use (&$claimed) {
            if ($claimed === null && str_starts_with($query->sql, 'update') && in_array(ReceiptProcessor::PROCESSING, $query->bindings, true)) {
                $claimed = false;
                $claimed = DB::table(ReceiptProcessor::TABLE)->first();
            }
        });
        $this->processor->process($id);

        expect((int) $claimed->lease_until_ts)->toBe(Carbon::now()->getTimestamp() + 120)
            ->and(Carbon::parse($claimed->lease_until)->getTimestamp())->toBe(Carbon::now()->getTimestamp() + 120);
    });
});

it('keeps the lease of a poller in force when the website moves east', function (string $from, string $to) {
    afinaFinanceBoot();
    Carbon::setTestNow('2026-12-31T23:30:00Z');
    afinaSiteZone($from);
    $connection = afinaFinanceConnectionFor('test');
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    DB::table('afina_checkpoints')->insert(['id' => '00000000-0000-4000-8000-000000000001', 'connection_id' => $connection->id(), 'consumer_id' => 'poll',
        'cursor_type' => 'updated_at', 'lease_token' => 'held'] + EventTime::columns('lease_until', Carbon::now()->addSeconds(60), EventTime::LATER));
    afinaSiteZone($to);
    afinaAdvance(30);

    expect($repo->hasLivePollLease($connection->id()))->toBeTrue()
        ->and(fn () => $repo->delete($connection->id(), $connection->configRevision()))->toThrow(ConnectionBusyException::class);

    // A lease without an end counts as live.
    DB::table('afina_checkpoints')->update(['lease_until' => null, 'lease_until_ts' => null]);
    expect($repo->hasLivePollLease($connection->id()))->toBeTrue();
    DB::table('afina_checkpoints')->update(EventTime::columns('lease_until', Carbon::now()->subSecond(), EventTime::LATER));
    expect($repo->hasLivePollLease($connection->id()))->toBeFalse();
})->with('moves east');

it('gives earlier rows their seconds in the present zone, leaves the repeated hour empty, and changes nothing twice', function () {
    afinaBoot();
    afinaSiteZone('Europe/Bratislava');
    $id = static fn (int $n): string => "00000000-0000-4000-8000-00000000000{$n}";
    $times = [1 => '2027-01-01 00:30:00', 2 => '2026-10-25 02:30:00', 3 => null];
    $migration = require afinaPath(AFINA_CLAIM_ZONE_MIGRATION);
    $receipts = require afinaPath(AFINA_RECEIPT_ZONE_MIGRATION);
    $migration->down();
    $receipts->down();

    foreach ($times as $n => $time) {
        DB::table('afina_checkpoints')->insert(['id' => $id($n), 'consumer_id' => "poll{$n}", 'cursor_type' => 'updated_at', 'lease_until' => $time]);
        DB::table('afina_document_issuers')->insert(['id' => $id($n), 'environment' => 'test', 'source' => 'scommerce', 'local_type' => 'order', 'local_id' => (string) $n,
            'state' => 'assigned', 'provider' => 'zoho', 'connection_id' => '', 'rule' => 'only', 'code' => '', 'reason' => '', 'providers' => '[]',
            'claimed_at' => $time, 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00']);
        DB::table(ReceiptProcessor::TABLE)->insert(['id' => $n, 'connection_id' => $id($n), 'provider' => 'mock', 'provider_event_id' => "evt{$n}",
            'body_hash' => 'sha256:' . str_repeat('0', 64), 'status' => 'processing', 'lease_until' => $time]);
    }

    $logger = new class extends AbstractLogger {
        public array $rows = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->rows[] = [strtok((string) $message, ' ') . ' ' . strtok(' '), $context];
        }
    };
    Container::getInstance()->instance(LoggerInterface::class, $logger);
    // A run that stopped after its first column.
    Schema::table('afina_document_issuers', static fn ($t) => $t->bigInteger('claimed_ts')->nullable());
    $migration->up();
    $receipts->up();
    $listed = $logger->rows;
    $read = static fn (): array => array_map(static fn ($v) => $v === null ? null : gmdate('Y-m-d H:i:s', (int) $v), [
        ...DB::table('afina_document_issuers')->orderBy('id')->pluck('claimed_ts')->all(),
        ...DB::table('afina_checkpoints')->orderBy('id')->pluck('lease_until_ts')->all(),
        ...DB::table(ReceiptProcessor::TABLE)->orderBy('id')->pluck('lease_until_ts')->all()]);
    $first = $read();
    $migration->up();
    $receipts->up();

    expect($first)->toBe(['2026-12-31 23:30:00', null, null, '2026-12-31 23:30:00', null, null, '2026-12-31 23:30:00', null, null])
        ->and($listed)->toBe([
            ['aFina: afina_document_issuers.claimed_at', ['zone' => 'Europe/Bratislava', 'ids' => [$id(2)]]],
            ['aFina: afina_checkpoints.lease_until', ['zone' => 'Europe/Bratislava', 'ids' => [$id(2)]]],
            ['aFina: afina_finance_webhook_receipts.lease_until', ['zone' => 'Europe/Bratislava', 'ids' => ['2']]],
        ])
        ->and($read())->toBe($first);
});
