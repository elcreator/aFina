<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../issuers.php';

use Carbon\Carbon;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Console\DocumentIssuerCommand;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * The Invoicing tab: the rules for who issues invoices and their changes, checking one order, and giving an order to
 * another service, also against a legal duty.
 */

beforeEach(function () {
    $this->app = afinaManagerBoot();
    [$this->issuers, $this->fakes] = afinaIssuers('efaktura', 'fakturoid');
    $this->app->instance(IssuerRuleStore::class, $this->store = afinaIssuerStore());
    $this->orders = new class () implements OrderProviderInterface {
        /** @var array<string, OrderSnapshot> */
        public array $orders = [];

        public function get(string $localId): OrderSnapshot
        {
            return $this->orders[$localId] ?? throw new NotFoundException('no order');
        }
    };
    $this->orders->orders['42'] = afinaIssuerOrder();
    $this->app->instance(OrderProviderInterface::class, $this->orders);

    $this->html = fn (array $query = []) => (string) afinaManagerGet(['tab' => 'issuers', 'environment' => 'test'] + $query)->getContent();
    // The form as the page has it: the environment and the revision shown.
    $this->rule = fn (string $action, array $fields = []) => afinaManagerPost('issuerRules', $fields + ['return' => 'environment=test', 'environment' => 'test', 'action' => $action,
        'expected_revision' => (string) $this->store->state('test')['revision'], 'reason' => 'tax advisor']);
    $this->providers = fn () => array_column($this->store->rules('test')->rules, 'provider');
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('warns while several services have no rules, on the tab, its badge and the overview', function () {
    $html = ($this->html)();
    $overview = (string) afinaManagerGet(['tab' => 'overview'])->getContent();

    expect($html)->toContain('no rule chooses between them')->toContain('Efaktura')->toContain('Fakturoid')
        // What aFina decides and what stays with the accountant.
        ->toContain('set that up with your accountant')
        ->not->toContain('aFina::')->not->toContain('ui_issuer')
        ->and($overview)->toContain('no rule chooses between them')->toContain('environment=test')->toContain('New orders wait without an invoice');

    $this->fakes['efaktura']->issues = false;

    expect(($this->html)())->not->toContain('no rule chooses between them')->toContain('you need no rules')->toContain('not connected')
        ->and((string) afinaManagerGet(['tab' => 'overview'])->getContent())->not->toContain('no rule chooses between them');
});

it('shows the tab without any issuing package, and when a package cannot say whether it is connected', function () {
    $this->fakes['fakturoid']->issues = true;
    $broken = new class ('zoho') extends AfinaFakeIssuer {
        public function issuesIn(string $environment): bool
        {
            throw new RuntimeException('settings');
        }
    };
    $this->app->make(Elcreator\aFina\Documents\Issuers\IssuerRegistry::class)->register($broken);

    expect(($this->html)())->toContain('could not say');

    afinaIssuers();
    expect(($this->html)())->toContain('No package that issues invoices is installed.');
});

it('says before the first live rule is saved that every order will need an address', function (string $environment, bool $enforced, bool $before, bool $said) {
    DB::table('afina_order_address_rule')->where('id', 1)->update(['enforced_at' => $enforced ? '2026-12-01 10:00:00' : null, 'before' => json_encode(['rules' => $before, 'connections' => []])]);
    $fields = ['provider' => 'fakturoid', 'environment' => $environment, 'return' => 'environment=' . $environment];
    $answer = ($this->rule)('add', $fields);

    expect(str_contains((string) $answer->getContent(), 'every order needs the address of the buyer, and this cannot be switched off'))->toBe($said)
        ->and($this->store->rules($environment)->rules)->toHaveCount($said ? 0 : 1);

    if ($said) {
        ($this->rule)('add', $fields + ['accept_warnings' => '1']);
        expect($this->store->rules($environment)->rules)->toHaveCount(1);
    }
})->with([
    'a shop without the rule' => ['live', false, false, true],
    'test orders' => ['test', false, false, false],
    'already required' => ['live', true, false, false],
    'it had live rules before the update' => ['live', false, true, false],
]);

it('adds, changes, moves and deletes rules, each with who and why', function () {
    $added = ($this->rule)('add', ['provider' => 'fakturoid']);

    expect($added->getStatusCode())->toBe(303)
        ->and($added->headers->get('Location'))->toContain('tab=issuers')->toContain('environment=test')->toContain('notice=issuer_rules_saved');

    // Orders that do not say the buyer went to the rule for everybody so far.
    $first = ['provider' => 'efaktura', 'country' => 'sk, cz', 'buyer' => 'business', 'position' => '1'];
    expect((string) ($this->rule)('add', $first)->getContent())->toContain('may wait for you in Reviews, also those that had a service so far: Buyer.');

    ($this->rule)('add', $first + ['accept_warnings' => '1']);
    expect(($this->providers)())->toBe(['efaktura', 'fakturoid'])
        ->and($this->store->rules('test')->rules[0]['match'])->toBe(['country' => ['SK', 'CZ'], 'buyer' => ['business']]);

    $edit = ($this->html)(['edit' => '1']);
    expect($edit)->toContain('Change rule 1')->toContain('value="SK, CZ"')->toContain('value="business" selected')->toContain('value="efaktura" selected');

    // Orders with only a delivery address went to rule 2 so far; now they wait for the billing country.
    $refused = ($this->rule)('change', ['rule' => '1', 'provider' => 'efaktura', 'billing_country' => 'SK', 'return' => 'environment=test&edit=1']);
    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('Orders that have only a delivery address and no billing country wait for you in Reviews')->toContain('Delivery to: SK, CZ, every other country.');

    ($this->rule)('change', ['rule' => '1', 'provider' => 'efaktura', 'billing_country' => 'SK', 'accept_warnings' => '1']);
    expect($this->store->rules('test')->rules[0]['match'])->toBe(['billing_country' => ['SK']]);

    ($this->rule)('move', ['rule' => '1', 'position' => '2']);
    expect(($this->providers)())->toBe(['fakturoid', 'efaktura']);

    $unconfirmed = ($this->rule)('delete', ['rule' => '2']);
    ($this->rule)('delete', ['rule' => '2', 'confirm' => '1']);
    expect($unconfirmed->getStatusCode())->toBe(422)->and(($this->providers)())->toBe(['fakturoid']);

    $html = ($this->html)();
    expect($html)->toContain('Rule deleted')->toContain('Rule moved')->toContain('manager:' . AFINA_MCP_MANAGER)->toContain('tax advisor')
        ->and(array_column($this->store->changes('test'), 'action'))->toBe(['delete', 'move', 'change', 'add', 'add']);
});

it('refuses a wrong rule next to its form and keeps what was typed', function () {
    $response = ($this->rule)('add', ['provider' => 'efaktura', 'country' => 'Slovakia', 'domain' => 'shop"><b>']);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Country takes two-letter country codes')->toContain('value="Slovakia"')->toContain('value="tax advisor"')
        ->toContain('value="shop&quot;&gt;&lt;b&gt;"')->not->toContain('"><b>')
        ->and($this->store->state('test')['own'])->toBeFalse()
        ->and((string) ($this->rule)('add', ['provider' => 'efaktura', 'reason' => ''])->getContent())->toContain('Enter a reason')
        ->and((string) ($this->rule)('add', ['provider' => 'nope'])->getContent())->toContain('not a service that issues documents here')
        ->and(($this->rule)('drop')->getStatusCode())->toBe(422);
});

it('asks before it saves a list that leaves buyers without a rule or a rule without orders', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'country' => 'SK']);
    ($this->rule)('add', ['provider' => 'fakturoid', 'country' => 'CZ']);

    // Several services without rules left every order waiting before too: nothing new to confirm.
    expect(($this->providers)())->toBe(['efaktura', 'fakturoid'])
        ->and(($this->html)())->toContain('No rule for orders from: every other country.');

    $refused = ($this->rule)('delete', ['rule' => '2', 'confirm' => '1']);

    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('No rule for orders from: CZ.')->toContain('name="accept_warnings"')
        ->and(($this->providers)())->toHaveCount(2);

    ($this->rule)('delete', ['rule' => '2', 'confirm' => '1', 'accept_warnings' => '1']);
    expect(($this->providers)())->toBe(['efaktura']);

    $covered = (string) ($this->rule)('add', ['provider' => 'efaktura', 'country' => 'SK', 'buyer' => 'consumer'])->getContent();
    expect($covered)->toContain('Rule 2 is never used.')->and(($this->providers)())->toHaveCount(1);

    $last = (string) ($this->rule)('delete', ['rule' => '1', 'confirm' => '1'])->getContent();
    expect($last)->toContain('every new order waits for you');

    ($this->rule)('add', ['provider' => 'efaktura', 'country' => 'SK', 'buyer' => 'consumer', 'accept_warnings' => '1']);
    expect(($this->html)())->toContain('the rules above already offer these orders to the same service');
});

