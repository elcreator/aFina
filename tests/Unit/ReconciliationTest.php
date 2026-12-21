<?php

require_once __DIR__ . '/../reconciliation.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Reconciliation\Classification as C;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntityIdentity;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Reconciliation\Unavailable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    Carbon::setTestNow('2027-01-20 10:00:00');
    [$this->store, $this->queries] = afinaReconciliation();
    $this->id = afinaZohoInvoice();
    $this->schema = afinaInvoiceSchema();
    $this->see = fn (array|Observation $local = [], array|Observation $external = [], ?int $token = null) => $this->store->observe($this->id, $this->schema, afinaOrderSubject(),
        is_array($local) ? Observation::present($local + afinaInvoice()) : $local, is_array($external) ? Observation::present($external + afinaInvoice()) : $external,
        $token ?? $this->store->token());
    $this->exported = fn (array $external = []) => $this->store->agree($this->id, $this->schema, afinaOrderSubject(), Observation::present(afinaInvoice()), Observation::present($external + afinaInvoice()));
});

afterEach(fn () => Carbon::setTestNow());

function afinaReconcileReason(Closure $call): ?string
{
    try {
        $call();
    } catch (ReconciliationException $e) {
        return $e->reason;
    }

    return null;
}

/** @return list<array{0: string, 1: ?string}> code and how it closed */
function afinaReconcileReviews(): array
{
    return DB::table('afina_reconciliation_reviews')->orderBy('id')->get()->map(static fn ($r) => [$r->code, $r->action])->all();
}

it('agrees on an equal first observation, also of a legacy link, and records the same reading once', function () {
    $first = ($this->see)();

    expect($first->comparison->classification)->toBe(C::CONVERGED)->and($first->record->classification)->toBe(C::UNCHANGED)
        ->and($first->record->baselineId)->not->toBeNull()->and($first->record->reviewCode)->toBeNull()->and($first->record->local->entityId)->toBe('42');

    $again = ($this->see)();
    expect($again->outcome)->toBe(ObserveResult::SAME)->and($again->record->revision)->toBe($first->record->revision)
        ->and(DB::table('afina_reconciliation_observations')->count())->toBe(2)->and(DB::table('afina_reconciliation_log')->count())->toBe(1);
});

it('asks about a legacy link that differs, without saying who changed', function () {
    $first = ($this->see)([], ['total' => '130']);

    expect($first->record->classification)->toBe(C::UNKNOWN)->and($first->record->reviewCode)->toBe(Reconciliation::NO_BASELINE)->and($first->writable())->toBeFalse();

    // Repaired there: the case ends by itself.
    expect(($this->see)()->record->reviewCode)->toBeNull()->and(afinaReconcileReviews())->toBe([[Reconciliation::NO_BASELINE, 'cleared']]);
});

