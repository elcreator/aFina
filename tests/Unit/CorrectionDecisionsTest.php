<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\CorrectionAdmin;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot());
    afinaDecisionSetup($this);
    $this->money = static fn (): array => array_map(static fn (string $t) => DB::table($t)->count(), ['afina_refunds', 'afina_refund_requests', 'afina_operations', 'afina_events', 'afina_transactions']);
    $this->admin = static function (array $permissions = [Permissions::VIEW, Permissions::REFUND], string $channel = Access::MANAGER): CorrectionAdmin {
        afinaMcpAs(AFINA_MCP_MANAGER, $permissions);

        return (new Operations(Container::getInstance(), Access::current($channel)))->correctionAdmin();
    };
    $this->page = static function (array $permissions = [Permissions::VIEW, Permissions::REFUND]): string {
        afinaMcpAs(AFINA_MCP_MANAGER, $permissions);

        return (string) afinaManagerGet(['tab' => 'documents', 'number' => 'FA-2027-0001'])->getContent();
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

/** An issued invoice of order 42 over 123.00, paid in full, and what the tests ask of it. */
function afinaDecisionSetup(object $test): void
{
    $test->invoice = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $test->ledger = new CorrectionLedger();
    $test->decisions = new CorrectionDecisions();
    $test->payment = DB::table('afina_payments')->insertGetId([
        'uuid' => (string) Str::uuid(), 'connection_id' => (string) Str::uuid(), 'provider' => 'mock', 'environment' => 'test',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => '42', 'context' => '{}',
        'amount_minor' => 12300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300,
        'create_operation_key' => 'checkout:' . Str::uuid(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $test->duties = fn (): array => array_map(static fn (CorrectionDuty $d) => [$d->kind, $d->amountMinor, $d->code], (new CorrectionQueries())->position($test->invoice)->duties);
    $test->seen = fn (string $id): string => $test->decisions->options($test->invoice)[$id]['seen'] ?? 'gone';
    $test->find = fn (string $id): CorrectionRecord => (new CorrectionQueries())->find($id);
}

function afinaDecisionRefund(int $paymentId, int $amount, string $status = 'confirmed'): string
{
    $uuid = (string) Str::uuid();
    DB::table('afina_refunds')->insert(['uuid' => $uuid, 'payment_id' => $paymentId, 'parent_fact_id' => (string) Str::uuid(), 'amount_minor' => $amount,
        'currency' => 'EUR', 'status' => $status, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    $status === 'confirmed' && DB::table('afina_payments')->where('id', $paymentId)->increment('refunded_minor', $amount);

    return $uuid;
}

function afinaDecisionNote(string $invoiceId, string $externalId, int $base, int $vat, mixed ...$override): string
{
    return afinaDocRegistry()->record(afinaDocInvoice(...$override + [
        'kind' => LegalDocument::CREDIT_NOTE, 'externalId' => $externalId, 'series' => 'DB', 'number' => 'DB-' . $externalId,
        'totals' => new DocumentTotals(new Money($base + $vat, 'EUR'), new Money($base, 'EUR'), new Money($vat, 'EUR'),
            [['rate' => '23', 'base_minor' => $base, 'vat_minor' => $vat, 'category' => 'S']]),
        'links' => [DocumentLink::order('scommerce', '42'), DocumentLink::document($invoiceId, 'corrects')],
    ]))->document->id;
}

function afinaDecisionCredit(object $test, string $key, int $base, int $vat, mixed ...$more): Correction
{
    return new Correction($test->invoice, 'efaktura', $key, 'EUR', [new CorrectionLine('23', -$base, -$vat, 'S')], ...$more);
}

/** The stable code of a refusal, or `accepted`. */
function afinaDecisionRefused(Closure $call): string
{
    try {
        $call();
    } catch (CorrectionException $e) {
        return $e->reason;
    } catch (AdminFailure $e) {
        return $e->extra['refusal'] ?? $e->error;
    }

    return 'accepted';
}

it('settles a credit with a refund made through aFina, which moves no money', function () {
    $refund = afinaDecisionRefund($this->payment, 3000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $before = ($this->money)();
    $done = ($this->admin)()->settle(['correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'refund', 'refund' => $refund, 'confirm' => '1']);
    $settlement = ($this->find)($credit->id)->settlements[0];

    expect($done['settlement'])->toMatchArray(['kind' => Settlement::REFUND, 'amount_minor' => 3000])
        ->and([$settlement->ref, $settlement->amountMinor, $settlement->actor])->toBe([$refund, 3000, 'manager:5'])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 1920, null]])
        ->and(($this->money)())->toBe($before)
        // The reason was left out: NULL, never a filler.
        ->and($this->decisions->history([$credit->id])[$credit->id])->toHaveCount(1)
        ->and($this->decisions->history([$credit->id])[$credit->id][0])->toMatchArray(['action' => 'settle', 'amount_minor' => 3000, 'note' => null, 'actor' => 'manager:5'])
        // The refund is used up: it is offered no more.
        ->and($this->decisions->options($this->invoice)[$credit->id]['settle']['refunds'])->toBe([]);
});

it('offers what the standing corrections left of a confirmed refund, and settles a second part under its own ref', function () {
    $refund = afinaDecisionRefund($this->payment, 6000);
    afinaDecisionRefund($this->payment, 500, 'pending');
    $first = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $second = $this->ledger->record(afinaDecisionCredit($this, 'cn-2', 2000, 460));
    $this->ledger->settle($first->id, new Settlement(Settlement::REFUND, $refund, 4000, 'EUR'));
    $offered = static fn (array $options): array => array_map(static fn (array $r) => [$r['id'], $r['left_minor'], $r['settles_minor']], $options['settle']['refunds']);
    $options = $this->decisions->options($this->invoice);
    $this->decisions->settleWithRefund($first->id, $refund, $options[$first->id]['seen'], 'manager:7');

    expect($offered($options[$first->id]))->toBe([[$refund, 2000, 920]])
        ->and($offered($options[$second->id]))->toBe([[$refund, 2000, 2000]])
        ->and(array_map(static fn ($s) => [$s->ref, $s->amountMinor], ($this->find)($first->id)->settlements))->toBe([[$refund, 4000], [$refund . '#2', 920]])
        ->and($offered($this->decisions->options($this->invoice)[$second->id]))->toBe([[$refund, 1080, 1080]]);
});

it('settles a credit with money returned elsewhere, with a day and evidence, up to what is open', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $args = fn (array $more = []): array => $more + ['correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'outside', 'amount' => '20.00',
        'settled_on' => '2027-01-14', 'evidence' => 'Statement 1/2027, line 4', 'reason' => 'agreed by phone', 'confirm' => '1'];
    $admin = ($this->admin)();

    expect(afinaDecisionRefused(fn () => $admin->settle($args(['amount' => '49.21']))))->toBe('exceeds_settleable')
        ->and(fn () => $admin->settle($args(['amount' => '0'])))->toThrow(AdminFailure::class, 'above zero')
        ->and(fn () => $admin->settle($args(['amount' => '1.234'])))->toThrow(AdminFailure::class, 'above zero')
        ->and(fn () => $admin->settle($args(['settled_on' => '2027-02-30'])))->toThrow(AdminFailure::class, 'YYYY-MM-DD')
        ->and(fn () => $admin->settle($args(['evidence' => ' '])))->toThrow(AdminFailure::class, 'evidence is required')
        ->and(fn () => $admin->settle($args(['with' => 'cash'])))->toThrow(AdminFailure::class, 'one of')
        ->and(fn () => $admin->settle($args(['confirm' => ''])))->toThrow(AdminFailure::class, 'Confirm')
        ->and(($this->find)($credit->id)->settlements)->toBe([]);

    $admin->settle($args());
    $settlement = ($this->find)($credit->id)->settlements[0];

    expect([$settlement->kind, $settlement->amountMinor, $settlement->settledOn, $settlement->evidence, $settlement->actor])
        ->toBe([Settlement::EXTERNAL_REFUND, 2000, '2027-01-14', 'Statement 1/2027, line 4', 'manager:5'])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2920, null]])
        // The same proof again would count one refund twice.
        ->and(afinaDecisionRefused(fn () => $admin->settle($args())))->toBe('already_recorded')
        ->and($this->decisions->history([$credit->id])[$credit->id])->toHaveCount(1);
});

it('applies a credit to what its own unpaid document had open, and offers it only then', function () {
    $paid = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));

    expect($this->decisions->options($this->invoice)[$paid->id]['settle']['applies_minor'])->toBe(0)
        ->and(afinaDecisionRefused(fn () => $this->decisions->applyToDocument($paid->id, ($this->seen)($paid->id), 'manager:7')))->toBe('exceeds_open');

    DB::table('afina_payments')->update(['captured_minor' => 10000]);
    ($this->admin)()->settle(['correction' => $paid->id, 'seen' => ($this->seen)($paid->id), 'with' => 'applied', 'confirm' => '1']);

    expect(array_map(static fn ($s) => [$s->kind, $s->ref, $s->amountMinor], ($this->find)($paid->id)->settlements))->toBe([[Settlement::APPLIED, $this->invoice, 2300]])
        ->and(($this->duties)())->toBe([[CorrectionDuty::SETTLE, 2620, null]]);
});

