<?php

require_once __DIR__ . '/../settings.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Admin\SettingAdmin;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Connectors\DeclaresDecisionDomains;
use Elcreator\aFina\Connectors\DecisionDomains;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mcp\Tools\MappingDeleteTool;
use Elcreator\aFina\Mcp\Tools\MappingSaveTool;
use Elcreator\aFina\Mcp\Tools\SettingApplyTool;
use Elcreator\aFina\Mcp\Tools\SettingCancelTool;
use Elcreator\aFina\Mcp\Tools\SettingPlanTool;
use Elcreator\aFina\Mcp\Tools\SettingPreviewTool;
use Elcreator\aFina\Mcp\Tools\SettingRevertTool;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKinds;
use Elcreator\aFina\Settings\SettingProposal;
use Illuminate\Support\Facades\DB;

/** Mapping domains a connector declares as accounting decisions: an agent changes none of them, the manager does. */
final class AfinaDecidingConnector implements ConnectorInterface, DeclaresDecisionDomains
{
    public static function decisionDomains(): array
    {
        return ['voucher_treatment'];
    }

    public function capabilities(ConnectionInterface $connection): array
    {
        return [];
    }

    public function health(ConnectionInterface $connection): array
    {
        return [];
    }
}

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->make(ConnectorRegistry::class)->register(
        new ConnectorManifest('decidingerp', 'fake::global.label', 'elcreator/fake', '1.0.0', 'erp', ['voucher_treatment', 'product_sku'], [], [], [], ['live'], AfinaDecidingConnector::class));
    $this->connection = afinaMcpConnection('decidingerp');
    $this->mapping = fn (string $value, string $domain = 'voucher_treatment') => ['connection' => $this->connection->id(), 'domain' => $domain, 'key' => 'GC-1', 'value' => $value];
    $this->stored = fn (string $domain = 'voucher_treatment') => $this->app->make(MappingRepository::class)->getExact(new MappingQuery($domain, 'GC-1', $this->connection->id(), 'live'))?->value;
    $this->manager = new Operations($this->app, new Access(AFINA_MCP_MANAGER));
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
});

afterEach(function () {
    Carbon::setTestNow();
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = false;
});

it('refuses an agent to save or delete such a mapping, and lets the manager', function () {
    $save = ($this->mapping)('promotional') + ['reason' => 'owner'];
    $refused = afinaMcpCall(MappingSaveTool::class, $save);
    $spaced = afinaMcpCall(MappingSaveTool::class, ['domain' => ' voucher_treatment '] + $save);

    expect($refused['ok'])->toBeFalse()
        ->and($refused['data'])->toMatchArray(['error' => 'refused', 'status' => 403])
        ->and($refused['data']['message'])->toContain('only a person')
        ->and($spaced['ok'])->toBeFalse()
        ->and(DB::table('afina_mappings')->count())->toBe(0);

    $this->manager->mappingSave($save);
    $replaced = afinaMcpCall(MappingSaveTool::class, ['value' => 'multi_purpose', 'expected_revision' => 1] + $save);
    $delete = ['connection' => $this->connection->id(), 'domain' => 'voucher_treatment', 'key' => 'GC-1', 'expected_revision' => 1, 'reason' => 'owner', 'confirm' => true];
    $deleted = afinaMcpCall(MappingDeleteTool::class, $delete);

    expect([$replaced['data']['status'], $deleted['data']['status']])->toBe([403, 403])
        ->and(($this->stored)())->toBe('promotional');

    $this->manager->mappingDelete($delete);
    expect(($this->stored)())->toBeNull();
});

it('refuses an agent every spelling the database may take for the same domain', function (string $domain) {
    $this->manager->mappingSave(($this->mapping)('promotional') + ['reason' => 'owner']);
    $save = ($this->mapping)('multi_purpose', $domain) + ['expected_revision' => 1, 'reason' => 'owner'];
    $saved = afinaMcpCall(MappingSaveTool::class, $save);
    $deleted = afinaMcpCall(MappingDeleteTool::class, ['confirm' => true] + array_diff_key($save, ['value' => true]));

    // By the fields of a mapping, and by the id of its setting, which is taken as it is.
    $key = MappingSettingKind::key($domain, 'GC-1', $this->connection->id(), 'live');
    $settings = [
        ($this->mapping)('multi_purpose', $domain),
        ['kind' => $key->kind, 'id' => $key->id, 'environment' => 'live', 'connection_id' => $key->connectionId, 'value' => 'multi_purpose'],
    ];
    $statuses = [];

    foreach ($settings as $setting) {
        $args = ['settings' => [$setting]];
        $later = $args + ['effective_on' => Carbon::now()->addDays(3)->format('Y-m-d'), 'time_zone' => 'UTC'];
        $statuses[] = afinaMcpCall(SettingApplyTool::class, $args + ['token' => afinaMcpCall(SettingPreviewTool::class, $args)['data']['token'], 'confirm' => true])['data']['status'] ?? null;
        $statuses[] = afinaMcpCall(SettingPlanTool::class, $later + ['token' => afinaMcpCall(SettingPreviewTool::class, $later)['data']['token'], 'confirm' => true])['data']['status'] ?? null;
    }

    // A plan stored before the check is refused when its day comes.
    $kind = $this->app->make(SettingKinds::class)->get(MappingSettingKind::KIND);

    expect([$saved['data']['status'] ?? null, $deleted['data']['status'] ?? null, ...$statuses])->toBe(array_fill(0, 6, 403))
        ->and(fn () => $kind->write($key, 'multi_purpose', $kind->read($key), new SettingDecision('mcp:7')))->toThrow(SettingException::class, 'only a person')
        ->and(($this->stored)())->toBe('promotional')
        ->and(DB::table('afina_mappings')->count())->toBe(1);
})->with(['Voucher_Treatment', ' voucher_treatment ', 'voucher_tréatment']);

