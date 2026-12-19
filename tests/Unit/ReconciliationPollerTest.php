<?php

require_once __DIR__ . '/../reconciliation.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Reconciliation\Classification as C;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    [$this->store, $this->queries, $this->poller, $this->source] = afinaReconciliation();
    $this->schema = afinaInvoiceSchema();
    $this->scope = new ScanRequest('zoho', 'live', 'invoice', 'c1', 'org-1');
    // Invoices of the orders with the same id.
    $this->have = function (array $invoices): void {
        foreach ($invoices as $id => $invoice) {
            $this->source->invoices[$id] = $invoice + afinaInvoice();
            $this->source->links[$id] = (string) $id;
            $this->source->orders[$id] = afinaInvoice();
        }
    };
    $this->record = fn (string $id) => $this->queries->find(afinaZohoInvoice($id));
});

afterEach(fn () => Carbon::setTestNow());

it('polls page by page, and a page repeated after a crash leaves no trace', function () {
    ($this->have)(['1' => [], '2' => ['total' => '1'], '3' => [], '99' => []]);
    unset($this->source->links['99']);
    $this->source->pages = [['1', '2'], ['3', '99']];

    // Killed after the entities of the first page and before its cursor.
    $restart = afinaRefuseInserts('afina_checkpoints', 'cursor_type', 'invoice');
    expect(fn () => $this->poller->poll($this->scope))->toThrow(Illuminate\Database\QueryException::class);
    $restart();

    $rows = static fn () => [DB::table('afina_reconciliation_log')->count(), DB::table('afina_reconciliation_observations')->count(), DB::table('afina_reconciliation_reviews')->count()];
    $before = $rows();
    expect($before)->toBe([2, 4, 1]);

    $result = $this->poller->poll($this->scope, maxPages: 1);
    expect($result->stopped)->toBe('max_pages')->and($result->checked)->toBe(2)->and($result->changed)->toBe(0)->and($rows())->toBe($before);

    // Goes on with the second page.
    $result = $this->poller->poll($this->scope);
    expect($result->pages)->toBe(1)->and($result->stopped)->toBeNull()->and($result->unlinked)->toBe(1)
        ->and($this->source->calls)->toBe(['scan 0', 'scan 0', 'scan 1'])
        ->and(($this->record)('99'))->toBeNull()->and(($this->record)('3')->classification)->toBe(C::UNCHANGED);
});

it('does not take an entity a page leaves out for deleted, also when the page was cut short', function () {
    ($this->have)(['1' => [], '2' => []]);
    $this->source->pages = [['1', '2']];
    $this->poller->poll($this->scope);

    $this->source->pages = [['1']];
    $this->source->cutShort = true;
    expect($this->poller->poll($this->scope)->stopped)->toBe('incomplete');
    $this->source->cutShort = false;
    $this->poller->poll($this->scope);
    expect(($this->record)('2')->classification)->toBe(C::UNCHANGED)->and(($this->record)('2')->reviewCode)->toBeNull();

    // Read by its id after a while, the service says so itself.
    unset($this->source->invoices['2']);
    Carbon::setTestNow('2027-02-01 10:00:00');
    $result = $this->poller->poll($this->scope);
    expect($result->reads)->toBe(1)->and(($this->record)('2')->reviewCode)->toBe(Reconciliation::MISSING);
});

it('keeps the cursor on a page that was cut short', function () {
    ($this->have)(['1' => [], '2' => []]);
    $this->source->pages = [['1'], ['2']];
    $this->source->cutShort = true;
    $this->poller->poll($this->scope);
    $this->source->cutShort = false;
    $this->poller->poll($this->scope);

    expect($this->source->calls)->toBe(['scan 0', 'scan 0', 'scan 1']);
});

it('reads an entity when the list does not establish its content, and only when its revision moved', function () {
    $this->source->detailed = false;
    $this->source->pages = [['1']];
    ($this->have)(['1' => ['rev' => 'r1']]);

    expect($this->poller->poll($this->scope)->reads)->toBe(1)->and($this->poller->poll($this->scope)->reads)->toBe(0);

    ($this->have)(['1' => ['rev' => 'r2', 'lines' => [afinaLine(['unit_net' => '120', 'tax_rate' => '0', 'tax_code' => 'Z'])]]]);
    expect($this->poller->poll($this->scope, maxReads: 0)->reads)->toBe(0)
        ->and(($this->record)('1')->recheckAt)->not->toBeNull()
        ->and($this->poller->poll($this->scope)->reads)->toBe(1);

    $record = ($this->record)('1');
    expect($record->comparison['fields'])->toBe(['lines' => C::EXTERNAL_ONLY])->and($record->externalRevision)->toBe('r2');
});

