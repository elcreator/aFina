<?php

require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../setup.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\SettingAdmin;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ProviderZone;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Mcp\Tools\SettingApplyTool;
use Elcreator\aFina\Mcp\Tools\SettingPlanTool;
use Elcreator\aFina\Mcp\Tools\SettingPreviewTool;
use Elcreator\aFina\Mcp\Tools\SettingRevertTool;
use Elcreator\aFina\Periods\BusinessZoneSetting;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Settings\EffectiveDate;
use Elcreator\aFina\Settings\SettingChange;
use Elcreator\aFina\Settings\SettingChanges;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingHistory;
use Elcreator\aFina\Settings\SettingProposal;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupRow;
use Elcreator\aFina\Support\BusinessZone;
use Elcreator\aFina\Support\SiteDay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The time zone the business keeps its books in: a shop in the EU, a business in California and its bank in Texas. */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    afinaSetupIssuers();
    (new aFinaServiceProvider($this->app))->register();
    $this->app->make(ConnectorRegistry::class)->register(FakeConnector::manifest());
    afinaSetupBeat();
    Carbon::setTestNow('2027-01-01 07:30:00');
    AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    afinaMcpAs(AFINA_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    \EvolutionCMS\eMCP\Support\CallPermissions::$destructive = true;
    $this->args = fn (?string $zone): array => ['settings' => [['kind' => 'business_zone', 'id' => 'time_zone'] + ($zone === null ? ['remove' => true] : ['value' => $zone])]];
    /** The row of the check for the site, or for a connection. */
    $this->row = function (string $connection = ''): ?SetupRow {
        afinaSetupHealth()->run('console');

        return array_values(array_filter(afinaSetupHealth()->rows(), static fn (SetupRow $r) => $r->check === 'business_zone' && $r->scope->connectionId === $connection))[0] ?? null;
    };
});

afterEach(function () {
    Carbon::setTestNow();
    unset(AfinaTestCore::$config['site_timezone']);
});

it('tells three days of one moment apart', function () {
    afinaBusinessZone('America/Los_Angeles');
    $at = new DateTimeImmutable('2027-01-01T07:30:00Z');
    $books = BusinessZone::current();

    expect([$books->zone, $books->isSet, $books->dayOf($at)])->toBe(['America/Los_Angeles', true, '2026-12-31'])
        ->and(SiteDay::of($at))->toBe('2027-01-01')
        ->and(SiteDay::of($at, ProviderZone::of(['time_zone' => 'America/Chicago'])))->toBe('2027-01-01')
        // An hour earlier it is still December at the bank too.
        ->and(SiteDay::of($at->modify('-2 hours'), 'America/Chicago'))->toBe('2026-12-31')
        // Both moments of the hour the clocks repeat, and one near midnight in summer.
        ->and($books->dayOf(new DateTimeImmutable('2027-11-07T08:30:00Z')))->toBe('2027-11-07')
        ->and($books->dayOf(new DateTimeImmutable('2027-11-07T09:30:00Z')))->toBe('2027-11-07')
        ->and($books->dayOf(new DateTimeImmutable('2027-07-01T06:30:00Z')))->toBe('2027-06-30');
});

it('uses the zone of the website while it is not set, and says so', function (?string $stored) {
    afinaBusinessZone($stored);
    $books = BusinessZone::current();

    expect([$books->zone, $books->isSet, $books->dayOf(new DateTimeImmutable('2026-12-31T23:30:00Z'))])->toBe(['Europe/Bratislava', false, '2027-01-01']);
})->with([null, 'Mars/Olympus', '-08:00']);

it('goes on without the settings table', function () {
    Schema::drop('afina_settings');

    expect(BusinessZone::current()->isSet)->toBeFalse()->and(BusinessZone::current()->zone)->toBe('Europe/Bratislava');
});

it('keeps the zone and the day it gave when the setting changes', function () {
    afinaBusinessZone('America/Los_Angeles');
    $at = new DateTimeImmutable('2027-01-01T07:30:00Z');
    $kept = BusinessZone::current();
    afinaBusinessZone('Pacific/Auckland');

    expect([$kept->zone, $kept->dayOf($at)])->toBe(['America/Los_Angeles', '2026-12-31'])
        ->and(BusinessZone::current()->dayOf($at))->toBe('2027-01-01');
});

