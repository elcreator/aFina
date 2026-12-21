<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';

use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRuleCheck;
use Elcreator\aFina\Documents\Issuers\IssuerRules;
use Illuminate\Support\Facades\DB;

/**
 * Where the rules for who issues invoices are kept (one list per environment: the database's, else the config
 * file's), how they change, and the warnings about a correct list that leaves something out.
 */

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    [$this->issuers, $this->fakes] = afinaIssuers('efaktura', 'fakturoid', 'zoho');
    $this->store = afinaIssuerStore();
    $this->save = fn (?array $rules, int $revision = 0, string $action = 'add') => $this->store->save('test', $rules, $revision, $action, 'manager:5', 'why');
});

/** @return list<array{match: array<string, list<string>>, provider: string}> rules as the kernel reads them */
function afinaReadRules(array ...$rules): array
{
    $read = IssuerRules::fromConfig(['test' => $rules], 'test', ['efaktura', 'fakturoid', 'zoho']);
    expect($read->errors)->toBe([]);

    return $read->rules;
}

it('uses the config file until the environment has a list of its own, also an empty one, and never mixes them', function () {
    AfinaIssuerRules::$rules = ['live' => [['provider' => 'fakturoid']], 'test' => [['provider' => 'fakturoid']]];
    $owner = fn (string $environment = 'test') => $this->issuers->preview(afinaIssuerOrder(environment: $environment), 'zoho')->owner;

    expect($owner())->toBe('fakturoid')->and($this->store->state('test'))->toMatchArray(['own' => false, 'revision' => 0]);

    ($this->save)([['match' => ['country' => 'sk'], 'provider' => 'zoho']]);

    expect($owner())->toBe('zoho')
        ->and($owner('live'))->toBe('fakturoid')
        ->and($this->store->rules('test')->rules)->toBe([['match' => ['country' => ['SK']], 'provider' => 'zoho']]);

    ($this->save)([], 1, 'delete');

    expect($owner())->toBe('')->and($this->issuers->preview(afinaIssuerOrder(), 'zoho')->code)->toBe('ISSUER_NOT_CHOSEN');

    ($this->save)(null, 2, 'reset');

    expect($owner())->toBe('fakturoid')->and($this->store->state('test'))->toMatchArray(['own' => false, 'revision' => 3, 'updated_by' => 'manager:5']);
});

it('is not touched by a broken config file once it has its own list', function () {
    AfinaIssuerRules::$rules = ['tset' => []];
    ($this->save)([['provider' => 'zoho']]);

    expect($this->issuers->ruleErrors('test'))->toBe([])->and($this->issuers->ruleErrors('live'))->not->toBe([]);
});

it('takes a list it cannot read as a mistake, not as no list', function (string $stored) {
    if (afinaOnServer() && !json_validate($stored)) {
        $this->markTestSkipped('a server json column refuses malformed text');
    }

    AfinaIssuerRules::test(['provider' => 'fakturoid']);
    ($this->save)([['provider' => 'zoho']]);
    DB::table('afina_document_issuer_rules')->update(['rules' => $stored]);

    expect($this->issuers->preview(afinaIssuerOrder(), 'zoho'))->toMatchObject(['owner' => '', 'code' => 'ISSUER_RULES_INVALID']);
})->with(['malformed JSON' => '{broken', 'the JSON value null' => 'null', 'a text' => '"broken"']);

it('reads the conditions of a rule in one order, whatever order the database returns them in', function () {
    $read = static fn (array $match) => IssuerRules::fromConfig(['test' => [['match' => $match, 'provider' => 'zoho']]], 'test', ['zoho'])->rules[0]['match'];

    expect($read(['buyer' => 'business', 'currency' => 'EUR', 'country' => ['SK', 'CZ']]))
        ->toBe(['country' => ['SK', 'CZ'], 'buyer' => ['business'], 'currency' => ['EUR']])
        ->and($read([]))->toBe([]);
});

