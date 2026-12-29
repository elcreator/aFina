<?php

require_once __DIR__ . '/../manager.php';
require_once __DIR__ . '/../documents.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\LiveCapabilities;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentDeadline;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Mcp\Tools\ObligationFulfilTool;
use Elcreator\aFina\Mcp\Tools\ObligationReopenTool;
use Elcreator\aFina\Mcp\Tools\ObligationsTool;
use Elcreator\aFina\Obligations\ConfigurationObligations;
use Elcreator\aFina\Obligations\DeadlineObligations;
use Elcreator\aFina\Obligations\Obligation;
use Elcreator\aFina\Obligations\ObligationException;
use Elcreator\aFina\Obligations\ObligationMarks;
use Elcreator\aFina\Obligations\ObligationPage;
use Elcreator\aFina\Obligations\ObligationScope;
use Elcreator\aFina\Obligations\ObligationSource;
use Elcreator\aFina\Obligations\ObligationSources;
use Elcreator\aFina\Obligations\Obligations;
use Elcreator\aFina\Obligations\PollObligations;
use Elcreator\aFina\Review\DigestMailer;
use Elcreator\aFina\Review\ReviewDigest;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** A connector's duties over an array: a skipped refund, a credit note the accountant owes. */
class FakeObligationSource implements ObligationSource
{
    public bool $broken = false;
    public bool $paged = false;
    /** @var array<string, Obligation> */
    public array $rows = [];

    public function key(): string
    {
        return 'fakebooks';
    }

    public function label(): string
    {
        return 'Fake books';
    }

    public function filters(): array
    {
        return ['order', 'connection', 'environment', 'code', 'period', 'entity'];
    }

    public function counts(ObligationScope $scope): array
    {
        $this->broken && throw new RuntimeException('db down');
        $out = [];

        foreach ($this->rows as $o) {
            $out[$o->state] = ($out[$o->state] ?? 0) + 1;
        }

        return $out;
    }

    public function page(ObligationScope $scope, int $page): ObligationPage
    {
        $this->broken && throw new RuntimeException('db down');

        $rows = array_values(array_filter($this->rows, static fn (Obligation $o) => in_array($o->state, $scope->states(), true)
            && ($scope->filter('order') === null || $o->order === $scope->filter('order'))));

        return $this->paged ? new ObligationPage(array_slice($rows, ($page - 1) * ObligationSource::PAGE_SIZE, ObligationSource::PAGE_SIZE), $page * ObligationSource::PAGE_SIZE < count($rows)) : new ObligationPage($rows);
    }

    public function find(string $ref, ObligationScope $scope): ?Obligation
    {
        return $this->rows[$ref] ?? null;
    }
}

/** A package's review source: what a person has to decide. */
final class FakeObligationReview implements ReviewSource
{
    /** @var list<ReviewItem> */
    public array $items = [];

    public function key(): string
    {
        return 'refunds';
    }

    public function label(): string
    {
        return 'Refund reviews';
    }

    public function openCount(?DateTimeInterface $since = null): int
    {
        return count($this->items);
    }

    public function open(int $page, array $filters = []): array
    {
        return array_slice(array_values(array_filter($this->items, static fn (ReviewItem $i) => ($filters['code'] ?? $i->code) === $i->code)), ($page - 1) * ReviewSource::PAGE_SIZE, ReviewSource::PAGE_SIZE);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
    }
}

final class ObligationDigestMailer implements DigestMailer
{
    public array $sent = [];

    public function send(string $to, string $subject, string $body): void
    {
        $this->sent[] = $body;
    }
}

function afinaObligationDuty(string $ref, string $state, mixed ...$o): Obligation
{
    return new Obligation(...$o + ['source' => 'fakebooks', 'ref' => $ref, 'kind' => 'credit_note', 'title' => 'Credit note for refund ' . $ref, 'state' => $state,
        'origin' => 'Refund of order 42', 'order' => '42', 'connectionId' => 'c1', 'environment' => 'live', 'details' => ['delivered' => 'true']]);
}

beforeEach(function () {
    $this->app = afinaDocumentsWire(afinaManagerBoot()); // the clock stands at 2027-01-15 09:30 UTC
    $this->app->singleton(ReviewSources::class);
    $this->app->singleton(ObligationSources::class);
    $this->connector = new FakeObligationSource();
    $this->review = new FakeObligationReview();
    $this->app->make(ObligationSources::class)->add($this->connector);
    $this->app->make(ReviewSources::class)->add($this->review);
    $this->connections = [];

    $line = static fn (CapabilityArea $area, CapabilityLevel $level, array $needs = []) => new Capability($area, TransactionType::REFUND, $level,
        evidence: new CapabilityEvidence('docs/refunds.md#refunds', 'tests/Unit/RefundsTest.php::exports a refund', ['Books 3.1'], '2026-12-01'),
        effectiveFrom: '2026-01-01', manualRoute: 'Create the credit note in Books.', needs: $needs);
    $this->registry = new CapabilityRegistry();
    $this->registry->register('books', static fn () => new CapabilityDeclaration('books', 'example/books', 1, [
        $line(CapabilityArea::ADJUSTMENT, CapabilityLevel::ASSISTED, [CapabilityNeed::setting('refund_export', 'Switch on the refund export.')]),
    ]), static fn (Connection $c) => new LiveCapabilities(settings: ['refund_export' => $c->config()['refund_export'] ?? null]));

    $this->app->bind(Obligations::class, fn ($app) => new Obligations($app->make(ObligationSources::class), $app->make(ReviewSources::class), new ObligationMarks(),
        new DeadlineObligations(), new PollObligations(7), new ConfigurationObligations($this->registry, fn () => $this->connections)));

    $deadline = static fn (string $kind, string $due) => new DocumentDeadline($kind, $due, 'Europe/Bratislava', 'SK 222/2004 § 85o');
    // Overdue (last day 2027-01-14), due today (2027-01-15) and far (2027-02-15), of two issuers, two connections and two orders.
    $this->late = afinaDocRegistry()->record(afinaDocInvoice(connectionId: 'c1', deadlines: [$deadline('report_by', '2027-01-14')]))->document;
    $this->soon = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-2', number: 'FA-2027-0002', issuerId: '2020999999', connectionId: 'c2',
        links: [DocumentLink::order('scommerce', '43')], deadlines: [$deadline('issue_by', '2027-01-15')]))->document;
    $this->far = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-3', number: 'FA-2027-0003', connectionId: 'c1', deadlines: [$deadline('report_by', '2027-02-15')]))->document;
    $this->ops = function (array $permissions, string $channel = Access::MANAGER): Operations {
        afinaMcpAs(7, $permissions);

        return new Operations(Container::getInstance(), new Access(7, $channel));
    };
    $this->items = fn (array $args = [], array $permissions = [Permissions::VIEW]): array => array_merge(...array_column(($this->ops)($permissions)->obligations($args)['sources'], 'items'));
    $this->duty = fn (array $items, string $source, string $needle) => array_values(array_filter($items, static fn (array $i) => $i['source'] === $source && str_contains($i['ref'], $needle)))[0] ?? null;
});

