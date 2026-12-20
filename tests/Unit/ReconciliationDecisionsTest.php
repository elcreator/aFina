<?php

require_once __DIR__ . '/../reconciliation.php';

use Carbon\Carbon;
use Elcreator\aFina\Mcp\Tools\ReviewActTool;
use Elcreator\aFina\Reconciliation\CaseAction;
use Elcreator\aFina\Reconciliation\CaseOffer;
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\OffersDecisions;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationCase;
use Elcreator\aFina\Reconciliation\ReconciliationException;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\Reconciliation\ReconciliationReviews;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\RowDiff;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewLink;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/** Decisions a connector adds to the reviews of its differences, who may take them and what they may lead to. */

class AfinaDecidingSource extends AfinaFakeReconciliationSource implements OffersDecisions
{
    public ?Closure $offer = null;
    public ?EntitySchema $other = null;

    public function schema(string $entityType): EntitySchema
    {
        return $this->other ?? parent::schema($entityType);
    }

    public function caseOffer(ReconciliationCase $case): CaseOffer
    {
        return $this->offer === null ? new CaseOffer() : ($this->offer)($case);
    }
}

beforeEach(function () {
    $this->app = afinaManagerBoot();
    $this->app->singleton(ReviewSources::class);
    Carbon::setTestNow('2027-01-20 10:00:00');
    [$this->store, $this->queries] = afinaReconciliation();
    $this->source = new AfinaDecidingSource();
    $sources = new ReconciliationSources();
    $sources->add($this->source);
    $this->poller = new ReconciliationPoller($this->store, $this->queries, new Elcreator\aFina\Checkpoints\CheckpointRepository(), $sources);
    $this->reviews = new ReconciliationReviews($this->store, $this->queries, $this->poller, $sources, $this->app->make('translator'));
    $this->app->make(ReviewSources::class)->add($this->reviews);
    $this->id = afinaZohoInvoice('1');
    $this->source->links = ['1' => '42'];
    $this->source->orders = ['42' => afinaInvoice()];
    $this->source->invoices = ['1' => afinaInvoice()];
    $this->poller->recheck($this->id);

    $this->offer = new CaseOffer(
        [
            CaseAction::note('request_correction', 'Ask for a correction', inputs: [new ReviewActionInput('evidence', 'text', 'Message')]),
            CaseAction::settle('correction_entered', 'A credit note corrects it', 'The service keeps its version.', [new ReviewActionInput('credit_note', 'text', 'Number', required: true)]),
            CaseAction::write('restore_local', 'Write the version of the shop', 'The next export writes over the change.', Permissions::REFUND),
        ],
        [new ReviewLink('Invoice in the service', 'https://books.example.com/app/20061111111#/invoices/460000000012345678'), new ReviewLink('Mappings', '?tab=mappings&connection=c1')],
        '2027-01-19',
        'The order is not exported.',
    );
    $this->source->offer = fn () => $this->offer;
    $this->edit = function (array $with): string {
        $this->source->invoices['1'] = afinaInvoice($with);
        $this->poller->recheck($this->id);

        return $this->reviews->open(1)[0]->id;
    };
    $this->record = fn () => $this->queries->find($this->id);
    $this->as = static fn (string ...$permissions) => afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, ...$permissions]);
    $this->send = fn (string $id, string $action, array $inputs = []) => afinaManagerPost('reviewAct', ['source' => 'reconciliation', 'id' => $id, 'action' => $action, 'reason' => 'As agreed', 'confirm' => '1', 'inputs' => $inputs]);
    $this->page = fn () => (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'reconciliation'])->getContent();
    $this->case = fn () => (string) afinaManagerGet(['tab' => 'reviews', 'source' => 'reconciliation', 'case' => $this->reviews->open(1)[0]->id])->getContent();
});

afterEach(fn () => Carbon::setTestNow());

