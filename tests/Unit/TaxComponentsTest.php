<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Tax\TaxComponent;
use Elcreator\aFina\Tax\TaxExemption;
use Elcreator\aFina\Tax\TaxGap;
use Elcreator\aFina\Tax\TaxMath;
use Elcreator\aFina\Tax\TaxSupport;
use Elcreator\aFina\Tax\TaxTotals;
use Illuminate\Support\Facades\DB;

/** ACC-11: several taxes per line, kept as their source stated them; what has none keeps its payload and hashes. */

/** Hashes computed by the code before ACC-11 for the rows and the document of this file. */
const AFINA_PRE_TAX_PLAIN = 'sha256:69c59818f36ff16205b25824f16bfbed0948d8126832117a7d2a4c0de97c3875';
const AFINA_PRE_TAX_PLAIN_PAYLOAD = 'sha256:b4341828b11576aedb898dc85227aa9bb5d10130b260feadd0b9fc4df409f3be';
const AFINA_PRE_TAX_TAXED = 'sha256:6445f3aa8744bb567fea47658e74e87440fd77999657383dd98addcda72fbc2b';
const AFINA_PRE_TAX_TAXED_PAYLOAD = 'sha256:015f2bb3d439fb0cef2848096cabfbfef1980df791c090ef59367aee8f7c2b0e';
const AFINA_PRE_TAX_DOCUMENT = 'sha256:04d6b62196c35defced191ece5d0a30d91af30fb8c7b52a8f00bc14e3524ff42';
const AFINA_PRE_TAX_FX_DOCUMENT = 'sha256:d7819ae6d092a944a85e9b9997fe22a248deb3bc3d3645797bd5d3ed6a35f5f4';

/** An s_orders row; without arguments it has no tax data at all. */
function afinaTaxRow(array $line = [], array $totals = [], string $currency = 'eur'): array
{
    return [
        'id' => 77, 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e77', 'user_id' => 9,
        'user_info' => json_encode(['id' => 9, 'first_name' => 'Jana', 'email' => 'jana@example.com']), 'delivery_info' => json_encode([]),
        'products' => json_encode([$line + ['line_key' => '7:0', 'product_id' => 7, 'option_id' => 0, 'sku' => 'A-1', 'product_sku' => 'A-1',
            'title' => 'Chair', 'quantity' => 1, 'priceAsFloat' => 100, 'sumAsFloat' => 100]]),
        'totals' => json_encode($totals), 'payment_info' => json_encode([]), 'meta' => json_encode(['integration' => ['environment' => 'live']]),
        'cost' => '100', 'currency' => $currency, 'payment_status' => 0, 'status' => 1,
        'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', 'deleted_at' => null,
    ];
}

function afinaTaxedRow(): array
{
    return afinaTaxRow(['tax_rate' => 23.0, 'tax_code' => 'VAT23', 'tax_amount' => 18.7, 'prices_include_tax' => true],
        ['tax_total' => 18.7, 'grand_total' => 100, 'shipping_tax_rate' => 23, 'prices_include_tax' => true]);
}

/** An added tax of $amount minor units at $rate on $basis. */
function afinaTax(?int $amount, ?string $rate = '21', ?int $basis = 10000, string $currency = 'EUR', mixed ...$more): TaxComponent
{
    return new TaxComponent(...$more + ['category' => TaxComponent::STANDARD, 'basis' => $basis === null ? null : new Money($basis, $currency),
        'rate' => $rate, 'amount' => $amount === null ? null : new Money($amount, $currency), 'included' => false]);
}

/** A tax that its source identified, so that it can be summed. */
function afinaKnownTax(?int $amount, ?string $rate = '21', ?int $basis = 10000, string $currency = 'EUR', mixed ...$more): TaxComponent
{
    return afinaTax($amount, $rate, $basis, $currency, ...$more + ['jurisdiction' => 'ES', 'sourceCode' => 'VAT']);
}