afterEach(function () {
    Carbon::setTestNow();
    date_default_timezone_set('UTC');
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('lists the deadlines of documents by the clock with their source, scope and last check', function () {
    $items = ($this->items)(['source' => 'deadlines']);
    $byKind = array_column($items, null, 'kind');

    expect(array_column($items, 'kind'))->toBe(['report_by', 'issue_by', 'report_by'])
        ->and($items[0])->toMatchArray(['state' => 'overdue', 'outstanding' => true, 'origin' => 'SK 222/2004 § 85o', 'legal_entity' => '2020123456', 'connection_id' => 'c1',
            'order' => '42', 'period' => '2027-01', 'due_date' => '2027-01-14', 'due_at' => '2027-01-14T23:00:00.000Z', 'provider' => 'efaktura', 'environment' => 'test'])
        ->and($items[0]['last_checked_at'])->not->toBeNull()
        ->and($items[0]['links'][0]['url'])->toBe('?tab=documents&number=FA-2027-0001')
        ->and($byKind['issue_by'])->toMatchArray(['state' => 'due', 'legal_entity' => '2020999999', 'order' => '43'])
        ->and(($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines'])['sources'][0]['counts'])->toBe(['due' => 2, 'overdue' => 1]);
});

it('changes a deadline from due to overdue at the end of its last day in its own time zone', function (string $now, string $state) {
    Carbon::setTestNow($now);
    $soon = ($this->duty)(($this->items)(['source' => 'deadlines', 'state' => 'all']), 'deadlines', $this->soon->id);

    expect($soon['state'])->toBe($state);
})->with([
    'a second before 2027-01-16 00:00 in Bratislava' => ['2027-01-15 22:59:59', 'due'],
    'at midnight there' => ['2027-01-15 23:00:00', 'overdue'],
]);

it('reads a date without a zone in the time zone of the site', function () {
    $this->review->items = [new ReviewItem('r1', 'REFUND_NO_CREDIT_NOTE', 'order:42', Carbon::now(), 'Refund without credit note', deadline: '2027-01-15')];
    Carbon::setTestNow('2027-01-15 08:00:00');
    $utc = ($this->duty)(($this->items)(['source' => 'review_refunds']), 'review_refunds', 'r1');

    // The 15th is over in Auckland while it is still afternoon of the 15th in UTC.
    date_default_timezone_set('Pacific/Auckland');
    Carbon::setTestNow('2027-01-16 02:00:00');
    $auckland = ($this->duty)(($this->items)(['source' => 'review_refunds']), 'review_refunds', 'r1');

    expect($utc['state'])->toBe('due')->and($auckland['state'])->toBe('overdue');
});

it('reads a date without a zone in the time zone of the business when it is set', function (string $now, string $state) {
    $this->review->items = [new ReviewItem('r1', 'REFUND_NO_CREDIT_NOTE', 'order:42', Carbon::now(), 'Refund without credit note', deadline: '2027-01-15')];
    afinaBusinessZone('America/Los_Angeles');
    date_default_timezone_set('Pacific/Auckland');
    Carbon::setTestNow(Carbon::parse($now, 'UTC'));
    $counts = array_column(($this->ops)([Permissions::VIEW])->obligations(['source' => 'review_refunds', 'state' => 'all'])['sources'], 'counts', 'key');

    expect(($this->duty)(($this->items)(['source' => 'review_refunds']), 'review_refunds', 'r1')['state'])->toBe($state)
        ->and(json_encode($counts))->toContain('"' . $state . '":1');
})->with([
    'the last second of the day in Los Angeles' => ['2027-01-16 07:59:59', 'due'],
    'midnight there' => ['2027-01-16 08:00:00', 'overdue'],
]);

it('scopes the list by legal entity, connection, order, period, kind and state in the query', function () {
    $kinds = fn (array $args) => array_column(($this->items)($args + ['source' => 'deadlines', 'state' => 'all']), 'kind');

    expect($kinds(['entity' => '2020999999']))->toBe(['issue_by'])
        ->and($kinds(['connection' => 'c1']))->toBe(['report_by', 'report_by'])
        ->and($kinds(['order' => '43']))->toBe(['issue_by'])
        ->and($kinds(['period' => '2027-02']))->toBe(['report_by'])
        ->and($kinds(['code' => 'issue_by']))->toBe(['issue_by'])
        ->and($kinds(['state' => 'overdue']))->toBe(['report_by'])
        ->and($kinds(['environment' => 'live']))->toBe([])
        ->and($kinds(['entity' => '2020123456', 'connection' => 'c1', 'period' => '2027-01']))->toBe(['report_by'])
        ->and(fn () => ($this->ops)([Permissions::VIEW])->obligations(['period' => '2027-13']))->toThrow(AdminFailure::class, 'YYYY-MM')
        ->and(fn () => ($this->ops)([Permissions::VIEW])->obligations(['state' => 'late']))->toThrow(AdminFailure::class, 'outstanding')
        ->and(fn () => ($this->ops)([Permissions::VIEW])->obligations(['source' => 'nope']))->toThrow(AdminFailure::class, 'Unknown obligation source');
});

it('pages each source and leaves out a source that cannot apply a filter, saying so', function () {
    $list = ($this->ops)([Permissions::VIEW])->obligations(['order' => '43']);

    expect($list['unscoped'])->toBe(['polls', 'configuration', 'review_refunds'])
        ->and(array_column($list['sources'], 'source'))->toBe(['deadlines', 'fakebooks']);

    for ($i = 0; $i < 52; $i++) {
        afinaDocRegistry()->record(afinaDocInvoice(externalId: "bulk-{$i}", number: "FA-B-{$i}", deadlines: [new DocumentDeadline('report_by', '2027-01-10', 'Europe/Bratislava')]));
    }

    $first = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines', 'state' => 'overdue']);
    $second = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines', 'state' => 'overdue', 'page' => 2]);

    expect(count($first['sources'][0]['items']))->toBe(50)->and($first['has_more'])->toBeTrue()
        ->and(count($second['sources'][0]['items']))->toBe(3)->and($second['has_more'])->toBeFalse()
        ->and($first['sources'][0]['counts']['overdue'])->toBe(53);
});

it('shows amounts only with the documents permission and never customer data', function () {
    $view = ($this->items)(['source' => 'deadlines'], [Permissions::VIEW]);
    $documents = ($this->items)(['source' => 'deadlines'], [Permissions::VIEW, Permissions::DOCUMENTS]);

    expect($view[0])->not->toHaveKey('amount_minor')
        ->and($documents[0])->toMatchArray(['amount_minor' => 12300, 'currency' => 'EUR'])
        ->and(json_encode([$view, $documents]))->not->toContain('Odberateľ')->not->toContain('12345678');
});

it('reads a failed poll, a stale one and entities never read as unknown, with the last successful check', function () {
    $row = fn (string $id, array $o) => DB::table('afina_reconciliations')->insert($o + ['uuid' => "00000000-0000-4000-8000-0000000000{$id}", 'identity_hash' => str_repeat($id, 32),
        'provider' => 'books', 'connection_id' => 'c1', 'environment' => 'live', 'organization' => 'org-1', 'entity_type' => 'invoice', 'stable_id' => "inv-{$id}",
        'local_id' => $id, 'checked_at' => '2027-01-14T09:00:00.000Z', 'created_at' => '2026-11-01 10:00:00']);
    $row('11', []); // fresh: nothing to report
    $row('12', ['connection_id' => 'c2', 'failure' => 'error', 'failures' => 2, 'checked_at' => '2027-01-14T08:00:00.000Z']);
    $row('13', ['connection_id' => 'c3', 'checked_at' => '2027-01-02T08:00:00.000Z']);
    $row('14', ['connection_id' => 'c4', 'checked_at' => null]);

    $items = ($this->items)(['source' => 'polls']);
    $byConnection = array_column($items, null, 'connection_id');

    expect(array_keys($byConnection))->toBe(['c4', 'c3', 'c2'])
        ->and($byConnection['c2'])->toMatchArray(['state' => 'unknown', 'outstanding' => true, 'flags' => ['stale_poll'], 'last_checked_at' => '2027-01-14T08:00:00.000Z', 'legal_entity' => 'org-1'])
        ->and($byConnection['c2']['details']['failed_last_read'])->toBe('1')
        ->and($byConnection['c3']['last_checked_at'])->toBe('2027-01-02T08:00:00.000Z')
        ->and($byConnection['c4'])->toMatchArray(['last_checked_at' => null, 'flags' => ['stale_poll', 'historical_gap']])
        ->and(($this->items)(['source' => 'polls', 'connection' => 'c3']))->toHaveCount(1);

    DB::table('afina_reconciliations')->where('connection_id', 'c2')->update(['failure' => null, 'failures' => 0, 'checked_at' => '2027-01-15T09:00:00.000Z']);

    expect(array_column(($this->items)(['source' => 'polls']), 'connection_id'))->toBe(['c4', 'c3']);
});

it('compares the creation time of a never-read entity in the column\'s own zone', function (string $zone, string $local, bool $listed) {
    afinaSiteZone($zone);
    Carbon::setTestNow('2027-01-15T12:00:00Z');
    DB::table('afina_reconciliations')->insert(['uuid' => '00000000-0000-4000-8000-000000000021', 'identity_hash' => str_repeat('c', 64), 'provider' => 'books',
        'connection_id' => 'c9', 'environment' => 'live', 'organization' => 'org-1', 'entity_type' => 'invoice', 'stable_id' => 'inv-9', 'local_id' => '9',
        'checked_at' => null, 'created_at' => $local]);
    $items = ($this->items)(['source' => 'polls', 'connection' => 'c9']);
    afinaSiteZone(null);

    expect($items !== [])->toBe($listed);
})->with([
    // Stale before 2027-01-08 12:00 UTC: 07:00 UTC in Auckland, 14:00 UTC in New York.
    'old in Auckland' => ['Pacific/Auckland', '2027-01-08 20:00:00', true],
    'new in New York' => ['America/New_York', '2027-01-08 09:00:00', false],
]);

it('shows an export switched off as blocked with its remedy, and an inactive connection once', function () {
    $this->connections = [
        new Connection('1', 'books', 'accounting', 'live', 'acme', 'active', ['refund_export' => true], 1, 1, null, true),
        new Connection('2', 'books', 'accounting', 'live', 'beta', 'active', ['refund_export' => false], 1, 1, null, true),
        new Connection('3', 'books', 'accounting', 'test', 'gamma', 'disabled', ['refund_export' => true], 1, 1, null, true),
    ];
    $items = ($this->items)(['source' => 'configuration']);

    expect(array_column($items, 'connection_id'))->toBe(['2', '3'])
        ->and($items[0])->toMatchArray(['state' => 'blocked', 'flags' => ['disabled_export', 'missing_configuration'], 'remedy' => 'Switch on the refund export.', 'kind' => 'setting_off'])
        ->and($items[1])->toMatchArray(['state' => 'blocked', 'kind' => 'connection_inactive', 'environment' => 'test'])
        ->and(($this->items)(['source' => 'configuration', 'connection' => '1']))->toBe([])
        ->and(($this->items)(['source' => 'configuration', 'environment' => 'live']))->toHaveCount(1);
});

it('classifies a review as due, overdue or blocked and shows its facts only with the amounts permission', function () {
    $this->review->items = [
        new ReviewItem('r1', 'REFUND_NO_CREDIT_NOTE', 'order:42', Carbon::now(), 'Refund without credit note', details: ['amount' => '10.00 EUR'], deadline: '2027-01-10'),
        new ReviewItem('r2', 'REFUND_NO_CREDIT_NOTE', 'order:43', Carbon::now(), 'Another refund', deadline: '2027-01-20'),
        new ReviewItem('r3', 'EXTERNAL_CREDIT', 'order:44', Carbon::now(), 'Credit note asked from the accountant', pending: 'The accountant issues it in Books.'),
    ];
    $list = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'review_refunds']);
    $items = array_column($list['sources'][0]['items'], null, 'ref');

    expect(array_column($items, 'state', 'ref'))->toBe(['r1' => 'overdue', 'r2' => 'due', 'r3' => 'blocked'])
        ->and($list['sources'][0]['counts'])->toBe(['overdue' => 1, 'due' => 1, 'blocked' => 1])
        ->and($items['r1']['review'])->toBe(['source' => 'refunds', 'id' => 'r1'])
        ->and($items['r1']['details'])->not->toHaveKey('amount')
        ->and($items['r3']['remedy'])->toBe('The accountant issues it in Books.')
        ->and(array_column(($this->items)(['source' => 'review_refunds', 'code' => 'EXTERNAL_CREDIT']), 'ref'))->toBe(['r3'])
        ->and(($this->items)(['source' => 'review_refunds'], [Permissions::VIEW, Permissions::DOCUMENTS])[0]['details']['amount'])->toBe('10.00 EUR');
});

it('keeps delivery success apart from the outcome a connector reports and shows a failed source as failed, not empty', function () {
    $this->connector->rows = [
        'refund-9' => afinaObligationDuty('refund-9', 'skipped', title: 'Refund 9 was skipped'),
        'credit-3' => afinaObligationDuty('credit-3', 'blocked', title: 'Credit note 3 waits for the accountant'),
        'done-1' => afinaObligationDuty('done-1', 'verified'),
    ];
    $list = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'fakebooks']);

    expect(array_column($list['sources'][0]['items'], 'state', 'ref'))->toBe(['refund-9' => 'skipped', 'credit-3' => 'blocked'])
        ->and($list['sources'][0]['items'][0]['details']['delivered'])->toBe('true')
        ->and($list['sources'][0]['outstanding'])->toBe(2);

    $this->connector->broken = true;
    $broken = ($this->ops)([Permissions::VIEW])->obligations([]);

    expect(array_column($broken['sources'], 'failed', 'source')['fakebooks'])->toBeTrue()
        ->and(array_column($broken['sources'], 'source'))->toContain('deadlines');
});