it('shows what the connector adds: its decisions, links, the deadline and what follows', function () {
    $seen = null;
    $this->source->offer = function (ReconciliationCase $case) use (&$seen) {
        $seen = $case;

        return $this->offer;
    };
    ($this->edit)(['total' => '130']);
    $row = $this->reviews->open(1)[0]->toArray();

    expect($seen->code)->toBe(Reconciliation::EXTERNAL_CHANGE)->and($seen->fields)->toBe(['total'])->and($seen->record->local->entityId)->toBe('42')
        ->and(array_column($row['actions'], 'key'))->toBe(['recheck', 'request_correction', 'correction_entered', 'restore_local', 'accept'])
        ->and($row['deadline'])->toBe('2027-01-19')->and($row['consequence'])->toBe('The order is not exported.')->and($row['links'])->toHaveCount(2);

    ($this->as)(Permissions::MANAGE);
    expect(($this->page)())->toContain('A credit note corrects it')->toContain('Overdue')->toContain('href="https://books.example.com/app/20061111111#/invoices/460000000012345678"')
        ->toContain('?tab=mappings&amp;connection=c1')->toContain('The order is not exported.');
});

it('offers only what fits: nothing to agree on or to write while it is unknown, and no plain acceptance where the connector withholds it', function () {
    $keys = fn () => array_column($this->reviews->open(1)[0]->toArray()['actions'], 'key');
    ($this->edit)(['total' => new Unavailable()]);
    expect($keys())->toBe(['recheck', 'request_correction', 'restore_local']);

    $this->offer = new CaseOffer($this->offer->actions, accept: false);
    $id = ($this->edit)(['total' => '130']);
    expect($keys())->toBe(['recheck', 'request_correction', 'correction_entered', 'restore_local'])
        ->and(fn () => $this->reviews->resolveWith($id, 'accept', 'm', ''))->toThrow(ReviewException::class);

    $this->source->invoices['2'] = $this->source->orders['43'] = afinaInvoice();
    $this->source->links['2'] = '43';
    $this->source->unreadable = ['2' => Unavailable::FORBIDDEN];
    $this->poller->recheck(afinaZohoInvoice('2'));
    expect(array_column($this->reviews->open(1)[1]->toArray()['actions'], 'key'))->toBe(['recheck', 'request_correction']);
});

it('offers only another reading when the connector fails to say, and the other sources go on', function () {
    ($this->edit)(['total' => '130']);
    $this->source->offer = static fn () => throw new RuntimeException('Jana');
    $item = $this->reviews->open(1)[0];

    expect(array_column($item->toArray()['actions'], 'key'))->toBe(['recheck'])->and($item->consequence)->toContain('could not say')
        ->and(fn () => $this->reviews->resolveWith($item->id, 'accept', 'm', ''))->toThrow(ReviewException::class);
});

it('records a note once, keeps the case open and lets no write rely on it', function () {
    $id = ($this->edit)(['total' => '130']);
    ($this->as)(Permissions::MANAGE);
    ($this->send)($id, 'request_correction', ['evidence' => 'mail of 2027-01-19']);
    $decided = fn () => $this->queries->history(($this->record)()->id, 'decided');

    expect($this->reviews->openCount())->toBe(1)->and($decided())->toHaveCount(1)->and($decided()[0]['data']['evidence'])->toBe('mail of 2027-01-19')
        ->and($decided()[0]['actor'])->toBe('manager:' . AFINA_MCP_MANAGER)->and(($this->page)())->toContain('Ask for a correction')->toContain('Noted on 2027-01-20');

    // The same form again, and another tab that was open before the note.
    expect(($this->send)($id, 'request_correction')->getStatusCode())->toBe(409)->and(($this->send)($id, 'accept')->getStatusCode())->toBe(409)->and($decided())->toHaveCount(1)
        ->and(fn () => $this->store->beginWrite($this->id, ($this->record)()->revision, 'op-1', 'request_correction'))->toThrow(ReconciliationException::class, 'writes nothing')
        ->and(fn () => $this->store->beginWrite($this->id, ($this->record)()->revision, 'op-1'))->toThrow(ReconciliationException::class);
});