it('finds an edit in the shop of an entity listed with its known revision', function (bool $detailed) {
    $this->source->detailed = $detailed;
    $this->source->pages = [['1']];
    ($this->have)(['1' => ['rev' => 'r1']]);
    $this->poller->poll($this->scope);

    // The accountant's version is accepted, and listed again and again.
    ($this->have)(['1' => ['rev' => 'r2', 'total' => '130']]);
    $this->poller->poll($this->scope);
    $record = ($this->record)('1');
    $record = $this->store->decide($record->id, $record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);
    Carbon::setTestNow('2027-01-21 10:00:00');
    $same = $this->poller->poll($this->scope);
    expect($same->reads)->toBe(0)->and($same->checked)->toBe(1)->and(($this->record)('1')->revision)->toBe($record->revision)
        ->and(($this->record)('1')->checkedAt)->toBe('2027-01-21T10:00:00.000Z');

    $this->source->orders['1'] = afinaInvoice(['total' => '140']);

    // Also when the run may read nothing more: the next one does.
    expect($this->poller->poll($this->scope, maxReads: 0)->reads)->toBe(0);
    $this->poller->poll($this->scope);
    expect(($this->record)('1')->reviewCode)->toBe(Reconciliation::ACCEPTED_AT_RISK);
})->with(['whole rows' => true, 'rows without the content' => false]);

it('goes on with the page when the local side of a known revision cannot be read', function (mixed $order) {
    $this->source->pages = [['1', '2']];
    ($this->have)(['1' => ['rev' => 'r1'], '2' => ['rev' => 'r1']]);
    $this->poller->poll($this->scope);

    $this->source->orders['1'] = $order;
    $result = $this->poller->poll($this->scope);
    expect($result->pages)->toBe(1)->and($result->failed)->toBe(1)->and($result->checked)->toBe(1)->and(($this->record)('1')->failure)->not->toBeNull();
})->with(['invalid' => [['total' => 12.5]], 'throws' => [null]]);

it('rechecks one entity on request, and drops a reading an export overtook', function () {
    ($this->have)(['1' => []]);
    $id = afinaZohoInvoice('1');
    expect($this->poller->recheck($id)->comparison->classification)->toBe(C::CONVERGED);

    $this->source->meanwhile = function () use ($id) {
        $now = Observation::present(afinaInvoice(['total' => '130']));
        $ticket = $this->store->beginWrite($id, $this->queries->find($id)->revision, 'op-1');
        $this->store->finishWrite($ticket, $this->schema, $now, $now);
    };
    expect($this->poller->recheck($id)->outcome)->toBe(ObserveResult::STALE)->and(($this->record)('1')->reviewCode)->toBeNull();

    $this->source->orders['1'] = $this->source->invoices['1'] = afinaInvoice(['total' => '130']);
    expect($this->poller->recheck($id)->outcome)->toBe(ObserveResult::SAME);

    $this->store->requestRecheck($id);
    expect($this->poller->poll($this->scope)->reads)->toBe(1)->and(($this->record)('1')->recheckAt)->toBeNull()
        ->and(fn () => $this->poller->recheck(afinaZohoInvoice('77')))->toThrow(ReconciliationException::class);
});

it('stops when the service is down, and opens no review for it', function () {
    foreach (range(1, 5) as $id) {
        ($this->have)([$id => []]);
        $this->source->unreadable[$id] = 'throw';
        $this->store->requestRecheck(afinaZohoInvoice((string) $id), afinaOrderSubject((string) $id));
    }

    $result = $this->poller->poll($this->scope);
    expect($result->stopped)->toBe('failing')->and($result->failed)->toBe(3)
        ->and(DB::table('afina_reconciliations')->where('failure', 'error')->count())->toBe(3)->and(DB::table('afina_reconciliation_reviews')->count())->toBe(0);
});

it('does not let one bad entity hold up the others', function () {
    ($this->have)(['1' => ['total' => 12.5], '2' => []]);
    $this->source->pages = [['1', '2']];
    $result = $this->poller->poll($this->scope);

    expect($result->failed)->toBe(1)->and($result->checked)->toBe(1)->and(($this->record)('1')->failure)->toBe('invalid_answer')
        ->and(($this->record)('1')->recheckAt)->toBe('2027-01-20T10:05:00.000Z');
});

it('reads an entity again whose first reading was invalid, also when no list names it any more', function () {
    ($this->have)(['1' => ['total' => 12.5]]);
    $this->source->pages = [['1']];
    $this->poller->poll($this->scope);
    expect(($this->record)('1')->failure)->toBe('invalid_answer')->and(($this->record)('1')->local?->entityId)->toBe('1');

    ($this->have)(['1' => []]);
    $this->source->pages = [[]];
    Carbon::setTestNow('2027-01-20 10:06:00');
    expect($this->poller->poll($this->scope)->reads)->toBe(1)->and(($this->record)('1')->classification)->toBe(C::UNCHANGED)->and(($this->record)('1')->failure)->toBeNull();
});

it('keeps the link of a record, and its failure, when the source names another local entity', function () {
    ($this->have)(['1' => [], '2' => []]);
    $this->poller->recheck(afinaZohoInvoice('1'));
    $this->source->links['1'] = '2';
    $this->source->pages = [['1']];

    expect($this->poller->poll($this->scope)->failed)->toBe(1)->and(($this->record)('1')->failure)->toBe('invalid_answer')->and(($this->record)('1')->local->entityId)->toBe('1');
});