it('does not warn about a rule for everybody followed by one for another service', function () {
    ($this->rule)('add', ['provider' => 'efaktura']);
    $second = ($this->rule)('add', ['provider' => 'fakturoid']);

    expect($second->getStatusCode())->toBe(303)->and(($this->html)())->not->toContain('Never used')->not->toContain('No rule for orders');
});

it('asks before the first rule narrows what the only service got', function () {
    $this->fakes['fakturoid']->issues = false;

    expect(($this->rule)('add', ['provider' => 'efaktura', 'country' => 'SK'])->getStatusCode())->toBe(422)
        // A rule for everybody changes nothing for them.
        ->and(($this->rule)('add', ['provider' => 'efaktura'])->getStatusCode())->toBe(303);
});

it('asks before it saves a list too large to check, and says so about the saved one', function () {
    $this->store->save('test', afinaManyIssuerRules('efaktura'), 0, 'add', 'manager:5', 'setup');
    $refused = ($this->rule)('delete', ['rule' => '1', 'confirm' => '1']);

    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('too many rules and values to check which orders no rule matches')->toContain('name="accept_warnings"')
        ->and($this->store->rules('test')->rules)->toHaveCount(199)
        ->and(($this->html)())->toContain('Not checked: there are too many rules and values')->not->toContain('ui_issuer');

    ($this->rule)('delete', ['rule' => '1', 'confirm' => '1', 'accept_warnings' => '1']);
    expect($this->store->rules('test')->rules)->toHaveCount(198);
});