it('lets the connector write after a decision for it, by who has the permission, and only while the difference is the same', function () {
    $id = ($this->edit)(['total' => '130']);
    ($this->as)(Permissions::MANAGE);
    expect(($this->page)())->toContain('needs the permission afina_refund')->and(($this->send)($id, 'restore_local')->getStatusCode())->toBe(403)->and(($this->record)()->decision)->toBeNull();

    ($this->as)(Permissions::REFUND);
    expect(($this->send)($id, 'restore_local')->getStatusCode())->toBe(403)->and(($this->record)()->decision)->toBeNull();

    // An agent has no more rights than its manager.
    ($this->as)(Permissions::MANAGE);
    $agent = afinaMcpCall(ReviewActTool::class, ['source' => 'reconciliation', 'id' => $id, 'action' => 'restore_local', 'confirm' => true]);
    expect(json_encode($agent))->toContain('afina_refund')->and(($this->record)()->decision)->toBeNull();

    ($this->as)(Permissions::MANAGE, Permissions::REFUND);
    $calls = count($this->source->calls);
    ($this->send)($id, 'restore_local');
    $found = $this->queries->decided('zoho', 'restore_local');

    expect($found)->toHaveCount(1)->and($found[0]->decision['writes'])->toBeTrue()->and($this->reviews->openCount())->toBe(1)
        // Read once again, and nothing else was asked of the connector.
        ->and(array_slice($this->source->calls, $calls))->toBe(['read 1'])
        ->and($this->queries->decided('zoho', 'restore_local', 'c2'))->toBe([])->and($this->queries->decided('zoho', 'request_correction'))->toBe([])
        ->and($this->queries->decided('zoho', 'restore_local', after: $found[0]->decision['id']))->toBe([]);

    $ticket = $this->store->beginWrite($this->id, $found[0]->revision, 'op-1', 'restore_local');
    $this->store->abandonWrite($ticket, 'timeout');
    ($this->edit)(['total' => '140']);
    expect($this->queries->decided('zoho', 'restore_local'))->toBe([])
        ->and(fn () => $this->store->beginWrite($this->id, ($this->record)()->revision, 'op-2', 'restore_local'))->toThrow(ReconciliationException::class);
});

it('closes only on what both sides have right now', function (string $action) {
    $id = ($this->edit)(['total' => '130']);
    $inputs = $action === 'accept' ? [] : ['credit_note' => 'CN-7'];
    ($this->as)(Permissions::MANAGE);

    $this->source->unreadable = ['1' => Unavailable::TIMEOUT];
    expect(($this->send)($id, $action, $inputs)->getStatusCode())->toBe(409)->and($this->reviews->openCount())->toBe(1);

    // Edited since the page was opened, and no poll has seen it yet.
    $this->source->unreadable = [];
    $this->source->invoices['1'] = afinaInvoice(['total' => '150']);
    expect(($this->send)($id, $action, $inputs)->getStatusCode())->toBe(409)->and($this->reviews->openCount())->toBe(1)
        ->and($this->queries->history(($this->record)()->id, 'decided'))->toBe([]);

    $response = ($this->send)($this->reviews->open(1)[0]->id, $action, $inputs);
    expect($response->getStatusCode())->toBe(303)->and($this->reviews->openCount())->toBe(0)
        ->and($this->queries->history(($this->record)()->id, 'decided')[0]['data']['inputs'] ?? [])->toBe($inputs);
})->with(['accept', 'correction_entered']);

it('takes a failed reading back: the same page can be sent once the service answers', function () {
    $id = ($this->edit)(['total' => '130']);
    $this->source->unreadable = ['1' => Unavailable::TIMEOUT];
    expect(fn () => $this->reviews->resolveWith($id, 'accept', 'm', ''))->toThrow(ReviewException::class);
    $this->source->unreadable = [];
    $this->reviews->resolveWith($id, 'accept', 'm', '');
    expect($this->reviews->openCount())->toBe(0);
});

it('asks again after an accepted difference is edited, and keeps the evidence of before', function () {
    $evidence = fn () => array_map(static fn (string $table) => DB::table($table)->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all(),
        ['afina_reconciliation_observations', 'afina_reconciliation_baselines', 'afina_reconciliation_log']);
    $id = ($this->edit)(['total' => '130']);
    ($this->as)(Permissions::MANAGE);
    ($this->send)($id, 'correction_entered', ['credit_note' => 'CN-7']);
    $before = $evidence();
    expect($this->reviews->openCount())->toBe(0);

    ($this->edit)(['total' => '99']);
    $after = $evidence();
    expect($this->reviews->openCount())->toBe(1);

    foreach ($before as $i => $rows) {
        expect(array_slice($after[$i], 0, count($rows)))->toBe($rows);
    }

    expect(($this->case)())->toContain('correction_entered')->toContain('CN-7')->toContain('As agreed')->toContain('130')->toContain('99');
});

