<?php

require_once __DIR__ . '/../setup.php';

use AfinaTests\Connections\FakeConnector;
use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityNeed;
use Elcreator\aFina\Capabilities\LiveCapabilities;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\AbstractConnectionSource;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Guidance\SettingHelp;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Setup\MappingNeed;
use Elcreator\aFina\Setup\OpenQuestion;
use Elcreator\aFina\Setup\PackageSetup;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SyncNeed;
use Illuminate\Support\Facades\DB;

/** What each of aFina's own setup checks finds, and that nothing unknown passes. */

beforeEach(function () {
    $this->app = afinaSetupBoot();
    $this->map = fn (string $connection, string $domain, string $key) => $this->app->make(MappingRepository::class)
        ->put(new MappingChange($domain, $key, 'V20', $connection, 'live'));
});

afterEach(fn () => Carbon::setTestNow());

it('finds a working connection without its tax mappings, and passes once they are there', function () {
    afinaSetupDescribe(new PackageSetup(mappings: [new MappingNeed('tax_code', ['SK:23', 'SK:5'], 'Tax codes')], syncs: [], questions: []));
    $id = afinaFakeConnection()->id();
    $finding = afinaSetupRow('mappings')->result->findings[0];

    expect(afinaSetupCodes('connection'))->toBe(['passed'])
        ->and(afinaSetupCodes('mappings'))->toBe(['blocked:mapping_missing'])
        // MySQL keeps the keys of a JSON column in its own order; the names count, not their order.
        ->and($finding->params)->toEqual(['domain' => 'Tax codes', 'keys' => 'SK:23, SK:5'])
        ->and($finding->who)->toBe(SetupRole::ACCOUNTANT)
        ->and($finding->continues)->toBeFalse()
        ->and($finding->target->value)->toBe('mapping:fakeerp.tax_code');

    ($this->map)($id, 'tax_code', 'SK:23');
    expect(afinaSetupRow('mappings')->result->findings[0]->params['keys'])->toBe('SK:5');

    ($this->map)($id, 'tax_code', 'SK:5');
    expect(afinaSetupCodes('mappings'))->toBe(['passed']);
});

it('finds the one mapping of the needed source behind a thousand others', function () {
    afinaSetupDescribe(new PackageSetup(mappings: [new MappingNeed('account', source: 'shop')], syncs: [], questions: []));
    $id = afinaFakeConnection()->id();
    ($this->map)($id, 'account', 'a-0000');
    $row = (array) DB::table('afina_mappings')->first();
    $rows = array_map(static fn (int $i) => ['id' => (string) \Illuminate\Support\Str::uuid(), 'source_key' => sprintf('a-%04d', $i)] + $row, range(1, 1000));
    array_map(static fn (array $part) => DB::table('afina_mappings')->insert($part), array_chunk($rows, 50));
    expect(afinaSetupCodes('mappings'))->toBe(['blocked:mapping_none']);

    DB::table('afina_mappings')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'source_key' => 'z', 'source' => 'shop'] + $row);
    expect(afinaSetupCodes('mappings'))->toBe(['passed']);
});

it('asks for one mapping of a domain whose keys are not known beforehand', function () {
    afinaSetupDescribe(new PackageSetup(mappings: [new MappingNeed('account', blocks: false, who: SetupRole::MANAGER)]));
    $id = afinaFakeConnection()->id();
    expect(afinaSetupCodes('mappings'))->toBe(['attention:mapping_none']);

    ($this->map)($id, 'account', 'anything');
    expect(afinaSetupCodes('mappings'))->toBe(['passed']);
});

it('calls the mappings unknown while the package does not say what it needs, and shows the keys deliveries stopped on', function () {
    $id = afinaFakeConnection()->id();
    expect(afinaSetupCodes('mappings'))->toBe(['unknown:mappings_undeclared']);

    $registry = $this->app->make(SubscriptionRegistry::class);
    $registry->subscribe('erp:a', ['OrderCreated'], $id, 'live');
    afinaMcpDelivery(afinaMcpEvent('7'), 'erp:a', ['status' => DeliveryStatus::DEAD, 'last_error' => 'No tax code [tax_code:SK:23]']);
    expect(afinaSetupCodes('mappings'))->toBe(['blocked:mapping_waiting', 'unknown:mappings_undeclared']);

    ($this->map)($id, 'tax_code', 'SK:23');
    expect(afinaSetupCodes('mappings'))->toBe(['unknown:mappings_undeclared']);
});