it('asks before it saves a rule too large to check, but not again for a change below it', function () {
    $codes = implode(',', array_slice(Countries::codes(), 0, 150));
    $wide = ['provider' => 'efaktura', 'country' => $codes, 'delivery_country' => $codes];
    ($this->rule)('add', ['provider' => 'efaktura', 'currency' => 'EUR']);
    $refused = ($this->rule)('add', $wide);

    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('whether they are ever used: 2.')->not->toContain('is never used');

    ($this->rule)('add', $wide + ['accept_warnings' => '1']);
    expect(($this->html)())->toContain('Not checked: this rule has too many values')
        ->and(($this->rule)('add', ['provider' => 'fakturoid'])->getStatusCode())->toBe(303);
});

it('asks before the last rule goes while a second service cannot say whether it is connected', function () {
    $this->fakes['fakturoid']->issues = false;
    $this->app->make(Elcreator\aFina\Documents\Issuers\IssuerRegistry::class)->register(new class ('zoho') extends AfinaFakeIssuer {
        public function issuesIn(string $environment): bool
        {
            throw new RuntimeException('settings');
        }
    });

    expect(($this->html)())->not->toContain('you need no rules');

    ($this->rule)('add', ['provider' => 'efaktura', 'accept_warnings' => '1']);
    $refused = ($this->rule)('delete', ['rule' => '1', 'confirm' => '1']);

    expect($refused->getStatusCode())->toBe(422)->and((string) $refused->getContent())->toContain('one could not say whether it is')
        ->and(($this->providers)())->toBe(['efaktura']);
});

it('copies the config file without warnings about what it does not change', function () {
    AfinaIssuerRules::test(...afinaManyIssuerRules('efaktura'));

    expect(($this->rule)('copy', ['confirm' => '1'])->getStatusCode())->toBe(303);
});

it('refuses a change made from a list somebody changed meanwhile, without pointing its form at another rule', function () {
    ($this->rule)('add', ['provider' => 'efaktura']);
    ($this->rule)('add', ['provider' => 'fakturoid']);
    $response = ($this->rule)('delete', ['rule' => '1', 'confirm' => '1', 'expected_revision' => '1']);

    expect($response->getStatusCode())->toBe(409)
        ->and((string) $response->getContent())->toContain('Somebody changed the rules meanwhile')->not->toContain('<details class="af-act" open')
        ->and(($this->providers)())->toBe(['efaktura', 'fakturoid']);
});