it('refuses an input that would be stored masked, and an undeclared one', function () {
    $id = ($this->edit)(['total' => '130']);
    ($this->as)(Permissions::MANAGE);

    expect(($this->send)($id, 'correction_entered', ['credit_note' => 'password=hunter2'])->getStatusCode())->toBe(409)
        ->and(($this->send)($id, 'correction_entered', ['credit_note' => 'CN-7', 'effect' => 'write'])->getStatusCode())->toBe(422)
        ->and($this->reviews->openCount())->toBe(1);
});

it('compares the lines one by one', function () {
    $second = ['sku' => 'MUG', 'unit_net' => '10'];
    $this->source->orders['42'] = afinaInvoice(['lines' => [afinaLine(), afinaLine(), afinaLine($second)]]);
    $this->source->invoices['1'] = afinaInvoice(['lines' => [afinaLine(), afinaLine(), afinaLine($second)]]);
    $this->poller->recheck($this->id);
    ($this->edit)(['lines' => [afinaLine(), afinaLine(['unit_net' => '120', 'tax_rate' => '0', 'tax_code' => 'Z']), ['sku' => 'FEE', 'qty' => '7', 'unit_net' => '3', 'tax_rate' => '5', 'tax_code' => 'R', 'account' => '9']]]);
    $lines = array_column($this->reviews->reviewCase($this->reviews->open(1)[0]->id)->fields, null, 'field')['lines'];
    $rows = array_column($lines['rows'], null, 'status');

    expect($lines['same_rows'])->toBe(1)->and($lines['rows'])->toHaveCount(3)
        ->and($rows['changed']['cells']['unit_net'])->toBe(['status' => 'changed', 'local' => '100', 'external' => '120', 'agreed_local' => '100', 'agreed_external' => '100'])
        ->and($rows['changed']['cells']['sku']['status'])->toBe('same')
        ->and($rows['only_local']['cells']['sku']['local'])->toBe('MUG')->and($rows['only_local']['cells']['sku']['agreed_external'])->toBe('MUG')
        ->and($rows['only_external']['cells']['sku']['external'])->toBe('FEE');
});

it('never shows an unread line value or side as equal, removed or empty', function () {
    $schema = new EntitySchema([FieldSpec::rows('lines', [FieldSpec::text('sku', clear: true), FieldSpec::decimal('qty'), FieldSpec::text('name')])]);
    $field = $schema->fields['lines'];
    $side = static fn (mixed $lines) => afinaValues()->snapshot($schema, Observation::present(['lines' => $lines]))->value($field);
    $line = ['sku' => 'A', 'qty' => '1', 'name' => 'Jana'];
    $of = static fn (mixed $a, mixed $b) => RowDiff::of($field, ['local' => $side($a), 'external' => $side($b), 'agreed_local' => null, 'agreed_external' => null]);

    expect($of([$line], [['qty' => new Unavailable()] + $line])['rows'][0]['status'])->toBe('unknown')
        ->and($of([$line], new Unavailable(Unavailable::TIMEOUT))['rows'][0]['status'])->toBe('unknown')
        ->and($of([$line], [])['rows'][0]['status'])->toBe('only_local')
        ->and($of([$line], [['name' => 'Eva'] + $line])['rows'][0]['cells']['name'])->toMatchArray(['status' => 'changed', 'local' => '********', 'external' => '********'])
        ->and($of([$line, $line], [$line, $line]))->toBe(['rows' => [], 'same_rows' => 2, 'more_rows' => 0]);

    // Far more lines than are matched by likeness: none is lost.
    $many = static fn (string $qty) => array_map(static fn (int $n) => ['sku' => "S{$n}", 'qty' => $qty, 'name' => 'x'], range(1, 150));
    $diff = $of($many('1'), $many('2'));
    expect(count($diff['rows']) + $diff['more_rows'])->toBe(200)->and($diff['same_rows'])->toBe(0);
});