it('pages the duties done by hand like any other list, with a has_more for each page', function () {
    $marks = new ObligationMarks();

    for ($i = 1; $i <= 120; $i++) {
        $this->connector->rows["r-{$i}"] = $duty = afinaObligationDuty("r-{$i}", 'skipped');
        $marks->fulfil($duty, 'manager:7', null, null);
    }

    $read = fn (int $page) => ($this->ops)([Permissions::VIEW])->obligations(['source' => 'fakebooks', 'state' => 'manually_fulfilled', 'page' => $page]);
    $pages = [$read(1), $read(2), $read(3), $read(4)];
    $refs = array_merge(...array_map(static fn (array $p) => array_column($p['sources'][0]['items'], 'ref'), $pages));

    expect(array_map(static fn (array $p) => count($p['sources'][0]['items']), $pages))->toBe([50, 50, 20, 0])
        ->and(array_map(static fn (array $p) => $p['has_more'], $pages))->toBe([true, true, false, false])
        ->and($refs)->toHaveCount(120)->and(array_unique($refs))->toHaveCount(120)
        ->and($pages[0]['sources'][0]['counts']['manually_fulfilled'])->toBe(120);
});

it('puts the duties done by hand before the pages of the source that lists the state itself', function () {
    $marks = new ObligationMarks();

    for ($i = 1; $i <= 52; $i++) {
        $this->connector->rows["r-{$i}"] = $duty = afinaObligationDuty("r-{$i}", 'skipped');
        $marks->fulfil($duty, 'manager:7', null, null);
    }

    $read = fn (int $page) => ($this->ops)([Permissions::VIEW])->obligations(['source' => 'fakebooks', 'state' => 'manually_fulfilled', 'page' => $page]);
    $this->connector->rows['waived-1'] = afinaObligationDuty('waived-1', 'manually_fulfilled');
    [$second, $last] = [$read(2), $read(3)];

    expect(array_column($last['sources'][0]['items'], 'ref'))->toBe(['waived-1'])->and($second['sources'][0]['items'])->toHaveCount(2)
        ->and($second['has_more'])->toBeTrue()
        ->and($last['has_more'])->toBeFalse();
});