/** 15 % IRPF withheld from 100.00. */
function afinaWithheld(int $amount = 1500, int $basis = 10000): TaxComponent
{
    return new TaxComponent(TaxComponent::WITHHOLDING, TaxComponent::WITHHELD, 'ES', new Money($basis, 'EUR'), '15', new Money($amount, 'EUR'), sourceCode: 'IRPF15');
}

/** @return list<?int> net, taxes, gross, withheld, payable */
function afinaTaxSums(TaxTotals $t): array
{
    return [$t->net?->amount_minor, $t->taxes?->amount_minor, $t->gross?->amount_minor, $t->withheld?->amount_minor, $t->payable?->amount_minor];
}

/** @param list<Money> $money @return list<int> */
function afinaMinor(array $money): array
{
    return array_map(static fn (Money $m) => $m->amount_minor, $money);
}

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps payloads, fingerprints and document hashes of data without tax components', function () {
    $plain = (new OrderMapper())->snapshot(afinaTaxRow());
    $taxed = (new OrderMapper())->snapshot(afinaTaxedRow());
    $fx = afinaDocInvoice(totals: new DocumentTotals(new Money(12300, 'EUR'), new Money(10000, 'EUR'), new Money(2300, 'EUR'),
        [['rate' => '23', 'base_minor' => 10000, 'vat_minor' => 2300]], new Money(57983, 'CZK'), ['rate' => '25.210', 'source' => 'CNB', 'date' => '2027-01-14']));

    expect($plain->fingerprint())->toBe(AFINA_PRE_TAX_PLAIN)
        ->and(EventValidator::payloadHash($plain->toArray()))->toBe(AFINA_PRE_TAX_PLAIN_PAYLOAD)
        ->and($taxed->fingerprint())->toBe(AFINA_PRE_TAX_TAXED)
        ->and(EventValidator::payloadHash($taxed->toArray()))->toBe(AFINA_PRE_TAX_TAXED_PAYLOAD)
        ->and(afinaDocInvoice()->contentHash())->toBe(AFINA_PRE_TAX_DOCUMENT)
        ->and($fx->contentHash())->toBe(AFINA_PRE_TAX_FX_DOCUMENT)
        // Nothing is made up from the single rate.
        ->and($taxed->lines[0]->taxComponents)->toBeNull()
        ->and($taxed->lines[0]->toArray())->not->toHaveKey('tax_components');

    $stored = afinaDocInvoice()->totals->toArray();
    expect(DocumentTotals::fromArray($stored)->toArray())->toBe($stored);
});

it('round-trips every field of a component', function () {
    $component = new TaxComponent(TaxComponent::INTRA_COMMUNITY, TaxComponent::ADDED, 'SK', new Money(-5000, 'EUR'), '0', new Money(0, 'EUR'), true,
        new TaxExemption('VATEX-EU-IC', 'Intra-community supply', 'vies:W123'), 'K');

    expect(TaxComponent::fromArray(json_decode(json_encode($component->toArray()), true)))->toEqual($component)
        ->and(TaxComponent::fromArray(TaxComponent::unknown()->toArray()))->toEqual(TaxComponent::unknown());
});

it('refuses a component that contradicts itself', function (array $args) {
    new TaxComponent(...$args);
})->throws(InvalidArgumentException::class)->with([
    'unknown category' => [['vat']],
    'a reverse charge with an amount' => [['category' => 'reverse_charge', 'amount' => new Money(2300, 'EUR')]],
    'an added withholding' => [['withholding', 'added']],
    'a withheld standard tax' => [['standard', 'withheld']],
    'withheld and in the price' => [['category' => 'withholding', 'direction' => 'withheld', 'included' => true]],
    'a currency as a jurisdiction' => [['category' => 'standard', 'jurisdiction' => 'EUR']],
    'a rate that is no decimal string' => [['category' => 'standard', 'rate' => '1e1']],
    'a negative rate' => [['category' => 'standard', 'rate' => '-5']],
    'two currencies' => [['category' => 'standard', 'basis' => new Money(1, 'EUR'), 'amount' => new Money(1, 'CZK')]],
]);

