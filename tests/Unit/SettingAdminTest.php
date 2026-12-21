<?php

require_once __DIR__ . '/../settings.php';

use AfinaTests\Settings\FakeRoutingKind;
use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mcp\Tools;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * The agent tools over SettingAdmin: preview, apply, plan, cancel, revert and the history. Every answer and every log
 * record is searched for the marker planted in a credential, a secret-named setting and a hidden mapping value.
 */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->connection = afinaFakeConnection();
    $this->repo = $this->app->make(ConnectionRepository::class);
    $this->mappings = $this->app->make(MappingRepository::class);
    // A setting nobody declared, named like a secret: it is kept, and never shown.
    $this->repo->upsert(new ConnectionChange('fakeerp', '', 'live', 'acme', 'active', ['base_url' => 'https://erp.example.test', 'webhook_secret' => AFINA_MCP_MARKER], $this->connection->configRevision()));
    $this->connection = $this->repo->get($this->connection->id());
    $this->mappings->put(new MappingChange('tax', 'SK', ['code' => 'S20', 'api_token' => AFINA_MCP_MARKER], $this->connection->id(), 'live'));
    $this->call = static fn (string $tool, array $args = []) => afinaMcpCall('Elcreator\\aFina\\Mcp\\Tools\\Setting' . $tool . 'Tool', $args);
    $this->timeout = fn () => $this->repo->get($this->connection->id())->config()['timeout'] ?? null;
    $this->taxCode = fn () => $this->mappings->getExact(new MappingQuery('tax', 'SK', $this->connection->id(), 'live'))?->value['code'] ?? null;
    $this->timeoutChange = fn (int $to = 30) => ['settings' => [['connection' => $this->connection->id(), 'config' => ['timeout' => $to]]]];
    // The change and its token, as the owner saw it.
    $this->decide = function (array $args, string $tool = 'Apply') {
        $preview = ($this->call)('Preview', $args);

        return ($this->call)($tool, $args + ['token' => $preview['data']['token'] ?? '', 'confirm' => true]);
    };
});

afterEach(function () {
    Carbon::setTestNow();
    unset($_SESSION['_token'], $_SESSION['mgrValidated']);
});

function afinaNoSecrets(array ...$answers): void
{
    foreach ($answers as $i => $answer) {
        expect(str_contains($answer['json'], AFINA_MCP_MARKER))->toBeFalse("answer {$i}");
    }

    expect(str_contains(json_encode(afinaMcpLog()->records), AFINA_MCP_MARKER))->toBeFalse('log');
}

it('refuses every tool to a manager without afina_manage, the history included', function () {
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW]);

    foreach (['Preview', 'Apply', 'Plan', 'Cancel', 'Revert', 'History'] as $tool) {
        $answer = ($this->call)($tool, ['change' => 1, 'token' => 'x', 'confirm' => true]);

        expect($answer['ok'])->toBeFalse($tool)->and($answer['data']['error'])->toBe('forbidden', $tool);
    }

    expect(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(0);
});

it('previews a change of a connection without writing, showing no hidden value', function () {
    $before = afinaRows('afina_setting_changes', 'afina_setting_revisions', 'afina_connections');
    $preview = ($this->call)('Preview', ($this->timeoutChange)());
    $item = $preview['data']['items'][0];

    expect($preview['ok'])->toBeTrue()
        ->and($preview['data']['applicable'])->toBeTrue()->and($preview['data']['token'])->not->toBe('')
        ->and($item['label'])->not->toBe('')
        // The difference says what changes; the whole settings of the connection are not shown.
        ->and($item)->not->toHaveKey('current')->not->toHaveKey('proposed')
        ->and($item['setting']['kind'])->toBe('connection')->and($item['setting']['connection_id'])->toBe($this->connection->id())
        ->and($item['diff'])->toHaveCount(1)->and($item['diff'][0])->toMatchArray(['path' => '/timeout', 'change' => 'added', 'new' => 30])
        ->and(array_column($item['impact'], 'area'))->toContain('new_transactions', 'issued_documents')
        // Where a value is hidden, never what it is.
        ->and($item['hidden'])->toBe(['/webhook_secret'])
        ->and(afinaRows('afina_setting_changes', 'afina_setting_revisions', 'afina_connections'))->toBe($before);

    afinaNoSecrets($preview);
});