it('stops inside a page when it is cancelled, and lists the page again', function () {
    $this->source->detailed = false;
    $this->source->pages = [['1', '2', '3'], ['4']];
    ($this->have)(['1' => ['rev' => 'r1'], '2' => ['rev' => 'r1'], '3' => ['rev' => 'r1'], '4' => ['rev' => 'r1']]);

    // A budget of two requests: the list and one reading.
    $budget = 2;
    $result = $this->poller->poll($this->scope, goOn: function () use (&$budget) {
        return $budget-- > 0;
    });
    expect($this->source->calls)->toBe(['scan 0', 'read 1'])->and($result->stopped)->toBe('cancelled')->and($result->pages)->toBe(0)
        ->and(DB::table('afina_checkpoints')->count())->toBe(0)->and(($this->record)('2'))->toBeNull();

    $this->source->calls = [];
    expect($this->poller->poll($this->scope)->stopped)->toBeNull()
        ->and($this->source->calls)->toBe(['scan 0', 'read 2', 'read 3', 'scan 1', 'read 4']);
});

it('leaves the rest of a page for later when the service fails, and the cursor goes on', function () {
    $this->source->detailed = false;
    $this->source->pages = [['1', '2', '3', '4'], ['5']];

    foreach (range(1, 5) as $id) {
        ($this->have)([$id => []]);
        $this->source->unreadable[$id] = 'throw';
    }

    $result = $this->poller->poll($this->scope);
    expect($result->stopped)->toBe('failing')->and($result->pages)->toBe(1)->and($result->reads)->toBe(3)->and(($this->record)('4')->recheckAt)->not->toBeNull();

    $this->source->calls = [];
    $this->poller->poll($this->scope);
    expect($this->source->calls[0])->toBe('scan 1');
});

it('reports another link also when the revision is known and both local entities look the same', function (bool $detailed, int $maxReads) {
    $this->source->detailed = $detailed;
    $this->source->pages = [['1']];
    ($this->have)(['1' => ['rev' => 'r1'], '2' => []]);
    $this->poller->poll($this->scope);

    $this->source->links['1'] = '2';
    $result = $this->poller->poll($this->scope, maxReads: $maxReads);
    expect($result->failed)->toBe(1)->and($result->checked)->toBe(0)->and(($this->record)('1')->failure)->toBe('invalid_answer')->and(($this->record)('1')->local->entityId)->toBe('1');
})->with(['whole rows' => [true, 50], 'read by id' => [false, 50], 'left for the next run' => [false, 0]]);

it('does not clear the failure of another link by reading the entity with the old one', function () {
    ($this->have)(['1' => ['rev' => 'r1'], '2' => []]);
    $this->source->pages = [['1']];
    $this->poller->poll($this->scope);
    $this->source->links['1'] = '2';
    $this->poller->poll($this->scope);

    // No list names it any more, and it is due.
    $this->source->pages = [[]];
    Carbon::setTestNow('2027-01-20 10:06:00');
    $result = $this->poller->poll($this->scope);
    expect($result->reads)->toBe(1)->and($result->failed)->toBe(1)->and(($this->record)('1')->failure)->toBe('invalid_answer')
        ->and(fn () => $this->poller->recheck(afinaZohoInvoice('1')))->toThrow(ReconciliationException::class)
        ->and(($this->record)('1')->failure)->toBe('invalid_answer');

    // A source that does not know the link leaves the one of the record.
    unset($this->source->links['1']);
    expect($this->poller->recheck(afinaZohoInvoice('1'))->outcome)->toBe(ObserveResult::SAME);
});

it('only records: a comparison and a decision make no event, delivery, job, operation or call that writes', function () {
    $counts = static fn () => array_map(static fn (string $table) => DB::table($table)->count(), ['afina_events', 'afina_deliveries', 'afina_operations', 'afina_jobs', 'afina_wake_signals']);
    $before = $counts();
    ($this->have)(['1' => []]);
    $this->source->pages = [['1']];
    $this->poller->poll($this->scope);
    $this->source->orders['1'] = afinaInvoice(['total' => '130']);
    $this->source->invoices['1'] = afinaInvoice(['total' => '140']);
    $record = $this->poller->recheck(afinaZohoInvoice('1'))->record;
    $this->store->decide($record->id, $record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);

    expect($record->reviewCode)->toBe(Reconciliation::CONFLICT)->and($counts())->toBe($before)->and($this->source->calls)->toBe(['scan 0', 'read 1']);

    foreach (glob(afinaPath('src/Reconciliation/*.php')) as $file) {
        expect(file_get_contents($file))->not->toMatch('/aFina\\\\(Operations|Outbox|Jobs|Transport|Connections)\\\\|Parking|EventPublisher/');
    }
});

it('takes one source per provider', function () {
    $sources = new ReconciliationSources();
    $sources->add($this->source);

    expect($sources->get('zoho'))->toBe($this->source)->and($sources->get('dolibarr'))->toBeNull()->and(fn () => $sources->add($this->source))->toThrow(InvalidArgumentException::class);
});