it('takes over the evidence an older version kept, only before the first reading', function () {
    $sides = [Observation::present(afinaInvoice()), Observation::present(afinaInvoice(['total' => '119.99']))];
    $imported = $this->store->agree($this->id, $this->schema, afinaOrderSubject(), ...[...$sides, 'imported' => true]);

    expect($imported->record->classification)->toBe(C::UNCHANGED)->and($imported->record->recheckAt)->not->toBeNull()
        ->and(($this->see)([], ['total' => '118'])->record->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
        ->and($this->store->agree($this->id, $this->schema, null, ...[...$sides, 'imported' => true])->record->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
});

it('records each classification with the review it needs', function (array $local, array $external, string $class, ?string $code) {
    ($this->exported)();
    $seen = ($this->see)($local, $external);

    expect($seen->comparison->classification)->toBe($class)->and($seen->record->reviewCode)->toBe($code)->and($seen->writable())->toBe($code === null);
})->with([
    'unchanged' => [[], [], C::UNCHANGED, null],
    'converged' => [['total' => '1'], ['total' => '1'], C::CONVERGED, null],
    'local only' => [['total' => '1'], [], C::LOCAL_ONLY, null],
    'external only' => [[], ['total' => '1'], C::EXTERNAL_ONLY, Reconciliation::EXTERNAL_CHANGE],
    'conflicting' => [['total' => '1'], ['total' => '2'], C::CONFLICTING, Reconciliation::CONFLICT],
    'unknown' => [[], ['total' => new Unavailable()], C::UNKNOWN, Reconciliation::FIELDS_UNKNOWN],
    'status and balance' => [[], ['status' => 'paid', 'balance' => '0'], C::EXTERNAL_ONLY, null],
]);

it('follows the fields of the service and keeps the case of the content', function () {
    ($this->exported)();
    $open = ($this->see)([], ['customer' => 'Other Buyer']);
    $decided = $this->store->decide($open->record->id, $open->record->revision, $this->schema, 'request_correction', 'manager:1', 'Asked the accountant', false);
    $paid = ($this->see)([], ['customer' => 'Other Buyer', 'status' => 'paid', 'balance' => '0']);

    expect($decided->decision['action'])->toBe('request_correction')->and($decided->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
        ->and($paid->outcome)->toBe(ObserveResult::COMPARED)
        ->and($paid->record->decision['action'])->toBe('request_correction')
        ->and(afinaReconcileReviews())->toBe([[Reconciliation::EXTERNAL_CHANGE, null]]);

    // Another edit of the content is another case.
    expect(($this->see)([], ['customer' => 'Third Buyer'])->record->decision)->toBeNull()
        ->and(afinaReconcileReviews())->toBe([[Reconciliation::EXTERNAL_CHANGE, 'replaced'], [Reconciliation::EXTERNAL_CHANGE, null]]);
});

it('accepts exactly one pair, once, and opens again on a later edit', function () {
    ($this->exported)();
    $seen = ($this->see)([], ['total' => '119.99']);
    $decide = fn () => $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'manager:1', 'Rounding, password: hunter2', true, 'mail of 2027-01-19');
    $accepted = $decide();

    expect($accepted->reviewCode)->toBeNull()->and($accepted->classification)->toBe(C::UNCHANGED)
        // The same form again, or a second manager.
        ->and(afinaReconcileReason($decide))->toBe(ReconciliationException::STALE)
        ->and(($this->see)([], ['total' => '119.99'])->outcome)->toBe(ObserveResult::SAME)
        ->and(($this->see)([], ['total' => '118'])->record->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);

    $history = $this->queries->history($accepted->id, 'decided');
    expect($history)->toHaveCount(1)->and($history[0]['actor'])->toBe('manager:1')->and($history[0]['reason'])->not->toContain('hunter2')
        ->and($history[0]['data'])->toMatchArray(['action' => 'accept', 'settles' => true, 'code' => Reconciliation::EXTERNAL_CHANGE, 'evidence' => 'mail of 2027-01-19'])
        ->and($history[0]['data']['baseline'])->not->toBe($history[0]['data']['baseline_before'])
        // Nothing recorded before was changed.
        ->and(DB::table('afina_reconciliation_baselines')->orderBy('id')->pluck('origin')->all())->toBe(['exported', 'decided'])
        ->and(DB::table('afina_reconciliation_observations')->where('side', 'external')->count())->toBe(3);
});

it('does not let the next export undo what a person accepted', function () {
    ($this->exported)(['total' => '119.99']); // rounded by the service, which the connector vouches for
    expect(($this->see)(['currency' => 'CZK'], ['total' => '119.99'])->writable())->toBeTrue();

    $seen = ($this->see)([], ['total' => '119.99', 'customer' => 'Corrected Buyer']);
    $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);
    // A payment there does not end the acceptance.
    $paid = ($this->see)([], ['total' => '119.99', 'customer' => 'Corrected Buyer', 'status' => 'paid']);
    expect($paid->writable())->toBeTrue();

    $edited = ($this->see)(['issue_date' => '2026-12-02'], ['total' => '119.99', 'customer' => 'Corrected Buyer', 'status' => 'paid']);
    expect($edited->comparison->classification)->toBe(C::LOCAL_ONLY)->and($edited->comparison->overwrites)->toBe(['customer'])->and($edited->writable())->toBeFalse()
        ->and($edited->record->reviewCode)->toBe(Reconciliation::ACCEPTED_AT_RISK)
        ->and(afinaReconcileReason(fn () => $this->store->beginWrite($this->id, $edited->record->revision, 'op-1')))->toBe(ReconciliationException::BLOCKED);

    // A person may ask for the export, which ends the acceptance.
    $decided = $this->store->decide($edited->record->id, $edited->record->revision, $this->schema, 'export_local', 'm', '', false);
    $now = Observation::present(afinaInvoice(['issue_date' => '2026-12-02']));
    $this->store->finishWrite($this->store->beginWrite($this->id, $decided->revision, 'op-1', 'export_local'), $this->schema, $now, $now);
    expect(($this->see)(['issue_date' => '2026-12-03'], ['issue_date' => '2026-12-02'])->writable())->toBeTrue();
});

it('asks again when the shop changes after a deletion was accepted', function () {
    ($this->exported)();
    $gone = Observation::deleted(DeletionEvidence::tombstone('status: deleted'));
    $seen = ($this->see)([], $gone);
    $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);

    expect(($this->see)([], $gone)->record->reviewCode)->toBeNull()
        ->and(($this->see)(['total' => '130'], $gone)->writable())->toBeFalse()
        ->and($this->queries->find($this->id)->reviewCode)->toBe(Reconciliation::ACCEPTED_AT_RISK);
});

