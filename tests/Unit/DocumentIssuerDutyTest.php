<?php

require_once __DIR__ . '/../documents.php';
require_once __DIR__ . '/../issuers.php';

use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Console\DocumentIssuerCommand;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerReviews;
use Illuminate\Support\Facades\DB;

// A legal duty to issue goes before the rules of the shop. Reasons are made up.

beforeEach(function () {
    $this->app = afinaDocumentsBoot();
    [$this->issuers, $this->fakes] = afinaIssuers('efaktura', 'fakturoid', 'zoho');
    AfinaIssuerRules::test(['match' => ['country' => 'SK'], 'provider' => 'fakturoid'], ['provider' => 'zoho']);
});

it('gives the order to the service that has to issue, whatever the rules say', function (mixed $rules) {
    AfinaIssuerRules::$rules = $rules;
    $this->fakes['efaktura']->answer = IssuerAnswer::required('a domestic company buys');

    $other = $this->issuers->claim(afinaIssuerOrder(), 'fakturoid', 'conn-f');
    $mine = $this->issuers->claim(afinaIssuerOrder(), 'efaktura', 'conn-e');

    expect($other)->toMatchObject(['status' => 'other', 'owner' => 'efaktura', 'rule' => 'required', 'code' => ''])
        ->and($other->message)->toBe('efaktura has to issue the documents of this order by law: a domestic company buys')
        ->and($other->outcome())->toMatchObject(['kind' => DeliveryOutcome::SUCCEEDED, 'receipt' => ['skipped' => 'other_issuer', 'issuer' => 'efaktura']])
        ->and($mine)->toMatchObject(['status' => 'mine', 'connectionId' => 'conn-e'])
        ->and($this->issuers->assignment(afinaIssuerIdentity()))
        ->toMatchObject(['state' => 'assigned', 'provider' => 'efaktura', 'rule' => 'required', 'reason' => 'a domestic company buys', 'code' => '']);
})->with([
    'a rule picks another service' => [['test' => [['provider' => 'fakturoid']]]],
    'no rules' => [[]],
    'rules with a mistake' => [['test' => [['match' => ['land' => 'SK'], 'provider' => 'zoho']]]],
]);

it('waits for the country of the buyer also when a service has to issue', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('a domestic company buys');

    expect($this->issuers->claim(afinaIssuerOrder(country: null), 'efaktura'))->toMatchObject(['status' => 'unresolved', 'code' => 'ISSUER_NO_COUNTRY'])
        ->and($this->issuers->claim(afinaIssuerOrder(), 'efaktura'))->toMatchObject(['status' => 'mine', 'rule' => 'required']);
});

it('leaves the order to a person when two services have to issue, also when a rule picks one of them', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('duty A');
    $this->fakes['fakturoid']->answer = IssuerAnswer::required('duty B');

    $decision = $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');

    expect($decision)->toMatchObject(['status' => 'unresolved', 'owner' => '', 'code' => 'ISSUER_SEVERAL_REQUIRED'])
        ->and($decision->message)->toBe('Several services have to issue for this order by law (efaktura, fakturoid). efaktura: duty A; fakturoid: duty B')
        ->and($decision->outcome())->toMatchObject(['kind' => DeliveryOutcome::PARKED, 'code' => 'ISSUER_SEVERAL_REQUIRED']);
});

it('leaves the order to a person while a duty may hold, also beside a certain duty of another service', function (?IssuerAnswer $fakturoid, string $message) {
    $this->fakes['efaktura']->answer = IssuerAnswer::mayBeRequired('the tax number of the buyer is missing');
    $this->fakes['fakturoid']->answer = $fakturoid;

    $decision = $this->issuers->claim(afinaIssuerOrder(), 'fakturoid');

    expect($decision)->toMatchObject(['status' => 'unresolved', 'code' => 'ISSUER_MAY_BE_REQUIRED', 'message' => $message])
        ->and($decision->outcome()->kind)->toBe(DeliveryOutcome::PARKED);

    // The order was completed: there is no duty, the rules decide again.
    $this->fakes['efaktura']->answer = IssuerAnswer::no('a consumer buys');
    $this->fakes['fakturoid']->answer = null;

    expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['status' => 'mine', 'rule' => 'rule:1'])
        ->and($this->issuers->assignment(afinaIssuerIdentity())->reason)->toBe('');
})->with([
    'a rule picks another service' => [null, 'efaktura may have to issue for this order by law, but cannot tell. efaktura: the tax number of the buyer is missing'],
    'another one has to' => [fn () => IssuerAnswer::required('duty B'),
        'efaktura may have to issue for this order by law, but cannot tell; fakturoid has to. efaktura: the tax number of the buyer is missing; fakturoid: duty B'],
]);

it('keeps the rules as they were for a plain unclear or no of a service they do not pick', function (IssuerAnswer $answer) {
    $this->fakes['efaktura']->answer = $answer;

    expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid'))->toMatchObject(['status' => 'mine', 'rule' => 'rule:1']);
})->with([fn () => IssuerAnswer::unclear('no data'), fn () => IssuerAnswer::no('not here')]);