it('saves the zone in the Settings tab after a preview, checked', function () {
    $page = fn () => (string) afinaManagerGet(['tab' => 'settings'])->getContent();
    $preview = fn (string $value) => (string) afinaManagerPost('settingPreview', ['form' => 'business_zone', 'value' => $value])->getContent();
    $confirm = function (string $value) use ($preview) {
        preg_match('/name="token" value="([^"]+)"/', $preview($value), $m);

        return afinaManagerPost('settingConfirm', ['form' => 'business_zone', 'value' => $value, 'token' => $m[1] ?? '', 'reason' => 'mine']);
    };

    expect($page())->toContain('Time zone of the business')->toContain('Not set. The time zone of the website counts: Europe/Bratislava.')
        ->toMatch('~<select name="value"[^>]*>\s*<option value=""></option>\s*</select>~');

    foreach (['-08:00', 'California', 'america/los_angeles'] as $wrong) {
        expect($preview($wrong))->toContain('This is not the name of a time zone')->not->toContain('name="token"');
    }

    // A refused zone is not shown as the e-mail address of the form above it.
    expect($preview('California'))->not->toMatch('~type="email"[^>]*value="California"~');
    expect($confirm('America/Los_Angeles')->headers->get('Location'))->toContain('notice=setting_applied')
        ->and(BusinessZone::current()->zone)->toBe('America/Los_Angeles')
        ->and($page())->toContain('<option value="America/Los_Angeles" selected>')->not->toContain('Not set. The time zone of the website')
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->value('reason'))->toBe('mine');

    $confirm('');
    expect(BusinessZone::current()->isSet)->toBeFalse();
});

it('lets an agent preview the zone and nothing more', function () {
    $args = ($this->args)('America/Los_Angeles');
    $later = $args + ['effective_on' => '2027-01-05', 'time_zone' => 'UTC'];
    $preview = afinaMcpCall(SettingPreviewTool::class, $args);
    $applied = afinaMcpCall(SettingApplyTool::class, $args + ['token' => $preview['data']['token'], 'confirm' => true]);
    $planned = afinaMcpCall(SettingPlanTool::class, $later + ['token' => afinaMcpCall(SettingPreviewTool::class, $later)['data']['token'], 'confirm' => true]);

    expect($preview['ok'])->toBeTrue()
        ->and([$applied['data']['status'], $planned['data']['status']])->toBe([403, 403])
        ->and($applied['data']['setting_error'])->toBe(SettingException::PEOPLE_ONLY)
        ->and(BusinessZone::current()->isSet)->toBeFalse()
        ->and(DB::table('afina_setting_changes')->where('origin', 'decision')->count())->toBe(0);

    $settings = new SettingAdmin($this->app, new Access(AFINA_MCP_MANAGER));
    $change = $settings->apply($args + ['token' => $settings->preview($args)['token'], 'reason' => 'Accountant'])['change']['id'];
    $reverted = afinaMcpCall(SettingRevertTool::class, ['change' => $change, 'token' => $settings->preview(['revert' => $change])['token'], 'confirm' => true]);

    expect($reverted['data']['status'])->toBe(403)->and(BusinessZone::current()->zone)->toBe('America/Los_Angeles');
});

it('refuses an agent in the code too, also when a plan of one comes due', function () {
    $changes = $this->app->make(SettingChanges::class);
    $proposals = [new SettingProposal(BusinessZoneSetting::key(), 'America/Los_Angeles')];
    expect(fn () => $changes->apply($proposals, $changes->preview($proposals)->token, 'mcp:5', 'why'))->toThrow(SettingException::class, 'Only a person');

    $day = EffectiveDate::on('2027-01-02', 'UTC');
    $planned = $changes->apply($proposals, $changes->preview($proposals, $day)->token, 'mcp:5', 'why', $day);
    Carbon::setTestNow('2027-01-02 00:01:00');
    $changes->activateDue();

    expect(BusinessZone::current()->isSet)->toBeFalse()
        ->and($this->app->make(SettingHistory::class)->change($planned->id)->status)->toBe(SettingChange::NEEDS_REVIEW);
});