it('does not present the total of the sources that answered as the whole when one fails', function () {
    $service = $this->app->make(Obligations::class);
    $whole = $service->outstanding();
    $this->connector->rows = ['refund-9' => afinaObligationDuty('refund-9', 'skipped')];
    $with = $service->outstanding();
    $this->connector->broken = true;
    $partial = $service->outstanding();
    afinaMcpAs(7, [Permissions::VIEW]);
    $page = (string) afinaManagerGet(['tab' => 'obligations'])->getContent();

    expect($whole['failed'])->toBe([])->and($with['count'])->toBe($whole['count'] + 1)
        ->and($partial['failed'])->toBe(['fakebooks'])->and($partial['count'])->toBe($whole['count'])
        ->and(($this->ops)([Permissions::VIEW])->obligationCount())->toBe(['count' => $whole['count'], 'failed' => true])
        ->and($page)->toContain('title="Some of the sources could not be read, so the count is unknown."')->not->toContain('title="Outstanding obligations');
});

it('refuses a source key that aFina uses itself', function () {
    $sources = new ObligationSources();
    $make = static fn (string $key) => new class($key) extends FakeObligationSource {
        public function __construct(private string $name)
        {
        }

        public function key(): string
        {
            return $this->name;
        }
    };

    foreach (['deadlines', 'polls', 'configuration', 'review_x', 'A'] as $key) {
        expect(fn () => $sources->add($make($key)))->toThrow(InvalidArgumentException::class);
    }

    $sources->add($make('books_x'));

    expect(fn () => $sources->add($make('books_x')))->toThrow(InvalidArgumentException::class);
});

it('records a duty done by hand only with afina_manage, a reason, the evidence and a confirmation, and takes it out of the outstanding count', function () {
    $ref = $this->late->id . ':report_by:2027-01-14';
    $args = ['source' => 'deadlines', 'ref' => $ref, 'reason' => 'Reported on paper', 'evidence' => 'Receipt 2027/118 of the tax office', 'confirm' => true];
    $before = ($this->ops)([Permissions::VIEW])->obligations([])['outstanding'];

    expect(fn () => ($this->ops)([Permissions::VIEW])->obligationFulfil($args))->toThrow(AdminFailure::class, 'afina_manage')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['reason' => ''] + $args))->toThrow(AdminFailure::class, 'reason')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['evidence' => ' '] + $args))->toThrow(AdminFailure::class, 'evidence')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['confirm' => false] + $args))->toThrow(AdminFailure::class, 'confirm')
        ->and(DB::table('afina_obligation_marks')->count())->toBe(0);

    $done = ($this->ops)([Permissions::MANAGE])->obligationFulfil($args);
    $after = ($this->ops)([Permissions::VIEW])->obligations([]);

    expect($done['state'])->toBe('manually_fulfilled')
        ->and($done['obligation']['manual']['reason'])->toBe('Reported on paper')
        ->and($after['outstanding'])->toBe($before - 1)
        ->and(array_column(($this->items)(['source' => 'deadlines']), 'kind'))->toBe(['issue_by', 'report_by'])
        ->and(array_column($after['sources'], 'counts', 'source')['deadlines'])->toBe(['due' => 2, 'manually_fulfilled' => 1]);

    $listed = ($this->items)(['source' => 'deadlines', 'state' => 'manually_fulfilled'], [Permissions::VIEW, Permissions::MANAGE]);
    $viewer = ($this->items)(['source' => 'deadlines', 'state' => 'manually_fulfilled'], [Permissions::VIEW]);

    // A viewer sees that it was done by hand, not who said so or why.
    expect($listed)->toHaveCount(1)
        ->and($listed[0]['manual'])->toMatchArray(['reason' => 'Reported on paper', 'evidence' => 'Receipt 2027/118 of the tax office', 'by' => 'manager:7'])
        ->and($viewer[0]['manual'])->toBe(['at' => $listed[0]['manual']['at']])
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil($args))->toThrow(AdminFailure::class, 'manually_fulfilled');
});