it('keeps stacked taxes apart and adds them once', function () {
    $gst = afinaTax(500, '5', 10000, 'CAD', jurisdiction: 'CA', sourceCode: 'GST');
    $qst = afinaTax(998, '9.975', 10000, 'CAD', jurisdiction: 'CA-QC', sourceCode: 'QST');
    $line = new OrderLine('1', 1, 0, 'A', 'A', 'Chair', '1', new Money(10000, 'CAD'), new Money(10000, 'CAD'), true, true, taxComponents: [$gst, $qst]);
    $totals = TaxTotals::of($line->lineTotal, $line->taxComponents);

    expect(afinaTaxSums($totals))->toBe([10000, 1498, 11498, 0, 11498])
        ->and($line->toArray()['tax_components'])->toBe([$gst->toArray(), $qst->toArray()])
        ->and(TaxTotals::merge([$gst, $qst]))->toEqual([$gst, $qst])
        ->and(TaxMath::difference($qst)->amount_minor)->toBe(0);
});

it('takes a withheld tax off the payable amount only', function () {
    $taxes = [afinaTax(2100, jurisdiction: 'ES'), afinaWithheld()];

    expect(afinaTaxSums(TaxTotals::of(new Money(10000, 'EUR'), $taxes)))->toBe([10000, 2100, 12100, 1500, 10600]);
});

it('never merges equal zero rates with different treatments', function () {
    $zero = static fn (string $category, ?TaxExemption $why = null) => afinaKnownTax(0, '0', 1000, category: $category, exemption: $why);
    $merged = TaxTotals::merge([
        $zero(TaxComponent::ZERO_RATED), $zero(TaxComponent::EXEMPT, new TaxExemption('E-1')), $zero(TaxComponent::EXEMPT, new TaxExemption('E-2')),
        $zero(TaxComponent::REVERSE_CHARGE), $zero(TaxComponent::EXPORT), $zero(TaxComponent::OUT_OF_SCOPE), $zero(TaxComponent::ZERO_RATED),
    ]);

    expect(array_map(static fn (TaxComponent $c) => [$c->category, $c->exemption?->code, $c->basis->amount_minor], $merged))->toBe([
        ['zero_rated', null, 2000], ['exempt', 'E-1', 1000], ['exempt', 'E-2', 1000], ['reverse_charge', null, 1000], ['export', null, 1000], ['out_of_scope', null, 1000],
    ])->and(afinaTax(1, '21.0')->identity())->toBe(afinaTax(2, '21')->identity())
        ->and(afinaTax(1, '10')->identity())->not->toBe(afinaTax(1, '1')->identity());
});

it('sums positive and negative corrections and leaves the originals as they were', function () {
    $lines = [[afinaKnownTax(2100)], [afinaKnownTax(-420, '21.0', -2000)], [afinaKnownTax(500, '10', 5000)], [afinaKnownTax(-600, '10', -6000)]];
    $before = serialize($lines);
    $merged = TaxTotals::merge(...$lines);

    expect(array_map(static fn (TaxComponent $c) => [$c->rate, $c->basis->amount_minor, $c->amount->amount_minor], $merged))
        ->toBe([['21', 8000, 1680], ['10', -1000, -100]])
        ->and(serialize($lines))->toBe($before)
        ->and((new DocumentTotals(new Money(8580, 'EUR'), taxComponents: $merged))->toArray()['tax_components'][1]['amount']['amount_minor'])->toBe(-100);
});

