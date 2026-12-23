<?php

use Carbon\Carbon;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityAnswer;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityArea as Area;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel as Level;
use Elcreator\aFina\Capabilities\CapabilityMatrix;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityReason as Reason;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\InvalidCapabilityException;
use Elcreator\aFina\Capabilities\KernelCapabilities;
use Elcreator\aFina\Capabilities\LiveCapabilities;
use Elcreator\aFina\Capabilities\StatutoryRequirement;
use Elcreator\aFina\Capabilities\Testing\EvidenceCheck;
use Elcreator\aFina\Capabilities\TransactionType as Type;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Finance\FinanceCapabilities;
use Elcreator\aFina\Finance\FinanceServiceProvider;

beforeEach(function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaCapEvidence(array $override = []): CapabilityEvidence
{
    return new CapabilityEvidence(...$override + [
        'source' => 'docs/refunds.md#refunds',
        'test' => 'tests/Unit/RefundsTest.php::exports a refund',
        'testedVersions' => ['Books 3.1'],
        'testedOn' => '2026-12-01',
    ]);
}

function afinaCapLine(Area $area, Type $type, Level $level = Level::AUTOMATED, array $override = []): Capability
{
    $claim = $level !== Level::UNVERIFIED;

    return new Capability(...$override + [
        'area' => $area,
        'transaction' => $type,
        'level' => $level,
        'evidence' => $claim ? afinaCapEvidence() : null,
        'effectiveFrom' => $claim ? '2026-01-01' : null,
        'manualRoute' => $claim && $level !== Level::AUTOMATED ? 'Do it in Books.' : '',
    ]);
}

/** A connector of a fake service: refunds behind a switch, reading back behind a permission. */
function afinaCapRegistry(?array $lines = null, ?Closure $live = null, array $requirements = []): CapabilityRegistry
{
    $registry = new CapabilityRegistry();
    $lines ??= [
        afinaCapLine(Area::INVOICE, Type::SALE, override: ['jurisdiction' => 'SK']),
        afinaCapLine(Area::INVOICE, Type::SALE, Level::UNVERIFIED, ['jurisdiction' => 'CZ']),
        afinaCapLine(Area::ADJUSTMENT, Type::REFUND, override: [
            'needs' => [CapabilityNeed::setting('refund_export', 'Switch on the refund export.')],
            'manualRoute' => 'Create the credit note in Books.',
        ]),
        afinaCapLine(Area::READ_BACK, Type::SALE, override: ['needs' => [CapabilityNeed::permission('invoices.read', 'Grant the API user the right to read invoices.')]]),
        afinaCapLine(Area::VOUCHER, Type::ANY, Level::UNSUPPORTED),
    ];
    $registry->register('books', static fn () => new CapabilityDeclaration('books', 'example/books', 3, $lines, $requirements), $live ?? static fn (Connection $c) => new LiveCapabilities(
        settings: ['refund_export' => $c->config()['refund_export'] ?? null],
        permissions: ['invoices.read' => $c->config()['can_read'] ?? null],
        permissionsCheckedAt: new DateTimeImmutable('2026-12-18T09:00:00Z'),
    ));

    return $registry;
}

function afinaCapConnection(array $config = ['refund_export' => true, 'can_read' => true], string $status = 'active', string $provider = 'books'): Connection
{
    return new Connection('7', $provider, 'accounting', 'live', 'acme', $status, $config, 1, 1, null, true);
}

function afinaCapPairs(CapabilityAnswer $a): array
{
    return [$a->level, $a->reason];
}

it('refuses every level but unverified without a source, a reproducible test, versions and a day', function (Level $level) {
    $line = static fn (array $o) => static fn () => afinaCapLine(Area::INVOICE, Type::SALE, $level, $o);

    expect($line(['evidence' => null]))->toThrow(InvalidCapabilityException::class, 'needs evidence')
        ->and($line(['effectiveFrom' => null]))->toThrow(InvalidCapabilityException::class, 'from which day')
        ->and($line([])()->level)->toBe($level);
})->with([Level::AUTOMATED, Level::ASSISTED, Level::EXTERNAL_ONLY, Level::UNSUPPORTED]);

it('takes an unverified line without evidence', function () {
    expect(afinaCapLine(Area::FX, Type::ANY, Level::UNVERIFIED)->evidence)->toBeNull();
});

it('refuses evidence that nobody could follow', function (array $override) {
    expect(fn () => afinaCapEvidence($override))->toThrow(InvalidCapabilityException::class);
})->with([
    'no source' => [['source' => '']],
    'prose as source' => [['source' => 'we tried it']],
    'plain http' => [['source' => 'http://example.com/api']],
    'a path out of the package' => [['source' => 'docs/../../secret.md']],
    'an absolute path' => [['source' => 'C:/docs/api.md']],
    'no test' => [['test' => '']],
    'a test file without a test' => [['test' => 'tests/Unit/RefundsTest.php']],
    'an empty test name' => [['test' => 'tests/Unit/RefundsTest.php:: ']],
    'no versions' => [['testedVersions' => []]],
    'an empty version' => [['testedVersions' => ['']]],
    'an impossible day' => [['testedOn' => '2026-02-30']],
    'an unknown system' => [['against' => 'production']],
]);

it('refuses a line that contradicts itself', function (Level $level, array $override, string $message) {
    expect(fn () => afinaCapLine(Area::INVOICE, Type::SALE, $level, $override))->toThrow(InvalidCapabilityException::class, $message);
})->with([
    'a country name' => [Level::AUTOMATED, ['jurisdiction' => 'Slovakia'], 'ISO 3166'],
    'a legal entity by name' => [Level::AUTOMATED, ['entity' => 'Acme s.r.o.'], 'lowercase code'],
    'a lowercase code' => [Level::AUTOMATED, ['jurisdiction' => 'sk'], 'ISO 3166'],
    'an impossible day' => [Level::AUTOMATED, ['effectiveFrom' => '2026-13-01'], 'calendar dates'],
    'an end before the start' => [Level::AUTOMATED, ['effectiveUntil' => '2025-12-31'], 'ends before'],
    'assisted without the manual part' => [Level::ASSISTED, ['manualRoute' => ' '], 'what a person does'],
    'unsupported without another way' => [Level::UNSUPPORTED, ['manualRoute' => ''], 'what a person does'],
    'needs of something not done' => [Level::UNSUPPORTED, ['needs' => [CapabilityNeed::setting('x', 'y')]], 'depends on no'],
    'an unknown need' => [Level::AUTOMATED, ['needs' => ['refund_export']], 'needs are a list'],
    'an empty limit' => [Level::AUTOMATED, ['limits' => ['']], 'limits'],
    'a reviewer without a day' => [Level::AUTOMATED, ['reviewer' => 'J. Novak'], 'a reviewer and a day'],
    'a review by nobody' => [Level::AUTOMATED, ['reviewedOn' => '2026-12-01'], 'a reviewer and a day'],
]);

it('refuses a need without a remedy and a declaration of another schema or with doubled days', function () {
    $line = static fn (?string $from, ?string $until) => afinaCapLine(Area::INVOICE, Type::SALE, override: ['effectiveFrom' => $from, 'effectiveUntil' => $until]);

    expect(fn () => CapabilityNeed::permission('read', ''))->toThrow(InvalidCapabilityException::class, 'what to do')
        ->and(fn () => new CapabilityDeclaration('books', 'example/books', 1, [$line('2026-01-01', null)], schemaVersion: 2))->toThrow(InvalidCapabilityException::class, 'schema version 2')
        ->and(fn () => new CapabilityDeclaration('books', 'example/books', 0, [$line('2026-01-01', null)]))->toThrow(InvalidCapabilityException::class, 'revision')
        ->and(fn () => new CapabilityDeclaration('books', 'example/books', 1, []))->toThrow(InvalidCapabilityException::class, 'at least one')
        ->and(fn () => new CapabilityDeclaration('books', 'example/books', 1, [$line('2026-01-01', '2026-06-30'), $line('2026-06-30', null)]))->toThrow(InvalidCapabilityException::class, 'twice')
        ->and((new CapabilityDeclaration('books', 'example/books', 1, [$line('2026-01-01', '2026-06-30'), $line('2026-07-01', null)]))->capabilities)->toHaveCount(2);
});

it('answers unverified, never supported, for whatever a declaration does not name exactly', function () {
    $registry = afinaCapRegistry();
    $ask = static fn (CapabilityQuery $q) => afinaCapPairs($registry->forConnection(afinaCapConnection(), $q));

    expect($ask(new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK')))->toBe([Level::AUTOMATED, null])
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::SALE, 'DE')))->toBe([Level::UNVERIFIED, Reason::JURISDICTION_UNTESTED])
        // Recorded as untested, not merely left out.
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::SALE, 'CZ')))->toBe([Level::UNVERIFIED, null])
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::SALE)))->toBe([Level::UNVERIFIED, Reason::JURISDICTION_UNTESTED])
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::ADVANCE, 'SK')))->toBe([Level::UNVERIFIED, Reason::TRANSACTION_UNTESTED])
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::ANY, 'SK')))->toBe([Level::UNVERIFIED, Reason::TRANSACTION_UNTESTED])
        ->and($ask(new CapabilityQuery(Area::FX)))->toBe([Level::UNVERIFIED, Reason::AREA_UNTESTED])
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK', edition: 'v9')))->toBe([Level::UNVERIFIED, Reason::EDITION_UNTESTED])
        ->and($ask(new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK', day: '2025-12-31')))->toBe([Level::UNVERIFIED, Reason::NOT_EFFECTIVE]);
});

