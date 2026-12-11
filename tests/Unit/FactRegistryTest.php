<?php

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Facts\FactCandidate;
use Elcreator\aFina\Facts\FactException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

function afinaCandidate(array $over = []): FactCandidate
{
    $a = $over + [
        'receipt' => 'rcpt-1', 'amount' => 1000, 'currency' => 'EUR', 'account' => 'acme',
        'aliases' => [], 'kind' => 'PaymentCaptured',
    ];

    return new FactCandidate(
        $a['kind'], 'adolibarr', 'dolibarr', $a['account'], 'live', $a['receipt'],
        new Money($a['amount'], $a['currency']), '2026-12-01T10:00:00.000Z',
        aliases: $a['aliases'],
    );
}

beforeEach(function () {
    $this->app = afinaBoot();
    $this->registry = new DatabaseFactRegistry();
});

it('creates a fact once and answers existing for an identical replay', function () {
    $first = $this->registry->record(afinaCandidate());
    $again = $this->registry->record(afinaCandidate());

    expect($first->status)->toBe(CanonicalFactResult::CREATED)
        ->and($first->eventId)->not->toBeNull()
        ->and($again->status)->toBe(CanonicalFactResult::EXISTING)
        ->and($again->factId)->toBe($first->factId)
        ->and($again->eventId)->toBe($first->eventId)
        ->and(DB::table('afina_facts')->count())->toBe(1);
});

it('quarantines the same receipt with a different amount, currency or account', function (array $change, string $field) {
    $first = $this->registry->record(afinaCandidate());
    $clash = $this->registry->record(afinaCandidate($change));

    expect($clash->status)->toBe(CanonicalFactResult::QUARANTINED)
        ->and($clash->eventId)->toBeNull()
        ->and($clash->conflict['fields'])->toContain($field)
        ->and($clash->conflict['against'] ?? null)->toBe($change === ['account' => 'other'] ? null : $first->factId)
        ->and(DB::table('afina_facts')->where('state', 'verified')->count())->toBe(1);
})->with([
    'amount' => [['amount' => 1001], 'amount'],
    'currency' => [['currency' => 'USD'], 'currency'],
]);

it('quarantines a known alias presented under another account', function () {
    $first = $this->registry->record(afinaCandidate(['aliases' => ['psp' => 'tx_9']]));
    $clash = $this->registry->record(afinaCandidate(['receipt' => 'rcpt-2', 'account' => 'other', 'aliases' => ['psp' => 'tx_9']]));

    expect($clash->status)->toBe(CanonicalFactResult::QUARANTINED)
        ->and($clash->conflict['fields'])->toContain('account')
        ->and($clash->conflict['against'])->toBe($first->factId);
});

it('resolves a verified alias to the existing fact and never stores a second accepted one', function () {
    $first = $this->registry->record(afinaCandidate(['aliases' => ['psp' => 'tx_9']]));
    $same = $this->registry->record(afinaCandidate(['receipt' => 'rcpt-2', 'aliases' => ['psp' => 'tx_9']]));
    $wrong = $this->registry->record(afinaCandidate(['receipt' => 'rcpt-3', 'amount' => 5, 'aliases' => ['psp' => 'tx_9']]));

    expect($same->status)->toBe(CanonicalFactResult::EXISTING)
        ->and($same->factId)->toBe($first->factId)
        ->and($wrong->status)->toBe(CanonicalFactResult::QUARANTINED)
        ->and(DB::table('afina_facts')->where('state', 'verified')->count())->toBe(1)
        // The extra receipt id became an alias of the same fact.
        ->and(DB::table('afina_event_aliases')->where('fact_id', $first->factId)->where('alias_value', 'rcpt-2')->count())->toBe(1);
});

it('quarantines a candidate whose aliases name two different facts', function () {
    $this->registry->record(afinaCandidate(['receipt' => 'a', 'aliases' => ['psp' => 'p1']]));
    $this->registry->record(afinaCandidate(['receipt' => 'b', 'aliases' => ['erp' => 'p2']]));
    $result = $this->registry->record(afinaCandidate(['receipt' => 'c', 'aliases' => ['psp' => 'p1', 'erp' => 'p2']]));

    expect($result->status)->toBe(CanonicalFactResult::QUARANTINED);
});

