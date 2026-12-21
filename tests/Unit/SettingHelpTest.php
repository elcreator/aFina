<?php

require_once __DIR__ . '/../connections.php';

use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\InvalidManifestException;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\ProviderException;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingHelp;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Support\AdviceNotice;
use Elcreator\aFina\Support\WordingCheck;
use Illuminate\Support\Facades\DB;

/** A connector whose settings carry help, beside ones that do not. */
final class AfinaHelpedConnector implements ConnectorInterface
{
    public const LONG = 'Should the invoice be created as soon as the order is placed, only once the payment has arrived, or when the parcel leaves the warehouse?';

    public static function manifest(mixed $guide = null): ConnectorManifest
    {
        return new ConnectorManifest('helperp', 'Help ERP', 'x/y', '1', 'erp', ['order'], [
            ['key' => 'invoice_on', 'type' => 'select', 'label' => 'Create invoices', 'options' => ['ordered', 'paid'], 'guide' => $guide ?? [
                'question' => self::LONG,
                'why' => 'The date of the invoice follows from it.',
                'choices' => ['ordered' => 'Invoices every <b>order</b>.', 'paid' => 'Invoices a paid order.'],
                'advice' => 'Ask your accountant on which day your invoices are due.',
                'consequences' => 'Invoices that exist stay as they are.',
                'related' => ['connection:helperp.prices_gross', 'mapping:helperp.tax_code', 'connection:not_installed.x'],
                'examples' => ['invoicing'],
            ]],
            ['key' => 'prices_gross', 'type' => 'bool', 'label' => 'Prices include tax', 'guide' => [
                'question' => 'Do your prices include tax?', 'choices' => ['1' => 'The price is the final one.', '0' => 'Tax comes on top.'], 'examples' => [['type' => 'pricing', 'currency' => 'JPY']]]],
            ['key' => 'note', 'type' => 'string', 'label' => 'Note', 'help' => 'One line.'],
            ['key' => 'lost', 'type' => 'string', 'label' => 'Lost', 'guide' => ['question' => 'helperp::global.no_such_key']],
        ], [['key' => 'api_key', 'type' => 'string', 'label' => 'API key', 'guide' => ['question' => 'Where do I find the key?']]], [], ['live'], self::class);
    }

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
    $this->app = afinaConnectionsBoot();
    $registry = new ConnectorRegistry();
    $registry->register(AfinaHelpedConnector::manifest());
    $this->app->make(ConnectionSources::class)->add(new ConnectorConnectionSource($registry));
    $this->app->singleton(SettingHelps::class);
    $this->helps = $this->app->make(SettingHelps::class);
    $this->page = fn (array $query) => (string) afinaManagerGet($query)->getContent();
});