it('concludes nothing for a country from a line that is not country-specific, unless the package does it nowhere', function () {
    $registry = afinaCapRegistry();

    expect(afinaCapPairs($registry->forConnection(afinaCapConnection(), new CapabilityQuery(Area::ADJUSTMENT, Type::REFUND))))->toBe([Level::AUTOMATED, null])
        ->and(afinaCapPairs($registry->forConnection(afinaCapConnection(), new CapabilityQuery(Area::ADJUSTMENT, Type::REFUND, 'SK'))))->toBe([Level::UNVERIFIED, Reason::JURISDICTION_UNTESTED])
        ->and(afinaCapPairs($registry->forConnection(afinaCapConnection(), new CapabilityQuery(Area::VOUCHER, Type::ANY, 'SK'))))->toBe([Level::UNSUPPORTED, null]);
});

it('still names the setting to switch on when the country is untested, without reading its level', function () {
    $answer = afinaCapRegistry()->forConnection(afinaCapConnection(['refund_export' => false]), new CapabilityQuery(Area::ADJUSTMENT, Type::REFUND, 'SK'));

    expect(afinaCapPairs($answer))->toBe([Level::UNVERIFIED, Reason::JURISDICTION_UNTESTED])
        ->and($answer->unmet[0]->remedy)->toBe('Switch on the refund export.')
        ->and($answer->manualRoute)->toBe('Create the credit note in Books.');
});