it('records a blocked reservation as issued by hand, by the number of the document aFina holds', function () {
    // The package named itself on its reservation: the person who issued it by hand is recorded all the same.
    $reserved = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 2000, 460, actor: 'efaktura', evidence: 'queue 9'));
    $this->ledger->block($reserved->id, 'second_correction_unsupported');
    $admin = ($this->admin)();
    $record = fn (string $number) => $admin->record(['correction' => $reserved->id, 'seen' => ($this->seen)($reserved->id), 'number' => $number,
        'evidence' => 'Issued in the service on 2027-01-15', 'confirm' => '1']);
    afinaDecisionNote($this->invoice, 'other', 100, 23);
    afinaDecisionNote($this->invoice, 'elsewhere', 2000, 460, links: [DocumentLink::order('scommerce', '42')]);

    expect(afinaDecisionRefused(fn () => $record('DB-none')))->toBe('document_unknown')
        ->and(afinaDecisionRefused(fn () => $record('DB-elsewhere')))->toBe('not_linked')
        ->and(afinaDecisionRefused(fn () => $record('DB-other')))->toBe('document_mismatch')
        ->and(($this->find)($reserved->id)->status)->toBe(CorrectionRecord::PENDING);

    $note = afinaDecisionNote($this->invoice, 'cn-hand', 2000, 460);
    $known = array_column($this->decisions->options($this->invoice)[$reserved->id]['record']['documents'], 'number');
    $record('DB-cn-hand');
    $issued = ($this->find)($reserved->id);

    expect($known)->toBe(['DB-other', 'DB-cn-hand'])
        ->and([$issued->status, $issued->route, $issued->documentId, $issued->issuedOn, $issued->blockedCode, $issued->actor, $issued->evidence])
        ->toBe([CorrectionRecord::ISSUED, Correction::EXTERNAL, $note, '2027-01-15', null, 'manager:5', 'Issued in the service on 2027-01-15'])
        ->and($this->decisions->history([$reserved->id])[$reserved->id][0])->toMatchArray(['action' => 'record', 'amount_minor' => 2460, 'actor' => 'manager:5']);
});