it('keeps who, when, why and what it was, and refuses a change made from an old list', function () {
    ($this->save)([['provider' => 'zoho']]);
    $this->store->save('test', [['provider' => 'fakturoid']], 1, 'change', 'manager:7', 'new contract, password=abcdef12');

    expect(fn () => ($this->save)([], 1, 'delete'))->toThrow(IssuerException::class, 'meanwhile')
        ->and(fn () => ($this->save)([], 0, 'delete'))->toThrow(IssuerException::class)
        ->and($this->store->rules('test')->rules[0]['provider'])->toBe('fakturoid');

    [$last, $first] = $this->store->changes('test');

    expect($last)->toMatchArray(['revision' => 2, 'action' => 'change', 'actor' => 'manager:7', 'before' => [['match' => [], 'provider' => 'zoho']],
        'after' => [['match' => [], 'provider' => 'fakturoid']]])
        ->and($last['reason'])->toContain('new contract')->not->toContain('abcdef12')
        ->and($last['at'])->not->toBeNull()
        ->and($first)->toMatchArray(['before' => null, 'reason' => 'why']);
});

it('refuses a new mistake and leaves nothing behind, but lets a list with two be mended one by one', function () {
    expect(fn () => ($this->save)([['match' => ['country' => 'Slovakia'], 'provider' => 'zoho']]))->toThrow(InvalidArgumentException::class, 'Rule 1: country takes')
        ->and(fn () => ($this->save)([['provider' => 'zoho'], ['match' => ['country' => 'SK'], 'provider' => 'zoho']]))->toThrow(InvalidArgumentException::class, 'Rule 2: never applies')
        ->and(DB::table('afina_document_issuer_rules')->count() + DB::table('afina_document_issuer_rule_changes')->count())->toBe(0);

    // Two packages were removed after their rules were saved.
    $gone = [['match' => [], 'provider' => 'pohoda'], ['match' => [], 'provider' => 'superfaktura']];
    ($this->save)([['provider' => 'zoho']]);
    DB::table('afina_document_issuer_rules')->update(['rules' => json_encode([...$gone, ['match' => [], 'provider' => 'zoho']])]);
    ($this->save)([$gone[1], ['provider' => 'zoho']], 1, 'delete');

    expect($this->store->rules('test')->errors)->toHaveCount(1);
    ($this->save)([['provider' => 'zoho']], 2, 'delete');
    expect($this->issuers->preview(afinaIssuerOrder(), 'zoho')->owner)->toBe('zoho');
});

it('decides the waiting orders by a saved list in the next check too, once', function () {
    $this->issuers->refresh('test');
    ($this->save)([['provider' => 'zoho']]);

    expect($this->issuers->refresh('test'))->toBeTrue()->and($this->issuers->refresh('test'))->toBeFalse()->and($this->issuers->refresh('live'))->toBeTrue();
});

it('works before its migration has run: the config file is used and nothing can be saved', function () {
    AfinaIssuerRules::test(['provider' => 'zoho']);
    DB::connection()->getSchemaBuilder()->drop('afina_document_issuer_rules');

    expect(afinaIssuerStore()->rules('test')->rules)->toHaveCount(1)
        ->and(fn () => afinaIssuerStore()->save('test', [], 0, 'add', 'manager:5', ''))->toThrow(IssuerException::class, 'migrations');

    // The test database is shared: the next test needs the table back.
    (require afinaPath('database/migrations/2026_12_31_000083_create_afina_document_issuer_rules.php'))->up();
});

it('finds rules no order reaches', function (array $rules, array $unreached) {
    expect(IssuerRuleCheck::unreached(afinaReadRules(...$rules)))->toBe($unreached);
})->with([
    'a rule for everybody, then another service' => [[['provider' => 'efaktura'], ['provider' => 'fakturoid']], []],
    'narrower, same service' => [[['match' => ['country' => ['SK', 'CZ']], 'provider' => 'zoho'], ['match' => ['country' => 'SK', 'buyer' => 'business'], 'provider' => 'zoho']], [1 => 'covered']],
    'narrower, other service' => [[['match' => ['country' => ['SK', 'CZ']], 'provider' => 'zoho'], ['match' => ['country' => 'SK'], 'provider' => 'fakturoid']], []],
    'wider, same service' => [[['match' => ['country' => 'SK'], 'provider' => 'zoho'], ['match' => ['country' => ['SK', 'CZ']], 'provider' => 'zoho']], []],
    'covered by two together' => [[['match' => ['country' => 'SK'], 'provider' => 'zoho'], ['match' => ['country' => 'CZ'], 'provider' => 'zoho'],
        ['match' => ['country' => ['SK', 'CZ'], 'currency' => 'EUR'], 'provider' => 'zoho']], [2 => 'covered']],
    'the payer under both names' => [[['match' => ['country' => 'SK'], 'provider' => 'zoho'], ['match' => ['billing_country' => 'SK'], 'provider' => 'zoho']], [1 => 'covered']],
    'an earlier condition it does not have' => [[['match' => ['country' => 'SK', 'currency' => 'EUR'], 'provider' => 'zoho'], ['match' => ['country' => 'SK'], 'provider' => 'zoho']], []],
    'two countries of one payer' => [[['match' => ['country' => 'SK', 'billing_country' => 'CZ'], 'provider' => 'zoho']], [0 => 'contradicts']],
    'one payer, any known billing country' => [[['match' => ['country' => 'SK', 'billing_country' => '*'], 'provider' => 'zoho']], []],
]);

