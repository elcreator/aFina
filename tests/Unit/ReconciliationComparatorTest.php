<?php

require_once __DIR__ . '/../reconciliation.php';

use Elcreator\aFina\Reconciliation\Classification as C;
use Elcreator\aFina\Reconciliation\Comparator;
use Elcreator\aFina\Reconciliation\DeletionEvidence;
use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aFina\Reconciliation\Values;
use Elcreator\aFina\Security\Crypt;

/** @param array<string, mixed>|Observation $local */
function afinaCompare(array|Observation $local, array|Observation $external, array|Observation|null $agreedLocal = null, array|Observation|null $agreedExternal = null, ?EntitySchema $schema = null)
{
    $schema ??= afinaInvoiceSchema();
    $values = afinaValues();
    $snap = static fn (array|Observation|null $side) => $side === null ? null : $values->snapshot($schema, is_array($side) ? Observation::present($side) : $side);

    return Comparator::compare($schema, $snap($local), $snap($external), $snap($agreedLocal), $snap($agreedExternal ?? $agreedLocal));
}

it('classifies by which side moved away from the agreed pair', function (array $local, array $external, string $expected) {
    $agreed = afinaInvoice();

    expect(afinaCompare($local + $agreed, $external + $agreed, $agreed)->classification)->toBe($expected);
})->with([
    'neither' => [[], [], C::UNCHANGED],
    'both to the same' => [['total' => '130'], ['total' => '130.00'], C::CONVERGED],
    'the shop' => [['total' => '130'], [], C::LOCAL_ONLY],
    'the service' => [[], ['total' => '130'], C::EXTERNAL_ONLY],
    'both' => [['total' => '130'], ['total' => '140'], C::CONFLICTING],
    'both, in different fields' => [['total' => '130'], ['currency' => 'CZK'], C::CONFLICTING],
    'a value nobody can read' => [[], ['total' => new Unavailable()], C::UNKNOWN],
    'the shop, while the other side cannot be read' => [['total' => '130'], ['total' => new Unavailable()], C::UNKNOWN],
]);

it('finds a tax change at an equal total', function () {
    $agreed = afinaInvoice();
    $found = afinaCompare($agreed, ['lines' => [afinaLine(['unit_net' => '120', 'tax_rate' => '0', 'tax_code' => 'EXEMPT'])]] + $agreed, $agreed);

    expect($found->classification)->toBe(C::EXTERNAL_ONLY)->and($found->undecided())->toBe(['lines'])->and($found->writable())->toBeFalse();
});

it('keeps an accepted difference agreed and sees only what is new', function () {
    $local = afinaInvoice();
    $external = ['total' => '119.99'] + $local;

    expect(afinaCompare($local, $external, $local, $external)->classification)->toBe(C::UNCHANGED)
        ->and(afinaCompare($local, ['total' => '118'] + $local, $local, $external)->classification)->toBe(C::EXTERNAL_ONLY)
        // repaired in the service: equal again, whoever moved
        ->and(afinaCompare($local, $local, $local, $external)->classification)->toBe(C::CONVERGED);
});

it('does not say who changed without a baseline', function () {
    $local = afinaInvoice();
    $same = afinaCompare($local, $local);
    $differs = afinaCompare($local, ['total' => '130'] + $local);

    expect($same->classification)->toBe(C::CONVERGED)
        ->and($differs->classification)->toBe(C::UNKNOWN)
        ->and($differs->undecided())->toBe(['total'])
        ->and($differs->needsDecision())->toBeTrue();
});

it('keeps status and balance apart from the content', function () {
    $agreed = afinaInvoice();
    $sent = afinaCompare($agreed, ['status' => 'sent', 'balance' => '20'] + $agreed, $agreed);

    expect($sent->of(FieldSpec::CONTENT))->toBe(C::UNCHANGED)
        ->and($sent->of(FieldSpec::STATUS))->toBe(C::EXTERNAL_ONLY)
        ->and($sent->of(FieldSpec::BALANCE))->toBe(C::EXTERNAL_ONLY)
        // the service owns both
        ->and($sent->needsDecision())->toBeFalse()->and($sent->writable())->toBeTrue();

    // A payment there and an edit here are no conflict.
    $both = afinaCompare(['total' => '130'] + $agreed, ['balance' => '20'] + $agreed, $agreed);
    expect($both->classification)->toBe(C::LOCAL_ONLY)->and($both->writable())->toBeTrue();

    // A void is what the shop decides about.
    expect(afinaCompare($agreed, ['voided' => true] + $agreed, $agreed)->needsDecision())->toBeTrue();
});