it('does not agree on a change of the shop the review did not show', function () {
    ($this->exported)();
    $seen = ($this->see)(['voided' => true], ['customer' => 'Corrected Buyer']);
    $left = $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);

    expect($left->comparison['fields'])->toBe(['voided' => C::LOCAL_ONLY])->and($left->reviewCode)->toBe(Reconciliation::ACCEPTED_AT_RISK);
});

it('keeps one change per revision in the database too', function () {
    ($this->exported)();
    $row = (array) DB::table('afina_reconciliation_log')->first();
    unset($row['id']);

    expect(fn () => DB::table('afina_reconciliation_log')->insert($row))->toThrow(UniqueConstraintViolationException::class);
});

it('does not agree on what nobody could read', function () {
    ($this->exported)();
    $seen = ($this->see)([], ['total' => new Unavailable(Unavailable::NOT_EXPOSED)]);

    expect(afinaReconcileReason(fn () => $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true)))->toBe(ReconciliationException::STATE);

    // The rest of the pair can be, and the unknown field stays a question.
    $seen = ($this->see)([], ['total' => new Unavailable(), 'currency' => 'CZK']);
    $left = $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);
    expect($left->reviewCode)->toBe(Reconciliation::FIELDS_UNKNOWN)->and(($this->see)([], ['currency' => 'CZK'])->record->reviewCode)->toBeNull();
});