it('counts a name the database would cut or read without its invisible characters as a decision', function () {
    $domains = new DecisionDomains($this->app);
    $id = $this->connection->id();

    expect($domains->has($id, 'voucher_treatment' . str_repeat(' ', 47) . 'x'))->toBeTrue()
        ->and($domains->has($id, "voucher\u{200B}_treatment"))->toBeTrue()
        ->and($domains->has($id, "voucher_treatment\0"))->toBeTrue()
        ->and($domains->has($id, "voucher_treatment\xE9"))->toBeTrue()
        ->and($domains->has($id, 'Product_SKU'))->toBeFalse()
        // A connector that declares no decisions keeps its own names.
        ->and($domains->has(afinaFakeConnection()->id(), 'tréatment'))->toBeFalse();
});

it('does not limit a person in the manager by the spelling', function () {
    $this->manager->mappingSave(($this->mapping)('promotional', 'voucher_tréatment') + ['reason' => 'owner']);

    expect(DB::table('afina_mappings')->count())->toBe(1);
});

it('leaves an agent the other domains, and the same name at a connector that declares none', function () {
    $other = afinaMcpConnection('dolibarr');
    $sku = afinaMcpCall(MappingSaveTool::class, ($this->mapping)('8', 'product_sku') + ['reason' => 'owner']);
    $elsewhere = afinaMcpCall(MappingSaveTool::class, ['connection' => afinaFakeConnection()->id()] + ($this->mapping)('x') + ['reason' => 'owner']);
    $domains = new DecisionDomains($this->app);

    expect([$sku['ok'], $elsewhere['ok']])->toBe([true, true])
        // No connector to ask, or a default mapping any connector may read: one that declares it is enough.
        ->and($domains->has($other->id(), 'voucher_treatment'))->toBeTrue()
        ->and($domains->has('', 'voucher_treatment'))->toBeTrue()
        ->and($domains->has('', 'product_sku'))->toBeFalse();
});

it('refuses an agent the way through the settings: apply, plan, revert and withdrawing a plan', function () {
    $args = ['settings' => [($this->mapping)('promotional')]];
    $preview = afinaMcpCall(SettingPreviewTool::class, $args);
    $applied = afinaMcpCall(SettingApplyTool::class, $args + ['token' => $preview['data']['token'], 'confirm' => true]);
    $later = $args + ['effective_on' => Carbon::now()->addDays(3)->format('Y-m-d'), 'time_zone' => 'UTC'];
    $planned = afinaMcpCall(SettingPlanTool::class, $later + ['token' => afinaMcpCall(SettingPreviewTool::class, $later)['data']['token'], 'confirm' => true]);

    expect([$applied['data']['status'], $planned['data']['status']])->toBe([403, 403])
        ->and($applied['data'])->toMatchArray(['error' => 'refused', 'setting_error' => SettingException::PEOPLE_ONLY])
        ->and(($this->stored)())->toBeNull()
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(0);

    // The manager applies it, and plans another; the agent takes back neither.
    $settings = new SettingAdmin($this->app, new Access(AFINA_MCP_MANAGER));
    $change = $settings->apply($args + ['token' => $settings->preview($args)['token'], 'reason' => 'Accountant'])['change']['id'];
    $next = ['settings' => [($this->mapping)('multi_purpose')]] + $later;
    $plan = $settings->apply($next + ['token' => $settings->preview($next)['token'], 'reason' => 'Accountant'], true)['change']['id'];
    $reverted = afinaMcpCall(SettingRevertTool::class, ['change' => $change, 'token' => $settings->preview(['revert' => $change])['token'], 'confirm' => true]);
    $cancelled = afinaMcpCall(SettingCancelTool::class, ['change' => $plan, 'confirm' => true]);

    expect([$reverted['data']['status'], $cancelled['data']['status']])->toBe([403, 403])
        ->and(($this->stored)())->toBe('promotional')
        ->and(DB::table('afina_setting_changes')->where('id', $plan)->value('status'))->toBe('scheduled');
});

it('refuses the write itself, for a plan an agent made before the connector declared the domain', function () {
    $key = MappingSettingKind::key('voucher_treatment', 'GC-1', $this->connection->id(), 'live');
    $kind = $this->app->make(SettingKinds::class)->get(MappingSettingKind::KIND);

    expect(fn () => $kind->write($key, 'promotional', $kind->read($key), new SettingDecision('mcp:7')))->toThrow(SettingException::class, 'only a person')
        ->and(fn () => afinaDecide([new SettingProposal($key, 'promotional')], actor: 'mcp:7'))->toThrow(SettingException::class)
        ->and(($this->stored)())->toBeNull();

    $kind->write($key, 'promotional', $kind->read($key), new SettingDecision('manager:7'));
    expect(($this->stored)())->toBe('promotional');
});