it('shows in the setup checks whether it is set, at once after a change', function () {
    $row = ($this->row)();
    expect($row->result->findings[0]->code)->toBe('business_zone_missing')
        ->and($row->result->findings[0]->params)->toBe(['zone' => 'Europe/Bratislava'])
        ->and($row->result->findings[0]->continues)->toBeTrue()
        ->and(afinaSetupStored('business_zone')->stale)->toBeNull();

    afinaBusinessZone('America/Los_Angeles');
    expect(afinaSetupStored('business_zone')->stale)->toBe(SetupRow::CHANGED);

    $row = ($this->row)();
    expect([$row->result->status->value, $row->result->params])->toBe(['passed', ['zone' => 'America/Los_Angeles']]);
});

it('compares only the zone a package says it takes days for the books in', function (?string $business, ?string $books, ?string $answer) {
    afinaBusinessZone($business);
    $id = afinaFakeConnection()->id();
    afinaSetupDescribe(static fn () => new PackageSetup(booksZone: $books));
    $row = ($this->row)($id);

    expect($row === null ? null : ($row->result->findings[0]->code ?? $row->result->status->value))->toBe($answer);
})->with([
    'says none, as a bank in Texas does' => ['America/Los_Angeles', null, null],
    'another zone' => ['America/Los_Angeles', 'Europe/Prague', 'books_zone_differs'],
    'an hour apart' => ['Europe/Bratislava', 'Europe/London', 'books_zone_differs'],
    'the same zone' => ['America/Los_Angeles', 'America/Los_Angeles', 'passed'],
    'another name with the same days' => ['Europe/Bratislava', 'Europe/Prague', 'passed'],
    'the same offset in winter only' => ['America/Phoenix', 'America/Denver', 'books_zone_differs'],
    'nothing to compare with' => [null, 'Europe/Prague', 'inapplicable'],
    'no zone' => ['America/Los_Angeles', 'Prague', 'books_zone_invalid'],
]);

it('takes the zone of the bank for one of the books only when the package says so', function () {
    $this->app->make(ConnectionSources::class)->add(new class () extends AbstractConnectionSource {
        public function schemas(): array
        {
            return [new ConnectionSchema('texas', 'bank', ['live'], [ProviderZone::field()])];
        }
    });
    afinaBusinessZone('America/Los_Angeles');
    $id = afinaConnections()->create('texas', '', 'live', 'bank', ['time_zone' => 'America/Chicago'])->connection->id();
    expect(($this->row)($id))->toBeNull();

    $this->app->make(SetupChecks::class)->describe('texas', static fn (Connection $c) => new PackageSetup(booksZone: ProviderZone::of($c->config())));
    $finding = ($this->row)($id)->result->findings[0];

    expect([$finding->code, $finding->params])->toBe(['books_zone_differs', ['zone' => 'America/Chicago', 'business' => 'America/Los_Angeles']])
        ->and(SiteDay::zone())->toBe('Europe/Bratislava');
});

it('leaves out a connection that is off or whose package fails to describe it', function () {
    afinaBusinessZone('America/Los_Angeles');
    $id = afinaFakeConnection()->id();
    $fail = false;
    afinaSetupDescribe(static function () use (&$fail) {
        return $fail ? throw new RuntimeException('no') : new PackageSetup(booksZone: 'Europe/Prague');
    });
    expect(($this->row)($id))->not->toBeNull();

    $fail = true;
    expect(($this->row)($id))->toBeNull();

    $fail = false;
    DB::table('afina_connections')->where('id', $id)->update(['status' => 'disabled']);
    expect(($this->row)($id))->toBeNull();
});

it('is read only by the code of aFina that the owner approved', function () {
    $users = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match('/\bBusinessZone(Setting)?\b/', (string) file_get_contents($file->getPathname())) === 1) {
            $users[] = $file->getBasename();
        }
    }

    sort($users, SORT_STRING);
    // The class and the setting, their form, the readiness check and its fingerprint, the day of money received by hand and overdue reviews.
    // Another user changes days: ask the owner.
    expect($users)->toBe(['BusinessZone.php', 'BusinessZoneCheck.php', 'BusinessZoneSetting.php', 'ManualMoney.php', 'ManualReceipts.php', 'ModuleController.php', 'ObligationScope.php', 'SettingAdmin.php', 'SetupState.php', 'aFinaServiceProvider.php']);
});