it('shows the rules of the config file read-only until they are copied, and can go back to them', function () {
    AfinaIssuerRules::test(['match' => ['country' => 'SK'], 'provider' => 'efaktura'], ['provider' => 'fakturoid']);
    $html = ($this->html)();

    expect($html)->toContain('come from the config file')->toContain('Copy from the config file')->toContain('Country: SK')->not->toContain('Add rule')
        ->and(($this->rule)('add', ['provider' => 'fakturoid'])->getStatusCode())->toBe(409)
        ->and(($this->rule)('delete', ['rule' => '1', 'confirm' => '1'])->getStatusCode())->toBe(409);

    ($this->rule)('copy', ['confirm' => '1']);
    AfinaIssuerRules::test(['provider' => 'fakturoid']);

    expect(($this->providers)())->toBe(['efaktura', 'fakturoid'])
        ->and(($this->html)())->toContain('These rules are kept here')->toContain('Add rule')->toContain('Use the config file again');

    ($this->rule)('reset', ['confirm' => '1']);
    expect(($this->providers)())->toBe(['fakturoid'])->and($this->store->state('test')['own'])->toBeFalse();
});

it('copies a config list with a mistake, so it can be corrected here', function () {
    AfinaIssuerRules::test(['match' => ['country' => 'Slovakia'], 'provider' => 'efaktura'], ['provider' => 'fakturoid']);

    expect(($this->html)())->toContain('none of them is used')->toContain('Country takes two-letter country codes');

    ($this->rule)('copy', ['confirm' => '1']);
    ($this->rule)('change', ['rule' => '1', 'provider' => 'efaktura', 'country' => 'SK']);

    expect($this->store->rules('test')->errors)->toBe([])->and(($this->providers)())->toBe(['efaktura', 'fakturoid']);
});

it('shows a viewer everything and changes nothing for them', function () {
    ($this->rule)('add', ['provider' => 'efaktura']);
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    afinaMcpAs(7, [Permissions::VIEW]);
    $html = ($this->html)(['order' => '42', 'edit' => '1']);

    expect($html)->toContain('Every order')->toContain('Efaktura issues for this order')->not->toContain('method="post"')
        ->and(($this->rule)('delete', ['rule' => '1', 'confirm' => '1'])->getStatusCode())->toBe(403)
        ->and(afinaManagerPost('issuerAssign', ['order' => '42', 'provider' => 'fakturoid', 'reason' => 'x'])->getStatusCode())->toBe(403)
        ->and(($this->providers)())->toBe(['efaktura']);
});

it('refuses both changes without the CSRF token of the session', function () {
    $fields = ['environment' => 'test', 'action' => 'add', 'provider' => 'efaktura', 'expected_revision' => '0', 'reason' => 'x'];

    expect(afinaManagerRoute('POST', '/issuers/rules', $fields)->getStatusCode())->toBe(403)
        ->and(afinaManagerRoute('POST', '/issuers/assign', ['order' => '42', '_token' => 'forged'])->getStatusCode())->toBe(403)
        ->and($this->store->state('test')['revision'])->toBe(0)
        ->and(afinaManagerRoute('POST', '/issuers/rules', $fields + ['_token' => AFINA_MANAGER_TOKEN])->getStatusCode())->toBe(303)
        ->and($this->store->state('test')['revision'])->toBe(1);
});

it('says who would issue for an order and why, without deciding it', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'country' => 'SK', 'accept_warnings' => '1']);
    $expected = ($this->html)(['order' => '42']);
    $this->orders->orders['43'] = afinaIssuerOrder('43', 'DE');
    $open = ($this->html)(['order' => '43']);
    $this->fakes['fakturoid']->answer = IssuerAnswer::required('a domestic company buys');
    $duty = ($this->html)(['order' => '42']);

    expect($expected)->toContain('Efaktura would issue for this order')->toContain('Rule 1 matches.')->toContain('Buyer: consumer')
        ->and($open)->toContain('No service can be chosen')->toContain('ISSUER_NO_RULE')->toContain('Country: DE')
        ->and($duty)->toContain('Fakturoid would issue')->toContain('It has to issue for this order by law')->toContain('a domestic company buys')
        ->and(($this->html)(['order' => '99']))->toContain('The shop has no order with the id 99.')
        ->and(DB::table('afina_document_issuers')->count())->toBe(0);
});