it('keeps an unknown fact out of every amount that depends on it, and no further', function (TaxComponent $component, array $expected, array $unknowns) {
    $sums = TaxTotals::of(new Money(10000, 'EUR'), [afinaTax(500, '5', jurisdiction: 'ES'), $component]);

    expect(afinaTaxSums($sums))->toBe($expected)->and($component->unknowns())->toBe($unknowns);
})->with([
    'amount' => [fn () => afinaTax(null, jurisdiction: 'ES'), [10000, null, null, 0, null], ['amount']],
    'in the price or not' => [fn () => afinaTax(100, jurisdiction: 'ES', included: null), [null, 600, null, 0, null], ['included']],
    'a zero, wherever it is' => [fn () => afinaTax(0, '0', jurisdiction: 'ES', included: null), [10000, 500, 10500, 0, 10500], ['included']],
    'a withheld amount' => [fn () => new TaxComponent(TaxComponent::WITHHOLDING, TaxComponent::WITHHELD), [10000, 500, 10500, null, null], ['jurisdiction', 'basis', 'rate', 'amount']],
    'everything' => [fn () => TaxComponent::unknown(), [null, null, null, null, null], ['category', 'direction', 'jurisdiction', 'basis', 'rate', 'amount', 'included']],
]);

it('tells "no tax applies" from "nobody told"', function () {
    expect(afinaTaxSums(TaxTotals::of(new Money(10000, 'EUR'), [])))->toBe([10000, 0, 10000, 0, 10000])
        ->and(afinaTaxSums(TaxTotals::of(new Money(10000, 'EUR'), null)))->toBe([null, null, null, null, null])
        ->and((new DocumentTotals(new Money(1, 'EUR'), taxComponents: []))->toArray()['tax_components'])->toBe([])
        ->and(TaxTotals::merge([afinaKnownTax(null)], [afinaKnownTax(100)]))->toEqual([afinaKnownTax(null, basis: 20000)]);
});

it('keeps taxes apart when a fact that identifies them is unknown', function (array $unknown) {
    // Opposite amounts: summed, they would be a zero, which of() counts as known.
    $lists = [[afinaKnownTax(...$unknown + ['amount' => 100, 'rate' => '1']), afinaKnownTax(...$unknown + ['amount' => -100, 'rate' => '1', 'basis' => -10000])], [afinaKnownTax(...$unknown + ['amount' => 100, 'rate' => '1'])]];
    $price = new Money(10000, 'EUR');
    $merged = TaxTotals::merge(...$lists);

    expect($merged)->toEqual(array_merge(...$lists))
        ->and(TaxTotals::of($price, $merged))->toEqual(TaxTotals::of($price, array_merge(...$lists)))
        ->and(TaxTotals::merge($merged, [afinaKnownTax(5), afinaKnownTax(6)]))->toEqual([...$merged, afinaKnownTax(11, basis: 20000)]);
})->with([
    'category' => [['category' => TaxComponent::UNKNOWN]],
    'direction' => [['direction' => TaxComponent::UNKNOWN]],
    'jurisdiction' => [['jurisdiction' => null]],
    'rate' => [['rate' => null]],
    'in the price or not' => [['included' => null]],
    'source code' => [['sourceCode' => null]],
]);

it('keeps every unreadable tax of an order in the sums of its document', function () {
    $lines = array_map(static fn (array $stored) => TaxComponent::read($stored, 'EUR'), [['junk', ['rate' => 21.5, 'source_code' => 'X']], ['junk', ['rate' => 10.5, 'source_code' => 'X']]]);

    expect(TaxTotals::merge(...$lines))->toEqual([TaxComponent::unknown(), TaxComponent::unknown('X'), TaxComponent::unknown(), TaxComponent::unknown('X')])
        // Whether a withheld tax is in the price is no question, so it can be summed.
        ->and(TaxTotals::merge([afinaWithheld()], [afinaWithheld(150, 1000)]))->toEqual([afinaWithheld(1650, 11000)]);
});