it('answers for the kind of legal entity only, as the connection knows it or the owner stated it', function () {
    $lines = [
        afinaCapLine(Area::INVOICE, Type::SALE, override: ['jurisdiction' => 'SK', 'entity' => 'vat_payer']),
        afinaCapLine(Area::RECEIPT, Type::SALE, override: ['jurisdiction' => 'SK']),
        afinaCapLine(Area::VOUCHER, Type::ANY, Level::UNSUPPORTED),
    ];
    $ask = static fn (string $live, ?string $asked = null, Area $area = Area::INVOICE, Type $type = Type::SALE) => afinaCapPairs(
        afinaCapRegistry($lines, static fn () => new LiveCapabilities(entity: $live))->forConnection(afinaCapConnection(), new CapabilityQuery($area, $type, 'SK', $asked)));

    expect($ask('vat_payer'))->toBe([Level::AUTOMATED, null])
        ->and($ask('', 'vat_payer'))->toBe([Level::AUTOMATED, null])
        ->and($ask('non_vat_payer'))->toBe([Level::UNVERIFIED, Reason::ENTITY_UNTESTED])
        ->and($ask('non_vat_payer', 'vat_payer'))->toBe([Level::UNVERIFIED, Reason::ENTITY_UNTESTED])
        ->and($ask(''))->toBe([Level::UNVERIFIED, Reason::ENTITY_UNTESTED])
        ->and($ask('', 'vat_payer', Area::RECEIPT))->toBe([Level::UNVERIFIED, Reason::ENTITY_UNTESTED])
        ->and($ask('non_vat_payer', null, Area::VOUCHER, Type::ANY))->toBe([Level::UNSUPPORTED, null]);
});