it('blocks while two services can issue and no rule chooses, and follows the rules after that', function () {
    $fakes = afinaSetupIssuers(['efaktura', 'fakturoid']);
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['blocked:issuer_rules_unset']);

    AfinaIssuerRules::$rules = ['live' => [['match' => ['country' => 'SK'], 'provider' => 'efaktura']]];
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['attention:issuer_gaps']);

    AfinaIssuerRules::$rules = ['live' => [['match' => ['country' => 'SK'], 'provider' => 'efaktura'], ['match' => [], 'provider' => 'fakturoid']]];
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['passed']);

    $fakes['fakturoid']->issues = false;
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['attention:issuer_rule_off']);

    AfinaIssuerRules::$rules = ['live' => [['match' => ['country' => 'Slovakia'], 'provider' => 'efaktura']]];
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['blocked:issuer_rules_invalid']);
});

it('never passes the issuers when a service cannot say whether it issues, or the rules are too many to compare', function () {
    $this->app->make(IssuerRegistry::class)->register(new class ('silent') extends AfinaFakeIssuer {
        public function issuesIn(string $environment): bool
        {
            throw new RuntimeException('no table');
        }
    });
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['unknown:issuer_silent']);

    afinaSetupIssuers(['efaktura'], afinaManyIssuerRules('efaktura'));
    expect(afinaSetupCodes('issuers', 'live'))->toBe(['unknown:issuer_gaps_unknown']);
});

it('leaves out what an absent or unconnected optional package would do', function () {
    foreach (['issuers', 'routes', 'workers', 'addresses'] as $check) {
        expect(afinaSetupCodes($check))->toBe(['inapplicable'], $check);
    }

    afinaSetupIssuers(['efaktura'])['efaktura']->issues = false;
    expect(afinaSetupRow('issuers')->result->note)->toBe('aFina::setup.none_issuers_connected');
});

it('finds two accounts of one service that may both take an order', function () {
    afinaSetupIssuers([FakeConnector::ID]);
    $answer = null;
    afinaSetupDescribe(function () use (&$answer) {
        return new PackageSetup(oneRoute: $answer);
    });
    afinaFakeConnection('one');
    expect(afinaSetupCodes('routes', 'live'))->toBe(['passed']);

    $second = afinaFakeConnection('two');
    expect(afinaSetupCodes('routes', 'live'))->toBe(['unknown:routes_silent']);

    $answer = true;
    expect(afinaSetupCodes('routes', 'live'))->toBe(['passed']);

    $answer = false;
    expect(afinaSetupCodes('routes', 'live'))->toBe(['attention:routes_double']);

    afinaConnections()->disable($second->id());
    expect(afinaSetupCodes('routes', 'live'))->toBe(['passed']);
});

it('reports rules that are never used', function () {
    afinaSetupIssuers([FakeConnector::ID], [['match' => ['country' => ['SK', 'CZ']], 'provider' => FakeConnector::ID], ['match' => ['country' => 'SK'], 'provider' => FakeConnector::ID]]);
    afinaFakeConnection();

    expect(afinaSetupCodes('routes', 'live'))->toBe(['attention:routes_unused'])
        ->and(afinaSetupRow('routes', 'live')->result->findings[0]->params)->toBe(['rules' => '2']);

    // One wrong rule and none is read, which is not the same as none overlapping.
    AfinaIssuerRules::$rules['live'][] = ['match' => ['country' => 'Slovakia'], 'provider' => FakeConnector::ID];
    expect(afinaSetupCodes('routes', 'live'))->toBe(['unknown:routes_rules_invalid']);
});