it('leads the orders that wait to the reviews', function () {
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');

    expect(($this->html)())->toContain('Orders that wait for a decision: 1')->toContain('tab=reviews&amp;source=document_issuer')
        ->and(($this->html)(['order' => '42']))->toContain('Choose the service in Reviews')->not->toContain('Give the order')
        ->and(afinaManagerPost('issuerAssign', ['order' => '42', 'provider' => 'fakturoid', 'reason' => 'x'])->getStatusCode())->toBe(409);
});

it('gives an order away from a service that has to issue by law only after the reason was read, and keeps that reason', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('a domestic company buys');
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    Carbon::setTestNow(Carbon::now()->addSeconds(DocumentIssuers::MIN_CLAIM_SECONDS + 1));
    $assign = fn (array $fields = []) => afinaManagerPost('issuerAssign', $fields + ['return' => 'environment=test&order=42', 'order' => '42', 'provider' => 'fakturoid', 'reason' => 'advisor says so']);

    expect(($this->html)(['order' => '42']))->toContain('Efaktura has to issue the invoice of this order by law')->toContain('a domestic company buys')->toContain('name="against_duty"');

    $refused = $assign();

    expect($refused->getStatusCode())->toBe(409)
        ->and((string) $refused->getContent())->toContain('because efaktura has to issue for it by law: a domestic company buys')
        ->and($this->issuers->assignment(afinaIssuerIdentity())->provider)->toBe('efaktura');

    expect($assign(['against_duty' => '1'])->getStatusCode())->toBe(303)
        ->and((array) DB::table('afina_document_issuer_actions')->first(['from_provider', 'from_rule', 'from_reason', 'to_provider', 'actor_id', 'reason']))->toBe([
            'from_provider' => 'efaktura', 'from_rule' => 'required', 'from_reason' => 'a domestic company buys', 'to_provider' => 'fakturoid',
            'actor_id' => 'manager:' . AFINA_MCP_MANAGER, 'reason' => 'advisor says so'])
        ->and(($this->html)(['order' => '42']))->toContain('Fakturoid issues for this order')->toContain('Efaktura had to issue by law: a domestic company buys')
        ->not->toContain('name="against_duty"');
});

it('moves an order without a duty with a reason only', function () {
    ($this->rule)('add', ['provider' => 'efaktura']);
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    $assign = fn (string $to) => afinaManagerPost('issuerAssign', ['order' => '42', 'provider' => $to, 'reason' => 'closing']);

    // The service may be issuing right now.
    expect((string) $assign('fakturoid')->getContent())->toContain('may be issuing for this order right now');

    Carbon::setTestNow(Carbon::now()->addSeconds(DocumentIssuers::MIN_CLAIM_SECONDS + 1));
    expect($assign('efaktura')->getStatusCode())->toBe(409)
        ->and($assign('nobody')->getStatusCode())->toBe(303)
        ->and(($this->html)(['order' => '42']))->toContain('No service issues for this order: an operator decided so.');
});

it('shows the duty in the shell and gives the order away only with --against-duty', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('a domestic company buys');
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    Carbon::setTestNow(Carbon::now()->addSeconds(DocumentIssuers::MIN_CLAIM_SECONDS + 1));
    $run = fn (array $options = []) => afinaRunCommand(new DocumentIssuerCommand(), $options + ['order' => '42', '--environment' => 'test', '--to' => 'fakturoid',
        '--actor' => 'jana', '--reason' => 'advisor'], $this->issuers, new OrderSources());
    [$code, $output] = $run();

    expect($code)->toBe(1)->and($output)->toContain('by law: a domestic company buys')->toContain('--against-duty')
        ->and($this->issuers->assignment(afinaIssuerIdentity())->provider)->toBe('efaktura');

    [$code, $output] = $run(['--against-duty' => true]);

    expect($code)->toBe(0)->and($output)->toContain('by law: a domestic company buys')->toContain('fakturoid (operator)')
        ->and(DB::table('afina_document_issuer_actions')->value('from_reason'))->toBe('a domestic company buys');
});