it('does not guess between two linked documents with one number', function () {
    $reserved = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 2000, 460));
    $this->ledger->block($reserved->id, 'credit_note_limit');

    foreach (['a', 'b'] as $series) {
        afinaDecisionNote($this->invoice, 'cn-' . $series, 2000, 460, series: $series, number: 'SAME-1');
    }

    expect(afinaDecisionRefused(fn () => $this->decisions->recordIssued($reserved->id, 'SAME-1', 'proof', ($this->seen)($reserved->id), 'manager:7')))->toBe('number_ambiguous');
});

it('records a reserved cancellation when the issuer cancelled the document in place', function () {
    $reserved = $this->ledger->reserve(new Correction($this->invoice, 'efaktura', 'storno-1', 'EUR', relation: Correction::CANCELS));
    $this->ledger->block($reserved->id, 'cancel_unsupported');
    $record = fn () => $this->decisions->recordIssued($reserved->id, 'FA-2027-0001', 'cancelled in the service', ($this->seen)($reserved->id), 'manager:7');

    expect(afinaDecisionRefused($record))->toBe('original_not_cancelled');

    afinaDocRegistry()->transition($this->invoice, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, '2027-01-15T08:00:00.000Z'));

    expect($record()->inPlace())->toBeTrue()
        ->and(($this->find)($reserved->id)->status)->toBe(CorrectionRecord::ISSUED);
});