afterEach(function () {
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

it('names a setting the same way everywhere', function () {
    $ids = [
        'connection:dolibarr.invoice_on' => SettingId::connection('dolibarr', 'invoice_on'),
        'connection:dolibarr.routes.tax_code' => SettingId::connection('dolibarr', 'routes', 'tax_code'),
        'mapping:zoho.azoho.deposit_account' => SettingId::mapping('zoho', 'azoho.deposit_account'),
        'aexample.routing:aexample.rules' => new SettingId('aexample.routing', 'aexample', 'rules'),
        'question:aexample.gift_card_tax' => SettingId::question('aexample', 'gift_card_tax'),
    ];

    foreach ($ids as $text => $id) {
        expect((string) $id)->toBe($text)->and(SettingId::parse($text))->toEqual($id);
    }

    expect($ids['mapping:zoho.azoho.deposit_account']->anchor())->toBe('af-help-mapping-zoho-azoho_2edeposit_5faccount');
});

it('gives different setting ids different anchors', function () {
    $ids = [
        new SettingId('connection', 'a', 'tax.code'), new SettingId('connection', 'a', 'tax-code'), new SettingId('connection', 'a', 'tax_code'),
        new SettingId('connection', 'a', 'tax:code'), new SettingId('connection', 'a', 'Tax.code'), new SettingId('connection', 'a', 'taxcode'),
        new SettingId('connection.x', 'a', 'k'), new SettingId('connection', 'x_a', 'k'), new SettingId('connection', 'x', 'a-k'), new SettingId('connection', 'x', 'a_k'),
    ];
    $anchors = array_map(static fn (SettingId $id) => $id->anchor(), $ids);

    expect($anchors)->toBe(array_values(array_unique($anchors)));

    foreach ($anchors as $anchor) {
        expect($anchor)->toMatch('/^[a-z][a-z0-9_-]*$/D')->and(rawurlencode($anchor))->toBe($anchor);
    }
});

it('refuses a text that is no setting id', function (string $id) {
    SettingId::parse($id);
})->with(['', 'connection', 'connection:dolibarr', 'dolibarr.invoice_on', 'connection:dolibarr.', 'Connection:a.b', 'connection:a.b c', "connection:a.b\n"])
    ->throws(GuidanceException::class);

it('keeps a field without help as it was and describes one with it', function () {
    $help = new SettingHelp('Why?', choices: [1 => 'One'], related: ['connection:a.b'], examples: ['refund']);

    expect((new ConnectionField('note'))->toArray())->not->toHaveKey('guide')
        ->and((new ConnectionField('note', guide: $help))->toArray()['guide'])->toBe([
            'question' => 'Why?', 'choices' => [1 => 'One'], 'related' => ['connection:a.b'],
            'examples' => [['type' => 'refund', 'amount' => '120.00', 'currency' => 'EUR', 'rate' => '20', 'refund' => '30.00']],
        ])
        ->and(SettingHelp::from($help->toArray()))->toEqual($help)
        ->and(fn () => new ConnectionField('mode', 'enum', options: ['1', '2'], guide: $help))->not->toThrow(ConnectionException::class)
        ->and(fn () => new ConnectionField('mode', 'enum', options: ['a'], guide: $help))->toThrow(ConnectionException::class, 'a choice it does not offer');
});

it('refuses malformed help in a manifest', function (mixed $guide) {
    $provider = static fn () => new ProviderManifest('helppay', 'Help Pay', '1.0', 'x/pay', '1', [['key' => 'mode', 'type' => 'string', 'guide' => $guide]]);

    expect(fn () => AfinaHelpedConnector::manifest($guide))->toThrow(InvalidManifestException::class)
        ->and($provider)->toThrow(ProviderException::class);
})->with([
    'no question' => [['why' => 'Because.']],
    'unknown part' => [['question' => 'Why?', 'script' => 'x']],
    'wrong type' => [['question' => 'Why?', 'choices' => 'all']],
    'choice without a text' => [['question' => 'Why?', 'choices' => ['a' => 1]]],
    'bad id' => [['question' => 'Why?', 'related' => ['elsewhere']]],
    'bad example' => [['question' => 'Why?', 'examples' => ['loan']]],
    'plain text' => ['Why?'],
]);

it('takes help from a payment provider too', function () {
    $manifest = new ProviderManifest('helppay', 'Help Pay', '1.0', 'x/pay', '1', [['key' => 'mode', 'type' => 'string', 'guide' => ['question' => 'Which mode?']]]);

    expect(FinanceConnectionSource::schemaOf($manifest)->field('mode')->guide->question)->toBe('Which mode?');
});

it('finds help by id, the added one before the declared one', function () {
    $this->helps->add(SettingId::mapping('helperp', 'tax_code'), ['question' => 'Which code?'], 'Tax codes');
    $this->helps->add('connection:helperp.note', ['question' => 'What is the note for?']);
    $view = $this->helps->view('connection:helperp.invoice_on');

    expect($view['question'])->toBe(AfinaHelpedConnector::LONG)
        // The setting of a package that is not installed is left out.
        ->and($view['related'])->toBe(['Prices include tax', 'Tax codes'])
        ->and($view['later'])->toContain('every setting stays as it is')
        ->and($this->helps->view('connection:helperp.note')['question'])->toBe('What is the note for?')
        ->and($this->helps->view('connection:helperp.lost'))->toBeNull()
        ->and($this->helps->view('connection:helperp.nothing'))->toBeNull()
        ->and($this->helps->view('connection:not_installed.x'))->toBeNull()
        ->and(array_column($this->helps->mappings('helperp'), 'domain'))->toBe(['tax_code'])
        ->and($this->helps->mappings('dolibarr'))->toBe([]);
});

it('shows help under its field, outside the label, and nothing where there is none', function () {
    $html = ($this->page)(['tab' => 'connections', 'add' => 'helperp']);
    preg_match_all('~<label[^>]*>.*?</label>~s', $html, $labels);
    preg_match('~<details class="af-act af-help" id="af-help-connection-helperp-invoice_5fon".*?</details>~s', $html, $help);

    expect(implode('', $labels[0]))->not->toContain('af-help')->not->toContain('<details')
        ->and($help[0])->toContain('<summary>' . AfinaHelpedConnector::LONG . '</summary>')
        ->toContain('Invoices every &lt;b&gt;order&lt;/b&gt;.')->toContain('Invoices a paid order.')
        ->toContain('Example with made-up amounts.')->toContain('Invoice when paid: it is dated day 3 with 120.00 EUR already received.')
        ->toContain('Ask your accountant on which day')->toContain('href="#' . AdviceNotice::ANCHOR . '"')
        // Nothing in it that a form would send, a script would run or a pointer would need to hover.
        ->and($help[0])->not->toMatch('~<(input|select|textarea|button|script)|\son[a-z]+=|\stitle=|\sname=~')
        ->and($html)->toContain('A price of 120 JPY that includes tax contains 20 JPY tax and 100 JPY without tax.')
        ->toContain('Where do I find the key?')
        ->toContain('<strong>Checked</strong>: The price is the final one.')->toContain('<strong>Not checked</strong>: Tax comes on top.')
        ->not->toContain('af-help-connection-helperp-note')->not->toContain('no_such_key')->not->toContain('aFina::guidance.')
        ->and(WordingCheck::text($html, WordingCheck::HTML))->toBe([]);

    // Every anchor once, or a link would lead to another setting.
    preg_match_all('~\sid="([^"]+)"~', $html, $ids);
    expect($ids[1])->toBe(array_values(array_unique($ids[1])));
});

it('leaves the stored choice alone while help is read', function () {
    $c = afinaConnections()->create('helperp', '', 'live', 'main', ['invoice_on' => 'paid'], ['api_key' => 'k'])->connection;
    $before = DB::table('afina_connections')->get()->toJson();
    $html = ($this->page)(['tab' => 'connections', 'edit' => $c->id()]);

    expect($html)->toContain('af-help-connection-helperp-invoice_5fon')->toMatch('~<option value="paid"\s+selected\s*>~')
        ->and(DB::table('afina_connections')->get()->toJson())->toBe($before)
        // The example's rate and amounts are offered as no value.
        ->and($html)->not->toMatch('~value="(20|120|120\.00)"~');
});

it('shows aFina\'s own examples and the help of the connection\'s mapping domains', function () {
    $this->helps->add(SettingId::mapping('helperp', 'payment_account'), ['question' => 'Which account takes the payments?', 'examples' => ['payment_accounts']]);
    $c = afinaConnections()->create('helperp', '', 'live', 'main', [], ['api_key' => 'k'])->connection;
    $mappings = ($this->page)(['tab' => 'mappings', 'connection' => $c->id()]);

    expect($mappings)->toContain('Which account takes the payments?')->toContain('3.00 EUR go out, and 0.00 EUR is left.');

    foreach ([$mappings, ($this->page)(['tab' => 'connections'])] as $html) {
        expect($html)->toContain('af-help-question-afina-worked_5fexamples')
            ->toContain('A price of 120.00 EUR that includes tax contains 20.00 EUR tax and 100.00 EUR without tax. The customer pays 120.00 EUR.')
            ->toContain('A price of 120.00 EUR without tax gets 24.00 EUR tax on top. The customer pays 144.00 EUR.')
            ->toContain('made-up rate of 20 %');
    }
});

it('keeps the form of a provider whose name makes no setting id', function () {
    $this->app->make(ConnectionSources::class)->add(new class () extends AbstractConnectionSource {
        public function schemas(): array
        {
            return [new ConnectionSchema('my-feed', 'feed', ['live'], [new ConnectionField('note', label: 'Feed note', guide: new SettingHelp('Why?'))])];
        }
    });
    $html = ($this->page)(['tab' => 'connections', 'add' => 'my-feed']);

    expect($html)->toContain('Feed note')->not->toContain('Why?');
});

it('brings the help of the fields inside a structured one', function () {
    $field = ['key' => 'routes', 'label' => 'Routes', 'type' => 'list', 'required' => false, 'secret' => false, 'options' => [], 'help' => '', 'items' => [
        'fields' => [['key' => 'tax', 'guide' => ['id' => 'connection:x.routes.tax', 'anchor' => 'a1', 'question' => 'Which tax code?', 'why' => '', 'choices' => [], 'advice' => '',
            'consequences' => '', 'later' => '', 'related' => [], 'examples' => []]]]]];
    $ui = new Elcreator\aFina\Manager\Ui($this->app->make('translator'), '', '', 'connections', []);

    expect($this->app->make('view')->make('aFina::manager.partials.connection-field', compact('field', 'ui'))->render())->toContain('</label>')->toContain('Which tax code?');
});

it('shows the help of a list\'s scalar items once, beside the list\'s own', function () {
    $guide = fn (string $anchor, string $question) => ['id' => 'connection:x.tags', 'anchor' => $anchor, 'question' => $question, 'why' => '', 'choices' => [], 'advice' => '',
        'consequences' => '', 'later' => '', 'related' => [], 'examples' => []];
    $field = ['key' => 'tags', 'label' => 'Tags', 'type' => 'list', 'required' => false, 'secret' => false, 'options' => [], 'help' => '',
        'guide' => $guide('own', 'About the list?'), 'items' => ['key' => 'tags', 'type' => 'string', 'guide' => $guide('item', 'What is a tag for?')]];
    $ui = new Elcreator\aFina\Manager\Ui($this->app->make('translator'), '', '', 'connections', []);
    $render = fn (array $f) => $this->app->make('view')->make('aFina::manager.partials.connection-field', ['field' => $f, 'ui' => $ui])->render();

    expect($render($field))->toContain('About the list?')->toContain('What is a tag for?');

    // An item guide at the parent's own anchor is the same help, not a second element with that id.
    $field['items']['guide']['anchor'] = 'own';
    expect(substr_count($render($field), 'id="own"'))->toBe(1);
});