it('tells an expired permission, a missing one and an unconfirmed one apart', function () {
    $granted = true;
    $at = '2026-12-05 10:00:00';
    afinaSetupCapabilities([afinaSetupLine([CapabilityNeed::permission('creditnotes.create', 'Connect again and allow credit notes.')])],
        function () use (&$granted, &$at) {
            return new LiveCapabilities(permissions: ['creditnotes.create' => $granted], permissionsCheckedAt: $at === null ? null : Carbon::parse($at));
        });
    $id = afinaFakeConnection()->id();
    expect(afinaSetupCodes('permissions'))->toBe(['passed'])->and(afinaSetupRow('permissions')->result->evidenceAt->format('Y-m-d'))->toBe('2026-12-05');

    $at = '2026-10-01 10:00:00';
    expect(afinaSetupCodes('permissions'))->toBe(['unknown:permissions_old']);

    $at = null;
    expect(afinaSetupCodes('permissions'))->toBe(['unknown:permissions_undated']);

    $granted = null;
    expect(afinaSetupCodes('permissions'))->toBe(['unknown:permission_unknown']);

    $granted = false;
    $at = '2026-12-05 10:00:00';
    expect(afinaSetupCodes('permissions'))->toBe(['blocked:permission_missing'])
        ->and(afinaSetupRow('permissions')->result->findings[0]->action)->toBe('Connect again and allow credit notes.')
        ->and(afinaSetupCodes('refunds'))->toBe(['attention:refunds_refused']);

    $this->app->make(ConnectionRepository::class)->transitionStatus($id, 'needs_reauth', 'invalid_grant');
    expect(afinaSetupCodes('permissions'))->toBe(['blocked:permissions_expired'])
        ->and(afinaSetupCodes('connection'))->toBe(['blocked:connection_reauth']);
});

it('finds a refund export that is switched off, also behind a line for one country, and links to the setting', function () {
    $on = false;
    afinaSetupCapabilities([afinaSetupLine([CapabilityNeed::setting('mode', 'Choose the mode that sends refunds.')], override: ['jurisdiction' => 'SK'])],
        function () use (&$on) {
            return new LiveCapabilities(settings: ['mode' => $on]);
        });
    $connection = afinaFakeConnection();
    $finding = afinaSetupRow('refunds')->result->findings[0];

    expect(afinaSetupCodes('refunds'))->toBe(['attention:refunds_off'])->and($finding->action)->toBe('Choose the mode that sends refunds.')
        ->and($finding->target->toArray())->toMatchArray(['value' => 'connection:fakeerp.mode', 'connection_id' => $connection->id()]);

    // On, but aFina does not know the seller's country, so it does not say that all is well.
    $on = true;
    expect(afinaSetupCodes('refunds'))->toBe(['unknown:refunds_country']);

    $on = null;
    expect(afinaSetupRow('refunds')->status())->toBe(SetupStatus::UNKNOWN);
});

it('passes refunds only on a claim of the package that holds for the connection', function (CapabilityLevel $level, string $answer) {
    afinaSetupCapabilities([afinaSetupLine([], $level)]);
    afinaFakeConnection();

    expect(afinaSetupCodes('refunds'))->toBe([$answer]);
})->with([
    [CapabilityLevel::AUTOMATED, 'passed'],
    [CapabilityLevel::ASSISTED, 'passed'],
    [CapabilityLevel::EXTERNAL_ONLY, 'attention:refunds_manual'],
    [CapabilityLevel::UNSUPPORTED, 'attention:refunds_manual'],
    [CapabilityLevel::UNVERIFIED, 'unknown:refunds_unverified'],
]);

it('does not take a package for harmless when its lines are for another kind of company', function () {
    afinaSetupCapabilities([afinaSetupLine([CapabilityNeed::permission('creditnotes.create', 'Allow credit notes.')], override: ['entity' => 'vat_payer'])]);
    afinaFakeConnection();

    expect(afinaSetupCodes('permissions'))->toBe(['unknown:capabilities_unmatched'])
        ->and(afinaSetupCodes('refunds'))->toBe(['unknown:capabilities_unmatched']);
});