it('never takes a timeout or a refusal for a deletion', function () {
    ($this->exported)();
    $before = $this->queries->find($this->id);
    $timeout = ($this->see)([], Observation::unavailable(Unavailable::TIMEOUT));

    expect($timeout->outcome)->toBe(ObserveResult::UNREADABLE)->and($timeout->comparison->classification)->toBe(C::UNKNOWN)->and($timeout->writable())->toBeFalse()
        ->and($timeout->record->classification)->toBe($before->classification)->and($timeout->record->revision)->toBe($before->revision)
        ->and($timeout->record->failure)->toBe('timeout')->and($timeout->record->recheckAt)->toBe('2027-01-20T10:05:00.000Z')->and($timeout->record->reviewCode)->toBeNull();

    $refused = ($this->see)([], Observation::unavailable(Unavailable::FORBIDDEN));
    expect($refused->record->reviewCode)->toBe(Reconciliation::UNREADABLE)->and($refused->record->recheckAt)->toBe('2027-01-20T10:10:00.000Z')
        ->and(($this->see)()->record->reviewCode)->toBeNull();

    $gone = ($this->see)([], Observation::deleted(DeletionEvidence::notFoundById('GET /organizations/org-1')));
    expect($gone->record->classification)->toBe(C::MISSING)->and($gone->record->reviewCode)->toBe(Reconciliation::MISSING)
        ->and(DB::table('afina_reconciliation_observations')->where('state', 'deleted')->value('evidence'))->toContain('not_found_by_id');

    $agreed = $this->store->decide($gone->record->id, $gone->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', 'Issued twice', true);
    expect($agreed->classification)->toBe(C::UNCHANGED)
        ->and(($this->see)([], Observation::deleted(DeletionEvidence::event('evt_1')))->record->reviewCode)->toBeNull()
        ->and(($this->see)()->record->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
});

it('keeps the same id of two organizations, environments and letter cases apart', function () {
    $sides = [Observation::present(afinaInvoice()), Observation::present(afinaInvoice())];
    $ids = [afinaZohoInvoice(), afinaZohoInvoice(organization: 'org-2'), afinaZohoInvoice('aB'), afinaZohoInvoice('ab'), new EntityIdentity('zoho', 'test', 'invoice', '9001', 'c1', 'org-1')];

    foreach ($ids as $n => $id) {
        $this->store->agree($id, $this->schema, afinaOrderSubject((string) $n), ...$sides);
    }

    $this->store->observe($ids[1], $this->schema, null, Observation::present(afinaInvoice()), Observation::present(afinaInvoice(['total' => '1'])), $this->store->token());

    expect(array_map(fn ($id) => $this->queries->find($id)->reviewCode, $ids))->toBe([null, Reconciliation::EXTERNAL_CHANGE, null, null, null])
        ->and($this->queries->find($ids[1])->local->entityId)->toBe('1')
        ->and(array_map(static fn ($r) => $r->identity->organization, $this->queries->ofLocal(afinaOrderSubject('1'))))->toBe(['org-2'])
        ->and(afinaReconcileReason(fn () => $this->store->requestRecheck($ids[0], afinaOrderSubject('7'))))->toBe(ReconciliationException::LINKED);
});

it('drops a poll that read before a write, and one that reads during it', function () {
    ($this->exported)();
    $token = $this->store->token(); // the poll reads the old invoice now
    $edited = ($this->see)(['total' => '130']);
    $ticket = $this->store->beginWrite($this->id, $edited->record->revision, 'op-1');

    $during = ($this->see)(['total' => '130'], ['total' => '130']);
    expect($during->outcome)->toBe(ObserveResult::BUSY)->and($during->comparison)->toBeNull();

    $done = $this->store->finishWrite($ticket, $this->schema, Observation::present(afinaInvoice(['total' => '130'])), Observation::present(afinaInvoice(['total' => '130.00']), 'r2'));
    $stale = ($this->see)(['total' => '130'], [], $token);

    expect($done->record->classification)->toBe(C::UNCHANGED)->and($done->record->writing)->toBeFalse()
        ->and($stale->outcome)->toBe(ObserveResult::STALE)->and($stale->record->revision)->toBe($done->record->revision)
        ->and($stale->record->reviewCode)->toBeNull()->and($stale->record->recheckAt)->not->toBeNull()
        ->and(($this->see)(['total' => '130'], ['total' => '130'])->record->recheckAt)->toBeNull();
});

it('lets one export at a time write, from the revision it compared', function () {
    ($this->exported)();
    $revision = ($this->see)(['total' => '130'])->record->revision;
    $ticket = $this->store->beginWrite($this->id, $revision, 'op-1');

    expect($this->store->beginWrite($this->id, $revision, 'op-1'))->toEqual($ticket) // after a crash
        ->and(afinaReconcileReason(fn () => $this->store->beginWrite($this->id, $revision, 'op-2')))->toBe(ReconciliationException::BUSY);

    $this->store->abandonWrite($ticket, 'timeout');
    $this->store->abandonWrite($ticket, 'timeout');
    expect($this->queries->find($this->id)->recheckAt)->not->toBeNull()
        ->and(afinaReconcileReason(fn () => $this->store->beginWrite($this->id, $revision, 'op-2')))->toBe(ReconciliationException::STALE);

    // The write had arrived after all.
    expect(($this->see)(['total' => '130'], ['total' => '130'])->comparison->classification)->toBe(C::CONVERGED);
});

it('finds out by a reading when an export never came back', function () {
    ($this->exported)();
    $ticket = $this->store->beginWrite($this->id, ($this->see)(['total' => '130'])->record->revision, 'op-1', seconds: 60);
    Carbon::setTestNow('2027-01-20 10:02:00');

    expect(($this->see)(['total' => '130'], ['total' => '125'])->record->reviewCode)->toBe(Reconciliation::CONFLICT);

    // Its late answer does not overwrite what was found since.
    $late = $this->store->finishWrite($ticket, $this->schema, Observation::present(afinaInvoice(['total' => '130'])), Observation::present(afinaInvoice(['total' => '130'])));
    expect($late->outcome)->toBe(ObserveResult::STALE)->and($late->record->reviewCode)->toBe(Reconciliation::CONFLICT)->and($late->record->recheckAt)->not->toBeNull();
});

it('refuses to write over an open difference unless the decision asks for it', function () {
    ($this->exported)();
    $seen = ($this->see)([], ['total' => '1']);
    expect(afinaReconcileReason(fn () => $this->store->beginWrite($this->id, $seen->record->revision, 'op-1')))->toBe(ReconciliationException::BLOCKED);

    $decided = $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, 'restore_local', 'm', '', false);
    expect(afinaReconcileReason(fn () => $this->store->beginWrite($this->id, $decided->revision, 'op-1')))->toBe(ReconciliationException::BLOCKED)
        ->and(afinaReconcileReason(fn () => $this->store->beginWrite($this->id, $decided->revision, 'op-1', 'escalate')))->toBe(ReconciliationException::BLOCKED);

    $ticket = $this->store->beginWrite($this->id, $decided->revision, 'op-1', 'restore_local');
    $done = $this->store->finishWrite($ticket, $this->schema, Observation::present(afinaInvoice()), Observation::present(afinaInvoice()));
    expect($done->record->reviewCode)->toBeNull()->and(afinaReconcileReviews())->toBe([[Reconciliation::EXTERNAL_CHANGE, 'exported']]);
});

it('lets the export of a new entity win over a poll that saw it first', function () {
    ($this->see)([], ['total' => '119.99']);

    expect(($this->exported)(['total' => '119.99'])->record->reviewCode)->toBeNull()
        // but never over what was exported before
        ->and(($this->exported)(['total' => '5'])->record->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
});

it('stores no personal value, in no table', function () {
    ($this->exported)();
    $seen = ($this->see)(['note' => 'Ring at Jana Nováková'], ['customer' => 'Jana Nováková']);
    $this->store->decide($seen->record->id, $seen->record->revision, $this->schema, Reconciliation::ACCEPT, 'm', '', true);

    foreach (['afina_reconciliations', 'afina_reconciliation_observations', 'afina_reconciliation_baselines', 'afina_reconciliation_log', 'afina_reconciliation_reviews'] as $table) {
        expect(DB::table($table)->get()->toJson(JSON_UNESCAPED_UNICODE))->not->toContain('Jana')->not->toContain('Test Buyer');
    }

    $shown = $this->queries->shown($seen->record->id, $this->schema);
    expect($shown['customer'])->toBe(array_fill_keys(['local', 'agreed_local', 'agreed_external', 'external'], '********'))->and($shown['total']['external'])->toBe('120');
});