it('shows reasons to who may decide, and personal values only on request to who may see them', function () {
    $id = ($this->edit)(['customer' => 'Jana Novakova']);
    ($this->as)(Permissions::MANAGE);
    ($this->send)($id, 'request_correction', ['evidence' => 'call with the accountant']);
    expect(($this->case)())->toContain('As agreed')->toContain('call with the accountant')->not->toContain('Show personal values')->not->toContain('Jana');

    $personal = fn () => afinaManagerPost('reviewPersonal', ['source' => 'reconciliation', 'case' => $this->reviews->open(1)[0]->id]);
    expect($personal()->getStatusCode())->toBe(403)->and((string) $personal()->getContent())->not->toContain('Jana');

    ($this->as)();
    expect(($this->case)())->toContain('request_correction')->not->toContain('As agreed')->not->toContain('call with the accountant')->not->toContain('Read both sides again</button>');

    ($this->as)(Permissions::DOCUMENTS);
    expect(($this->case)())->toContain('Show personal values')->not->toContain('Jana');
    $rows = DB::table('afina_reconciliation_observations')->count();
    expect((string) $personal()->getContent())->toContain('Jana Novakova')->toContain('Test Buyer')->and(DB::table('afina_reconciliation_observations')->count())->toBe($rows)
        ->and(json_encode(DB::table('afina_reconciliation_observations')->get()))->not->toContain('Jana')
        ->and(json_encode(afinaMcpOps()->reviewsForAgent([])))->not->toContain('Jana');

    $this->source->invoices['1'] = afinaInvoice(['customer' => 'Eva Mala']);
    expect((string) $personal()->getContent())->toContain('Eva Mala')->toContain('not any more as this review says');
    $this->source->unreadable = ['1' => 'throw'];
    expect((string) $personal()->getContent())->toContain('could not be read now')->not->toContain('Eva');
});

it('shows fields whose name only sounds like a credential, and an empty value apart from none', function () {
    $this->source->other = new EntitySchema([
        FieldSpec::text('note', clear: true),
        FieldSpec::rows('taxes', [FieldSpec::text('tax_authority', clear: true), FieldSpec::decimal('amount')]),
    ]);
    $side = static fn (string $amount, ?string $note) => ['note' => $note, 'taxes' => [['tax_authority' => 'CZ-FU', 'amount' => $amount]]];
    $this->id = afinaZohoInvoice('5');
    $this->source->links['5'] = '45';
    $this->source->orders['45'] = $side('1', null);
    $this->source->invoices['5'] = $side('2', 'x');
    $this->poller->recheck($this->id);
    ($this->as)();

    expect(($this->case)())->toContain('tax_authority')->toContain('CZ-FU')->toContain('(empty)')->toContain('<td>-</td>');
});

it('goes back to the list when the case is closed', function () {
    $id = ($this->edit)(['total' => '130']);
    $this->reviews->resolveWith($id, 'accept', 'm', '');
    ($this->as)();
    expect((string) afinaManagerGet(['tab' => 'reviews', 'source' => 'reconciliation', 'case' => $id])->getContent())->toContain('That review is closed')
        ->and($this->reviews->find('1'))->toBeNull();
});

it('refuses a decision or link that is not safe to offer', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'a taken key' => [fn () => CaseAction::note('accept', 'x')],
    'a key decide() refuses' => [fn () => CaseAction::note('Restore-Local', 'x')],
    'a write that does not say what follows' => [fn () => CaseAction::write('restore', 'x', '', Permissions::MANAGE)],
    'a settlement that does not' => [fn () => CaseAction::settle('agree', 'x', ' ')],
    'a long input' => [fn () => CaseAction::note('note', 'x', inputs: [new ReviewActionInput('a', 'text', 'x', maxLength: 501)])],
    'the same decision twice' => [fn () => new CaseOffer([CaseAction::note('a1', 'x'), CaseAction::note('a1', 'y')])],
    'no real deadline' => [fn () => new CaseOffer(deadline: '2027-02-30')],
    'a script' => [fn () => new ReviewLink('x', 'javascript:alert(1)')],
    'a module path' => [fn () => new ReviewLink('x', '//evil.example.com')],
    'credentials' => [fn () => new ReviewLink('x', 'https://a:b@example.com')],
    'a token' => [fn () => new ReviewLink('x', 'https://example.com/?access_token=abc')],
    'a token in the fragment' => [fn () => new ReviewLink('x', 'https://example.com/#/a?token=abc')],
]);