it('lists other accounting work a setting keeps off', function () {
    $on = false;
    afinaSetupCapabilities([afinaSetupLine([CapabilityNeed::setting('send_invoices', 'Switch on the invoices.')], override: ['area' => CapabilityArea::INVOICE, 'transaction' => TransactionType::SALE])],
        function () use (&$on) {
            return new LiveCapabilities(settings: ['send_invoices' => $on]);
        });
    $id = afinaFakeConnection()->id();
    expect(afinaSetupCodes('features'))->toBe(['attention:feature_off'])
        ->and(afinaSetupRow('features')->result->findings[0]->target->toArray())->toMatchArray(['value' => 'connections', 'query' => ['edit' => $id]])
        ->and(afinaSetupCodes('refunds'))->toBe(['unknown:refunds_undeclared']);

    $on = null;
    expect(afinaSetupCodes('features'))->toBe(['unknown:feature_unknown']);

    $on = true;
    expect(afinaSetupCodes('features'))->toBe(['passed']);
});

it('passes nothing but the connection of a package that says nothing', function () {
    $id = afinaFakeConnection()->id();
    afinaSetupHealth()->run('console');
    $answers = [];

    foreach (afinaSetupHealth()->rows() as $row) {
        if ($row->scope->connectionId === $id) {
            $answers[$row->check] = $row->status()->value;
        }
    }

    ksort($answers);
    expect($answers)->toBe(['connection' => 'passed', 'decisions' => 'unknown', 'features' => 'unknown', 'mappings' => 'unknown', 'permissions' => 'unknown', 'refunds' => 'unknown', 'synchronization' => 'unknown']);
});

it('relies on a check by the service only while it is recent and of the present settings', function () {
    $id = afinaFakeConnection()->id();
    expect(afinaSetupCodes('connection'))->toBe(['passed']);

    Carbon::setTestNow('2027-01-20 10:00:00');
    expect(afinaSetupCodes('connection'))->toBe(['unknown:connection_check_old'])
        ->and(afinaSetupRow('connection')->result->evidenceAt->format('Y-m-d'))->toBe('2026-12-06');

    afinaConnections()->test($id);
    expect(afinaSetupCodes('connection'))->toBe(['passed']);

    $repository = $this->app->make(ConnectionRepository::class);
    $repository->replaceCredentials($id, $repository->get($id)->credentialsRevision(), ['api_key' => 'another']);
    expect(afinaSetupCodes('connection'))->toBe(['unknown:connection_changed']);

    FakeConnector::$health = ['ok' => false, 'message' => 'No.'];
    afinaConnections()->test($id);
    expect(afinaSetupCodes('connection'))->toBe(['blocked:connection_error']);

    afinaConnections()->disable($id);
    expect(afinaSetupCodes('connection'))->toBe(['inapplicable']);
});

it('does not rely on a check that does not say which settings it used', function () {
    $id = afinaFakeConnection()->id();
    // As aFina stored it before the setup checks.
    $this->app->make(ConnectionRepository::class)->recordCheck($id, ['status' => 'active', 'checked' => true, 'checked_at' => '2026-12-06T10:00:00.000Z'], 'active');
    expect(afinaSetupCodes('connection'))->toBe(['unknown:connection_unrevised']);

    afinaConnections()->test($id);
    expect(afinaSetupCodes('connection'))->toBe(['passed']);
});

it('does not pass a connection no service has confirmed', function () {
    afinaMcpConnection(); // active as a configuration file writes it, never checked

    expect(afinaSetupCodes('connection'))->toBe(['unknown:connection_unchecked']);
});

it('tells when the background runs stopped', function () {
    afinaFakeConnection();
    expect(afinaSetupCodes('workers'))->toBe(['passed']);

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    expect(afinaSetupCodes('workers'))->toBe(['blocked:worker_deliver', 'blocked:worker_jobs']);
});