it('refuses order totals and taxes in several currencies', function (array $facts) {
    expect(fn () => new OrderTotals(...$facts))->toThrow(InvalidArgumentException::class);
})->with([
    'payable' => [['grandTotal' => new Money(100, 'EUR'), 'payableTotal' => new Money(100, 'CZK')]],
    'withheld' => [['subtotalNet' => new Money(100, 'EUR'), 'withheldTotal' => new Money(10, 'CZK')]],
    'two lists' => [['taxComponents' => [afinaTax(21)], 'shippingTaxComponents' => [afinaTax(21, currency: 'CZK')]]],
    'a list beside a total' => [['shippingGross' => new Money(100, 'EUR'), 'taxComponents' => [afinaTax(21, currency: 'CZK')]]],
]);

it('splits a price that contains its taxes without losing a minor unit', function (int $gross, string $currency, array $rates, int $net, array $taxes) {
    $split = TaxMath::split(new Money($gross, $currency), $rates);

    expect($split['net']->amount_minor)->toBe($net)->and(afinaMinor($split['taxes']))->toBe($taxes)
        ->and($net + array_sum($taxes))->toBe($gross);
})->with([
    'one rate' => [12100, 'EUR', [['rate' => '21']], 10000, [2100]],
    'rounded' => [1000, 'EUR', [['rate' => '23']], 813, [187]],
    'two taxes side by side' => [11498, 'CAD', [['rate' => '5'], ['rate' => '9.975']], 10000, [500, 998]],
    'a tax on a tax' => [11550, 'CAD', [['rate' => '5'], ['rate' => '10', 'on_tax' => true]], 10000, [500, 1050]],
    'JPY has no minor unit' => [1000, 'JPY', [['rate' => '10']], 909, [91]],
    'JPY, two taxes share one yen' => [10, 'JPY', [['rate' => '5'], ['rate' => '5']], 9, [1, 0]],
    'KWD has three decimals' => [1234, 'KWD', [['rate' => '5']], 1175, [59]],
    'a negative correction mirrors the positive' => [-1000, 'EUR', [['rate' => '23']], -813, [-187]],
    'at 0 %' => [1000, 'EUR', [['rate' => '0'], ['rate' => '0.0']], 1000, [0, 0]],
]);

it('reads an inclusive price back to the same amounts', function () {
    ['net' => $net, 'taxes' => [$tax]] = TaxMath::split(new Money(1000, 'JPY'), [['rate' => '10']]);
    $sums = TaxTotals::of(new Money(1000, 'JPY'), [afinaTax($tax->amount_minor, '10', $net->amount_minor, 'JPY', included: true)]);

    expect(afinaTaxSums($sums))->toBe([909, 91, 1000, 0, 1000]);

    $mixed = TaxTotals::of(new Money(12100, 'EUR'), [afinaTax(2100, included: true), afinaTax(300, TaxComponent::NO_RATE, null, category: TaxComponent::OTHER)]);
    expect(afinaTaxSums($mixed))->toBe([10000, 2400, 12400, 0, 12400]);
});

it('rounds by line or by document, and spreads the document tax over the lines', function (string $currency, string $rate, array $bases, array $byLine, int $byDocument, array $shares) {
    $lines = array_map(static fn (int $b) => TaxMath::tax(new Money($b, $currency), $rate), $bases);
    $merged = TaxTotals::merge(array_map(static fn (int $b, Money $t) => afinaKnownTax($t->amount_minor, $rate, $b, $currency), $bases, $lines))[0];
    $document = TaxMath::tax(new Money(array_sum($bases), $currency), $rate);

    expect(afinaMinor($lines))->toBe($byLine)
        ->and($document->amount_minor)->toBe($byDocument)
        ->and(TaxMath::difference($merged)->amount_minor)->toBe(array_sum($byLine) - $byDocument)
        ->and(afinaMinor(TaxMath::allocate($document, $bases)))->toBe($shares)
        ->and(array_sum($shares))->toBe($byDocument);
})->with([
    'EUR' => ['EUR', '21', [33, 33, 33], [7, 7, 7], 21, [7, 7, 7]],
    'EUR, lines round up' => ['EUR', '25', [10, 10, 10], [3, 3, 3], 8, [3, 3, 2]],
    'JPY' => ['JPY', '8', [99, 99, 99], [8, 8, 8], 24, [8, 8, 8]],
    'JPY, lines round down' => ['JPY', '10', [14, 14, 14], [1, 1, 1], 4, [2, 1, 1]],
    'KWD' => ['KWD', '5', [1010, 1010, 1010], [51, 51, 51], 152, [51, 51, 50]],
    'with a negative line' => ['EUR', '10', [105, -25, 14], [11, -3, 1], 9, [10, -2, 1]],
    'all negative' => ['EUR', '25', [-10, -10, -10], [-3, -3, -3], -8, [-3, -3, -2]],
]);

