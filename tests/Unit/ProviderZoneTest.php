<?php

require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../setup.php';
require_once __DIR__ . '/../settlement.php';

use Carbon\Carbon;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connections\ProviderZone;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Setup\SetupChecks;
use Illuminate\Support\Facades\DB;

/** The time zone a service works in, as a field of its connection. */

afterEach(function () {
    Carbon::setTestNow();
    afinaSiteZone(null);
});

/** Connection kinds: `texas` declares the shared field, `ownzone` one of its own under the same key, as aDolibarr does. */
function afinaZoneKinds(object $app): void
{
    $app->make(ConnectionSources::class)->add(new class () extends AbstractConnectionSource {
        public function schemas(): array
        {
            return [
                new ConnectionSchema('texas', 'bank', ['live', 'test'], [ProviderZone::field()]),
                new ConnectionSchema('ownzone', 'erp', ['live'], [new ConnectionField('time_zone', 'enum', options: DateTimeZone::listIdentifiers(), label: 'Time zone of the ERP')]),
            ];
        }
    });
}

it('is an optional choice of IANA names without a default in every kind of declaration', function () {
    $args = ['id' => 'zoned', 'labelKey' => 'Zoned', 'package' => 'afina/tests', 'version' => '1', 'type' => 'erp', 'domains' => [], 'publicSettings' => [ProviderZone::connectorSetting()],
        'secretSettings' => [], 'operations' => [], 'environments' => ['live'], 'connectorClass' => AfinaTests\Connections\FakeConnector::class];
    $mock = get_object_vars(MockPaymentProvider::manifestDefinition());
    $schemas = [
        new ConnectionSchema('zoned', 'bank', ['live'], [ProviderZone::field()]),
        ConnectorConnectionSource::schemaOf(new ConnectorManifest(...$args)),
        FinanceConnectionSource::schemaOf(new ProviderManifest(...['configSchema' => [ProviderZone::providerSetting()], 'accountField' => ''] + $mock)),
    ];

    foreach ($schemas as $schema) {
        $field = $schema->field('time_zone');

        expect($field->toArray())->toBe(ProviderZone::field()->toArray())
            ->and([$field->type, $field->required, $field->default])->toBe(['enum', false, null])
            ->and($field->options)->toContain('America/Chicago', 'UTC')->not->toContain('+02:00')->not->toContain('CET')
            ->and(ProviderZone::declaredBy($schema))->toBeTrue();
    }

    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';
    expect($lang)->toHaveKeys([substr(ProviderZone::LABEL, 14), substr(ProviderZone::HELP, 14)]);
});

it('reads the zone of a connection and takes nothing else for one', function (mixed $stored, ?string $zone) {
    expect(ProviderZone::of(['time_zone' => $stored]))->toBe($zone)->and(ProviderZone::of([]))->toBeNull();
})->with([['America/Chicago', 'America/Chicago'], [' America/Chicago ', 'America/Chicago'], ['', null], ['-06:00', null], ['Texas', null], [null, null], [['America/Chicago'], null]]);

it('says that the zone is not set, only for the shared field, until it is chosen', function () {
    $app = afinaSetupBoot();
    afinaZoneKinds($app);
    $scopes = static fn (): array => array_map(static fn ($s) => $s->connectionId, $app->make(SetupChecks::class)->get('time_zone')->scopes());
    afinaConnections()->create('ownzone', '', 'live', 'erp');
    expect($scopes())->toBe([]);

    $bank = afinaConnections()->create('texas', '', 'live', 'bank')->connection;
    expect($scopes())->toBe([$bank->id()])
        ->and(afinaSetupCodes('time_zone'))->toBe(['attention:time_zone_missing'])
        ->and(afinaSetupRow('time_zone')->result->findings[0]->continues)->toBeTrue();

    expect(fn () => afinaConnections()->update($bank->id(), $bank->configRevision(), ['time_zone' => '-06:00']))->toThrow(ConnectionException::class);
    $bank = afinaConnections()->update($bank->id(), $bank->configRevision(), ['time_zone' => 'America/Chicago'])->connection;
    expect(afinaSetupCodes('time_zone'))->toBe(['passed'])
        ->and(afinaSetupRow('time_zone')->result->params)->toBe(['zone' => 'America/Chicago']);

    afinaConnections()->update($bank->id(), $bank->configRevision(), ['time_zone' => '']);
    expect(afinaSetupCodes('time_zone'))->toBe(['attention:time_zone_missing']);
});

it('shows the field in the form with its help and an empty first choice', function () {
    afinaZoneKinds(afinaSetupBoot());
    $html = (string) afinaManagerGet(['tab' => 'connections', 'add' => 'texas'])->getContent();

    expect($html)->toContain('Time zone of the service')->toContain('The service sends days without it.')
        ->toMatch('~<select name="[^"]*time_zone[^"]*"[^>]*>\s*<option value=""></option>~');
});

it('has a text for everything the check says', function () {
    $lang = require dirname(__DIR__, 2) . '/lang/en/setup.php';

    expect($lang)->toHaveKeys(['check_time_zone', 'affects_time_zone', 'ok_time_zone', 'time_zone_missing', 'time_zone_missing_action']);
});

it('names the day of a settlement in the zone of the connection when the reading named none', function (string $site, string $from, ?string $named, ?string $connected, string $day) {
    $app = afinaSetupBoot();
    Carbon::setTestNow('2027-03-10 08:00:00');
    afinaSiteZone($site);
    afinaZoneKinds($app);
    [$source, $importer, , $reviews] = afinaSettlements();
    $id = afinaConnections()->create('texas', '', 'live', 'bank', $connected === null ? [] : ['time_zone' => $connected])->connection->id();
    $start = $named === null ? $from : (new DateTimeImmutable($from))->setTimezone(new DateTimeZone($named));
    $source->cutAt = 1;
    $importer->import(afinaSettleScope(connection: $id), $start, '2027-02-01T06:00:00.000Z');
    $kept = DB::table('afina_settlement_periods')->get(['period_from', 'period_to', 'day_zone', 'day_zone_from'])->all();
    $item = $reviews->open(1)[0];

    expect($item->title)->toContain($day)
        ->and($reviews->find($item->id)->title)->toBe($item->title)
        // What the period keeps is what it was read with.
        ->and($kept[0]->period_from)->toBe($from)
        ->and($kept[0]->day_zone_from)->toBe($named === null ? 'assumed' : 'recorded')
        ->and($kept[0]->day_zone)->toBe($named ?? (str_ends_with($from, 'T00:00:00.000Z') ? 'UTC' : $site));
})->with([
    'the connection' => ['Europe/Bratislava', '2026-12-31T22:30:00.000Z', null, 'Pacific/Auckland', '2027-01-01'],
    'west of the website' => ['Pacific/Auckland', '2027-01-01T05:30:00.000Z', null, 'America/Chicago', '2026-12-31'],
    'midnight UTC' => ['Europe/Bratislava', '2027-01-01T00:00:00.000Z', null, 'America/Chicago', '2026-12-31'],
    'three zones: business in California, bank in Texas' => ['Europe/Bratislava', '2027-01-01T06:30:00.000Z', 'America/Los_Angeles', 'America/Chicago', '2026-12-31'],
    'the reading goes first' => ['Europe/Bratislava', '2027-01-01T05:30:00.000Z', 'America/New_York', 'America/Chicago', '2027-01-01'],
    'not set, as before' => ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', null, null, '2027-01-01'],
]);