it('applies a previewed change as a decision, with no reason when the owner gave none', function () {
    $applied = ($this->decide)(($this->timeoutChange)());
    $change = $applied['data']['change'];

    expect($applied['ok'])->toBeTrue()
        ->and($change)->toMatchArray(['status' => 'applied', 'origin' => 'decision', 'actor' => 'mcp:' . AFINA_MCP_MANAGER, 'reason' => null, 'effective_on' => null])
        ->and($change['impact'])->not->toBe([])->and($change['settings'])->not->toBe([])
        ->and(($this->timeout)())->toBe(30);

    $reasoned = ($this->decide)(($this->timeoutChange)(45) + ['reason' => 'New ERP limits']);

    expect($reasoned['data']['change']['reason'])->toBe('New ERP limits')->and(($this->timeout)())->toBe(45);
    afinaNoSecrets($applied, $reasoned);
});

it('asks the agent to confirm and for the token of the preview', function () {
    $preview = ($this->call)('Preview', ($this->timeoutChange)());
    $args = ($this->timeoutChange)();
    $unconfirmed = ($this->call)('Apply', $args + ['token' => $preview['data']['token']]);
    $untokened = ($this->call)('Apply', $args + ['confirm' => true]);

    expect($unconfirmed['data']['error'])->toBe('invalid')->and($unconfirmed['data']['errors'])->toHaveKey('confirm')
        ->and($untokened['data']['errors'])->toHaveKey('token')
        ->and(($this->timeout)())->toBeNull();
});

it('refuses a stale preview, also when the setting moved past aFina, and a token of other values', function () {
    $args = ($this->timeoutChange)();
    $preview = ($this->call)('Preview', $args);
    $this->repo->upsert(new ConnectionChange('fakeerp', '', 'live', 'acme', 'active', ['base_url' => 'https://other.example.test', 'webhook_secret' => AFINA_MCP_MARKER], $this->repo->get($this->connection->id())->configRevision()));

    $stale = ($this->call)('Apply', $args + ['token' => $preview['data']['token'], 'confirm' => true]);
    $other = ($this->call)('Apply', ($this->timeoutChange)(99) + ['token' => $preview['data']['token'], 'confirm' => true]);

    expect($stale['data']['error'])->toBe('afina.conflict')->and($stale['data']['setting_error'])->toBe('stale')
        ->and($other['data']['setting_error'])->toBe('stale')
        ->and(($this->timeout)())->toBeNull();
});

it('applies a set of settings all or none', function () {
    $args = ['settings' => [
        ['connection' => $this->connection->id(), 'config' => ['timeout' => 30]],
        ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'value' => ['code' => 'S23']],
    ]];
    // The second needs another value than the connector accepts: a connection in a map form only.
    $args['settings'][0]['config'] = 'not an object';
    $refused = ($this->call)('Preview', $args);
    $args['settings'][0]['config'] = ['timeout' => 'soon'];
    $invalid = ($this->call)('Preview', $args);

    expect($refused['data']['errors'])->toHaveKey('config')
        ->and(array_column(array_column($invalid['data']['items'], 'problem'), 'reason'))->toBe(['invalid'])->and($invalid['data']['applicable'])->toBeFalse();

    $applied = ($this->call)('Apply', $args + ['token' => $invalid['data']['token'], 'confirm' => true]);

    expect($applied['data']['error'])->toBe('invalid')
        ->and(($this->taxCode)())->toBe('S20')->and(($this->timeout)())->toBeNull();

    $args['settings'][0]['config'] = ['timeout' => 30];
    $both = ($this->decide)($args);

    expect($both['ok'])->toBeTrue()->and(($this->taxCode)())->toBe('S23')->and(($this->timeout)())->toBe(30)
        ->and(DB::table('afina_setting_revisions')->where('change_id', $both['data']['change']['id'])->count())->toBe(2);
    afinaNoSecrets($refused, $invalid, $applied, $both);
});