it('stops the only service just for a duty that may hold', function (?IssuerAnswer $answer, string $status, string $rule, string $code) {
    [$issuers, $fakes] = afinaIssuers('efaktura');
    $fakes['efaktura']->answer = $answer;

    expect($issuers->claim(afinaIssuerOrder(), 'efaktura'))->toMatchObject(['status' => $status, 'rule' => $rule, 'code' => $code]);
})->with([
    'yes' => [null, 'mine', 'only', ''],
    'no' => [fn () => IssuerAnswer::no('a consumer'), 'mine', 'only', ''],
    'unclear' => [fn () => IssuerAnswer::unclear('no data'), 'mine', 'only', ''],
    'required' => [fn () => IssuerAnswer::required('duty'), 'mine', 'required', ''],
    'may be required' => [fn () => IssuerAnswer::mayBeRequired('no tax number'), 'unresolved', '', 'ISSUER_MAY_BE_REQUIRED'],
]);

it('does not ask a service without a connection that issues', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('duty');
    $this->fakes['efaktura']->issues = false;

    expect($this->issuers->claim(afinaIssuerOrder(), 'fakturoid')->rule)->toBe('rule:1');
});

it('keeps an order with a document or an owner where it is, whatever duty is named later', function () {
    $this->fakes['zoho']->holdings['1'] = IssuerHolding::document('conn-z');
    $this->issuers->claim(afinaIssuerOrder('2'), 'fakturoid');
    $this->fakes['efaktura']->answer = IssuerAnswer::required('duty');

    expect($this->issuers->claim(afinaIssuerOrder('1'), 'efaktura'))->toMatchObject(['owner' => 'zoho', 'rule' => 'document'])
        ->and($this->issuers->claim(afinaIssuerOrder('2'), 'efaktura'))->toMatchObject(['owner' => 'fakturoid', 'rule' => 'rule:1']);
});

it('shows the duty in a preview, in the command and in the review, and lets a person decide', function () {
    $command = fn () => afinaRunCommand(new DocumentIssuerCommand(), ['order' => '42', '--environment' => 'test'], $this->issuers, new OrderSources())[1];
    $reviews = new IssuerReviews($this->issuers, $this->app->make(IssuerRegistry::class));
    $this->fakes['efaktura']->answer = IssuerAnswer::mayBeRequired('the tax number of the buyer is missing');
    $this->issuers->claim(afinaIssuerOrder(), 'zoho');
    $item = $reviews->open(1)[0];

    expect($item->code)->toBe('ISSUER_MAY_BE_REQUIRED')
        ->and($item->details['why'])->toContain('the tax number of the buyer is missing')
        ->and($command())->toContain('not decided: ISSUER_MAY_BE_REQUIRED.')->toContain('the tax number of the buyer is missing');

    $reviews->resolveWith($item->id, 'assign.zoho', 'manager:5', 'no duty, says the accountant');

    expect($this->issuers->claim(afinaIssuerOrder(), 'zoho'))->toMatchObject(['status' => 'mine', 'rule' => 'operator']);

    DB::table('afina_document_issuers')->delete();
    $this->fakes['efaktura']->answer = IssuerAnswer::required('a domestic company buys');

    expect($this->issuers->preview(afinaIssuerOrder(), 'zoho'))->toMatchObject(['owner' => 'efaktura', 'rule' => 'required',
        'message' => 'efaktura has to issue the documents of this order by law: a domestic company buys'])
        ->and(DB::table('afina_document_issuers')->count())->toBe(0);

    $this->issuers->claim(afinaIssuerOrder(), 'efaktura');

    expect($command())->toContain('efaktura (required)')->toEndWith('It has to issue by law: a domestic company buys');
});

it('masks secrets in the reason and fits it into its column', function () {
    $this->fakes['efaktura']->answer = IssuerAnswer::required('token=abcdef ' . str_repeat('long ', 200));
    $this->issuers->claim(afinaIssuerOrder(), 'efaktura');
    $reason = $this->issuers->assignment(afinaIssuerIdentity())->reason;

    expect(strlen($reason))->toBeLessThanOrEqual(500)->and($reason)->not->toContain('abcdef')
        ->and(fn () => IssuerAnswer::required(' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => IssuerAnswer::mayBeRequired(''))->toThrow(InvalidArgumentException::class);
});

it('takes only the payer country as billing_country, never the delivery country', function (array $order, ?string $rule, ?string $code) {
    AfinaIssuerRules::test(['match' => ['billing_country' => 'sk'], 'provider' => 'fakturoid'], ['provider' => 'zoho']);

    expect($this->issuers->ruleErrors('test'))->toBe([])
        ->and($this->issuers->preview(afinaIssuerOrder(...$order), 'zoho'))->toMatchObject(['rule' => $rule, 'code' => $code]);
})->with([
    'the payer' => [['shipping' => ['country' => 'CZ']], 'rule:1', ''],
    'another payer' => [['country' => 'DE', 'shipping' => ['country' => 'SK']], 'rule:2', ''],
    'only a delivery country' => [['country' => null, 'shipping' => ['country' => 'SK']], '', 'ISSUER_NO_COUNTRY'],
]);

it('refuses a country name in billing_country', function () {
    AfinaIssuerRules::test(['match' => ['billing_country' => 'Slovakia'], 'provider' => 'zoho']);

    expect($this->issuers->ruleErrors('test')[0])->toContain('billing_country takes two-letter country codes');
});