it('refuses to spread over weights that add up to zero', function () {
    TaxMath::allocate(new Money(1, 'EUR'), [100, -100]);
})->throws(InvalidArgumentException::class);

it('passes every tax on or says which one it cannot, with the manual route', function () {
    $support = new TaxSupport('Enter the invoice by hand.', [TaxComponent::STANDARD, TaxComponent::EXEMPT], jurisdictions: ['CA']);
    $codes = static fn (array $components) => array_map(static fn (TaxGap $g) => [$g->code, $g->index, $g->fact], $support->gaps($components));
    $gst = afinaTax(500, '5', jurisdiction: 'CA', sourceCode: 'GST');

    expect($codes([$gst]))->toBe([])
        ->and($codes([afinaTax(500, '5', jurisdiction: 'CA-BC')]))->toBe([])
        ->and($codes([$gst, afinaTax(700, '7', jurisdiction: 'CA-BC')]))->toBe([[TaxGap::STACKED, 1, null]])
        ->and($codes([$gst, afinaWithheld()]))->toBe([[TaxGap::CATEGORY, 1, null], [TaxGap::DIRECTION, 1, null], [TaxGap::JURISDICTION, 1, null]])
        // The currency says nothing about the jurisdiction.
        ->and($codes([afinaTax(500, '5', 10000, 'CAD')]))->toBe([[TaxGap::FACT_UNKNOWN, 0, 'jurisdiction']])
        ->and($codes([afinaTax(null, '5', jurisdiction: 'CA')]))->toBe([[TaxGap::FACT_UNKNOWN, 0, 'amount']])
        ->and(array_column($codes([TaxComponent::unknown()]), 0))->toBe(array_fill(0, 6, TaxGap::FACT_UNKNOWN));

    $mixed = new TaxSupport('aDemo::global.manual', [TaxComponent::STANDARD], perLine: 2);
    expect($mixed->gaps([afinaTax(500, '5', included: true), afinaTax(700, '7')])[0]->code)->toBe(TaxGap::MIXED_INCLUSION);

    $mapping = $mixed->map([afinaTax(500, '5', sourceCode: 'GST'), afinaTax(700, '7', sourceCode: 'PST')],
        static fn (TaxComponent $c) => ['GST' => 'tax-1'][$c->sourceCode] ?? null);
    expect($mapping->complete())->toBeFalse()
        ->and($mapping->targets)->toBe([0 => 'tax-1'])
        ->and([$mapping->gaps[0]->code, $mapping->gaps[0]->index, $mapping->gaps[0]->manualRoute])->toBe([TaxGap::UNMAPPED, 1, 'aDemo::global.manual'])
        ->and($mapping->message())->toBe('Tax 2 (standard, 7 %, jurisdiction unknown, 7.00 EUR, code PST) has no mapping.')
        ->and($mixed->map([afinaTax(500)], static fn () => 'x')->complete())->toBeTrue();

    foreach (TaxGap::CODES as $code) {
        expect($code)->toMatch('/^[A-Z][A-Z0-9_]{2,63}$/D');
    }
});