it('refuses a duplicate statement and a stale or unknown duty, and keeps one row for a submit sent twice', function () {
    $duty = afinaObligationDuty('refund-9', 'skipped');
    $this->connector->rows = ['refund-9' => $duty, 'done-1' => afinaObligationDuty('done-1', 'verified')];
    $args = ['source' => 'fakebooks', 'ref' => 'refund-9', 'reason' => 'Credited in Books', 'evidence' => 'CN-2027-5', 'confirm' => true];
    $obligations = $this->app->make(Obligations::class);
    $obligations->fulfil('fakebooks', 'refund-9', 'manager:7', 'r', 'e', new ObligationScope());

    expect(fn () => $obligations->fulfil('fakebooks', 'refund-9', 'manager:8', 'again', 'again', new ObligationScope()))->toThrow(ObligationException::class, 'manually_fulfilled')
        ->and((new ObligationMarks())->fulfil($duty, 'manager:8', 'again', 'again'))->toBeFalse()
        ->and(DB::table('afina_obligation_marks')->count())->toBe(1)
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['ref' => 'done-1'] + $args))->toThrow(AdminFailure::class, 'verified')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['ref' => 'gone'] + $args))->toThrow(AdminFailure::class, 'unknown')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'nowhere'] + $args))->toThrow(AdminFailure::class, 'No obligation source');
});

it('shows a duty as verified once its source reports the outcome, and drops it from the outstanding count', function () {
    $ref = $this->late->id . ':report_by:2027-01-14';
    $before = ($this->ops)([Permissions::VIEW])->obligations([])['outstanding'];
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'deadlines', 'ref' => $ref, 'reason' => 'r', 'evidence' => 'e', 'confirm' => true]);
    afinaDocRegistry()->fulfil($this->late->id, 'report_by', '2027-01-14T10:00:00.000Z', 'upo-1');
    $verified = ($this->items)(['source' => 'deadlines', 'state' => 'verified'], [Permissions::VIEW, Permissions::MANAGE]);
    $viewer = ($this->items)(['source' => 'deadlines', 'state' => 'verified']);
    $agent = array_merge(...array_column(($this->ops)([Permissions::VIEW, Permissions::MANAGE], Access::MCP)->obligations(['source' => 'deadlines', 'state' => 'verified'])['sources'], 'items'));

    expect(($this->ops)([Permissions::VIEW])->obligations([])['outstanding'])->toBe($before - 1)
        ->and($verified)->toHaveCount(1)
        ->and($verified[0])->toMatchArray(['state' => 'verified', 'outstanding' => false, 'evidence' => 'upo-1'])
        // the free text of a source stays on the manager pages: neither a viewer nor an agent gets it
        ->and($viewer[0])->toMatchArray(['state' => 'verified', 'evidence' => null])
        ->and($agent[0]['evidence'])->toBeNull()
        ->and($verified[0])->not->toHaveKey('manual');
});

it('reopens a duty, keeps the earlier statement and lets a new one be made', function () {
    $args = ['source' => 'deadlines', 'ref' => $this->late->id . ':report_by:2027-01-14', 'reason' => 'Reported on paper', 'evidence' => 'Receipt 1', 'confirm' => true];
    ($this->ops)([Permissions::MANAGE])->obligationFulfil($args);

    expect(fn () => ($this->ops)([Permissions::VIEW])->obligationReopen($args))->toThrow(AdminFailure::class, 'afina_manage')
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationReopen(['reason' => ''] + $args))->toThrow(AdminFailure::class, 'reason');

    ($this->ops)([Permissions::MANAGE])->obligationReopen(['reason' => 'Wrong document'] + $args);

    expect(array_column(($this->items)(['source' => 'deadlines']), 'kind'))->toBe(['report_by', 'issue_by', 'report_by'])
        ->and(fn () => ($this->ops)([Permissions::MANAGE])->obligationReopen(['reason' => 'again'] + $args))->toThrow(AdminFailure::class, 'No statement stands');

    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['evidence' => 'Receipt 2'] + $args);

    expect(DB::table('afina_obligation_marks')->orderBy('id')->pluck('evidence')->all())->toBe(['Receipt 1', 'Receipt 2'])
        ->and(DB::table('afina_obligation_marks')->whereNotNull('reopened_at')->value('reopen_reason'))->toBe('Wrong document');
});

it('does not cover a duty that comes back as a new one', function () {
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'deadlines', 'ref' => $this->late->id . ':report_by:2027-01-14', 'reason' => 'r', 'evidence' => 'e', 'confirm' => true]);
    // The package sets a new end for the same deadline: a new duty, with a new ref.
    afinaDocRegistry()->record(afinaDocInvoice(connectionId: 'c1', deadlines: [new DocumentDeadline('report_by', '2027-01-13', 'Europe/Bratislava', 'SK 222/2004 § 85o')]));
    $late = ($this->duty)(($this->items)(['source' => 'deadlines']), 'deadlines', $this->late->id);

    expect($late['state'])->toBe('overdue')->and($late['ref'])->toEndWith(':report_by:2027-01-13');
});

it('lets an agent leave out the reason or the evidence and stores none, never filler', function () {
    $args = ['source' => 'fakebooks', 'ref' => 'refund-9', 'confirm' => true];
    $this->connector->rows = ['refund-9' => afinaObligationDuty('refund-9', 'skipped')];
    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE]);

    $noConfirm = afinaMcpCall(ObligationFulfilTool::class, ['confirm' => false] + $args);
    $ok = afinaMcpCall(ObligationFulfilTool::class, $args);
    $row = DB::table('afina_obligation_marks')->first();

    expect($noConfirm['ok'])->toBeFalse()->and($ok['ok'])->toBeTrue()
        ->and([$row->reason, $row->evidence, $row->actor])->toBe([null, null, 'mcp:7'])
        ->and($ok['data']['state'])->toBe('manually_fulfilled');

    $listed = afinaMcpCall(ObligationsTool::class, ['source' => 'fakebooks', 'state' => 'all']);

    expect($listed['data']['sources'][0]['items'][0]['title'])->toBe('Credit note for refund refund-9')
        ->and($listed['data']['sources'][0]['items'][0]['manual'])->toHaveKey('at')->not->toHaveKey('reason')->not->toHaveKey('by')
        ->and(afinaMcpCall(ObligationReopenTool::class, $args)['ok'])->toBeTrue()
        ->and(afinaMcpCall(ObligationReopenTool::class, $args)['ok'])->toBeFalse();
});

it('answers an agent with text for titles and remedies, not translation keys', function () {
    afinaMcpAs(7, [Permissions::VIEW]);
    $list = afinaMcpCall(ObligationsTool::class, ['source' => 'deadlines']);
    $first = $list['data']['sources'][0];

    expect($first['label'])->toBe('Document deadlines')
        ->and($first['items'][0]['title'])->toBe('Deadline report_by of document FA-2027-0001')
        ->and($first['items'][0]['remedy'])->not->toContain('::')
        ->and($first['items'][0]['links'][0]['label'])->toBe('Document');
});