it('returns the first change when the same apply is sent twice', function () {
    $args = ($this->timeoutChange)();
    $token = ($this->call)('Preview', $args)['data']['token'];
    $first = ($this->call)('Apply', $args + ['token' => $token, 'confirm' => true]);
    $second = ($this->call)('Apply', $args + ['token' => $token, 'confirm' => true]);

    expect($second['data']['change']['id'])->toBe($first['data']['change']['id'])
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(1);
});

it('treats the removal of a setting like a delete: only through the destructive gate', function () {
    $args = ['settings' => [['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'remove' => true]]];
    $token = ($this->call)('Preview', $args)['data']['token'];
    $ungated = ($this->call)('Apply', $args + ['token' => $token, 'confirm' => true]);

    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
    $gated = ($this->call)('Apply', $args + ['token' => $token, 'confirm' => true]);

    expect($ungated['data']['message'])->toContain('mcp:destructive')->and($gated['ok'])->toBeTrue()->and(($this->taxCode)())->toBeNull();
    // A change that removes nothing is no delete.
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = false;
    expect(($this->decide)(($this->timeoutChange)())['ok'])->toBeTrue();
});

it('removes a mapping and keeps the hidden part of its value hidden', function () {
    $preview = ($this->call)('Preview', ['settings' => [['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'value' => ['code' => 'S23', 'api_token' => '********']]]]);
    $item = $preview['data']['items'][0];

    expect($item['diff'])->toHaveCount(1)->and($item['diff'][0]['path'])->toBe('/code')
        ->and($item['hidden'])->toBe(['/api_token'])->and($item['hides_change'])->toBeFalse();

    $replaced = ($this->decide)(['settings' => [['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'value' => ['code' => 'S23', 'api_token' => '********']]]]);
    // The mask kept what is stored.
    expect($this->mappings->getExact(new MappingQuery('tax', 'SK', $this->connection->id(), 'live'))->value)->toBe(['code' => 'S23', 'api_token' => AFINA_MCP_MARKER]);

    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
    $removed = ($this->decide)(['settings' => [['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'remove' => true]]]);

    expect($removed['ok'])->toBeTrue()->and(($this->taxCode)())->toBeNull();
    afinaNoSecrets($preview, $replaced, $removed);
});

it('shows a changed hidden value as changed, never what it is', function () {
    $args = ['settings' => [['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'value' => ['code' => 'S20', 'api_token' => 'a-new-token-value']]]];
    $preview = ($this->call)('Preview', $args);

    expect($preview['data']['items'][0]['hides_change'])->toBeTrue()
        ->and($preview['data']['items'][0]['diff'][0])->toMatchArray(['hidden' => true, 'old' => '********', 'new' => '********']);
    expect(str_contains($preview['json'], 'a-new-token-value'))->toBeFalse();
    afinaNoSecrets($preview);
});

it('names the hidden places of a refused value, so that nobody carries it on', function () {
    $secret = 'a-typed-secret-' . 'value';
    // The mask has nothing stored to fill it in, so the value is refused before it is checked.
    $args = ['settings' => [['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'A-1', 'value' => ['note' => '********', 'api_token' => $secret]]]];
    $preview = ($this->call)('Preview', $args);
    $item = $preview['data']['items'][0];

    expect($item['problem']['reason'])->toBe('hidden_value')->and($item['hidden'])->toContain('/api_token')
        ->and(str_contains($preview['json'], $secret))->toBeFalse();
    afinaNoSecrets($preview);

    // A value the setting does not accept, mask or not.
    $args['settings'][0]['value'] = ['pad' => str_repeat('x', 4200), 'api_token' => $secret];
    $preview = ($this->call)('Preview', $args);

    expect($preview['data']['items'][0]['problem'])->not->toBeNull()->and($preview['data']['items'][0]['hidden'])->toContain('/api_token')
        ->and(str_contains($preview['json'], $secret))->toBeFalse();
});

it('plans a change for a business day in a named time zone and applies it on that day', function () {
    $args = ($this->timeoutChange)() + ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'];
    $preview = ($this->call)('Preview', $args);
    $planned = ($this->decide)($args, 'Plan');
    $change = $planned['data']['change'];

    expect($preview['data']['effective'])->toBe(['date' => '2027-01-01', 'time_zone' => 'Europe/Bratislava', 'at' => '2026-12-31T23:00:00Z'])
        ->and($change)->toMatchArray(['status' => 'scheduled', 'effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'])
        ->and(($this->timeout)())->toBeNull();

    $listed = ($this->call)('History', ['status' => 'scheduled']);

    // What waits is shown with its difference, not with a value.
    $waiting = ($this->call)('History', ['change' => $change['id']])['data']['change'];

    expect(array_column($listed['data']['changes'], 'id'))->toBe([$change['id']])
        ->and($waiting['proposal'][0]['diff'][0])->toMatchArray(['path' => '/timeout', 'new' => 30])
        ->and($waiting['settings'])->not->toBe([]);

    Carbon::setTestNow('2026-12-31 22:59:00');
    afinaSettings()->activateDue();
    expect(($this->timeout)())->toBeNull();
    Carbon::setTestNow('2026-12-31 23:00:01');
    afinaSettings()->activateDue();

    expect(($this->timeout)())->toBe(30)
        ->and(($this->call)('History', ['change' => $change['id']])['data']['change']['status'])->toBe('applied');
});

it('refuses a plan without a date or zone, a date that has begun, and a date sent to apply', function () {
    $zone = ['effective_on' => '2027-01-01'];
    $noZone = ($this->call)('Preview', ($this->timeoutChange)() + $zone);
    $onlyZone = ($this->call)('Preview', ($this->timeoutChange)() + ['time_zone' => 'Europe/Bratislava']);
    $begun = ($this->call)('Preview', ($this->timeoutChange)() + ['effective_on' => '2026-12-06', 'time_zone' => 'Europe/Bratislava']);
    $noDate = ($this->call)('Plan', ($this->timeoutChange)() + ['token' => 'x', 'confirm' => true]);
    $dated = ($this->call)('Apply', ($this->timeoutChange)() + $zone + ['time_zone' => 'Europe/Bratislava', 'token' => 'x', 'confirm' => true]);
    $offset = ($this->call)('Preview', ($this->timeoutChange)() + $zone + ['time_zone' => '+01:00']);

    expect($noZone['data']['errors'])->toHaveKey('time_zone')
        ->and($onlyZone['data']['errors'])->toHaveKey('effective_on')
        ->and($begun['data']['errors'])->toHaveKey('effective_on')
        ->and($noDate['data']['errors'])->toHaveKey('effective_on')
        ->and($dated['data']['errors'])->toHaveKey('effective_on')
        ->and($offset['data']['errors'])->toHaveKey('time_zone')
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(0);
});

it('lets a setting have one plan, and withdraws it', function () {
    $args = ($this->timeoutChange)() + ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava'];
    $planned = ($this->decide)($args, 'Plan');
    $second = ($this->call)('Preview', ($this->timeoutChange)(60) + ['effective_on' => '2027-02-01', 'time_zone' => 'Europe/Bratislava']);
    $id = $planned['data']['change']['id'];

    expect($second['data']['items'][0]['problem']['reason'])->toBe('already_scheduled')
        ->and($second['data']['items'][0]['open_changes'][0]['id'])->toBe($id);

    $unconfirmed = ($this->call)('Cancel', ['change' => $id]);
    $cancelled = ($this->call)('Cancel', ['change' => $id, 'confirm' => true, 'reason' => 'Accountant changed their mind']);
    $again = ($this->call)('Cancel', ['change' => $id, 'confirm' => true]);

    expect($unconfirmed['data']['errors'])->toHaveKey('confirm')
        ->and($cancelled['data']['change'])->toMatchArray(['status' => 'cancelled', 'closed_reason' => 'Accountant changed their mind', 'closed_by' => 'mcp:' . AFINA_MCP_MANAGER])
        ->and($again['data']['error'])->toBe('not_found');

    Carbon::setTestNow('2027-01-02 10:00:00');
    afinaSettings()->activateDue();
    expect(($this->timeout)())->toBeNull();
});

it('refuses a setting that a configuration file sets', function () {
    FakeRoutingKind::$file = ['live' => [['provider' => 'books']]];
    $args = ['settings' => [['kind' => 'invoice_routing', 'id' => 'rules', 'environment' => 'live', 'value' => [['provider' => 'ledger']]]]];
    $preview = ($this->call)('Preview', $args);
    $applied = ($this->call)('Apply', $args + ['token' => $preview['data']['token'], 'confirm' => true]);

    expect($preview['data']['applicable'])->toBeFalse()
        ->and($preview['data']['items'][0]['problem']['reason'])->toBe('managed_elsewhere')->and($preview['data']['items'][0]['managed_by'])->toBe('file')
        ->and($applied['data']['error'])->toBe('refused')->and($applied['data']['setting_error'])->toBe('managed_elsewhere');
});

it('changes a setting of a package, replacing its whole value', function () {
    $args = ['settings' => [['kind' => 'invoice_routing', 'id' => 'rules', 'environment' => 'live', 'value' => [['provider' => 'books'], ['provider' => 'ledger']]]]];
    $applied = ($this->decide)($args);
    $unknown = ($this->call)('Preview', ['settings' => [['kind' => 'invoice_routing', 'id' => 'rules', 'environment' => 'live', 'value' => [['provider' => 'nowhere']]]]]);
    $nothing = ($this->call)('Preview', ['settings' => [['kind' => 'no_such_kind', 'id' => 'x', 'value' => 1]]]);

    expect($applied['ok'])->toBeTrue()
        ->and($unknown['data']['items'][0]['problem']['reason'])->toBe('invalid')
        ->and($nothing['data']['error'])->toBe('not_found');
});

it('takes a change back as a new version, previewed and confirmed', function () {
    $first = ($this->decide)(($this->timeoutChange)());
    $second = ($this->decide)(($this->timeoutChange)(45));
    $id = $second['data']['change']['id'];
    $preview = ($this->call)('Preview', ['revert' => $id]);

    expect($preview['data']['items'][0]['diff'][0])->toMatchArray(['path' => '/timeout', 'old' => 45, 'new' => 30]);

    $unconfirmed = ($this->call)('Revert', ['change' => $id, 'token' => $preview['data']['token']]);
    $reverted = ($this->call)('Revert', ['change' => $id, 'token' => $preview['data']['token'], 'confirm' => true, 'reason' => 'Wrong limit']);
    $change = $reverted['data']['change'];

    expect($unconfirmed['data']['errors'])->toHaveKey('confirm')
        ->and($change)->toMatchArray(['status' => 'applied', 'reverts' => $id, 'reason' => 'Wrong limit'])
        ->and(($this->timeout)())->toBe(30);

    $versions = ($this->call)('History', ['connection' => $this->connection->id()])['data']['versions'];

    // The earlier versions stay; the revert is one more.
    expect(array_column($versions, 'change_id'))->toContain($first['data']['change']['id'], $id, $change['id'])
        ->and(array_key_exists('value', $versions[0]))->toBeFalse();

    // Taking back what is not applied has no earlier version to go to.
    expect(($this->call)('Preview', ['revert' => 999])['data']['error'])->toBe('not_found')
        ->and(($this->call)('Preview', ['revert' => 'abc'])['data']['errors'])->toHaveKey('revert');
    afinaNoSecrets($first, $second, $preview, $reverted);
});

it('reads the history of changes, one change and one setting, without secrets', function () {
    $applied = ($this->decide)(($this->timeoutChange)() + ['reason' => 'ERP limit']);
    $id = $applied['data']['change']['id'];
    $list = ($this->call)('History');
    $one = ($this->call)('History', ['change' => $id]);
    $mapping = ($this->call)('History', ['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK']);
    $badStatus = ($this->call)('History', ['status' => 'bogus']);
    $missing = ($this->call)('History', ['change' => 4040]);

    expect($list['data']['changes'][0])->toMatchArray(['id' => $id, 'origin' => 'decision', 'reason' => 'ERP limit'])
        ->and($list['data']['changes'][0])->not->toHaveKey('proposal')
        ->and($one['data']['change']['revisions'][0]['diff'][0]['path'])->toBe('/timeout')
        ->and($one['data']['change']['proposal'])->toBe([])
        ->and($mapping['data']['versions'])->not->toBe([])
        ->and($badStatus['data']['errors'])->toHaveKey('status')
        ->and($missing['data']['error'])->toBe('not_found');
    afinaNoSecrets($list, $one, $mapping);
});

it('logs who changed which kinds, never values', function () {
    ($this->decide)(($this->timeoutChange)() + ['reason' => 'ERP limit']);
    ($this->decide)(['settings' => [['connection' => $this->connection->id(), 'domain' => 'tax', 'key' => 'SK', 'value' => ['code' => 'S23', 'api_token' => '********']]]]);
    $records = array_values(array_filter(afinaMcpLog()->records, static fn (array $r) => $r['message'] === 'aFina settings change'));

    expect($records)->toHaveCount(2)
        ->and($records[0]['context'])->toMatchArray(['actor_id' => 'mcp:' . AFINA_MCP_MANAGER, 'action' => 'apply', 'kinds' => ['connection'], 'reason' => 'ERP limit', 'outcome' => 'applied'])
        ->and($records[1]['context']['kinds'])->toBe(['mapping'])
        ->and(array_keys($records[0]['context']))->toBe(['actor_id', 'action', 'change', 'kinds', 'reason', 'outcome']);
    afinaNoSecrets(['json' => '']);
});

it('refuses a set that is empty, too large or not a list of settings', function () {
    $answers = array_map(fn ($settings) => ($this->call)('Preview', ['settings' => $settings])['data'], [
        [], 'nothing', [['connection' => $this->connection->id()]], ['x' => 1], array_fill(0, 21, ['connection' => $this->connection->id(), 'config' => ['timeout' => 1]]), ['no'],
    ]);

    foreach ($answers as $answer) {
        expect($answer['error'])->toBe('invalid')->and($answer['errors'])->toHaveKey('settings');
    }

    expect(($this->call)('Preview', ['settings' => [['connection' => 'nope', 'config' => ['timeout' => 1]]]])['data']['error'])->toBe('not_found');
});

it('refuses a mapping for an unknown order source however it is named, and keeps the known ones and removals', function () {
    $conn = $this->connection->id();
    $mapping = static fn (string $source, array $more = []) => ['settings' => [['connection' => $conn, 'domain' => 'tax', 'key' => 'SK', 'source' => $source, 'value' => ['code' => 'S23']] + $more]];
    $raw = static fn (string $source, array $more = []) => ['settings' => [['kind' => 'mapping', 'id' => json_encode([$conn, $source, 'tax', 'SK']), 'environment' => 'live', 'connection_id' => $conn, 'value' => ['code' => 'S23']] + $more]];
    $count = fn () => DB::table('afina_setting_changes')->count();

    // No adapter reported: nothing can be judged unknown.
    expect(($this->call)('Preview', $mapping('ghostshop'))['ok'])->toBeTrue();

    $this->app->singleton(OrderSources::class, fn () => tap(new OrderSources(), fn ($s) => $s->register('scommerce')));
    $before = $count();

    foreach ([$mapping('ghostshop'), $raw('ghostshop')] as $args) {
        foreach (['Preview', 'Apply', 'Plan'] as $tool) {
            $answer = ($this->call)($tool, $args + ['token' => 'x', 'confirm' => true] + ($tool === 'Apply' ? [] : ['effective_on' => '2027-01-01', 'time_zone' => 'Europe/Bratislava']))['data'];
            expect($answer['error'] ?? null)->toBe('invalid', $tool)->and(json_encode($answer['errors']))->toContain('source');
        }
    }

    expect($count())->toBe($before)->and(($this->taxCode)())->toBe('S20');

    // A known source, no source, and the removal of a mapping of a source that is gone.
    expect(($this->call)('Preview', $mapping('scommerce'))['ok'])->toBeTrue()
        ->and(($this->call)('Preview', $mapping(''))['ok'])->toBeTrue()
        ->and(($this->call)('Preview', $raw('scommerce'))['ok'])->toBeTrue()
        ->and(($this->call)('Preview', $mapping('ghostshop', ['remove' => true]))['ok'])->toBeTrue();
});