it('needs evidence for a deletion and takes nothing else for one', function () {
    $agreed = afinaInvoice();
    $deleted = Observation::deleted(DeletionEvidence::notFoundById('GET /organizations/1'));

    expect(afinaCompare($agreed, $deleted, $agreed)->classification)->toBe(C::MISSING)
        ->and(afinaCompare($agreed, $deleted, $agreed)->missing)->toBe(['external'])
        // also the first time, and when the other side cannot be read
        ->and(afinaCompare($agreed, $deleted)->classification)->toBe(C::MISSING)
        ->and(afinaCompare(Observation::unavailable(Unavailable::ERROR), $deleted, $agreed)->classification)->toBe(C::MISSING)
        ->and(afinaCompare($deleted, $agreed, $agreed)->missing)->toBe(['local'])
        ->and(afinaCompare($deleted, $deleted, $agreed)->classification)->toBe(C::CONVERGED)
        // agreed on
        ->and(afinaCompare($agreed, $deleted, $agreed, $deleted)->classification)->toBe(C::UNCHANGED)
        ->and(afinaCompare(['total' => '1'] + $agreed, $deleted, $agreed, $deleted)->classification)->toBe(C::LOCAL_ONLY);

    $back = afinaCompare($agreed, $agreed, $agreed, $deleted);
    expect($back->classification)->toBe(C::EXTERNAL_ONLY)->and($back->restored)->toBe(['external'])->and($back->needsDecision())->toBeTrue();

    foreach (Unavailable::REASONS as $reason) {
        expect(afinaCompare($agreed, Observation::unavailable($reason), $agreed)->classification)->toBe(C::UNKNOWN);
    }

    expect(fn () => DeletionEvidence::notFoundById(' '))->toThrow(InvalidArgumentException::class);
});

it('reads decimals and the order of rows as the same, and keeps duplicate rows', function () {
    $agreed = ['lines' => [afinaLine(['sku' => 'A']), afinaLine(['sku' => 'B']), afinaLine(['sku' => 'B'])]] + afinaInvoice();
    $lines = static fn (array ...$rows) => afinaCompare($agreed, ['lines' => $rows] + $agreed, $agreed)->classification;

    expect($lines(afinaLine(['sku' => 'B', 'qty' => '1.000']), afinaLine(['sku' => 'A', 'unit_net' => '+100.0']), afinaLine(['sku' => 'B'])))->toBe(C::UNCHANGED)
        ->and($lines(afinaLine(['sku' => 'A']), afinaLine(['sku' => 'B'])))->toBe(C::EXTERNAL_ONLY)
        ->and($lines(afinaLine(['sku' => 'A']), afinaLine(['sku' => 'A']), afinaLine(['sku' => 'B'])))->toBe(C::EXTERNAL_ONLY);
});

it('sees tax codes swapped between two lines', function () {
    $agreed = ['lines' => [afinaLine(['sku' => 'A', 'tax_code' => 'X']), afinaLine(['sku' => 'B', 'tax_code' => 'Y'])]] + afinaInvoice();
    $swapped = ['lines' => [afinaLine(['sku' => 'A', 'tax_code' => 'Y']), afinaLine(['sku' => 'B', 'tax_code' => 'X'])]] + $agreed;

    expect(afinaCompare($agreed, $swapped, $agreed)->classification)->toBe(C::EXTERNAL_ONLY);
});