it('tells two configurations of one connector apart: a refund export switched off', function () {
    $registry = afinaCapRegistry();
    $query = new CapabilityQuery(Area::ADJUSTMENT, Type::REFUND);
    $on = $registry->forConnection(afinaCapConnection(['refund_export' => true]), $query);
    $off = $registry->forConnection(afinaCapConnection(['refund_export' => false]), $query);

    expect(afinaCapPairs($on))->toBe([Level::AUTOMATED, null])
        ->and(afinaCapPairs($off))->toBe([Level::UNSUPPORTED, Reason::SETTING_OFF])
        ->and($off->capability->level)->toBe(Level::AUTOMATED)
        ->and($off->unmet[0]->remedy)->toBe('Switch on the refund export.')
        ->and($off->manualRoute)->toBe('Create the credit note in Books.')
        // The package's own claim is the same for both.
        ->and($registry->declared('books', $query)->level)->toBe(Level::AUTOMATED);
});

it('lowers a claim to unsupported when its read permission is missing', function () {
    $answer = afinaCapRegistry()->forConnection(afinaCapConnection(['can_read' => false]), new CapabilityQuery(Area::READ_BACK, Type::SALE));

    expect(afinaCapPairs($answer))->toBe([Level::UNSUPPORTED, Reason::PERMISSION_MISSING])
        ->and($answer->unmet[0]->remedy)->toContain('right to read invoices')
        ->and($answer->manualRoute)->toBe(CapabilityRegistry::DEFAULT_ROUTE)
        ->and($answer->permissionsCheckedAt?->format('Y-m-d'))->toBe('2026-12-18');
});

it('reads an unknown setting or permission as unverified', function (mixed $value) {
    $answer = afinaCapRegistry()->forConnection(afinaCapConnection(['can_read' => $value]), new CapabilityQuery(Area::READ_BACK, Type::SALE));

    expect(afinaCapPairs($answer))->toBe([Level::UNVERIFIED, Reason::LIVE_STATE_UNKNOWN])
        ->and($answer->unmet)->toBe([])
        ->and($answer->unknown[0]->key)->toBe('invoices.read');
})->with([null, 'true', 1, 'unknown']);

