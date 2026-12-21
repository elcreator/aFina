<?php

require_once __DIR__ . '/../connections.php';

use Carbon\Carbon;
use Elcreator\aFina\Capabilities\CapabilityArea as Area;
use Elcreator\aFina\Capabilities\StatutoryRequirement;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Console\GuidanceReportCommand;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\GuidanceRecord;
use Elcreator\aFina\Guidance\GuidanceStatement;
use Elcreator\aFina\Guidance\GuidanceTopic;
use Elcreator\aFina\Guidance\GuidanceView;
use Elcreator\aFina\Guidance\KernelGuidance;
use Elcreator\aFina\Guidance\LinkProbe;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\StreamLinkProbe;
use Elcreator\aFina\Support\WordingCheck;
use Illuminate\Support\Facades\DB;

/** A connector with one setting that names a topic and one that does not. */
final class AfinaGuidedConnector implements ConnectorInterface
{
    public function capabilities(ConnectionInterface $connection): array
    {
        return [];
    }

    public function health(ConnectionInterface $connection): array
    {
        return ['ok' => true];
    }
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
    $this->app = afinaConnectionsBoot();
    $this->app->singleton(SettingHelps::class);
    $this->app->singleton(GuidanceLibrary::class, static function () {
        $library = new GuidanceLibrary();
        $library->register(KernelGuidance::PACKAGE, KernelGuidance::records(...));

        return $library;
    });
    $this->state = fn (mixed ...$registrations) => $this->app->make('config')->set('cms.settings.aFina.guidance.registrations', $registrations);
    $this->page = fn (array $query = ['tab' => 'connections']) => (string) afinaManagerGet($query)->getContent();
    $this->view = fn (string ...$topics) => $this->app->make(GuidanceView::class)->of(array_map(GuidanceTopic::parse(...), $topics));
    // Guidance of another package for the same case, with one statement.
    $this->other = fn (string $text, array $law = []) => $this->app->make(GuidanceLibrary::class)->register('books', static fn () => [
        new GuidanceRecord('books.hu_vat_payer.invoice', 1, GuidanceTopic::parse('invoice/sale'), 'HU', 'vat_payer', 'Invoices', 'Which day counts?', [
            GuidanceStatement::law(new StatutoryRequirement(...$law + ['id' => 'LB-XX-1', 'area' => Area::INVOICE, 'jurisdiction' => 'HU', 'summary' => 'x', 'provision' => 'Act § 1',
                'version' => 'text in force on 2026-01-01', 'source' => 'https://law.example/1', 'checkedOn' => '2026-12-01']), $text),
        ], ['Advances.'], '2026-01-01', '2027-06-30'),
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('offers every registration, closed and named, while none is stated', function () {
    $html = ($this->page)();

    expect($html)->toContain('Nobody has stated where your company is registered')
        ->toContain('<summary>Slovakia, VAT payer</summary>')->toMatch('~<summary>Czech[^<]*, VAT payer</summary>~')->toContain('<summary>Another country or registration</summary>')
        ->toContain('<strong>No accountant or tax adviser has reviewed this text. Show it to yours before you rely on it.</strong>')
        ->toContain('<strong>Law:</strong>')->toContain('<strong>What the software does:</strong>')->toContain('<strong>Made-up example:</strong>')
        ->toMatch('~<a href="https://static\.slov-lex\.sk/static/SK/ZZ/2004/222/20260101\.print\.html" target="_blank" rel="noopener noreferrer"\s+hreflang="sk"~')
        ->toContain('SK 222/2004 Z. z. § 73 ods. 1 písm. a)')->toContain('text in force on 2026-01-01; the text from 2027-01-01 reads the same, read on 2026-12-19')
        ->toContain('Sources read on 2026-12-19, to be read again by 2027-06-30.')
        ->toContain('<summary>Another version, for events from 2027-01-01 to 2030-06-30</summary>')
        ->not->toContain('aFina::guidance')->not->toMatch('~<details[^>]*\sopen~')
        ->and(WordingCheck::text($html, WordingCheck::HTML))->toBe([]);
});

it('shows the registrations the owner stated and no other', function () {
    ($this->state)(['jurisdiction' => 'CZ', 'registration' => 'vat_payer']);
    $one = ($this->view)('invoice/sale');
    ($this->state)(['jurisdiction' => 'CZ', 'registration' => 'vat_payer'], ['jurisdiction' => 'SK', 'registration' => 'vat_payer'], ['jurisdiction' => 'CZ', 'registration' => 'vat_payer']);
    $two = ($this->view)('invoice/sale');
    $refs = static fn (array $view) => array_map(static fn (array $c) => array_column($c['cases'][0]['records'], 'ref'), $view['contexts']);

    expect($refs($one))->toBe([['afina.cz_vat_payer.invoice_date@1']])->and($one['notes'])->toBe([])->and($one['elsewhere'])->toBeFalse()
        ->and($refs($two))->toBe([['afina.cz_vat_payer.invoice_date@1'], ['afina.sk_vat_payer.invoice_date@1']])
        ->and($two['notes'])->toHaveCount(1)->and($two['notes'][0])->toContain('Ask your tax adviser which one a sale belongs to.');
});

it('explains the gap for an unsupported country and for an entry it cannot read', function () {
    ($this->state)(['jurisdiction' => 'AT', 'registration' => 'vat_payer'], 'SK', ['jurisdiction' => 'SK'], ['jurisdiction' => 'SK', 'registration' => ['x']]);
    $html = ($this->page)();

    expect($html)->toContain('<summary>Austria, VAT payer</summary>')->toContain('That does not mean that nothing applies. Ask your accountant.')
        ->toContain('An entry of guidance.registrations is not readable')->not->toContain('slov-lex');
});

it('says that guidance could not be read when no other is left to show', function () {
    $library = new GuidanceLibrary();
    $library->register('broken', static fn () => throw new RuntimeException('a secret'));
    $this->app->instance(GuidanceLibrary::class, $library);

    expect(($this->view)('invoice/sale')['contexts'])->toBe([])
        ->and(($this->page)())->toContain('The guidance of an installed package could not be read')->not->toContain('a secret');
});

it('does not follow the language of the page and says when a text is not translated', function () {
    $refs = static fn (array $view) => array_map(static fn (array $c) => array_map(static fn (array $case) => array_column($case['records'], 'ref'), $c['cases']), $view['contexts']);
    $english = ($this->view)('invoice/sale', 'adjustment/refund');
    $this->app->make('translator')->setLocale('sk');
    $slovak = ($this->view)('invoice/sale', 'adjustment/refund');
    $record = $slovak['contexts'][0]['cases'][0]['records'][0];

    expect($refs($slovak))->toBe($refs($english))->and($slovak['notes'][0])->toContain('Nobody has stated')
        ->and($english['contexts'][0]['cases'][0]['records'][0]['english'])->toBeFalse()
        ->and($record['english'])->toBeTrue()->and($record['statements'][0]['text'])->toContain('A VAT payer makes out')
        ->and($record['statements'][0]['source']['url'])->toStartWith('https://')
        ->and(($this->page)())->toContain('Shown in English: this version is not translated yet.');
});

it('names a text that is missing in every language and keeps its source', function () {
    ($this->state)(['jurisdiction' => 'HU', 'registration' => 'vat_payer']);
    ($this->other)('books::global.no_such_key');
    $statement = ($this->view)('invoice/sale')['contexts'][0]['cases'][0]['records'][0]['statements'][0];

    expect($statement['text'])->toBe('The text of this statement is missing. Follow the source.')->and($statement['source']['url'])->toBe('https://law.example/1');
});

it('escapes the texts of packages and links nothing but https', function () {
    ($this->state)(['jurisdiction' => 'HU', 'registration' => 'vat_payer']);
    ($this->other)('Rule <b>one</b> (§ 1).', ['source' => 'javascript:alert(1)', 'checkedOn' => null]);

    expect(($this->page)())->not->toContain('javascript:')->toContain('Rule &lt;b&gt;one&lt;/b&gt; (§ 1).')
        ->toContain('not compared with the official text')->toContain('At least one source was not compared');
});

it('warns once the day to read the sources again has passed', function () {
    ($this->state)(['jurisdiction' => 'SK', 'registration' => 'vat_payer']);
    Carbon::setTestNow('2027-06-30 23:00:00');
    $due = ($this->page)();
    Carbon::setTestNow('2027-07-01 00:00:01');

    expect($due)->not->toContain('should have been read again by now')->and(($this->page)())->toContain('should have been read again by now');
});

it('shows guidance beside a setting that names its topic and changes nothing', function () {
    $registry = new ConnectorRegistry();
    $registry->register(new ConnectorManifest('guidederp', 'Guided ERP', 'x/y', '1', 'erp', ['order'], [
        ['key' => 'invoice_on', 'type' => 'select', 'label' => 'Create invoices', 'options' => ['ordered', 'paid'], 'guide' => ['question' => 'When is the invoice made out?', 'topics' => ['invoice/sale']]],
        ['key' => 'note', 'type' => 'string', 'label' => 'Note', 'guide' => ['question' => 'What is the note for?']],
    ], [['key' => 'api_key', 'type' => 'string', 'label' => 'API key']], [], ['live'], AfinaGuidedConnector::class));
    $this->app->make(ConnectionSources::class)->add(new ConnectorConnectionSource($registry));
    $c = afinaConnections()->create('guidederp', '', 'live', 'main', ['invoice_on' => 'paid'], ['api_key' => 'k'])->connection;
    $before = DB::table('afina_connections')->get()->toJson();
    $html = ($this->page)(['tab' => 'connections', 'edit' => $c->id()]);
    $at = (int) strpos($html, 'id="af-help-connection-guidederp-invoice_5fon"');
    $next = (int) strpos($html, '<label', $at);
    $help = substr($html, $at, $next - $at);

    expect($at)->toBeGreaterThan(0)->and($next)->toBeGreaterThan($at)
        ->and($help)->toContain('Rules by country and registration')->toContain('afina.sk_vat_payer.invoice_date@1')->not->toContain('refund_correction')
        // Nothing in it that a form would send or a script would run.
        ->not->toMatch('~<(input|select|textarea|button|form|script)|\son[a-z]+=|\sname=~')
        ->and(substr($html, $next))->not->toContain('Rules by country and registration')
        ->and($html)->toMatch('~<option value="paid"\s+selected\s*>~')
        ->and(DB::table('afina_connections')->get()->toJson())->toBe($before);
});

it('names the authority beside each source and shows no example from a text that is overdue', function () {
    $current = ($this->page)();
    $today = ($this->view)('invoice/sale')['contexts'][1]['cases'][0];
    Carbon::setTestNow('2028-06-01 10:00:00');
    $overdue = ($this->page)();
    $case = ($this->view)('invoice/sale')['contexts'][1]['cases'][0];

    expect($current)->toContain('published by Slov-Lex, legal portal of the Ministry of Justice of the Slovak Republic')
        ->toContain('published by e-Sbírka, legal portal of the Ministry of the Interior of the Czech Republic')
        ->toContain('<strong>Made-up example:</strong>')
        // The text of today is fine; the one for days to come is not shown with an example.
        ->and($today['records'][0]['stale'])->toBeFalse()->and($today['others'][0]['stale'])->toBeTrue()
        ->and($overdue)->toContain('The sources should have been read again by now. The law may or may not have changed.')
        ->toContain('No example or suggestion is drawn from this text. It changes no setting. Take the question below to your accountant or tax lawyer.')
        ->toContain('Ask your accountant:')->and(array_column($case['records'][0]['statements'], 'kind'))->not->toContain('example')->and($overdue)
        ->and(WordingCheck::text($overdue, WordingCheck::HTML))->toBe([])
        // The case says it already, so the version does not repeat it.
        ->and($case['records'][0]['stale'])->toBeTrue()->and($case['records'][0]['warnings'])->toBe([])->and($case['gaps'])->toHaveCount(2);
});

it('shows why a withdrawn text was withdrawn and a source without an authority as such', function () {
    ($this->other)('Rule (§ 1).', ['authority' => '']);
    $this->app->make(GuidanceLibrary::class)->register('gone', static fn () => [
        new GuidanceRecord('gone.hu_vat_payer.invoice', 1, GuidanceTopic::parse('invoice/sale'), 'HU', 'vat_payer', 'Invoices', 'Which day counts?', [
            GuidanceStatement::law(new StatutoryRequirement('LB-XX-2', Area::INVOICE, 'HU', 'x', 'Act § 2', 'text in force on 2026-01-01', 'https://law.example/2', '2026-12-01'), 'Rule (§ 2).'),
        ], ['Advances.'], '2026-01-01', '2027-06-30', withdrawnOn: '2026-12-01', withdrawnReason: 'The act was repealed.'),
    ]);
    ($this->state)(['jurisdiction' => 'HU', 'registration' => 'vat_payer']);
    $html = ($this->page)();

    expect($html)->toContain('Withdrawn on 2026-12-01: The act was repealed.')->toContain('publisher not stated')
        ->toContain('The package withdrew this text.');
});

it('changes no setting and writes nothing while it shows, judges and reports outdated guidance', function () {
    ($this->other)('Rule (§ 1).');
    $this->app->make(GuidanceLibrary::class)->register('gone', static fn () => [
        new GuidanceRecord('gone.hu_vat_payer.invoice', 1, GuidanceTopic::parse('invoice/sale'), 'HU', 'vat_payer', 'Invoices', 'Which day counts?', [
            GuidanceStatement::law(new StatutoryRequirement('LB-XX-2', Area::INVOICE, 'HU', 'x', 'Act § 2', 'text in force on 2026-01-01', 'https://law.example/2', '2026-12-01'), 'Rule (§ 2).'),
        ], ['Advances.'], '2026-01-01', '2026-06-30', withdrawnOn: '2026-12-01', withdrawnReason: 'The act was repealed.'),
    ]);
    ($this->state)(['jurisdiction' => 'HU', 'registration' => 'vat_payer'], ['jurisdiction' => 'SK', 'registration' => 'vat_payer']);
    Carbon::setTestNow('2028-06-01 10:00:00');
    $config = $this->app->make('config')->get('cms.settings.aFina');
    $statements = [];
    DB::listen(static function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $html = ($this->page)();
    $command = new GuidanceReportCommand();
    $input = new Symfony\Component\Console\Input\ArrayInput(['--json' => true, '--strict' => true], $command->getDefinition());
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $command->setInput($input);
    $command->setOutput(new Illuminate\Console\OutputStyle($input, $output));
    // As the console runs it: the container supplies the library, the translator and the probe.
    $this->app->alias('translator', Illuminate\Translation\Translator::class);
    $this->app->bind(LinkProbe::class, StreamLinkProbe::class);
    $code = $this->app->call([$command, 'handle']);
    $report = json_decode(trim($output->fetch()), true);

    expect($html)->toContain('Withdrawn on 2026-12-01: The act was repealed.')
        ->and($code)->toBe(1)->and(array_column($report['findings'], 'kind'))->toContain('review_overdue')->toContain('withdrawn')
        ->and($report['links'][0]['status'])->toBe('unchecked')
        ->and($this->app->make('config')->get('cms.settings.aFina'))->toBe($config)
        ->and(array_filter($statements, static fn (string $sql) => !str_starts_with(strtolower(ltrim($sql)), 'select')))->toBe([]);
});