it('finds the buyers no rule matches', function (array $rules, array $gaps) {
    expect(IssuerRuleCheck::gaps(afinaReadRules(...$rules), false))->toBe($gaps);
})->with([
    'a rule for everybody' => [[['match' => ['country' => 'SK'], 'provider' => 'efaktura'], ['provider' => 'zoho']], []],
    'both kinds of buyer' => [[['match' => ['buyer' => 'business'], 'provider' => 'efaktura'], ['match' => ['buyer' => 'consumer'], 'provider' => 'zoho']], []],
    'other countries' => [[['match' => ['country' => ['SK', 'CZ']], 'provider' => 'zoho']],
        [['countries' => [], 'others' => true, 'any' => false, 'partly' => false, 'delivery_only' => false, 'example' => []]]],
    'consumers of one country' => [[['match' => ['country' => 'SK', 'buyer' => 'business'], 'provider' => 'efaktura'], ['match' => ['country' => 'CZ'], 'provider' => 'zoho']], [
        ['countries' => ['SK'], 'others' => false, 'any' => false, 'partly' => true, 'delivery_only' => false, 'example' => ['buyer' => ['consumer']]],
        ['countries' => [], 'others' => true, 'any' => false, 'partly' => false, 'delivery_only' => false, 'example' => []],
    ]],
    'no country named' => [[['match' => ['currency' => 'EUR'], 'provider' => 'zoho']],
        [['countries' => [], 'others' => true, 'any' => true, 'partly' => true, 'delivery_only' => false, 'example' => ['currency' => []]]]],
    'nothing' => [[], [['countries' => [], 'others' => true, 'any' => true, 'partly' => false, 'delivery_only' => false, 'example' => []]]],
]);

it('finds the orders with only a delivery address that wait for the billing country', function (array $after, ?array $before, array $gaps) {
    $was = $before === null ? null : ['rules' => afinaReadRules(...$before), 'single' => false];
    $found = array_filter(IssuerRuleCheck::gaps(afinaReadRules(...$after), false, $was), static fn (array $gap) => $gap['delivery_only']);

    expect(array_map(static fn (array $gap) => [$gap['countries'], $gap['others'], $gap['example']], array_values($found)))->toBe($gaps);
})->with(function () {
    $sk = ['match' => ['country' => 'SK'], 'provider' => 'zoho'];
    $payer = ['match' => ['billing_country' => 'SK'], 'provider' => 'zoho'];
    $business = ['match' => ['billing_country' => 'SK', 'buyer' => 'business'], 'provider' => 'zoho'];
    $delivery = ['match' => ['delivery_country' => 'SK'], 'provider' => 'zoho'];
    $all = ['provider' => 'fakturoid'];

    return [
        'country becomes billing country' => [[$payer], [$sk], [[['SK'], false, []]]],
        'and back' => [[$sk], [$payer], []],
        'it waited before too' => [[$payer, $all], [$payer], []],
        'a rule above already takes them' => [[$sk, $payer], null, []],
        'a rule above takes them by the delivery country' => [[$delivery, $payer], null, []],
        'a rule below does not get them' => [[$payer, $all], [$sk, $all], [[['SK'], true, []]]],
        'any known billing country' => [[['match' => ['billing_country' => '*'], 'provider' => 'zoho']], [$all], [[[], true, []]]],
        'only for businesses' => [[$business, $all], [$all], [[['SK'], true, ['buyer' => ['business']]]]],
    ];
});