it('names an optional field or column it could not compare, and a difference in what is known all the same', function () {
    $agreed = afinaInvoice();
    $without = static function (array $line): array {
        unset($line['account']);

        return $line;
    };
    $found = afinaCompare($agreed, ['lines' => [$without(afinaLine())], 'note' => new Unavailable(Unavailable::NOT_EXPOSED)] + $agreed, $agreed);

    expect($found->classification)->toBe(C::UNCHANGED)->and($found->unverified())->toBe(['lines.account', 'note'])->and($found->unknown())->toBe([])
        ->and(afinaCompare($agreed, ['lines' => [$without(afinaLine(['qty' => 2]))]] + $agreed, $agreed)->classification)->toBe(C::EXTERNAL_ONLY);

    // A required column is another matter.
    $line = afinaLine();
    unset($line['tax_code']);
    expect(afinaCompare($agreed, ['lines' => [$line]] + $agreed, $agreed)->unknown())->toBe(['lines']);
});

it('asks about an optional column that shows a difference the first time it is readable', function () {
    $local = afinaInvoice();
    $line = afinaLine();
    unset($line['account']);
    $agreedExternal = ['lines' => [$line]] + $local;
    $now = ['lines' => [afinaLine(['account' => '999'])]] + $local;

    $found = afinaCompare($local, $now, $local, $agreedExternal);
    expect($found->classification)->toBe(C::UNKNOWN)->and($found->undecided())->toBe(['lines'])
        ->and(afinaCompare($local, $local, $local, $agreedExternal)->writable())->toBeTrue();
});

it('does not compare a field with what another version of it stored', function () {
    $old = new EntitySchema([FieldSpec::text('tax', clear: true), FieldSpec::decimal('total')]);
    $new = new EntitySchema([FieldSpec::text('tax', clear: true, version: 2), FieldSpec::decimal('total')]);
    $agreed = afinaValues()->snapshot($old, Observation::present(['tax' => 'S', 'total' => '1']));
    $now = static fn (string $tax) => afinaValues()->snapshot($new, Observation::present(['tax' => $tax, 'total' => '1']));

    expect(Comparator::compare($new, $now('standard'), $now('standard'), $agreed, $agreed)->classification)->toBe(C::CONVERGED)
        ->and(Comparator::compare($new, $now('standard'), $now('zero'), $agreed, $agreed)->undecided())->toBe(['tax']);
});

it('hides personal texts, compares them all the same and survives a new key', function () {
    $schema = afinaInvoiceSchema();
    [$one, $two] = [Crypt::generateKey(), Crypt::generateKey()];
    $with = static fn (Crypt $crypt, string $name) => (new Values(static fn () => $crypt))->snapshot($schema, Observation::present(['customer' => $name] + afinaInvoice()));
    $agreed = $with(new Crypt($one), 'Jana Nováková');
    $compare = static fn ($now) => Comparator::compare($schema, $agreed, $now, $agreed, $agreed);

    expect(json_encode($agreed->toArray(), JSON_UNESCAPED_UNICODE))->not->toContain('Jana')->not->toContain(hash('sha256', 'Jana Nováková'))
        ->and($compare($with(new Crypt($two, [$one]), 'Jana Nováková'))->classification)->toBe(C::UNCHANGED)
        ->and($compare($with(new Crypt($two, [$one]), 'Eva Nováková'))->classification)->toBe(C::EXTERNAL_ONLY)
        // The old key is gone: nobody can say, and it is not called a change.
        ->and($compare($with(new Crypt($two), 'Jana Nováková'))->fields['customer']->externalChanged)->toBeFalse()
        ->and($compare($with(new Crypt($two), 'Jana Nováková'))->classification)->toBe(C::UNKNOWN);
});

it('hides a clear text that looks like a credential', function () {
    $schema = new EntitySchema([FieldSpec::text('note', clear: true)]);
    $stored = afinaValues()->snapshot($schema, Observation::present(['note' => 'password: hunter2']));

    expect(json_encode($stored->toArray()))->not->toContain('hunter2');
});

it('refuses floats, unknown fields and values of another type without repeating them', function (array $fields) {
    try {
        afinaValues()->snapshot(afinaInvoiceSchema(), Observation::present($fields));
        $this->fail('Accepted.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->not->toContain('Jana');
    }
})->with([[['total' => 120.0]], [['iban' => 'Jana']], [['total' => 'Jana']], [['issue_date' => '2026-02-30']], [['lines' => [['name' => 'Jana']]]]]);