it('reads a package that cannot say as unverified, also for a line without needs', function (?Closure $live) {
    $answer = afinaCapRegistry(null, $live)->forConnection(afinaCapConnection(), new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK'));

    expect(afinaCapPairs($answer))->toBe([Level::UNVERIFIED, Reason::LIVE_STATE_UNKNOWN]);
})->with([
    'it throws' => [fn () => throw new RuntimeException('no database')],
    'it answers something else' => [fn () => ['refund_export' => true]],
]);

it('supports a line with needs only when the package registered how to check them', function () {
    $registry = new CapabilityRegistry();
    $registry->register('books', static fn () => new CapabilityDeclaration('books', 'example/books', 1, [
        afinaCapLine(Area::ADJUSTMENT, Type::REFUND, override: ['needs' => [CapabilityNeed::setting('refund_export', 'Switch it on.')]]),
        afinaCapLine(Area::PAYMENT, Type::SALE),
    ]));

    expect(afinaCapPairs($registry->forConnection(afinaCapConnection(), new CapabilityQuery(Area::ADJUSTMENT, Type::REFUND))))->toBe([Level::UNVERIFIED, Reason::LIVE_STATE_UNKNOWN])
        ->and(afinaCapPairs($registry->forConnection(afinaCapConnection(), new CapabilityQuery(Area::PAYMENT, Type::SALE))))->toBe([Level::AUTOMATED, null]);
});

it('supports nothing on a connection that does not work, and leaves what it never did as it was', function (string $status) {
    $registry = afinaCapRegistry();

    expect(afinaCapPairs($registry->forConnection(afinaCapConnection(status: $status), new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK'))))->toBe([Level::UNSUPPORTED, Reason::CONNECTION_INACTIVE])
        ->and(afinaCapPairs($registry->forConnection(afinaCapConnection(status: $status), new CapabilityQuery(Area::INVOICE, Type::SALE, 'CZ'))))->toBe([Level::UNVERIFIED, null]);
})->with(['pending_auth', 'needs_reauth', 'paused', 'disabled', 'error']);

it('answers for the API edition of the connection only', function () {
    $lines = [
        afinaCapLine(Area::E_INVOICE, Type::SALE, override: ['edition' => 'v3']),
        afinaCapLine(Area::FX, Type::ANY, Level::UNSUPPORTED),
    ];
    $ask = static fn (string $live, ?string $asked = null, Area $area = Area::E_INVOICE, Type $type = Type::SALE) => afinaCapPairs(
        afinaCapRegistry($lines, static fn () => new LiveCapabilities(edition: $live))->forConnection(afinaCapConnection(), new CapabilityQuery($area, $type, edition: $asked)));

    expect($ask('v3'))->toBe([Level::AUTOMATED, null])
        ->and($ask('v3', 'v3'))->toBe([Level::AUTOMATED, null])
        ->and($ask('v2'))->toBe([Level::UNVERIFIED, Reason::EDITION_UNTESTED])
        ->and($ask('v2', 'v3'))->toBe([Level::UNVERIFIED, Reason::EDITION_UNTESTED])
        ->and($ask(''))->toBe([Level::UNVERIFIED, Reason::EDITION_UNTESTED])
        ->and($ask('v3', null, Area::FX, Type::ANY))->toBe([Level::UNSUPPORTED, null]);
});

it('changes the answer on the day a line takes over', function () {
    $registry = afinaCapRegistry([
        afinaCapLine(Area::E_INVOICE, Type::SALE, Level::EXTERNAL_ONLY, ['jurisdiction' => 'SK', 'effectiveUntil' => '2026-12-31']),
        afinaCapLine(Area::E_INVOICE, Type::SALE, override: ['jurisdiction' => 'SK', 'effectiveFrom' => '2027-01-01']),
    ]);
    $on = static fn (?string $day) => $registry->declared('books', new CapabilityQuery(Area::E_INVOICE, Type::SALE, 'SK', day: $day))->level;

    expect($on('2026-12-31'))->toBe(Level::EXTERNAL_ONLY)->and($on('2027-01-01'))->toBe(Level::AUTOMATED)->and($on(null))->toBe(Level::EXTERNAL_ONLY);
});

it('shows a connection without a declaration as unverified in every entity', function () {
    $answers = afinaCapRegistry()->overview(afinaCapConnection(provider: 'older'), 'SK');

    expect($answers)->toHaveCount(count(Area::cases()))
        ->and(array_unique(array_map(static fn (CapabilityAnswer $a) => $a->level->value . $a->reason?->value, $answers)))->toBe(['unverifiednot_declared'])
        ->and($answers[0]->manualRoute)->toBe(CapabilityRegistry::DEFAULT_ROUTE)
        ->and((require afinaPath('lang/en/global.php'))['capability_manual_route'])->toBeString();
});

it('gives the whole picture of a connection, with the gaps', function () {
    $answers = afinaCapRegistry()->overview(afinaCapConnection(['refund_export' => false, 'can_read' => true]), 'SK');
    $by = [];

    foreach ($answers as $a) {
        $by["{$a->query->area->value}/{$a->query->transaction->value}"] = [$a->level->value, $a->reason?->value];
    }

    expect($by)->toMatchArray([
        'invoice/sale' => ['automated', null],
        'adjustment/refund' => ['unverified', 'jurisdiction_untested'],
        'voucher/any' => ['unsupported', null],
        'retention/any' => ['unverified', 'area_untested'],
    ])->and($by)->toHaveCount(count(Area::cases()));
});

it('leaves a provider unverified when its declaration is refused, and says why without the text of a foreign error', function () {
    $registry = afinaCapRegistry();
    $registry->register('broken', static fn () => new CapabilityDeclaration('broken', 'example/broken', 1, [afinaCapLine(Area::FX, Type::ANY, override: ['evidence' => null])]));
    $registry->register('failing', static fn () => throw new RuntimeException('password=hunter2'));
    $registry->register('foreign', static fn () => $registry->declaration('books'));
    $query = new CapabilityQuery(Area::FX);

    foreach (['broken' => 'fx/any: automated needs evidence', 'failing' => 'RuntimeException', 'foreign' => 'another provider'] as $provider => $error) {
        expect(afinaCapPairs($registry->declared($provider, $query)))->toBe([Level::UNVERIFIED, Reason::DECLARATION_INVALID])
            ->and($registry->error($provider))->toContain($error)->not->toContain('hunter2');
    }

    expect($registry->error('books'))->toBeNull()
        ->and($registry->error('older'))->toBeNull()
        ->and(array_map(static fn ($d) => $d->provider, $registry->all()))->toBe(['books']);
});

it('answers with neither of two declarations of one provider', function () {
    $registry = afinaCapRegistry();
    $registry->declaration('books');
    $registry->register('books', static fn () => new CapabilityDeclaration('books', 'example/other', 1, [afinaCapLine(Area::FX, Type::ANY)]));

    expect($registry->declared('books', new CapabilityQuery(Area::INVOICE, Type::SALE, 'SK'))->reason)->toBe(Reason::DECLARATION_INVALID)
        ->and($registry->error('books'))->toContain('More than one');
});

it('keeps what the law asks for apart from what a package does', function () {
    $requirement = static fn (string $id, array $o = []) => new StatutoryRequirement(...$o + ['id' => $id, 'area' => Area::INVOICE, 'jurisdiction' => 'DE', 'summary' => 'Something is due.']);
    $registry = afinaCapRegistry(requirements: [
        $requirement('LB-DE-A'),
        $requirement('LB-DE-B', ['transaction' => Type::REFUND]),
        $requirement('LB-DE-C', ['effectiveFrom' => '2027-01-01', 'entity' => 'vat_payer']),
    ]);
    $ids = static fn (CapabilityQuery $q) => array_map(static fn ($r) => $r->id, $registry->requirements($q));

    // Required there, yet nothing follows for the connector.
    expect($ids(new CapabilityQuery(Area::INVOICE, Type::SALE, 'DE')))->toBe(['LB-DE-A'])
        ->and($registry->forConnection(afinaCapConnection(), new CapabilityQuery(Area::INVOICE, Type::SALE, 'DE'))->level)->toBe(Level::UNVERIFIED)
        ->and($ids(new CapabilityQuery(Area::INVOICE, Type::SALE, 'DE', day: '2027-01-01')))->toBe(['LB-DE-A', 'LB-DE-C'])
        ->and($ids(new CapabilityQuery(Area::INVOICE, Type::SALE, 'DE', 'non_vat_payer', day: '2027-01-01')))->toBe(['LB-DE-A'])
        ->and($ids(new CapabilityQuery(Area::INVOICE, Type::SALE, 'AT')))->toBe([])
        ->and($ids(new CapabilityQuery(Area::INVOICE, Type::SALE)))->toBe([])
        ->and($requirement('LB-DE-A')->verified())->toBeFalse()
        ->and(fn () => $requirement('LB-DE-A', ['checkedOn' => '2026-12-19']))->toThrow(InvalidCapabilityException::class, 'provision')
        ->and(fn () => $requirement('paragraph 14'))->toThrow(InvalidCapabilityException::class, 'legal-basis');
});

it('writes an answer as plain data with its declared line and remedies', function () {
    $data = afinaCapRegistry()->forConnection(afinaCapConnection(['refund_export' => false]), new CapabilityQuery(Area::ADJUSTMENT, Type::REFUND))->toArray();

    expect($data)->toMatchArray([
        'provider' => 'books', 'connection_id' => '7', 'level' => 'unsupported', 'reason' => 'setting_off', 'day' => '2026-12-19', 'revision' => 3,
        'permissions_checked_at' => '2026-12-18T09:00:00.000Z',
        'unmet' => [['kind' => 'setting', 'key' => 'refund_export', 'remedy' => 'Switch on the refund export.']],
    ])->and($data['declared'])->toMatchArray(['level' => 'automated', 'reviewer' => null])
        ->and($data['declared']['evidence'])->toMatchArray(['against' => 'simulated', 'tested_on' => '2026-12-01'])
        ->and(json_encode($data, JSON_THROW_ON_ERROR))->toBeString();
});

it('finds evidence whose file, test or legal entry is gone', function () {
    $line = static fn (string $source, string $test) => afinaCapLine(Area::FX, Type::ANY, override: ['evidence' => afinaCapEvidence(['source' => $source, 'test' => $test])]);
    $missing = static fn (Capability $c, array $r = []) => EvidenceCheck::missing(new CapabilityDeclaration('books', 'example/books', 1, [$c], $r), afinaPath());
    $own = 'tests/Unit/AccountingCapabilitiesTest.php::finds evidence whose file, test or legal entry is gone';

    expect($missing($line('docs/finance.md#refunds', $own)))->toBe([])
        ->and($missing($line('https://example.com/api', $own)))->toBe([])
        ->and($missing($line('docs/gone.md', $own)))->toBe(['fx/any/: docs/gone.md'])
        ->and($missing($line('docs/finance.md', $own . ' now')))->toHaveCount(1)
        ->and($missing($line('docs/finance.md', 'tests/Unit/GoneTest.php::x')))->toHaveCount(1)
        ->and($missing($line('docs/finance.md', $own), [new StatutoryRequirement('LB-SK-VAT', Area::FX, 'SK', 'x')]))->toBe(['docs/legal-basis.md: LB-SK-VAT']);
});

it('declares every entity for the kernel and Finance, backs each claim and has no reviewer it cannot name', function () {
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    (new FinanceServiceProvider($app))->register();
    $registry = $app->make(CapabilityRegistry::class);
    $declarations = $registry->all();
    $lines = array_merge(...array_map(static fn ($d) => $d->capabilities, $declarations));

    expect(array_map(static fn ($d) => $d->provider, $declarations))->toBe([KernelCapabilities::PROVIDER, FinanceCapabilities::PROVIDER])
        ->and([$registry->error('afina'), $registry->error('afina_finance')])->toBe([null, null])
        ->and(array_values(array_diff(array_column(Area::cases(), 'value'), array_map(static fn (Capability $c) => $c->area->value, $lines))))->toBe([])
        ->and(array_filter($lines, static fn (Capability $c) => $c->reviewer !== ''))->toBe([]);

    foreach ($declarations as $declaration) {
        expect(EvidenceCheck::missing($declaration, afinaPath()))->toBe([]);
    }
});

it('registers the kernel alone without Finance', function () {
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();

    expect(array_map(static fn ($d) => $d->provider, $app->make(CapabilityRegistry::class)->all()))->toBe(['afina']);
});

it('publishes the matrix as declared', function () {
    $file = afinaPath('docs/accounting-capabilities.md');
    $matrix = "<!-- matrix:start -->\n\n" . CapabilityMatrix::markdown(KernelCapabilities::declaration(), FinanceCapabilities::declaration()) . "\n<!-- matrix:end -->";
    $doc = (string) file_get_contents($file);

    if (getenv('AFINA_WRITE_DOCS') === '1') {
        $doc = (string) preg_replace_callback('/<!-- matrix:start -->.*<!-- matrix:end -->/s', static fn () => $matrix, $doc);
        file_put_contents($file, $doc);
    }

    expect(str_contains($doc, $matrix))->toBeTrue('docs/accounting-capabilities.md differs from the declarations; run this test with AFINA_WRITE_DOCS=1.');
});

it('lists entities nobody declared as unverified in the matrix and keeps its cells whole', function () {
    $text = CapabilityMatrix::markdown(new CapabilityDeclaration('books', 'example/books', 1, [afinaCapLine(Area::FX, Type::ANY, override: ['limits' => ["EUR | USD\nonly"]])]));

    expect($text)->toContain('| invoice | - | - | - | - | **unverified** |')->toContain('EUR \| USD only')
        ->and(substr_count($text, "\n"))->toBe(4 + count(Area::cases()))
        ->and($text)->toStartWith("Format 1. Declarations: `books` of example/books, revision 1.\n");
});

/** The kernel and Finance as the service providers register them, with an optional package of the voucher area. */
function afinaCapSite(?Closure $package = null): CapabilityRegistry
{
    $app = afinaBoot();
    (new aFinaServiceProvider($app))->register();
    (new FinanceServiceProvider($app))->register();

    if ($package !== null) {
        $app->afterResolving(CapabilityRegistry::class, $package);
    }

    return $app->make(CapabilityRegistry::class);
}

function afinaCapVoucherLine(array $override = []): Capability
{
    return afinaCapLine(Area::VOUCHER, Type::ANY, Level::ASSISTED, $override + ['limits' => ['Classifies each gift card as a manager approved it.'],
        'manualRoute' => 'Classify the cards waiting for review.']);
}

/** @return array<string, list<array{0: string, 1: string}>> provider and level per area/transaction */
function afinaCapSiteMap(CapabilityRegistry $registry): array
{
    $by = [];

    foreach ($registry->siteOverview() as $a) {
        $by["{$a->query->area->value}/{$a->query->transaction->value}"][] = [$a->provider, $a->level->value];
    }

    return $by;
}

it('shows the kernel and Finance for the site, with the kernel voucher line while no package declares vouchers', function () {
    $registry = afinaCapSite();
    $voucher = array_values(array_filter($registry->siteOverview(), static fn (CapabilityAnswer $a) => $a->query->area === Area::VOUCHER));
    $declared = array_merge(...array_map(static fn ($d) => $d->capabilities, $registry->all()));
    $cells = array_values(array_unique(array_map(static fn (Capability $c) => "{$c->area->value}/{$c->transaction->value}", $declared)));

    expect($voucher)->toHaveCount(1)
        ->and([$voucher[0]->provider, $voucher[0]->level, $voucher[0]->reason])->toBe(['afina', Level::UNVERIFIED, null])
        ->and($voucher[0]->capability->limits)->toBe(['aFina does not classify vouchers.'])
        ->and(array_keys(afinaCapSiteMap($registry)))->toEqualCanonicalizing($cells)
        ->and(afinaCapSiteMap($registry)['payment/sale'])->toBe([['afina_finance', 'automated']])
        ->and(afinaCapSiteMap($registry)['retention/any'])->toBe([['afina', 'assisted']]);
});

it('shows the declaration of a package without a connection in place of the kernel line for its area', function () {
    $registry = afinaCapSite(static fn (CapabilityRegistry $r) => $r->registerPackage('avoucher', [Area::VOUCHER],
        static fn () => new CapabilityDeclaration('avoucher', 'elcreator/avoucher', 1, [afinaCapVoucherLine()])));
    $by = afinaCapSiteMap($registry);
    $voucher = array_values(array_filter($registry->siteOverview('SK'), static fn (CapabilityAnswer $a) => $a->query->area === Area::VOUCHER));

    expect($by['voucher/any'])->toBe([['avoucher', 'assisted']])
        ->and($voucher[0]->capability->limits)->toBe(['Classifies each gift card as a manager approved it.'])
        ->and($voucher[0]->reason)->toBe(Reason::JURISDICTION_UNTESTED)
        ->and($by['payment/sale'])->toBe([['afina_finance', 'automated']])
        ->and($by)->toEqual(array_replace(afinaCapSiteMap(afinaCapSite()), ['voucher/any' => [['avoucher', 'assisted']]]))
        ->and($registry->error('avoucher'))->toBeNull()
        ->and($registry->declared('avoucher', new CapabilityQuery(Area::VOUCHER))->level)->toBe(Level::ASSISTED);
});

it('keeps the kernel line when the package declaration is refused, names no area or answers outside its areas', function (Closure $register, string $error) {
    $registry = afinaCapSite($register);

    expect(afinaCapSiteMap($registry)['voucher/any'])->toBe([['afina', 'unverified']])
        ->and($registry->error('avoucher'))->toContain($error)
        ->and(afinaCapSiteMap($registry))->toEqual(afinaCapSiteMap(afinaCapSite()));
})->with([
    'refused' => [static fn (CapabilityRegistry $r) => $r->registerPackage('avoucher', [Area::VOUCHER],
        static fn () => new CapabilityDeclaration('avoucher', 'elcreator/avoucher', 1, [afinaCapVoucherLine(['evidence' => null])])), 'needs evidence'],
    'no area' => [static fn (CapabilityRegistry $r) => $r->registerPackage('avoucher', [],
        static fn () => new CapabilityDeclaration('avoucher', 'elcreator/avoucher', 1, [afinaCapVoucherLine()])), 'names the areas'],
    'another area' => [static fn (CapabilityRegistry $r) => $r->registerPackage('avoucher', [Area::VOUCHER],
        static fn () => new CapabilityDeclaration('avoucher', 'elcreator/avoucher', 1, [afinaCapVoucherLine(), afinaCapLine(Area::TAX, Type::SALE)])), 'area tax'],
    'twice' => [static function (CapabilityRegistry $r) {
        foreach ([1, 2] as $revision) {
            $r->registerPackage('avoucher', [Area::VOUCHER], static fn () => new CapabilityDeclaration('avoucher', 'elcreator/avoucher', $revision, [afinaCapVoucherLine()]));
        }
    }, 'More than one'],
]);

it('shows two packages of one area side by side and answers an area nobody declares as not declared', function () {
    $registry = new CapabilityRegistry();

    foreach (['bvoucher', 'avoucher'] as $provider) {
        $registry->registerPackage($provider, [Area::VOUCHER], static fn () => new CapabilityDeclaration($provider, "elcreator/{$provider}", 1, [afinaCapVoucherLine()]));
    }

    $answers = $registry->siteOverview();
    $fx = array_values(array_filter($answers, static fn (CapabilityAnswer $a) => $a->query->area === Area::FX));

    expect(array_map(static fn (CapabilityAnswer $a) => $a->provider, array_values(array_filter($answers, static fn ($a) => $a->query->area === Area::VOUCHER))))
        ->toBe(['avoucher', 'bvoucher'])
        ->and($answers)->toHaveCount(count(Area::cases()) + 1)
        ->and([$fx[0]->provider, $fx[0]->level, $fx[0]->reason])->toBe(['afina', Level::UNVERIFIED, Reason::NOT_DECLARED]);
});