it('reminds once per period about what is overdue, blocked, skipped or unknown, never about what is only due or done by hand', function () {
    $mailer = new ObligationDigestMailer();
    $digest = fn () => (new ReviewDigest($this->app->make(ReviewSources::class), $mailer, $this->app->make('translator'), 'ops@example.test', 3,
        'https://example.test/manager/modules/x?tab=reviews', $this->app->make(Obligations::class)))->run();
    $this->connector->rows = ['refund-9' => afinaObligationDuty('refund-9', 'skipped')];

    $first = $digest(); // one overdue deadline and one skipped refund; the deadline due today is not named

    expect($first['sent'])->toBeTrue()
        ->and($mailer->sent[0])->toContain('2 accounting obligations need attention (1 overdue, 0 blocked, 1 skipped, 0 unknown)')
        ->and($mailer->sent[0])->toContain('?tab=obligations')
        ->and($mailer->sent[0])->not->toContain('FA-2027')->not->toContain('refund-9');

    Carbon::setTestNow('2027-01-15 11:30:00');
    expect($digest()['reason'])->toBe('nothing_new');

    // A new duty is named alone; the earlier ones stay quiet inside the period, and one done by hand is not named.
    $this->connector->rows['credit-3'] = afinaObligationDuty('credit-3', 'blocked');
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'fakebooks', 'ref' => 'refund-9', 'reason' => 'r', 'evidence' => 'e', 'confirm' => true]);
    $third = $digest();

    expect($third['sent'])->toBeTrue()->and(end($mailer->sent))->toContain('1 accounting obligations need attention (0 overdue, 1 blocked, 0 skipped, 0 unknown)');

    // After the period the open ones are named again, and so is the deadline that fell overdue meanwhile.
    Carbon::setTestNow('2027-01-20 09:30:00');
    $later = $digest();

    expect($later['sent'])->toBeTrue()->and(end($mailer->sent))->toContain('3 accounting obligations need attention (2 overdue, 1 blocked, 0 skipped, 0 unknown)');
});

it('reaches the duties past the scan limit once the earlier ones were named', function () {
    $mailer = new ObligationDigestMailer();
    $digest = fn () => (new ReviewDigest($this->app->make(ReviewSources::class), $mailer, $this->app->make('translator'), 'ops@example.test', 3,
        'https://example.test/manager/modules/x?tab=reviews', $this->app->make(Obligations::class)))->run();
    $this->connector->paged = true;

    for ($i = 0; $i < Obligations::FLAGGED_PER_SOURCE; $i++) {
        $this->connector->rows['r-' . sprintf('%04d', $i)] = afinaObligationDuty('r-' . sprintf('%04d', $i), 'skipped');
    }

    expect($digest()['sent'])->toBeTrue(); // the first 500 are named, with the overdue deadline

    // A duty that arises after them sorts behind them: the same first 500 must not hide it.
    $this->connector->rows['r-9999'] = afinaObligationDuty('r-9999', 'blocked');
    Carbon::setTestNow('2027-01-15 11:30:00');
    $next = $digest();

    expect($next['sent'])->toBeTrue()->and(end($mailer->sent))->toContain('1 accounting obligations need attention (0 overdue, 1 blocked, 0 skipped, 0 unknown)');
    Carbon::setTestNow('2027-01-15 12:30:00');
    expect($digest()['reason'])->toBe('nothing_new');
});

it('keeps the order filter on a duty done by hand when its document belongs to several orders', function () {
    $deadline = new DocumentDeadline('report_by', '2027-03-01', 'Europe/Bratislava', 'SK 222/2004 § 85o');
    $multi = afinaDocRegistry()->record(afinaDocInvoice(externalId: 'ef-9', number: 'FA-2027-0009', connectionId: 'c1',
        links: [DocumentLink::order('scommerce', '50'), DocumentLink::order('scommerce', '51')], deadlines: [$deadline]))->document;
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'deadlines', 'ref' => $multi->id . ':report_by:2027-03-01', 'reason' => 'r', 'evidence' => 'e', 'confirm' => true]);

    foreach (['50', '51'] as $order) {
        $read = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines', 'order' => $order, 'state' => 'all'])['sources'][0];
        $done = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines', 'order' => $order, 'state' => 'manually_fulfilled'])['sources'][0];

        expect($read['counts'])->toBe(['manually_fulfilled' => 1])->and($read['outstanding'])->toBe(0)
            ->and(array_column($done['items'], 'kind'))->toBe(['report_by']);
    }

    $other = ($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines', 'order' => '52', 'state' => 'all'])['sources'][0];
    expect($other['counts'])->toBe([]);
});

it('never lets a failing obligation source stop the digest of reviews', function () {
    $mailer = new ObligationDigestMailer();
    $this->connector->broken = true;
    $this->review->items = [new ReviewItem('r1', 'X', 'order:42', Carbon::now(), 'Case')];
    $report = (new ReviewDigest($this->app->make(ReviewSources::class), $mailer, $this->app->make('translator'), 'ops@example.test', 3, '', $this->app->make(Obligations::class)))->run();

    expect($report['sent'])->toBeTrue()->and($mailer->sent[0])->toContain('Refund reviews: 1 open');
});

it('renders the tab with states, flags and the forms only for a manager, and shows the outstanding count as its badge', function () {
    $this->connector->rows = ['refund-9' => afinaObligationDuty('refund-9', 'skipped', flags: ['disabled_export'])];
    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE]);
    $manager = (string) afinaManagerGet(['tab' => 'obligations'])->getContent();

    expect($manager)->toContain('Obligations')->toContain('Overdue')->toContain('Skipped')->toContain('Export switched off')
        ->toContain('Credit note for refund refund-9')->toContain('Deadline report_by of document FA-2027-0001')
        ->toContain('obligations/fulfil')->toContain('name="evidence" required')
        ->toContain('title="Outstanding obligations: 4"');

    afinaMcpAs(7, [Permissions::VIEW]);
    $viewer = (string) afinaManagerGet(['tab' => 'obligations', 'state' => 'all'])->getContent();

    expect($viewer)->toContain('Overdue')->not->toContain('obligations/fulfil')->not->toContain('Odberateľ');
});

it('records a duty from the manager page and shows who said it, why and with what evidence', function () {
    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE]);
    $_SESSION['_token'] = AFINA_MANAGER_TOKEN;
    $post = afinaManagerPost('obligationFulfil', ['source' => 'deadlines', 'ref' => $this->late->id . ':report_by:2027-01-14', 'reason' => 'Reported on paper',
        'evidence' => 'Receipt 2027/118', 'confirm' => '1', 'return' => 'tab=obligations']);
    $page = (string) afinaManagerGet(['tab' => 'obligations', 'state' => 'manually_fulfilled', 'notice' => 'obligation_fulfilled'])->getContent();

    expect($post->getStatusCode())->toBe(303)->and($post->headers->get('Location'))->toContain('notice=obligation_fulfilled')
        ->and($page)->toContain('Recorded as done by hand.')->toContain('Reported on paper')->toContain('Receipt 2027/118')->toContain('obligations/reopen');

    $refused = afinaManagerPost('obligationFulfil', ['source' => 'deadlines', 'ref' => $this->soon->id . ':issue_by:2027-01-15', 'reason' => 'x', 'confirm' => '1', 'return' => 'tab=obligations']);

    expect($refused->getStatusCode())->toBe(422)->and((string) $refused->getContent())->toContain('evidence');
});