it('finds a connection that fell behind and a run of its package that stopped', function () {
    $last = null;
    afinaSetupDescribe(function () use (&$last) {
        return new PackageSetup(syncs: [new SyncNeed('Invoices', $last, 60)]);
    });
    $this->app->make(SubscriptionRegistry::class)->subscribe('erp:a', ['OrderCreated'], afinaFakeConnection()->id(), 'live');
    expect(afinaSetupCodes('synchronization'))->toBe(['unknown:sync_never']);

    $last = Carbon::parse('2026-12-06 09:30:00');
    expect(afinaSetupCodes('synchronization'))->toBe(['passed']);

    $last = Carbon::parse('2026-12-06 08:00:00');
    expect(afinaSetupCodes('synchronization'))->toBe(['attention:sync_old']);

    $last = Carbon::now();
    afinaMcpDelivery(afinaMcpEvent('7'), 'erp:a', ['created_at' => '2026-12-06 08:00:00', 'next_at' => null]);
    expect(afinaSetupCodes('synchronization'))->toBe(['attention:sync_late']);

    DB::table('afina_consumer_pauses')->insert(['consumer_id' => 'erp:a', 'paused_at' => Carbon::now(), 'reason' => 'down', 'waits' => 3]);
    expect(afinaSetupCodes('synchronization'))->toBe(['blocked:sync_paused', 'attention:sync_late']);
});

it('lists the decisions a package waits for, with the person, the effect and a known deadline', function () {
    afinaSetupDescribe(new PackageSetup(questions: [new OpenQuestion('question:fakeerp.gift_card_tax', 'When is tax recorded for gift cards?', SetupRole::TAX_ADVISER, true,
        'The export of gift card sales.', deadline: new DateTimeImmutable('2027-01-31'), deadlineSource: 'Notice of Fake ERP')]));
    afinaFakeConnection();

    expect(afinaSetupRow('decisions')->result->findings[0]->toArray())->toMatchArray(['status' => 'blocked', 'code' => 'decision_open', 'who' => 'tax_adviser', 'continues' => false,
        'affects' => 'The export of gift card sales.', 'deadline' => '2027-01-31', 'deadline_source' => 'Notice of Fake ERP']);
});

it('lists a setting that explains a choice and has no value', function () {
    $this->app->make(ConnectionSources::class)->add(new class () extends AbstractConnectionSource {
        public function schemas(): array
        {
            $guide = new SettingHelp('When?', choices: ['ordered' => 'Early.', 'paid' => 'Late.'], advice: 'Ask.');

            return [new ConnectionSchema('guided', 'erp', ['live'], [
                new ConnectionField('invoice_on', 'enum', options: ['ordered', 'paid'], label: 'Invoice date', guide: $guide),
                new ConnectionField('with_default', 'enum', options: ['ordered', 'paid'], default: 'paid', guide: $guide),
                new ConnectionField('plain'),
            ])];
        }
    });
    $connection = afinaConnections()->create('guided', '', 'live', 'a')->connection;
    expect(afinaSetupCodes('decisions'))->toBe(['attention:setting_open', 'unknown:decisions_undeclared'])
        ->and(afinaSetupRow('decisions')->result->findings[0]->params)->toBe(['setting' => 'Invoice date']);

    afinaConnections()->update($connection->id(), $connection->configRevision(), ['invoice_on' => 'paid']);
    expect(afinaSetupCodes('decisions'))->toBe(['unknown:decisions_undeclared']);
});

it('asks for the address rule only where a shop gives its orders', function () {
    $this->app->instance(OrderProviderInterface::class, new class () implements OrderProviderInterface {
        public function get(string $localId): OrderSnapshot
        {
            return afinaIssuerOrder($localId);
        }
    });
    DB::table('afina_order_address_rule')->updateOrInsert(['id' => 1], ['enforced_at' => null]);
    expect(afinaSetupCodes('addresses'))->toBe(['attention:address_off']);

    (new AddressRule())->switchOn('console');
    expect(afinaSetupCodes('addresses'))->toBe(['passed']);

    DB::table('afina_order_address_rule')->delete();
    expect(afinaSetupCodes('addresses'))->toBe(['unknown:address_unknown']);
});