it('reads stored components of an order and keeps an unreadable one as an unknown tax', function () {
    $vat = afinaTax(2100, jurisdiction: 'ES');
    $order = (new OrderMapper())->snapshot(afinaTaxRow(
        ['tax_components' => [$vat->toArray(), ['rate' => 21.5, 'source_code' => 'X'] + $vat->toArray(), 'junk', afinaTax(1, currency: 'USD')->toArray()]],
        ['tax_components' => [$vat->toArray(), afinaWithheld()->toArray()], 'shipping_tax_components' => [], 'withheld_total' => 15, 'payable_total' => '106.00', 'tax_rounding' => 'line'],
    ));

    expect($order->lines[0]->taxComponents)->toEqual([$vat, TaxComponent::unknown('X'), TaxComponent::unknown(), TaxComponent::unknown()])
        ->and($order->totals->taxComponents)->toEqual([$vat, afinaWithheld()])
        ->and($order->totals->toArray())->toMatchArray(['shipping_tax_components' => [], 'withheld_total' => ['amount_minor' => 1500, 'currency' => 'EUR'],
            'payable_total' => ['amount_minor' => 10600, 'currency' => 'EUR'], 'tax_rounding' => 'line'])
        ->and((new OrderMapper())->snapshot(afinaTaxRow(['tax_components' => 'n/a']))->lines[0]->taxComponents)->toEqual([TaxComponent::unknown()])
        ->and((new OrderMapper())->snapshot(afinaTaxRow([], ['tax_rounding' => 'other']))->totals)->toBeNull()
        ->and($order->withRevision(2)->lines[0]->taxComponents)->toBe($order->lines[0]->taxComponents);
});

it('publishes an order once when tax components first appear, and nothing for an unchanged one', function () {
    $app = afinaDocumentsBoot();
    $ingest = new OrderIngest($app->make(EventPublisher::class));
    $with = afinaTaxRow(['tax_components' => [afinaTax(2100)->toArray(), afinaWithheld()->toArray()]]);

    $ingest->ingest(afinaTaxRow());
    expect(DB::table('afina_source_state')->value('last_fingerprint'))->toBe(AFINA_PRE_TAX_PLAIN)
        ->and($ingest->ingest(afinaTaxRow()))->toBeNull()
        ->and($ingest->ingest($with)?->record->event->event_type)->toBe('OrderUpdated')
        ->and($ingest->ingest($with))->toBeNull()
        ->and((new OrderMapper())->snapshot($with)->priorFingerprints())->toBe([])
        // The formats of earlier versions had no such key.
        ->and((new OrderMapper())->snapshot($with)->olderFingerprints())->toBe((new OrderMapper())->snapshot(afinaTaxRow())->olderFingerprints());

    $journal = json_decode(DB::table('afina_source_journal')->where('revision', 2)->value('after'), true);
    expect(TaxComponent::read($journal['lines'][0]['tax_components'], 'EUR'))->toEqual([afinaTax(2100), afinaWithheld()]);
});

it('stores the tax detail of a document and reads it back', function () {
    afinaDocumentsBoot();
    $totals = new DocumentTotals(new Money(10600, 'EUR'), new Money(10000, 'EUR'), new Money(2100, 'EUR'), taxComponents: [afinaTax(2100), afinaWithheld()],
        gross: new Money(12100, 'EUR'), withheld: new Money(1500, 'EUR'), taxRounding: TaxMath::DOCUMENT);
    $id = afinaDocRegistry()->record(afinaDocInvoice(totals: $totals))->document->id;

    expect(afinaDocQueries()->find($id)->totals)->toEqual($totals);
});