it('refuses an obligation or a scope that breaks the contract', function () {
    expect(fn () => afinaObligationDuty('', 'due'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaObligationDuty('x', 'done'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaObligationDuty('x', 'due', flags: ['made_up']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaObligationDuty('x', 'due', dueDate: '2027-1-5'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ObligationScope(['order' => '1', 'colour' => 'red']))->toThrow(InvalidArgumentException::class)
        ->and(afinaObligationDuty('x', 'unknown')->outstanding())->toBeTrue()
        ->and(afinaObligationDuty('x', 'manually_fulfilled')->outstanding())->toBeFalse()
        ->and(afinaObligationDuty('x', 'verified')->outstanding())->toBeFalse();
});

it('hides a source that is not installed on the site as empty, not as an error', function () {
    DB::statement('DROP TABLE afina_obligation_marks');

    expect((new ObligationMarks())->standing(['a']))->toBe([])
        ->and((new ObligationMarks())->standingOf('deadlines'))->toBe([])
        ->and(($this->ops)([Permissions::VIEW])->obligations(['source' => 'deadlines'])['sources'][0]['failed'])->toBeFalse();
});

it('keeps what people wrote off the agent channel, also in the answer to the agent that recorded it', function () {
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'deadlines', 'ref' => $this->late->id . ':report_by:2027-01-14', 'reason' => 'Jana Nováková sent it by post',
        'evidence' => 'Receipt 7', 'confirm' => true]);
    afinaMcpAs(7, [Permissions::VIEW, Permissions::MANAGE]);
    $list = afinaMcpCall(ObligationsTool::class, ['source' => 'deadlines', 'state' => 'all']);
    $this->connector->rows = ['refund-9' => afinaObligationDuty('refund-9', 'skipped')];
    $fulfilled = afinaMcpCall(ObligationFulfilTool::class, ['source' => 'fakebooks', 'ref' => 'refund-9', 'reason' => 'Petra Nová confirmed', 'confirm' => true]);

    expect($list['json'])->not->toContain('Jana')->not->toContain('Receipt 7')->not->toContain('manager:7')
        ->and($fulfilled['json'])->not->toContain('Petra')
        ->and((string) afinaManagerGet(['tab' => 'obligations', 'state' => 'manually_fulfilled'])->getContent())->toContain('Jana Nováková sent it by post');
});

it('blanks what people wrote about the duties of a document when an erasure restricts it', function () {
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'deadlines', 'ref' => $this->late->id . ':report_by:2027-01-14', 'reason' => 'Jana Nováková sent it by post',
        'evidence' => 'Receipt 7', 'confirm' => true]);
    $other = ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'deadlines', 'ref' => $this->soon->id . ':issue_by:2027-01-15', 'reason' => 'Another order',
        'evidence' => 'Receipt 8', 'confirm' => true]);
    (new Elcreator\aFina\Privacy\SubjectData())->erase(new Elcreator\aFina\Privacy\SubjectSelector([['type' => 'order', 'id' => '42']]), 'admin', 'GDPR request');
    $rows = DB::table('afina_obligation_marks')->orderBy('id')->get();

    // Order 42 owns the first document only; the other statement is somebody else's.
    expect([$rows[0]->reason, $rows[0]->evidence])->toBe([null, null])
        ->and([$rows[1]->reason, $rows[1]->evidence])->toBe(['Another order', 'Receipt 8'])
        ->and($other['state'])->toBe('manually_fulfilled');
});

it('does not let a person mark a review or a connection setting as done by hand', function () {
    $this->review->items = [new ReviewItem('r1', 'X', 'order:42', Carbon::now(), 'Case')];
    $this->connections = [new Connection('2', 'books', 'accounting', 'live', 'beta', 'active', ['refund_export' => false], 1, 1, null, true)];
    $listed = ($this->items)(['state' => 'all']);

    foreach ([['review_refunds', 'r1'], ['configuration', '2:adjustment/refund:setting_off']] as [$source, $ref]) {
        expect(fn () => ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => $source, 'ref' => $ref, 'reason' => 'r', 'evidence' => 'e', 'confirm' => true]))
            ->toThrow(AdminFailure::class, 'dealt with where it comes from');
    }

    expect(array_column(array_filter($listed, static fn (array $i) => in_array($i['source'], ['review_refunds', 'configuration'], true)), 'manual_allowed'))->toBe([false, false])
        ->and(array_column(array_filter($listed, static fn (array $i) => $i['source'] === 'deadlines'), 'manual_allowed'))->each->toBeTrue()
        ->and(DB::table('afina_obligation_marks')->count())->toBe(0)
        ->and((string) afinaManagerGet(['tab' => 'obligations', 'state' => 'all'])->getContent())->not->toContain('name="ref" value="r1"');
});

it('keeps the ref of a read-back gap while its oldest problem lasts, however many siblings were read', function () {
    $row = fn (string $id, array $o) => DB::table('afina_reconciliations')->insert($o + ['uuid' => "00000000-0000-4000-8000-0000000000{$id}", 'identity_hash' => str_repeat($id, 32),
        'provider' => 'books', 'connection_id' => 'c1', 'environment' => 'live', 'organization' => 'org-1', 'entity_type' => 'invoice', 'stable_id' => "inv-{$id}",
        'local_id' => $id, 'created_at' => '2026-11-01 10:00:00']);
    $row('11', ['checked_at' => '2027-01-14T09:00:00.000Z']);
    $row('12', ['checked_at' => '2027-01-02T08:00:00.000Z']);
    $ref = fn () => ($this->items)(['source' => 'polls'])[0]['ref'];
    $first = $ref();
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'polls', 'ref' => $first, 'reason' => 'Read by the accountant', 'evidence' => 'Call of 2027-01-15', 'confirm' => true]);

    // A healthy sibling is read again a day later; the stale one is not.
    DB::table('afina_reconciliations')->where('local_id', '11')->update(['checked_at' => '2027-01-16T09:00:00.000Z']);
    Carbon::setTestNow('2027-01-16 10:00:00');

    expect(($this->items)(['source' => 'polls']))->toBe([])
        ->and(($this->items)(['source' => 'polls', 'state' => 'manually_fulfilled'])[0]['ref'])->toBe($first);

    // Once that entity is read, a later gap is a new duty.
    DB::table('afina_reconciliations')->where('local_id', '12')->update(['checked_at' => '2027-01-16T09:30:00.000Z']);
    Carbon::setTestNow('2027-02-10 10:00:00');

    expect(($this->items)(['source' => 'polls'])[0]['ref'])->not->toBe($first);
});