it('does not forget the duty when the same service is chosen again', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('a domestic company buys');
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    Carbon::setTestNow(Carbon::now()->addSeconds(DocumentIssuers::MIN_CLAIM_SECONDS + 1));
    $again = $this->issuers->assign(afinaIssuerIdentity(), 'efaktura', 'jana', 'run it again');

    expect($again->duty())->toBe('a domestic company buys')->and($again->assignedBy)->toBe('jana')
        ->and(fn () => $this->issuers->assign(afinaIssuerIdentity(), 'fakturoid', 'jana', 'away'))->toThrow(IssuerException::class, 'by law');
});

it('asks for the migrations instead of failing while the audit lacks its new columns', function () {
    $schema = DB::connection()->getSchemaBuilder();
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    $schema->table('afina_document_issuer_actions', static fn ($table) => $table->dropColumn(['from_rule', 'from_reason']));

    try {
        DB::table('afina_document_issuer_actions')->insert(['id' => 'a', 'issuer_id' => DB::table('afina_document_issuers')->value('id'), 'from_state' => 'unresolved',
            'to_provider' => 'efaktura', 'actor_id' => 'manager:5']);

        expect(fn () => $this->issuers->assign(afinaIssuerIdentity(), 'efaktura', 'manager:5', 'why', true))->toThrow(IssuerException::class, 'migrations')
            ->and($this->issuers->decisions($this->issuers->assignment(afinaIssuerIdentity()))[0])->toMatchArray(['to' => 'efaktura', 'from_rule' => '', 'from_reason' => '']);
    } finally {
        // The test database is shared: the next test needs the columns back.
        (require afinaPath('database/migrations/2026_12_31_000083_create_afina_document_issuer_rules.php'))->up();
    }
});

it('keeps why an order was undecided when it is decided in the reviews', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::mayBeRequired('the tax number is missing');
    $this->issuers->claim($this->orders->orders['42'], 'efaktura');
    $this->issuers->assign(afinaIssuerIdentity(), 'fakturoid', 'manager:5', 'no duty', true);

    expect(DB::table('afina_document_issuer_actions')->value('from_reason'))->toContain('the tax number is missing');
});

/** The token of the preview on a page, '' when it shows none. */
function afinaPreviewToken(string $html): string
{
    return preg_match('/name="token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
}

it('previews a change with what it affects, saves nothing until it is confirmed, and records it as previewed', function () {
    $preview = ($this->rule)('add', ['provider' => 'efaktura', 'preview' => '1', 'accept_warnings' => '1']);
    $html = (string) $preview->getContent();

    expect($preview->getStatusCode())->toBe(422)
        ->and($html)->toContain('Nothing is saved yet. This is what changes:')->toContain('Applies at once.')
        ->toContain('Orders that have a service keep it and the version of the rules that decided it.')->toContain('Confirm the change')
        ->not->toContain('aFina::')->not->toContain('ui_issuer')
        ->and($this->store->state('test')['revision'])->toBe(0);

    $done = ($this->rule)('add', ['provider' => 'efaktura', 'token' => afinaPreviewToken($html)]);
    $latest = Elcreator\aFina\Documents\Issuers\IssuerRuleSetting::key('test');

    expect($done->getStatusCode())->toBe(303)->and($done->headers->get('Location'))->toContain('notice=issuer_rules_applied')
        ->and(($this->providers)())->toBe(['efaktura'])
        ->and($this->app->make(Elcreator\aFina\Settings\SettingHistory::class)->change($this->app->make(Elcreator\aFina\Settings\SettingHistory::class)->latest($latest)->changeId))
        ->toMatchObject(['origin' => 'decision', 'actor' => 'manager:' . AFINA_MCP_MANAGER, 'reason' => 'tax advisor'])
        ->and(($this->html)())->toContain('previewed')->toContain('Previewed change applied');
});

it('refuses a confirmed preview after the rules changed since', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'accept_warnings' => '1']);
    $token = afinaPreviewToken((string) ($this->rule)('add', ['provider' => 'fakturoid', 'preview' => '1'])->getContent());
    $this->store->save('test', [['provider' => 'fakturoid']], 1, 'change', 'manager:9', 'meanwhile');
    $stale = ($this->rule)('add', ['provider' => 'fakturoid', 'token' => $token]);

    expect($token)->not->toBe('')->and($stale->getStatusCode())->toBe(409)
        ->and((string) $stale->getContent())->toContain('since the preview')
        ->and(($this->providers)())->toBe(['fakturoid']);
});