it('releases a blocked reservation only, with a reason of the list, so its amount can be corrected again', function () {
    $reserved = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 10000, 2300));
    $admin = ($this->admin)();
    $abandon = fn (string $code = 'no_correction_due') => $admin->abandon(['correction' => $reserved->id, 'seen' => ($this->seen)($reserved->id), 'reason_code' => $code,
        'reason' => 'Goodwill, see ticket 17', 'confirm' => '1']);

    expect(afinaDecisionRefused($abandon))->toBe('not_blocked');

    $this->ledger->block($reserved->id, 'credit_note_limit');

    expect(fn () => $abandon('because'))->toThrow(AdminFailure::class, 'reason_code is one of')
        ->and($abandon()['status'])->toBe(CorrectionRecord::ABANDONED)
        ->and(($this->find)($reserved->id)->reasonCode)->toBe('no_correction_due')
        ->and((new CorrectionQueries())->position($this->invoice)->remainingMinor)->toBe(12300)
        ->and(($this->duties)())->toBe([])
        ->and($this->decisions->history([$reserved->id])[$reserved->id][0])->toMatchArray(['action' => 'abandon', 'reason_code' => 'no_correction_due', 'note' => 'Goodwill, see ticket 17', 'actor' => 'manager:5']);
});

it('refuses a decision without afina_refund, and any decision of an agent', function () {
    $refund = afinaDecisionRefund($this->payment, 4920);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $args = ['correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'refund', 'refund' => $refund, 'confirm' => '1'];

    foreach (['settle', 'record', 'abandon'] as $action) {
        expect(afinaDecisionRefused(fn () => ($this->admin)([Permissions::VIEW, Permissions::MANAGE, Permissions::DOCUMENTS])->{$action}($args)))->toBe('forbidden')
            ->and(fn () => ($this->admin)([Permissions::VIEW, Permissions::REFUND], Access::MCP)->{$action}($args))->toThrow(AdminFailure::class, 'Only a person');
    }

    expect(($this->find)($credit->id)->settlements)->toBe([]);
});

it('refuses a decision from a page shown before the correction changed', function () {
    $refund = afinaDecisionRefund($this->payment, 3000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $seen = ($this->seen)($credit->id);
    $this->ledger->settle($credit->id, new Settlement(Settlement::RETAINED, 'balance-42', 1000, 'EUR'));

    expect(afinaDecisionRefused(fn () => $this->decisions->settleWithRefund($credit->id, $refund, $seen, 'manager:7')))->toBe('changed')
        ->and(afinaDecisionRefused(fn () => $this->decisions->settleOutside($credit->id, 100, '2027-01-14', 'proof', $seen, 'manager:7')))->toBe('changed');

    // Another correction of the same order took the refund: the choice shown is no longer there.
    $seen = ($this->seen)($credit->id);
    $other = $this->ledger->record(afinaDecisionCredit($this, 'cn-2', 2000, 460));
    $this->ledger->settle($other->id, new Settlement(Settlement::REFUND, $refund, 2460, 'EUR'));

    expect(afinaDecisionRefused(fn () => $this->decisions->settleWithRefund($credit->id, $refund, $seen, 'manager:7')))->toBe('changed')
        ->and(($this->find)($credit->id)->settledMinor())->toBe(1000)
        ->and($this->decisions->history([$credit->id]))->toBe([])
        ->and(afinaDecisionRefused(fn () => $this->decisions->applyToDocument((string) Str::uuid(), $seen, 'manager:7')))->toBe('correction_unknown');
});

it('records only the first of two people settling the same credit at once', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-decisions');
    afinaDocumentsWire(afinaBoot($file));

    try {
        afinaDecisionSetup($this);
        $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
        $seen = ($this->seen)($credit->id);
        $peer = new CorrectionDecisions(new CorrectionQueries('peer'), null, 'peer');
        $second = static fn () => $peer->settleOutside($credit->id, 2000, '2027-01-14', 'Statement 2', $seen, 'manager:8');
        $raced = null;

        // The second person sends the form while the first decision holds the original and has stored its settlement.
        DB::listen(function ($query) use (&$raced, $second) {
            if ($raced === null && $query->connectionName === 'default' && str_starts_with(strtolower(afinaPlainSql($query->sql)), 'insert into afina_document_correction_settlements')) {
                try {
                    $second();
                    $raced = 'accepted';
                } catch (Throwable $e) {
                    $raced = $e instanceof CorrectionException ? $e->reason : (afinaIsLockTimeout($e) ? 'lock_timeout' : get_class($e) . ': ' . $e->getMessage());
                }
            }
        });

        $this->decisions->settleOutside($credit->id, 2000, '2027-01-14', 'Statement 1', $seen, 'manager:7');

        expect($raced)->toBe('lock_timeout')
            ->and(afinaDecisionRefused($second))->toBe('changed')
            ->and(array_map(static fn ($s) => [$s->ref, $s->actor], ($this->find)($credit->id)->settlements))->toBe([['Statement 1', 'manager:7']])
            ->and($this->decisions->history([$credit->id])[$credit->id])->toHaveCount(1);
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

it('stores a decision of the widest size', function () {
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $actor = 'manager:' . str_repeat('9', 56);
    $this->decisions->settleOutside($credit->id, 100, '2027-01-14', str_repeat('é', 191), ($this->seen)($credit->id), $actor, str_repeat('ab ', 170));
    $stored = $this->decisions->history([$credit->id])[$credit->id][0];

    expect([$stored['evidence'], $stored['actor']])->toBe([str_repeat('é', 191), $actor])
        ->and(mb_strlen($stored['note']))->toBeLessThanOrEqual(500);
});

it('shows corrections and duties to a viewer, evidence with the documents permission, and forms with afina_refund only', function () {
    $refund = afinaDecisionRefund($this->payment, 1000);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    $this->decisions->settleOutside($credit->id, 2000, '2027-01-14', 'Statement 1/2027', ($this->seen)($credit->id), 'manager:7', 'Asked by the shop');
    $blocked = $this->ledger->reserve(afinaDecisionCredit($this, 'refund-9', 1000, 230));
    $this->ledger->block($blocked->id, 'second_correction_unsupported');

    $viewer = ($this->page)([Permissions::VIEW]);
    $reader = ($this->page)([Permissions::VIEW, Permissions::DOCUMENTS]);
    $holder = ($this->page)();

    expect($viewer)->toContain('Corrections and refunds')->toContain('-49.20 EUR')->toContain('Refund outside aFina 20.00 EUR')->toContain('second_correction_unsupported')
        ->toContain('Credit not settled')->toContain('29.20 EUR')->toContain('Money returned without a correction')->toContain('To be issued')
        ->not->toContain('Statement 1/2027')->not->toContain('manager:7')->not->toContain('Asked by the shop')->not->toContain('documents/corrections/')->not->toContain('aFina::global.')
        ->and($reader)->toContain('Statement 1/2027')->toContain('manager:7')->toContain('Asked by the shop')->not->toContain('documents/corrections/')
        ->and($holder)->toContain('documents/corrections/settle')->toContain('documents/corrections/record')->toContain('documents/corrections/abandon')
        ->toContain('id="correction-' . $credit->id . '"')
        ->toContain('<option value="' . $refund . '">')->toContain('of which 29.20 EUR is still open')->toContain('No money moves now')
        ->not->toContain('Statement 1/2027')->not->toContain('aFina::global.');
});

it('shows no corrections on documents without any, nor to agents', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND, Permissions::DOCUMENTS]);
    $rows = static fn (string $channel): array => (new Operations(Container::getInstance(), Access::current($channel)))->documents(['order' => '42'])['documents'];

    expect($rows(Access::MANAGER)[0]['corrections'])->toBeNull()
        ->and(($this->page)())->not->toContain('Corrections and refunds');

    afinaDecisionRefund($this->payment, 1000);
    afinaDecisionNote($this->invoice, 'cn-1', 4000, 920);
    $shown = array_column($rows(Access::MANAGER), 'corrections', 'kind');

    // The refund and the credit note are duties of the invoice, not of the credit note.
    expect(array_column($shown['invoice']['duties'], 'kind'))->toBe([CorrectionDuty::RECORD, CorrectionDuty::CORRECT])
        ->and($shown['credit_note'])->toBeNull()
        ->and($rows(Access::MCP)[0])->not->toHaveKey('corrections');
});

it('decides from the manager page, and shows the tab again with the refusal', function () {
    $refund = afinaDecisionRefund($this->payment, 4920);
    $credit = $this->ledger->record(afinaDecisionCredit($this, 'cn-1', 4000, 920));
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::REFUND]);
    $fields = ['return' => 'tab=documents&number=FA-2027-0001', 'correction' => $credit->id, 'seen' => ($this->seen)($credit->id), 'with' => 'refund', 'refund' => $refund, 'confirm' => '1'];
    $done = afinaManagerPost('correctionSettle', $fields);
    $again = afinaManagerPost('correctionSettle', $fields);

    expect($done->getStatusCode())->toBe(303)
        ->and((string) $done->headers->get('Location'))->toContain('notice=correction_settled')->toContain('number=FA-2027-0001')
        ->and($again->getStatusCode())->toBe(409)
        ->and((string) $again->getContent())->toContain('changed after the page was shown')
        ->and(afinaManagerRoute('POST', '/documents/corrections/settle', $fields + ['_token' => 'wrong'])->getStatusCode())->not->toBe(303)
        ->and(($this->find)($credit->id)->settlements)->toHaveCount(1);
});