it('does not let a duty done by hand cover a later read-back gap that begins on the same day', function () {
    $row = fn (string $id, array $o) => DB::table('afina_reconciliations')->insert($o + ['uuid' => "00000000-0000-4000-8000-0000000000{$id}", 'identity_hash' => str_repeat($id, 32),
        'provider' => 'books', 'connection_id' => 'c1', 'environment' => 'live', 'organization' => 'org-1', 'entity_type' => 'invoice', 'stable_id' => "inv-{$id}",
        'local_id' => $id, 'created_at' => '2026-11-01 10:00:00']);
    $row('12', ['checked_at' => '2027-01-02T08:00:00.000Z']);
    $row('13', ['checked_at' => '2027-01-02T20:00:00.000Z']);
    $first = ($this->items)(['source' => 'polls'])[0]['ref'];
    ($this->ops)([Permissions::MANAGE])->obligationFulfil(['source' => 'polls', 'ref' => $first, 'reason' => 'Read by the accountant', 'evidence' => 'Call of 2027-01-15', 'confirm' => true]);

    DB::table('afina_reconciliations')->where('local_id', '12')->update(['checked_at' => '2027-01-15T09:00:00.000Z']);
    $next = ($this->items)(['source' => 'polls']);

    expect($next)->toHaveCount(1)
        ->and($next[0]['ref'])->not->toBe($first)
        ->and($next[0]['state'])->toBe('unknown');
});

it('finds the oldest problem of a group across entities read stale and never read, on every database', function () {
    $row = fn (string $id, array $o) => DB::table('afina_reconciliations')->insert($o + ['uuid' => "00000000-0000-4000-8000-0000000000{$id}", 'identity_hash' => str_repeat($id, 32),
        'provider' => 'books', 'connection_id' => 'c1', 'environment' => 'live', 'organization' => 'org-1', 'entity_type' => 'invoice', 'stable_id' => "inv-{$id}",
        'local_id' => $id]);
    // Read last at 08:00, and never read though linked at 10:00 the same day: the first is the oldest problem.
    $row('12', ['checked_at' => '2027-01-02T08:00:00.000Z', 'created_at' => '2026-11-01 10:00:00']);
    $row('14', ['checked_at' => null, 'created_at' => '2027-01-02 10:00:00']);
    $first = ($this->items)(['source' => 'polls']);

    DB::table('afina_reconciliations')->where('local_id', '14')->update(['checked_at' => '2027-01-15T09:00:00.000Z']);

    expect($first)->toHaveCount(1)
        ->and($first[0]['details']['never_read'])->toBe('1')
        ->and(($this->items)(['source' => 'polls'])[0]['ref'])->toBe($first[0]['ref']);
});

it('counts every review of a code, also past the pages it reads to tell the states apart', function () {
    $this->review->items = [new ReviewItem('late', 'ONE', 'order:1', Carbon::now(), 'Late', deadline: '2027-01-10')];

    for ($i = 0; $i < 520; $i++) {
        $this->review->items[] = new ReviewItem("r{$i}", 'REFUND_NO_CREDIT_NOTE', "order:{$i}", Carbon::now(), 'Refund', deadline: '2027-01-20');
    }

    $counts = fn (array $args) => ($this->ops)([Permissions::VIEW])->obligations(['source' => 'review_refunds'] + $args)['sources'][0]['counts'];

    expect($counts(['code' => 'REFUND_NO_CREDIT_NOTE']))->toBe(['due' => 500, 'unknown' => 20])
        ->and($counts(['code' => 'ONE']))->toBe(['overdue' => 1])
        ->and($counts([]))->toBe(['overdue' => 1, 'due' => 499, 'unknown' => 21]);
});

it('asks for each declared line in its own jurisdiction, so a line for one country is not missed', function () {
    $line = new Capability(CapabilityArea::ADJUSTMENT, TransactionType::REFUND, CapabilityLevel::ASSISTED, 'SK',
        evidence: new CapabilityEvidence('docs/refunds.md#refunds', 'tests/Unit/RefundsTest.php::exports a refund', ['Books 3.1'], '2026-12-01'),
        effectiveFrom: '2026-01-01', manualRoute: 'Create the credit note in Books.', needs: [CapabilityNeed::setting('refund_export', 'Switch on the refund export.')]);
    $this->registry = new CapabilityRegistry();
    $this->registry->register('books', static fn () => new CapabilityDeclaration('books', 'example/books', 1, [$line]),
        static fn (Connection $c) => new LiveCapabilities(settings: ['refund_export' => $c->config()['refund_export'] ?? null]));
    $this->connections = [
        new Connection('1', 'books', 'accounting', 'live', 'acme', 'active', ['refund_export' => true], 1, 1, null, true),
        new Connection('2', 'books', 'accounting', 'live', 'beta', 'active', ['refund_export' => false], 1, 1, null, true),
    ];
    $items = ($this->items)(['source' => 'configuration']);

    expect(array_column($items, 'connection_id'))->toBe(['2'])
        ->and($items[0])->toMatchArray(['kind' => 'setting_off', 'ref' => '2:adjustment/refund/SK:setting_off', 'flags' => ['disabled_export', 'missing_configuration']]);
});

it('resolves the obligations and the digest from the service provider', function () {
    $provider = new Elcreator\aFina\aFinaServiceProvider($this->app);
    $provider->register();
    $this->app->forgetInstance(ObligationSources::class);
    $this->app->forgetInstance(ReviewSources::class);
    $this->app->bind(DigestMailer::class, ObligationDigestMailer::class);
    $this->app['config']->set('cms.settings.aFina.operator_email', 'ops@example.test');

    $read = $this->app->make(Obligations::class)->read(new ObligationScope());
    $digest = $this->app->make(ReviewDigest::class)->run();

    expect(array_column($read['sources'], 'source'))->toContain('deadlines', 'polls', 'configuration')
        ->and(array_column($read['sources'], 'failed'))->each->toBeFalse()
        ->and($read['outstanding'])->toBeGreaterThan(0)
        ->and($digest['sent'])->toBeTrue();
});

it('names the obligations in the subject and intro of a digest only they triggered', function () {
    $mailer = new ObligationDigestMailer();
    $subjects = [];
    $capture = new class($subjects) implements DigestMailer {
        public function __construct(public array &$subjects)
        {
        }

        public function send(string $to, string $subject, string $body): void
        {
            $this->subjects[] = [$subject, $body];
        }
    };
    (new ReviewDigest($this->app->make(ReviewSources::class), $capture, $this->app->make('translator'), 'ops@example.test', 3, '', $this->app->make(Obligations::class)))->run();

    expect($subjects[0][0])->toBe('aFina: accounting obligations need attention')->and($subjects[0][1])->toStartWith('These obligations wait for an operator.');
});
