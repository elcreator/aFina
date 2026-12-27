<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerAssignment;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRules;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const AFINA_ISSUER_RULES = [
    ['match' => ['country' => 'SK', 'buyer' => 'business'], 'provider' => 'efaktura'],
    ['match' => ['country' => ['sk', 'CZ']], 'provider' => 'fakturoid'],
    ['provider' => 'zoho'],
];

beforeEach(function () {
    afinaDocumentsBoot();
    $this->three = function (): array {
        $made = afinaIssuers('efaktura', 'fakturoid', 'zoho');
        AfinaIssuerRules::test(...AFINA_ISSUER_RULES);

        return $made;
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

// ---------------------------------------------------------------- without rules

it('gives every order to the only service when there are no rules, whatever the order says or the service accepts', function () {
    [$issuers, $fakes] = afinaIssuers('fakturoid');
    $fakes['fakturoid']->answer = IssuerAnswer::no('it does not matter without rules');

    $decision = $issuers->claim(afinaIssuerOrder(country: 'DE'), 'fakturoid', 'conn-1');
    $stored = $issuers->assignment(afinaIssuerIdentity());

    expect($decision->isMine())->toBeTrue()
        ->and($decision->outcome())->toBeNull()
        ->and($decision)->toMatchObject(['owner' => 'fakturoid', 'connectionId' => 'conn-1', 'rule' => 'only', 'code' => ''])
        ->and($stored)->toMatchObject(['state' => 'assigned', 'provider' => 'fakturoid', 'connectionId' => 'conn-1', 'assignedBy' => 'fakturoid'])
        ->and($stored->claimedAt?->equalTo(Carbon::now()))->toBeTrue();
});

it('gives the order to the only service that issues in the environment when another one is installed but disabled', function () {
    [$issuers, $fakes] = afinaIssuers('fakturoid', 'zoho');
    $fakes['zoho']->issues = false;

    expect($issuers->claim(afinaIssuerOrder(), 'fakturoid')->rule)->toBe('only');
});

it('leaves the order undecided when several services issue and there are no rules: one row, no owner, a park', function () {
    [$issuers] = afinaIssuers('efaktura', 'fakturoid', 'zoho');

    $decisions = array_map(static fn (string $p) => $issuers->claim(afinaIssuerOrder(), $p), ['efaktura', 'fakturoid', 'zoho']);
    $outcome = $decisions[0]->outcome();

    expect(array_unique(array_column($decisions, 'status')))->toBe([IssuerDecision::UNRESOLVED])
        ->and($decisions[0]->code)->toBe('ISSUER_NOT_CHOSEN')
        ->and($decisions[0]->message)->toContain('efaktura, fakturoid, zoho')
        ->and(DB::table('afina_document_issuers')->count())->toBe(1)
        ->and($outcome)->toMatchObject(['kind' => DeliveryOutcome::PARKED, 'code' => 'ISSUER_NOT_CHOSEN', 'remedy' => 'aFina::global.remedy_issuer_not_chosen'])
        ->and(array_map(static fn ($s) => $s->key(), $outcome->wakeOn))
        ->toBe(['scommerce/order/42', 'afina/document_issuer/test:scommerce:order:42', 'afina/document_issuer_rules/test']);
});

it('stores nothing when no service issues, and forgets an undecided order then', function () {
    [$issuers, $fakes] = afinaIssuers('fakturoid', 'zoho');
    $issuers->claim(afinaIssuerOrder(), 'zoho');
    $fakes['fakturoid']->issues = $fakes['zoho']->issues = false;

    expect($issuers->claim(afinaIssuerOrder(), 'zoho')->code)->toBe('ISSUER_NONE')
        ->and(DB::table('afina_document_issuers')->count())->toBe(0);
});

// ---------------------------------------------------------------- rules

it('takes the first matching rule', function (array $order, string $provider, string $rule, ?string $country) {
    [$issuers] = ($this->three)();

    expect($issuers->preview(afinaIssuerOrder(...$order), 'zoho'))->toMatchObject(['owner' => $provider, 'rule' => $rule, 'country' => $country]);
})->with([
    'a Slovak company' => [['buyer' => OrderCustomer::COMPANY], 'efaktura', 'rule:1', 'SK'],
    'a Slovak consumer' => [[], 'fakturoid', 'rule:2', 'SK'],
    'a Czech company' => [['country' => 'CZ', 'buyer' => OrderCustomer::COMPANY], 'fakturoid', 'rule:2', 'CZ'],
    'anyone else' => [['country' => 'DE'], 'zoho', 'rule:3', 'DE'],
    'the payer before the delivery' => [['country' => 'DE', 'shipping' => ['country' => 'CZ']], 'zoho', 'rule:3', 'DE'],
    'the delivery without a payer country' => [['country' => null, 'shipping' => ['country' => 'cz']], 'fakturoid', 'rule:2', 'CZ'],
]);

it('matches on delivery country, currency and domain', function () {
    [$issuers] = afinaIssuers('fakturoid', 'zoho');
    AfinaIssuerRules::test(
        ['match' => ['delivery_country' => '*', 'currency' => 'czk'], 'provider' => 'fakturoid'],
        ['match' => ['domain' => ['Shop.example'], 'currency' => '*'], 'provider' => 'zoho'],
    );
    $ask = static fn (array $order) => $issuers->preview(afinaIssuerOrder(...$order), 'zoho');

    expect($ask(['shipping' => ['country' => 'CZ'], 'currency' => 'CZK'])->rule)->toBe('rule:1')
        ->and($ask(['delivery' => false, 'currency' => 'CZK'])->rule)->toBe('rule:1')
        ->and($ask(['shipping' => ['country' => 'CZ'], 'domain' => 'shop.example'])->rule)->toBe('rule:2')
        ->and($ask(['delivery' => true, 'currency' => 'CZK'])->code)->toBe('ISSUER_NO_COUNTRY')
        ->and($ask(['currency' => 'EUR'])->code)->toBe('ISSUER_FACT_MISSING')
        ->and($ask(['currency' => 'EUR', 'domain' => 'other.example'])->code)->toBe('ISSUER_NO_RULE');
});

it('takes the payer country as the delivery country only of an order that ships nothing', function (array $order, ?string $rule, ?string $code) {
    [$issuers] = afinaIssuers('fakturoid', 'zoho');
    AfinaIssuerRules::test(['match' => ['delivery_country' => 'SK'], 'provider' => 'fakturoid'], ['provider' => 'zoho']);
    $lines = array_map(static fn (bool $ships) => new OrderLine('l' . (int) $ships, 1, 0, 'S', 'S', 'Item', '1', new Money(100, 'EUR'),
        new Money(100, 'EUR'), $ships, false), $order['lines'] ?? []);

    expect($issuers->preview(afinaIssuerOrder(...['lines' => $lines] + $order), 'zoho'))->toMatchObject(['rule' => $rule, 'code' => $code]);
})->with([
    'digital' => [['delivery' => false, 'lines' => [false]], 'rule:1', null],
    'digital, another country' => [['delivery' => false, 'country' => 'DE'], 'rule:2', null],
    'digital with a leftover delivery address' => [['delivery' => false, 'shipping' => ['country' => 'CZ']], 'rule:1', null],
    'digital without a country' => [['delivery' => false, 'country' => null], null, 'ISSUER_NO_COUNTRY'],
    'digital without a payer country, with a leftover delivery address' => [['delivery' => false, 'country' => null, 'shipping' => ['country' => 'SK']], null, 'ISSUER_NO_COUNTRY'],
    'digital with the country by its name' => [['delivery' => false, 'country' => null, 'countryText' => 'Slovensko'], 'rule:1', null],
    'digital with a text that names no country' => [['delivery' => false, 'country' => null, 'countryText' => 'abroad'], null, 'ISSUER_NO_COUNTRY'],
    'digital with two letters that are no country' => [['delivery' => false, 'country' => 'XX'], null, 'ISSUER_NO_COUNTRY'],
    'mixed' => [['delivery' => true, 'shipping' => ['country' => 'CZ'], 'lines' => [true, false]], 'rule:2', null],
    'mixed without a delivery country' => [['delivery' => true, 'lines' => [true, false]], null, 'ISSUER_NO_COUNTRY'],
    'a shipped line added to a digital order' => [['delivery' => false, 'lines' => [false, true]], null, 'ISSUER_NO_COUNTRY'],
    'not known whether it ships' => [['delivery' => null, 'lines' => [false]], null, 'ISSUER_NO_COUNTRY'],
    'not known whether it ships, with a delivery country' => [['delivery' => null, 'country' => 'DE', 'shipping' => ['country' => 'SK']], 'rule:1', null],
]);

it('does not guess a missing country, not even with a rule for everyone after it', function (array $order) {
    [$issuers] = ($this->three)();

    expect($issuers->claim(afinaIssuerOrder(...$order), 'zoho'))->toMatchObject(['status' => 'unresolved', 'code' => 'ISSUER_NO_COUNTRY', 'country' => null]);
})->with([
    'none' => [['country' => null]],
    'free text, though the delivery country is known' => [['country' => null, 'countryText' => 'Congo', 'shipping' => ['country' => 'CZ']]],
]);

it('waits for a person without a country also when no rule looks at it', function () {
    [$issuers] = afinaIssuers('fakturoid', 'zoho');
    AfinaIssuerRules::test(['match' => ['currency' => 'CZK'], 'provider' => 'fakturoid'], ['provider' => 'zoho']);

    expect($issuers->claim(afinaIssuerOrder(country: null), 'zoho')->code)->toBe('ISSUER_NO_COUNTRY')
        ->and($issuers->claim(afinaIssuerOrder('43', country: null, delivery: false), 'zoho')->code)->toBe('ISSUER_NO_COUNTRY');
});

it('goes on to the next matching rule after a no, and to a person after an unclear answer', function () {
    [$issuers, $fakes] = ($this->three)();
    $company = afinaIssuerOrder(buyer: OrderCustomer::COMPANY);

    $fakes['efaktura']->answer = IssuerAnswer::unclear('the buyer has no DIC');
    $unclear = $issuers->preview($company, 'zoho');
    $fakes['efaktura']->answer = IssuerAnswer::no('not a Peppol buyer');
    $next = $issuers->preview($company, 'zoho');
    $fakes['fakturoid']->answer = $fakes['zoho']->answer = IssuerAnswer::no('not here');
    $nobody = $issuers->preview($company, 'zoho');

    expect($unclear->code)->toBe('ISSUER_UNCLEAR')
        ->and($unclear->message)->toContain('the buyer has no DIC')
        ->and($next)->toMatchObject(['owner' => 'fakturoid', 'rule' => 'rule:2'])
        ->and($nobody->code)->toBe('ISSUER_NO_RULE')
        ->and($nobody->message)->toContain('efaktura (rule 1) does not take it: not a Peppol buyer');
});

it('gives the orders a service refuses to the rule after its rule for every order', function (array $match) {
    [$issuers, $fakes] = afinaIssuers('efaktura', 'fakturoid');
    AfinaIssuerRules::test(['match' => $match, 'provider' => 'efaktura'], ['provider' => 'fakturoid']);

    $accepted = $issuers->claim(afinaIssuerOrder('1'), 'fakturoid');
    $fakes['efaktura']->answer = IssuerAnswer::no('not a Peppol buyer');
    $refused = $issuers->claim(afinaIssuerOrder('2'), 'fakturoid');

    expect($issuers->ruleErrors('test'))->toBe([])
        ->and($accepted)->toMatchObject(['owner' => 'efaktura', 'rule' => 'rule:1'])
        ->and($refused)->toMatchObject(['owner' => 'fakturoid', 'rule' => 'rule:2']);
})->with(['no conditions' => [[]], 'any country' => [['country' => '*']]]);

it('does not fall through to another service when the one a rule picks is not connected', function () {
    [$issuers, $fakes] = ($this->three)();
    $fakes['fakturoid']->issues = false;

    expect($issuers->claim(afinaIssuerOrder(), 'zoho'))->toMatchObject(['status' => 'unresolved', 'code' => 'ISSUER_NOT_CONNECTED']);
});

it('refuses a list of rules with any mistake', function (mixed $rules, string $error) {
    $parsed = IssuerRules::fromConfig(is_array($rules) && array_is_list($rules) ? ['test' => $rules] : $rules, 'test', ['fakturoid', 'zoho']);

    expect($parsed->rules)->toBe([])->and(implode('; ', $parsed->errors))->toContain($error);
})->with([
    'unknown field' => [[['match' => ['lang' => 'sk'], 'provider' => 'zoho']], 'unknown field lang'],
    'unknown provider' => [[['provider' => 'efaktura']], 'efaktura is not a service that issues documents here; known: fakturoid, zoho'],
    'no provider' => [[['match' => ['country' => 'SK']]], 'it names no provider'],
    'unknown key' => [[['when' => [], 'provider' => 'zoho']], 'unknown keys when'],
    'the same service after its rule for every order' => [[['match' => ['country' => '*', 'buyer' => ['business', 'consumer']], 'provider' => 'zoho'], ['provider' => 'fakturoid'], ['match' => ['country' => 'SK'], 'provider' => 'zoho']], 'rule 3 never applies, because rule 1 already offers every order to zoho'],
    'the same service after any delivery country' => [[['match' => ['delivery_country' => '*'], 'provider' => 'zoho'], ['provider' => 'zoho']], 'rule 2 never applies, because rule 1 already offers every order to zoho'],
    'a country name' => [[['match' => ['country' => 'Slovakia'], 'provider' => 'zoho']], 'country takes two-letter country codes'],
    'an unknown buyer' => [[['match' => ['buyer' => 'company'], 'provider' => 'zoho']], 'buyer takes business or consumer'],
    'a star beside values' => [[['match' => ['country' => ['*', 'SK']], 'provider' => 'zoho']], 'lists * beside other values'],
    'an empty list' => [[['match' => ['country' => []], 'provider' => 'zoho']], 'country has no value'],
    'a list of conditions' => [[['match' => ['SK'], 'provider' => 'zoho']], 'match is a map of fields'],
    'another environment' => [['prod' => []], 'under live and test, not under prod'],
    'no list' => [['test' => ['match' => [], 'provider' => 'zoho']], 'test is not a list of rules'],
    'no array' => ['zoho', 'the setting is not a list of rules'],
]);

it('issues nothing while the rules have a mistake, except for orders that have an owner', function () {
    [$issuers] = ($this->three)();
    $issuers->claim(afinaIssuerOrder('1'), 'fakturoid');
    AfinaIssuerRules::test(['match' => ['land' => 'SK'], 'provider' => 'fakturoid']);

    expect($issuers->claim(afinaIssuerOrder('1'), 'fakturoid')->isMine())->toBeTrue()
        ->and($issuers->claim(afinaIssuerOrder('2'), 'fakturoid')->code)->toBe('ISSUER_RULES_INVALID')
        ->and($issuers->ruleErrors('test'))->toHaveCount(1)
        ->and($issuers->ruleErrors('live'))->toBe([]);
});

// ---------------------------------------------------------------- the decision stays

it('fixes the owner also when another service asks first, so its skip stays right whatever changes later', function () {
    [$issuers, $fakes] = ($this->three)();

    $skipped = $issuers->claim(afinaIssuerOrder(), 'zoho', 'conn-z');
    AfinaIssuerRules::test(['provider' => 'zoho']);
    $fakes['fakturoid']->issues = false;
    $changed = $issuers->claim(afinaIssuerOrder(country: 'DE'), 'zoho', 'conn-z');
    $owner = $issuers->claim(afinaIssuerOrder(country: 'DE'), 'fakturoid', 'conn-f');

    expect($skipped->outcome())->toMatchObject(['kind' => DeliveryOutcome::SUCCEEDED, 'receipt' => ['skipped' => 'other_issuer', 'issuer' => 'fakturoid']])
        ->and($skipped->connectionId)->toBe('')
        ->and($changed->owner)->toBe('fakturoid')
        ->and($owner)->toMatchObject(['status' => 'mine', 'connectionId' => 'conn-f', 'country' => 'SK'])
        ->and($issuers->claim(afinaIssuerOrder(), 'fakturoid', 'conn-other')->connectionId)->toBe('conn-f');
});

it('keeps test and live, shops, types and ids of different case apart', function () {
    [$issuers] = afinaIssuers('zoho');

    $issuers->claim(afinaIssuerOrder('a1'), 'zoho');
    $issuers->claim(afinaIssuerOrder('A1'), 'zoho');
    $issuers->claim(afinaIssuerOrder('a1', environment: 'live'), 'zoho');
    $issuers->claim(afinaIssuerOrder('a1'), 'zoho', orderType: 'subscription');

    expect(DB::table('afina_document_issuers')->count())->toBe(4)
        ->and($issuers->assignment(afinaIssuerIdentity('a1', 'live'))?->provider)->toBe('zoho')
        ->and($issuers->assignment(new OrderIdentity('test', 'other', 'a1')))->toBeNull();
});

it('gives two workers one owner when the second decides between the read and the write of the first', function () {
    [$issuers, $fakes] = ($this->three)();
    $second = null;
    $fakes['zoho']->meanwhile = function () use (&$second) {
        // The second worker already has the new rules.
        AfinaIssuerRules::test(['provider' => 'zoho']);
        $second = afinaIssuersOn(null)->claim(afinaIssuerOrder(), 'zoho', 'conn-z');
        AfinaIssuerRules::test(...AFINA_ISSUER_RULES);
    };

    $first = $issuers->claim(afinaIssuerOrder(), 'fakturoid', 'conn-f');

    expect($second->isMine())->toBeTrue()
        ->and($first)->toMatchObject(['status' => 'other', 'owner' => 'zoho'])
        ->and(DB::table('afina_document_issuers')->count())->toBe(1)
        ->and($issuers->assignment(afinaIssuerIdentity())->connectionId)->toBe('conn-z');
});

it('does not let a late undecided answer replace the owner another worker stored', function () {
    [$issuers, $fakes] = afinaIssuers('fakturoid', 'zoho');
    $fakes['zoho']->meanwhile = function () {
        AfinaIssuerRules::test(['provider' => 'zoho']);
        afinaIssuersOn(null)->claim(afinaIssuerOrder(), 'zoho');
        AfinaIssuerRules::$rules = [];
    };

    expect($issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['status' => 'other', 'owner' => 'zoho']);
});

it('lets only one of two database sessions store the owner', function () {
    $file = tempnam(sys_get_temp_dir(), 'afina-issuers');
    afinaDocumentsWire(afinaBoot($file));
    [$issuers, $fakes] = ($this->three)();
    $peer = afinaIssuersOn('peer');

    try {
        $fakes['efaktura']->meanwhile = static fn () => $peer->claim(afinaIssuerOrder(), 'zoho');
        $first = $issuers->claim(afinaIssuerOrder(), 'fakturoid');

        // A session that cannot write gets an error, never a decision of its own.
        DB::beginTransaction();
        DB::table('afina_document_issuers')->where('local_id', '42')->update(['updated_at' => Carbon::now()]);
        $refused = null;

        try {
            $peer->claim(afinaIssuerOrder(), 'fakturoid');
        } catch (Illuminate\Database\QueryException $e) {
            $refused = $e;
        }

        DB::rollBack();

        expect($first)->toMatchObject(['status' => 'mine', 'owner' => 'fakturoid'])
            ->and($refused !== null && afinaIsLockTimeout($refused))->toBeTrue()
            ->and(DB::connection('peer')->table('afina_document_issuers')->count())->toBe(1);
    } finally {
        DB::disconnect('peer');
        DB::disconnect();
        @unlink($file);
    }
});

it('refuses a claim in a transaction and by a package that is not registered', function () {
    [$issuers] = afinaIssuers('zoho');

    expect(fn () => DB::transaction(fn () => $issuers->claim(afinaIssuerOrder(), 'zoho')))->toThrow(IssuerException::class, 'outside database transactions')
        ->and(fn () => $issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toThrow(IssuerException::class, 'not registered')
        ->and(DB::table('afina_document_issuers')->count())->toBe(0);
});

it('waits instead of issuing while a package cannot answer', function () {
    [$issuers, $fakes] = afinaIssuers('zoho');
    $fakes['zoho']->meanwhile = static fn () => throw new RuntimeException('secret detail');

    $failed = $issuers->claim(afinaIssuerOrder(), 'zoho');
    $again = $issuers->claim(afinaIssuerOrder(), 'zoho');

    expect($failed->code)->toBe('ISSUER_CHECK_FAILED')
        ->and($failed->message)->not->toContain('secret detail')
        ->and($again->isMine())->toBeTrue();
});

it('previews without storing anything', function () {
    [$issuers] = ($this->three)();

    expect($issuers->preview(afinaIssuerOrder(), 'fakturoid')->isMine())->toBeTrue()
        ->and(DB::table('afina_document_issuers')->count())->toBe(0);
});

// ---------------------------------------------------------------- orders from before

it('gives an order from before the update to the service whose document it has', function (string $kind, ?string $lifecycle, bool $kept) {
    Schema::drop('afina_document_issuers');
    $id = afinaDocRegistry()->record(afinaDocInvoice(kind: $kind, connectionId: 'conn-e'))->document->id;
    $lifecycle === null || afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, $lifecycle));
    [$issuers] = ($this->three)();

    $before = $issuers->claim(afinaIssuerOrder(), 'fakturoid');
    (require afinaPath('database/migrations/2026_12_30_000001_create_afina_document_issuers.php'))->up();
    (require afinaPath('database/migrations/2027_01_20_000001_add_afina_claim_and_receipt_lease_seconds.php'))->up();
    $after = $issuers->claim(afinaIssuerOrder(), 'fakturoid');

    expect($before)->toMatchObject(['status' => 'unresolved', 'code' => 'ISSUER_NOT_READY'])
        ->and($after)->toMatchObject($kept ? ['owner' => 'efaktura', 'rule' => 'document', 'connectionId' => 'conn-e'] : ['owner' => 'fakturoid', 'rule' => 'rule:2'])
        ->and(DB::table('afina_documents')->count())->toBe(1);
})->with([
    'an invoice' => [LegalDocument::INVOICE, null, true],
    'a proforma' => [LegalDocument::ADVANCE_INVOICE, null, true],
    'a cancelled invoice' => [LegalDocument::INVOICE, DocumentStatus::CANCELLED, false],
    'a fiscal receipt' => [LegalDocument::FISCAL_RECEIPT, null, false],
]);

it('takes the connection of the newest document, whatever the public ids of the documents are', function (array $uuids) {
    foreach (['conn-old', 'conn-new'] as $i => $connection) {
        $id = afinaDocRegistry()->record(afinaDocInvoice(connectionId: $connection, externalId: "ef-{$i}", number: "FA-{$i}"))->document->id;
        DB::table('afina_documents')->where('uuid', $id)->update(['uuid' => $uuids[$i]]);
    }

    [$issuers] = ($this->three)();

    expect($issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['owner' => 'efaktura', 'connectionId' => 'conn-new']);
})->with([
    'ascending' => [['00000000-0000-4000-8000-000000000001', 'ffffffff-ffff-4fff-8fff-fffffffffff2']],
    'descending' => [['ffffffff-ffff-4fff-8fff-fffffffffff1', '00000000-0000-4000-8000-000000000002']],
]);

it('gives an order to a service that reports a document or an unfinished creation itself, also a disabled one', function (IssuerHolding $holding) {
    [$issuers, $fakes] = ($this->three)();
    $fakes['zoho']->holdings['42'] = $holding;
    $fakes['zoho']->issues = false;

    expect($issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['owner' => 'zoho', 'rule' => 'document', 'connectionId' => 'conn-z']);
})->with([fn () => IssuerHolding::document('conn-z'), fn () => IssuerHolding::unfinished('conn-z')]);

it('lets nobody issue for an order with documents of two services, and cancels nothing', function () {
    [$issuers, $fakes] = ($this->three)();
    $id = afinaDocRegistry()->record(afinaDocInvoice())->document->id;
    $fakes['zoho']->holdings['42'] = IssuerHolding::document();

    $answers = array_map(static fn (string $p) => $issuers->claim(afinaIssuerOrder(), $p)->code, ['efaktura', 'fakturoid', 'zoho']);

    expect($answers)->toBe(array_fill(0, 3, 'ISSUER_CONFLICT'))
        ->and($issuers->assignment(afinaIssuerIdentity()))->toMatchObject(['state' => IssuerAssignment::CONFLICT, 'providers' => ['efaktura', 'zoho']])
        ->and(afinaDocQueries()->find($id)->status())->toBe(DocumentStatus::ISSUED);

    // Cancelled in its own service: the other one keeps the order.
    afinaDocRegistry()->transition($id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED));

    expect($issuers->claim(afinaIssuerOrder(), 'zoho'))->toMatchObject(['status' => 'mine', 'rule' => 'document']);
});

it('counts only documents of this very order', function () {
    [$issuers] = ($this->three)();
    afinaDocRegistry()->record(afinaDocInvoice(links: [DocumentLink::order('other', '42')]));
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-2', number: 'FA-2', links: [DocumentLink::order('scommerce', '42', 'subscription')]));
    afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-3', number: 'FA-3', environment: 'live'));

    expect($issuers->preview(afinaIssuerOrder(), 'zoho')->rule)->toBe('rule:2');
});

// ---------------------------------------------------------------- the registry

it('registers a service once under the provider id of its documents', function () {
    $registry = new IssuerRegistry();
    $registry->register(new AfinaFakeIssuer('zoho'));
    $registry->register(new AfinaFakeIssuer('zoho'));
    $other = new class('zoho') extends AfinaFakeIssuer {
    };

    expect(array_keys($registry->all()))->toBe(['zoho'])
        ->and(fn () => $registry->register($other))->toThrow(InvalidArgumentException::class, 'already registered')
        ->and(fn () => $registry->register(new AfinaFakeIssuer('nobody')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $registry->register(new AfinaFakeIssuer('My Invoices')))->toThrow(InvalidArgumentException::class);
});