it('plans a change for a business date, shows it and withdraws it', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'accept_warnings' => '1']);
    $fields = ['provider' => 'fakturoid', 'effective_on' => '2027-01-16'];
    $zoneless = ($this->rule)('add', $fields);
    $preview = (string) ($this->rule)('add', $fields + ['time_zone' => 'Europe/Bratislava'])->getContent();
    $planned = ($this->rule)('add', $fields + ['time_zone' => 'Europe/Bratislava', 'token' => afinaPreviewToken($preview)]);
    $page = ($this->html)();
    $plan = $this->app->make(Elcreator\aFina\Settings\SettingHistory::class)->open()[0];

    expect($zoneless->getStatusCode())->toBe(422)->and((string) $zoneless->getContent())->toContain('Name the time zone of the business')
        ->and($preview)->toContain('Applies from 2027-01-16, Europe/Bratislava.')
        ->and($planned->headers->get('Location'))->toContain('notice=issuer_rules_planned')
        ->and(($this->providers)())->toBe(['efaktura'])
        ->and($page)->toContain('Planned changes')->toContain('Change ' . $plan->id . ' from 2027-01-16 (Europe/Bratislava)')->toContain('Waits for its date');

    $reasonless = afinaManagerPost('issuerPlanCancel', ['return' => 'environment=test', 'environment' => 'test', 'change' => (string) $plan->id, 'reason' => '']);
    $withdrawn = afinaManagerPost('issuerPlanCancel', ['return' => 'environment=test', 'environment' => 'test', 'change' => (string) $plan->id, 'reason' => 'not yet']);

    expect($reasonless->getStatusCode())->toBe(422)
        ->and($withdrawn->headers->get('Location'))->toContain('notice=issuer_plan_cancelled')
        ->and($this->app->make(Elcreator\aFina\Settings\SettingHistory::class)->open())->toBe([])
        ->and(($this->html)())->not->toContain('Planned changes');
});

it('takes an earlier version back through a preview, as a new version', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'accept_warnings' => '1']);
    ($this->rule)('change', ['rule' => '1', 'provider' => 'fakturoid', 'accept_warnings' => '1']);
    $page = ($this->html)();
    $preview = (string) ($this->rule)('restore', ['revision' => '1'])->getContent();
    ($this->rule)('restore', ['revision' => '1', 'token' => afinaPreviewToken($preview)]);
    $versions = $this->app->make(Elcreator\aFina\Settings\SettingHistory::class)->revisions(Elcreator\aFina\Documents\Issuers\IssuerRuleSetting::key('test'));

    expect($page)->toContain('Take this version back')->toContain('saved at once')->toContain('Rule changed')
        ->and($preview)->toContain('Nothing is saved yet')
        ->and(($this->providers)())->toBe(['efaktura'])
        ->and(array_map(static fn ($v) => $v->revision, $versions))->toBe([3, 2, 1])
        ->and((string) ($this->rule)('restore', ['revision' => '9'])->getContent())->toContain('Only a version with a list of its own can be taken back');
});

it('says which version of the rules decided an order', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'country' => 'SK', 'accept_warnings' => '1']);
    $this->issuers->claim(afinaIssuerOrder(), 'efaktura');
    ($this->rule)('change', ['rule' => '1', 'provider' => 'fakturoid', 'country' => 'SK', 'accept_warnings' => '1']);

    expect(($this->html)(['order' => '42']))->toContain('Decided by version 1 of the rules.')->toContain('SK')
        ->and(DB::table('afina_document_issuers')->value('rules_revision'))->toBe(1);
});

it('asks before a change of now leaves a planned change unfit for its date', function () {
    ($this->rule)('add', ['provider' => 'efaktura', 'accept_warnings' => '1']);
    $fields = ['provider' => 'fakturoid', 'effective_on' => '2027-01-16', 'time_zone' => 'Europe/Bratislava'];
    ($this->rule)('add', $fields + ['token' => afinaPreviewToken((string) ($this->rule)('add', $fields)->getContent())]);
    $plan = $this->app->make(Elcreator\aFina\Settings\SettingHistory::class)->open()[0];
    // The form of rule 1 is open, as after its link.
    $asked = ($this->rule)('change', ['rule' => '1', 'provider' => 'fakturoid', 'return' => 'environment=test&edit=1']);
    $preview = (string) ($this->rule)('change', ['rule' => '1', 'provider' => 'fakturoid', 'preview' => '1', 'return' => 'environment=test&edit=1'])->getContent();
    $warning = 'Change ' . $plan->id . ' of these rules is planned from 2027-01-16 (Europe/Bratislava).';

    expect($asked->getStatusCode())->toBe(422)->and((string) $asked->getContent())->toContain($warning)
        ->and(($this->providers)())->toBe(['efaktura'])
        ->and($preview)->toContain($warning)->toContain('Nothing is saved yet');

    $saved = ($this->rule)('change', ['rule' => '1', 'provider' => 'fakturoid', 'accept_warnings' => '1']);

    expect($saved->getStatusCode())->toBe(303)->and(($this->providers)())->toBe(['fakturoid']);
});