it('stores a repeated conflicting replay once', function () {
    $this->registry->record(afinaCandidate());
    $a = $this->registry->record(afinaCandidate(['amount' => 7]));
    $b = $this->registry->record(afinaCandidate(['amount' => 7]));

    expect($b->factId)->toBe($a->factId)
        ->and(DB::table('afina_facts')->where('state', 'quarantined')->count())->toBe(1);
});

it('treats kind, environment and provider as part of the identity', function () {
    $this->registry->record(afinaCandidate());
    $refund = $this->registry->record(afinaCandidate(['kind' => 'PaymentRefunded', 'amount' => 3]));

    expect($refund->status)->toBe(CanonicalFactResult::CREATED);
});

it('enforces alias and scope uniqueness in the database', function () {
    $first = $this->registry->record(afinaCandidate(['aliases' => ['psp' => 'tx_1']]));
    $row = (array) DB::table('afina_event_aliases')->where('alias_type', 'psp')->first();
    $row['id'] = 'dup-id';

    expect(fn () => DB::table('afina_event_aliases')->insert($row))->toThrow(UniqueConstraintViolationException::class);

    $fact = (array) DB::table('afina_facts')->where('fact_id', $first->factId)->first();
    $fact['fact_id'] = 'dup-fact';

    expect(fn () => DB::table('afina_facts')->insert($fact))->toThrow(UniqueConstraintViolationException::class);
});

it('keeps receipt ids case-sensitive', function () {
    $a = $this->registry->record(afinaCandidate(['receipt' => 'pay_Ab']));
    $b = $this->registry->record(afinaCandidate(['receipt' => 'pay_aB']));

    expect($b->status)->toBe(CanonicalFactResult::CREATED)->and($b->factId)->not->toBe($a->factId);
});

it('rejects malformed candidates', function () {
    expect(fn () => afinaCandidate(['receipt' => '']))->toThrow(FactException::class)
        ->and(fn () => new FactCandidate('K', 'p', 'd', '', 'live', 'r', new Money(10, 'EUR'), 'yesterday'))->toThrow(FactException::class)
        ->and(fn () => new FactCandidate('K', 'p', 'd', '', 'live', 'r', new Money(10, 'EUR'), '2026-12-01T10:00:00.000Z', allocations: [['key' => 'a', 'amount_minor' => 11]]))
        ->toThrow(FactException::class);
});

it('records a new fact and a quarantine without a locking read of fact rows not there yet', function () {
    $statements = afinaLockedStatements();
    $this->registry->record(afinaCandidate(['aliases' => ['charge' => 'ch_1']]));
    $this->registry->record(afinaCandidate(['amount' => 1001]));

    $locked = array_filter($statements->getArrayCopy(), static fn (string $sql) => str_contains($sql, 'for update')
        && str_contains($sql, 'from "afina_facts"'));

    expect(array_values($locked))->toHaveCount(1) // the accepted fact the quarantined replay is compared with
        ->and(DB::table('afina_facts')->count())->toBe(2);
});

it('reads the aliases it attaches with a lock on the retry after a lost race', function () {
    $first = $this->registry->record(afinaCandidate(['aliases' => ['charge' => 'ch_1']]));
    $statements = afinaLockedStatements();

    // The retry record() makes after a unique violation: a plain read there may miss the winner's rows on InnoDB.
    $result = (fn (FactCandidate $c) => $this->attempt($c, true))
        ->call($this->registry, afinaCandidate(['receipt' => 'rcpt-2', 'aliases' => ['charge' => 'ch_1']]));

    $aliasReads = array_filter($statements->getArrayCopy(), static fn (string $sql) => str_starts_with($sql, 'select')
        && str_contains($sql, 'afina_event_aliases'));

    expect($result->status)->toBe(CanonicalFactResult::EXISTING)
        ->and($result->factId)->toBe($first->factId)
        ->and($aliasReads)->not->toBe([])
        ->and(array_filter($aliasReads, static fn (string $sql) => !str_contains($sql, 'for update')))->toBe([])
        ->and(DB::table('afina_event_aliases')->where('fact_id', $first->factId)->count())->toBe(3);
});