it('names only the buyers a change leaves without a rule', function () {
    $before = afinaReadRules(['match' => ['country' => 'SK'], 'provider' => 'efaktura'], ['match' => ['country' => 'CZ'], 'provider' => 'fakturoid']);
    $new = static fn (array $after, array $was, bool $single = false) => array_column(IssuerRuleCheck::gaps($after, $single, ['rules' => $was, 'single' => $single]), 'countries');

    expect($new([$before[1]], $before))->toBe([['SK']])
        ->and($new($before, [$before[1]]))->toBe([])
        ->and($new([$before[0]], []))->toBe([])
        // The only service got every order without rules; the first rule narrows it.
        ->and(IssuerRuleCheck::gaps([$before[0]], true, ['rules' => [], 'single' => true])[0]['others'])->toBeTrue();
});

it('checks a list for the whole EU without trouble', function () {
    $eu = explode(' ', 'AT BE BG HR CY CZ DK EE FI FR DE GR HU IE IT LV LT LU MT NL PL PT RO SK SI ES SE');
    $rules = afinaReadRules(...array_map(static fn (string $c) => ['match' => ['country' => $c, 'delivery_country' => $eu, 'currency' => ['EUR', 'CZK', 'PLN'], 'buyer' => 'business'], 'provider' => 'zoho'], $eu));
    $started = microtime(true);
    $gaps = IssuerRuleCheck::gaps($rules, false);

    expect($gaps)->toHaveCount(2)->and($gaps[0]['countries'])->toBe($eu)
        ->and(IssuerRuleCheck::unreached($rules))->toBe([])
        ->and(microtime(true) - $started)->toBeLessThan(2.0);
});

it('finds the missing facts that make orders wait which had a service', function (array $after, array $before, array $waits, bool $single = false) {
    expect(IssuerRuleCheck::waits(afinaReadRules(...$after), ['rules' => afinaReadRules(...$before), 'single' => $single]))->toBe($waits);
})->with(function () {
    $all = ['provider' => 'fakturoid'];
    $domain = ['match' => ['domain' => 'shop.sk'], 'provider' => 'zoho'];
    $buyer = ['match' => ['country' => 'SK', 'buyer' => '*'], 'provider' => 'zoho'];

    return [
        'a rule above asks for the domain' => [[$domain, $all], [$all], ['domain']],
        'moved above' => [[$domain, $all], [$all, $domain], ['domain']],
        'a rule below is not reached' => [[$all, $domain], [$all], []],
        'it waited before too' => [[$domain, $buyer, $all], [$domain, $all], ['buyer']],
        'nobody had them' => [[$domain], [], []],
        'the delivery country' => [[['match' => ['delivery_country' => '*'], 'provider' => 'zoho']], [$all], ['delivery_country']],
        'the first rule of the only service' => [[$all], [], [], true],
    ];
});

it('never calls a list fine that is too large to check', function () {
    $codes = array_slice(Countries::codes(), 0, 150);
    $wide = ['match' => ['country' => $codes, 'delivery_country' => $codes], 'provider' => 'zoho'];
    $many = afinaReadRules(...afinaManyIssuerRules('zoho'));

    expect(IssuerRuleCheck::unreached(afinaReadRules(['match' => ['currency' => 'EUR'], 'provider' => 'zoho'], $wide)))->toBe([1 => 'unchecked'])
        ->and(IssuerRuleCheck::unreached(afinaReadRules($wide)))->toBe([])
        ->and(IssuerRuleCheck::gaps($many, false))->toBeNull()
        ->and(IssuerRuleCheck::gaps(array_slice($many, 1), false, ['rules' => $many, 'single' => false]))->toBeNull()
        // The only service gets every order without rules, whatever there was before.
        ->and(IssuerRuleCheck::gaps([], true, ['rules' => $many, 'single' => true]))->toBe([]);
});

it('is wired by the service provider: the decision reads the saved list', function () {
    $this->app = afinaBoot();
    (new Elcreator\aFina\aFinaServiceProvider($this->app))->register();
    $registry = $this->app->make(IssuerRegistry::class);
    $registry->register(new AfinaFakeIssuer('fakturoid'));
    $registry->register(new AfinaFakeIssuer('zoho'));
    $this->app['config']->set('cms.settings.aFina.document_issuers.rules.test', [['provider' => 'zoho']]);
    $owner = fn () => $this->app->make(Elcreator\aFina\Documents\Issuers\DocumentIssuers::class)->preview(afinaIssuerOrder(), 'zoho')->owner;

    expect($owner())->toBe('zoho');
    $this->app->make(Elcreator\aFina\Documents\Issuers\IssuerRuleStore::class)->save('test', [['provider' => 'fakturoid']], 0, 'copy', 'manager:5', 'why');
    expect($owner())->toBe('fakturoid');
});