it('refuses a negative total, another currency and an unknown rounding in document totals', function (array $args) {
    new DocumentTotals(...['total' => new Money(100, 'EUR')] + $args);
})->throws(InvalidArgumentException::class)->with([
    'negative gross' => [fn () => ['gross' => new Money(-1, 'EUR')]],
    'withheld in another currency' => [fn () => ['withheld' => new Money(1, 'CZK')]],
    'a component in another currency' => [fn () => ['taxComponents' => [afinaTax(1, currency: 'CZK')]]],
    'no component' => [fn () => ['taxComponents' => ['21']]],
    'rounding' => [fn () => ['taxRounding' => 'receipt']],
]);

it('takes a repeated report of an issued document that only begins or ceases to send the tax detail', function () {
    afinaDocumentsBoot();
    $registry = afinaDocRegistry();
    $totals = afinaDocInvoice()->totals;
    $detail = static fn (int $vat) => $totals->withTaxDetailOf(new DocumentTotals($totals->total, taxComponents: [afinaTax($vat, '23')]));

    $registry->record(afinaDocInvoice());
    $later = $registry->record(afinaDocInvoice(totals: $detail(2300)));
    expect($later->changed)->toBeFalse()->and($later->document->totals->taxComponents)->toBeNull();

    $other = ['externalId' => 'ef-2', 'number' => 'FA-2'];
    $registry->record(afinaDocInvoice(...$other, totals: $detail(2300)));
    $without = $registry->record(afinaDocInvoice(...$other));
    expect($without->changed)->toBeFalse()->and($without->document->totals->taxComponents)->toEqual([afinaTax(2300, '23')]);

    // Another tax, or another total beside the new detail, is other content.
    expect(fn () => $registry->record(afinaDocInvoice(...$other, totals: $detail(2301))))->toThrow(DocumentConflictException::class)
        ->and(fn () => $registry->record(afinaDocInvoice(totals: new DocumentTotals(new Money(12301, 'EUR'), taxComponents: []))))->toThrow(DocumentConflictException::class);

    $draft = ['externalId' => 'ef-3', 'number' => null, 'lifecycle' => DocumentStatus::DRAFT];
    $registry->record(afinaDocInvoice(...$draft));
    expect($registry->record(afinaDocInvoice(...$draft, totals: $detail(2300)))->document->totals->taxComponents)->toEqual([afinaTax(2300, '23')]);
});

it('shows the taxes in the manager and the exemption text only with the documents permission', function () {
    afinaDocumentsWire(afinaManagerBoot());
    $exempt = afinaTax(0, '0', category: TaxComponent::EXEMPT, exemption: new TaxExemption('E-132', 'Printed reason', 'file:proof-7'));
    $document = afinaDocRegistry()->record(afinaDocInvoice(totals: new DocumentTotals(new Money(8500, 'EUR'), gross: new Money(10000, 'EUR'),
        withheld: new Money(1500, 'EUR'), taxComponents: [$exempt, afinaWithheld(), TaxComponent::unknown('LOCAL')])))->document;

    $viewer = (string) afinaManagerGet(['tab' => 'documents', 'order' => '42'])->getContent();
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::DOCUMENTS]);
    $holder = (string) afinaManagerGet(['tab' => 'documents', 'order' => '42'])->getContent();

    expect($viewer)->toContain('Exempt')->toContain('E-132')->toContain('IRPF15')->toContain('Unknown tax')->toContain('not known')->toContain('85.00 EUR')
        ->and($viewer)->not->toContain('Printed reason')->not->toContain('proof-7')->not->toContain('ui_tax')
        ->and($holder)->toContain('Printed reason')->toContain('proof-7')
        ->and($document->toArray()['totals']['tax_components'][0]['exemption'])->toBe(['code' => 'E-132', 'hidden' => ['reason', 'evidence']])
        ->and($document->toArray()['totals']['tax_components'][1]['exemption'])->toBeNull()
        ->and($document->toArray(true)['totals']['tax_components'][0])->toBe($exempt->toArray());

    $lang = require afinaPath('lang/en/global.php');

    foreach (TaxComponent::CATEGORIES as $category) {
        expect($lang)->toHaveKey('ui_tax_category_' . $category);
    }
});