it('keeps listing the changes from before the versions however many came after', function () {
    DB::table('afina_document_issuer_rules')->insert(['environment' => 'test', 'rules' => '[{"match":{},"provider":"efaktura"}]', 'revision' => 1,
        'updated_by' => 'manager:1', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
    DB::table('afina_document_issuer_rule_changes')->insert(['id' => 'old-change', 'environment' => 'test', 'revision' => 1, 'action' => 'add', 'rules_before' => null,
        'rules_after' => '[{"match":{},"provider":"efaktura"}]', 'actor_id' => 'manager:1', 'reason' => 'the very first rule', 'created_at' => '2026-12-01 10:00:00']);

    foreach (range(1, 11) as $i) {
        ($this->rule)('change', ['rule' => '1', 'provider' => $i % 2 === 1 ? 'fakturoid' : 'efaktura', 'country' => '', 'accept_warnings' => '1']);
    }

    expect($this->store->state('test')['revision'])->toBe(12)
        ->and(($this->html)())->toContain('Changes before versions were kept')->toContain('the very first rule')
        ->and(($this->rule)('change', ['rule' => '1', 'provider' => 'efaktura', 'preview' => '1'])->getStatusCode())->toBe(422);
});

it('still shows the tab while the settings history is not installed', function () {
    $schema = DB::connection()->getSchemaBuilder();

    foreach (['afina_setting_uses', 'afina_setting_revisions', 'afina_setting_changes', 'afina_settings'] as $table) {
        $schema->drop($table);
    }

    try {
        $page = ($this->html)();
        $rule = ($this->rule)('add', ['provider' => 'efaktura', 'accept_warnings' => '1']);

        expect($page)->toContain('Invoicing')->not->toContain('Planned changes')
            ->and($rule->getStatusCode())->toBe(303)
            ->and(($this->providers)())->toBe(['efaktura']);
    } finally {
        // The test database is shared: the next test needs the history tables back.
        (require afinaPath('database/migrations/2026_12_31_000270_create_afina_setting_history.php'))->up();
    }
});

it('offers the countries, currencies and sites of a rule by name and posts them as before', function () {
    $html = ($this->html)();

    expect(substr_count($html, 'data-af-values>'))->toBe(5)
        ->and(substr_count($html, '<option value="UA">Ukraine (UA)</option>'))->toBe(3)
        ->and($html)->toContain('<option value="EUR">EUR')->toContain('<option value="default">default</option>')
        ->toContain('<option value="*">any known value</option>')
        ->and(substr_count($html, '<option value="?">another site key…</option>'))->toBe(1)
        ->and($html)
        // The posted field, in the form the rules read.
        ->toMatch('~<input type="text" name="country"[^>]*>~');

    ($this->rule)('add', ['provider' => 'fakturoid', 'country' => 'UA, SK', 'currency' => 'EUR', 'domain' => 'default']);

    expect($this->store->rules('test')->rules[0]['match'])->toBe(['country' => ['UA', 'SK'], 'currency' => ['EUR'], 'domain' => ['default']])
        ->and(($this->html)(['edit' => '1']))->toMatch('~<input type="text" name="country"[^>]* value="UA, SK"~');
});

it('names every currency of the table once', function () {
    $names = Elcreator\aFina\Events\CurrencyTable::names();

    expect($names)->toHaveKeys(['EUR', 'UAH', 'JPY', 'KWD', 'CLF'])->and(array_filter($names, static fn ($name, $code) => !str_starts_with($name, $code), ARRAY_FILTER_USE_BOTH))->toBe([]);
});
