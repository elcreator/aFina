<?php

require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\ProfileAdmin;
use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Console\SettingsActivateCommand;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Guidance\GuidanceLibrary;
use Elcreator\aFina\Guidance\KernelGuidance;
use Elcreator\aFina\Profiles\ProfileApprover;
use Elcreator\aFina\Profiles\ProfileException;
use Elcreator\aFina\Profiles\SettingProfiles;
use Elcreator\aFina\Settings\Kinds\ConnectionSettingKind;
use Elcreator\aFina\Settings\Kinds\MappingSettingKind;
use Elcreator\aFina\Settings\SettingProposal;
use Illuminate\Support\Facades\DB;

/** Reviewed settings saved under a name: bound to the values, flagged on change, activated and cloned only on purpose. */

beforeEach(function () {
    $this->app = afinaSettingsBoot();
    $this->app->singleton(GuidanceLibrary::class, static function () {
        $library = new GuidanceLibrary();
        $library->register(KernelGuidance::PACKAGE, KernelGuidance::records(...));

        return $library;
    });
    Carbon::setTestNow('2026-12-21 10:00:00');
    $this->profiles = new SettingProfiles($this->app);
    $this->live = afinaFakeConnection('acme', 'live');
    $this->other = afinaFakeConnection('globex', 'live');
    $this->erp = fn (Connection $c) => ConnectionSettingKind::key($c);
    $this->tax = fn (Connection $c) => MappingSettingKind::key('tax', 'SK-23', $c->id(), $c->environment());
    $this->config = fn (Connection $c) => $this->app->make(ConnectionRepository::class)->get($c->id())->config();
    $this->setConfig = fn (Connection $c, array $changes) => afinaDecide([new SettingProposal(($this->erp)($c), $changes + ($this->config)($c))]);
    ($this->setConfig)($this->live, ['mode' => 'invoices']);
    afinaDecide([new SettingProposal(($this->tax)($this->live), 'S23')]);
    // Guidance in force today.
    $this->guidance = null;

    foreach ($this->app->make(GuidanceLibrary::class)->all() as $record) {
        $this->guidance ??= $this->app->make(GuidanceLibrary::class)->freshness($record) === [] ? $record->id . '@' . $record->version : null;
    }

    $this->owner = fn (string $on = '2026-12-20') => new ProfileApprover(ProfileApprover::OWNER, 'Jana Novakova', $on, evidence: 'Letter of 20 December');
    // A tax profile of the live connection: its mode and the SK-23 tax code, approved as recorded by the owner.
    $this->approved = function (array $meta = [], ?array $settings = null, string $name = 'Tax setup') {
        $ref = $this->profiles->draft($this->live->id(), $name, $settings ?? [['key' => ($this->erp)($this->live), 'places' => ['/mode']], ['key' => ($this->tax)($this->live)]],
            $meta + ['guidance' => [$this->guidance], 'exclusions' => ['Gift cards']], 'manager:1');
        $this->profiles->approve($ref, $this->profiles->version($ref)['hash'], ($this->owner)(), 'manager:1');

        return $ref;
    };
    $this->refusal = function (callable $call): ?string {
        try {
            $call();
        } catch (ProfileException $e) {
            return $e->reason;
        }

        return null;
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('approves a named version bound to the exact reviewed values, with approver, scope, period, guidance, connectors and exclusions', function () {
    $ref = ($this->approved)(['effective_from' => '2026-12-01', 'effective_until' => '2027-12-31', 'time_zone' => 'Europe/Bratislava']);
    $view = $this->profiles->version($ref, true);
    $items = array_column($view['items'], null, 'target');

    expect($view)->toMatchArray(['name' => 'Tax setup', 'version' => 1, 'state' => 'approved', 'in_effect' => true, 'needs_review' => false, 'environment' => 'live',
        'connection_id' => $this->live->id(), 'guidance' => [$this->guidance], 'exclusions' => ['Gift cards'],
        'connectors' => [['connector' => 'fakeerp', 'versions' => '1.0.0']],
        'effective' => ['from' => '2026-12-01', 'until' => '2027-12-31', 'time_zone' => 'Europe/Bratislava']])
        ->and($view['approver'])->toBe(['source' => 'owner', 'approved_on' => '2026-12-20', 'user_id' => null, 'name' => 'Jana Novakova', 'evidence' => 'Letter of 20 December'])
        ->and($items[($this->erp)($this->live)->hash]['values'])->toBe(['/mode' => 'invoices'])
        ->and($items[($this->erp)($this->live)->hash]['bound_revision'])->toBe(afinaSettingHistory()->latest(($this->erp)($this->live))->revision)
        ->and($items[($this->tax)($this->live)->hash]['values'])->toBe(['' => 'S23'])
        // The name of the approver is for the manager pages only.
        ->and($this->profiles->version($ref)['approver'])->not->toHaveKey('name');
});

it('approves only the draft the reviewer saw, and only once', function () {
    $ref = $this->profiles->draft($this->live->id(), 'Tax setup', [['key' => ($this->tax)($this->live)]], [], 'manager:1');
    $hash = $this->profiles->version($ref)['hash'];

    expect(($this->refusal)(fn () => $this->profiles->approve($ref, str_repeat('0', 64), ($this->owner)(), 'manager:1')))->toBe(ProfileException::STALE)
        // An accountant approves with their own account only.
        ->and(($this->refusal)(fn () => $this->profiles->approve($ref, $hash, new ProfileApprover(ProfileApprover::ACCOUNTANT, 'J. N.', '2026-12-21', 7), 'manager:1')))->toBe(ProfileException::INVALID)
        ->and(($this->refusal)(fn () => $this->profiles->approve($ref, $hash, ($this->owner)('2026-12-22'), 'manager:1')))->toBe(ProfileException::INVALID) ;

    $this->profiles->approve($ref, $hash, new ProfileApprover(ProfileApprover::ACCOUNTANT, 'J. N.', '2026-12-21', 7), 'manager:7');

    expect($this->profiles->version($ref)['approver'])->toBe(['source' => 'accountant', 'approved_on' => '2026-12-21', 'user_id' => 7])
        ->and(($this->refusal)(fn () => $this->profiles->approve($ref, $hash, ($this->owner)(), 'manager:1')))->toBe(ProfileException::STATE);
});

it('flags the approval when a tax mapping changes, keeps it flagged after the value is restored, and leaves unrelated approvals intact', function () {
    $tax = ($this->approved)();
    $url = ($this->approved)([], [['key' => ($this->erp)($this->live), 'places' => ['/base_url']]], 'Service address');

    // A new credential is no setting: neither approval moves.
    afinaConnections()->setCredentials($this->live->id(), ['api_key' => 'rotated-' . bin2hex(random_bytes(4))]);
    expect($this->profiles->check())->toBe(0);

    $change = afinaDecide([new SettingProposal(($this->tax)($this->live), 'S20')]);
    $this->profiles->check();
    $flags = $this->profiles->version($tax)['flags'];

    expect($flags)->toHaveCount(1)
        ->and($flags[0])->toMatchArray(['reason' => 'settings_changed', 'subject' => ($this->tax)($this->live)->hash])
        ->and($flags[0]['detail']['change_id'])->toBe($change->id)
        ->and($this->profiles->version($url)['needs_review'])->toBeFalse();

    // Taking the change back restores the value, not the approval.
    afinaDecide(afinaSettings()->revert($change->id));
    expect($this->profiles->version($tax))->toMatchArray(['state' => 'approved', 'needs_review' => true])
        ->and($this->profiles->preview($tax)['problems'][0]['code'])->toBe('needs_review')
        ->and(($this->refusal)(fn () => $this->profiles->activate($tax, $this->profiles->preview($tax)['token'], 'manager:1')))->toBe(ProfileException::NEEDS_REVIEW);

    // Only a newly approved version clears it; the flagged one is superseded and kept.
    $next = $this->profiles->draft($this->live->id(), 'Tax setup', [['key' => ($this->erp)($this->live), 'places' => ['/mode']], ['key' => ($this->tax)($this->live)]], [],
        'manager:1', explode('@', $tax)[0]);
    $this->profiles->approve($next, $this->profiles->version($next)['hash'], ($this->owner)(), 'manager:1');

    expect($next)->toEndWith('@2')
        ->and($this->profiles->version($tax)['state'])->toBe('superseded')
        ->and($this->profiles->version($next))->toMatchArray(['state' => 'approved', 'needs_review' => false]);
});

it('flags a change of an unreviewed field of the same setting not at all, and one made past aFina as soon as it is seen', function () {
    $tax = ($this->approved)();
    ($this->setConfig)($this->live, ['notes' => 'Shop in Bratislava']);
    expect($this->profiles->check())->toBe(0);

    // Written straight to the database: found on the next check.
    $config = ['mode' => 'orders'] + ($this->config)($this->live);
    DB::table('afina_connections')->where('id', $this->live->id())->update(['config' => json_encode($config)]);

    expect($this->profiles->check())->toBe(1)
        ->and($this->profiles->version($tax)['flags'][0]['reason'])->toBe('settings_changed');
});

it('flags changed guidance, a connector version outside the listed ones and a connection that moved to another account', function () {
    $guided = ($this->approved)([], null, 'Guided');
    $connector = ($this->approved)(['connectors' => [['connector' => 'fakeerp', 'versions' => '0.9.*, 0.8.1']]], null, 'Old connector');
    // The package released a next version of the guidance the approval relied on.
    [$id, $number] = explode('@', $this->guidance);
    $this->app->singleton(GuidanceLibrary::class, static function () use ($id, $number) {
        $records = KernelGuidance::records();
        $relied = array_values(array_filter($records, static fn ($r) => $r->id === $id && $r->version === (int) $number))[0];
        $next = (new ReflectionClass($relied))->newInstanceArgs(['id' => $id, 'version' => max(array_map(static fn ($r) => $r->id === $id ? $r->version : 0, $records)) + 1,
            'topic' => $relied->topic, 'jurisdiction' => $relied->jurisdiction, 'registration' => $relied->registration, 'title' => $relied->title, 'question' => $relied->question,
            'statements' => $relied->statements, 'limits' => $relied->limits, 'effectiveFrom' => $relied->effectiveFrom, 'reviewBy' => $relied->reviewBy]);
        $library = new GuidanceLibrary();
        $library->register(KernelGuidance::PACKAGE, static fn () => [...$records, $next]);

        return $library;
    });
    $this->profiles->check();

    expect(array_column($this->profiles->version($guided)['flags'], 'reason'))->toBe(['guidance_changed'])
        ->and(array_column($this->profiles->version($connector)['flags'], null, 'reason')['connector_version'])->toMatchArray(['reason' => 'connector_version', 'detail' => ['installed' => '1.0.0', 'versions' => '0.9.*, 0.8.1']]);

    $this->app->singleton(GuidanceLibrary::class, static function () {
        $library = new GuidanceLibrary();
        $library->register(KernelGuidance::PACKAGE, KernelGuidance::records(...));

        return $library;
    });
    $fine = ($this->approved)(['connectors' => [['connector' => 'fakeerp', 'versions' => '1.0.*']]], null, 'Current');
    expect($this->profiles->version($fine)['needs_review'])->toBeFalse();

    // Guidance no installed package has any more.
    $this->app->singleton(GuidanceLibrary::class, static fn () => new GuidanceLibrary());
    expect(array_column($this->profiles->version($fine)['flags'], 'reason'))->toBe(['guidance_missing']);

    DB::table('afina_connections')->where('id', $this->live->id())->update(['account_key' => 'initech']);
    expect(array_column($this->profiles->version($fine)['flags'], 'reason'))->toContain('scope_changed');
});

it('reads an approval as expired after its last day and as not yet in effect before its first', function () {
    $ref = ($this->approved)(['effective_from' => '2027-01-01', 'effective_until' => '2027-01-31', 'time_zone' => 'Europe/Bratislava']);
    expect($this->profiles->version($ref))->toMatchArray(['state' => 'approved', 'in_effect' => false])
        ->and($this->profiles->preview($ref)['problems'][0]['code'])->toBe('not_in_effect');

    Carbon::setTestNow('2027-01-31 22:59:00');
    expect($this->profiles->version($ref))->toMatchArray(['state' => 'approved', 'in_effect' => true]);

    Carbon::setTestNow('2027-01-31 23:00:00');
    expect($this->profiles->version($ref))->toMatchArray(['state' => 'expired', 'in_effect' => false]);
});

it('withdraws an approval and keeps it to explain earlier transactions', function () {
    $ref = ($this->approved)();
    $key = ($this->tax)($this->live);
    $used = afinaSettingHistory()->latest($key)->revision;

    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->profiles->withdraw($ref, 'manager:1', 'The accountant revoked it');
    Carbon::setTestNow('2026-12-23 10:00:00');
    afinaDecide([new SettingProposal($key, 'S20')]);

    $then = $this->profiles->coverage($key, new DateTimeImmutable('2026-12-21 12:00:00 UTC'));

    expect($this->profiles->version($ref, true)['closed'])->toMatchArray(['by' => 'manager:1', 'reason' => 'The accountant revoked it'])
        ->and($this->profiles->version($ref)['state'])->toBe('withdrawn')
        ->and($then)->toHaveCount(1)
        ->and($then[0])->toMatchArray(['ref' => $ref, 'state' => 'withdrawn', 'bound_revision' => $used])
        ->and($this->profiles->coverage($key, new DateTimeImmutable('2026-12-22 12:00:00 UTC')))->toBe([])
        // A transaction that used the later value was never covered.
        ->and($this->profiles->coverage($key, new DateTimeImmutable('2026-12-21 12:00:00 UTC'), $used + 1))->toBe([])
        ->and(($this->refusal)(fn () => $this->profiles->withdraw($ref, 'manager:1')))->toBe(ProfileException::STATE);
});

it('clones to another business as a draft without credentials or unverified account ids, and activates it only after approval', function () {
    $source = ($this->approved)();
    $credentials = DB::table('afina_connections')->where('id', $this->other->id())->value('credentials');
    $draft = $this->profiles->clone($source, $this->other->id(), 'manager:1', 'Globex tax setup');
    $view = $this->profiles->version($draft);
    $items = array_column($view['items'], null, 'target');
    $tax = ($this->tax)($this->other);

    expect($view)->toMatchArray(['state' => 'draft', 'approver' => null, 'cloned_from' => $source, 'connection_id' => $this->other->id(), 'name' => 'Globex tax setup'])
        ->and($items[($this->erp)($this->other)->hash]['values'])->toBe(['/mode' => 'invoices'])
        // The fake connector cannot confirm a tax code in another account: the reviewer enters it.
        ->and($items[$tax->hash])->toMatchArray(['values' => ['' => null], 'left_out' => 'unverified_id'])
        ->and(json_encode($view))->not->toContain('S23')
        ->and(($this->refusal)(fn () => $this->profiles->approve($draft, $view['hash'], ($this->owner)(), 'manager:1')))->toBe(ProfileException::INVALID)
        ->and($this->profiles->preview($draft)['applicable'])->toBeFalse();

    $this->profiles->fill($draft, $tax->hash, ['' => 'G23'], 'manager:1');
    $hash = $this->profiles->version($draft)['hash'];
    // Nothing changes at the destination before an authorized activation of an approved version.
    expect(($this->refusal)(fn () => $this->profiles->activate($draft, $this->profiles->preview($draft)['token'], 'manager:1')))->toBe(ProfileException::STATE);

    $this->profiles->approve($draft, $hash, ($this->owner)(), 'manager:1');
    $preview = $this->profiles->preview($draft);

    expect($preview['applicable'])->toBeTrue()
        ->and(array_column($preview['settings']['items'], 'proposed'))->toContain('G23')
        ->and(($this->config)($this->other))->not->toHaveKey('mode');

    expect(($this->refusal)(fn () => $this->profiles->activate($draft, 'stale', 'manager:1')))->toBe(ProfileException::STALE);
    $changeId = $this->profiles->activate($draft, $preview['token'], 'manager:1', 'Same setup as Acme');

    $after = $this->profiles->version($draft);
    expect(($this->config)($this->other))->toMatchArray(['mode' => 'invoices', 'base_url' => 'https://erp.example.test'])
        ->and(afinaSettingHistory()->latest($tax)->value)->toBe('G23')
        ->and(DB::table('afina_connections')->where('id', $this->other->id())->value('credentials'))->toBe($credentials)
        ->and($changeId)->toBeInt()
        ->and($after['needs_review'])->toBeFalse()
        ->and(array_filter(array_column($after['items'], 'bound_revision')))->toHaveCount(2)
        ->and(array_column($this->profiles->events($draft), 'event'))->toBe(['cloned', 'filled', 'approved', 'activating', 'activated'])
        // The source profile is untouched by all of it.
        ->and($this->profiles->version($source))->toMatchArray(['state' => 'approved', 'needs_review' => false]);
});

it('keeps account ids within the same account and refuses a clone to another service or an unconfirmed account', function () {
    $source = ($this->approved)();
    $test = afinaFakeConnection('acme', 'test');
    $draft = $this->profiles->version($this->profiles->clone($source, $test->id(), 'manager:1'));

    expect(array_column($draft['items'], 'left_out'))->toBe([null, null])
        ->and(array_column($draft['items'], 'values'))->toContain(['' => 'S23']);

    DB::table('afina_connections')->where('id', $this->other->id())->update(['provider' => 'otherbooks']);
    expect(($this->refusal)(fn () => $this->profiles->clone($source, $this->other->id(), 'manager:1')))->toBe(ProfileException::INVALID) ;
});

it('restores an older approved configuration only through an approved draft of it', function () {
    $v1 = ($this->approved)();
    $change = afinaDecide([new SettingProposal(($this->tax)($this->live), 'S20')]);
    $this->profiles->check();

    // The older values, cloned back into a draft of the same business: approved again, then activated.
    $restore = $this->profiles->clone($v1, $this->live->id(), 'manager:1', 'Tax setup (restored)');
    $this->profiles->approve($restore, $this->profiles->version($restore)['hash'], ($this->owner)(), 'manager:1');

    // Approved while the tax code differs: that setting is not in force until the version is activated.
    expect(array_column($this->profiles->version($restore)['items'], 'bound_revision', 'target')[($this->tax)($this->live)->hash])->toBeNull();

    $this->profiles->activate($restore, $this->profiles->preview($restore)['token'], 'manager:1');

    expect(afinaSettingHistory()->latest(($this->tax)($this->live))->value)->toBe('S23')
        ->and($this->profiles->version($restore)['needs_review'])->toBeFalse()
        ->and($this->profiles->version($v1)['needs_review'])->toBeTrue()
        ->and($change->id)->toBeInt();
});

it('keeps a secret inside a reviewed setting out of the profile and fills it from the destination on activation', function () {
    afinaDecide([new SettingProposal(MappingSettingKind::key('webhook', 'orders', $this->live->id(), 'live'), ['url' => 'https://hooks.example.test', 'token' => 'abcd' . bin2hex(random_bytes(12))])]);
    $ref = ($this->approved)([], [['key' => MappingSettingKind::key('webhook', 'orders', $this->live->id(), 'live')]], 'Webhook');
    $view = $this->profiles->version($ref);

    expect($view['items'][0]['values']['']['token'])->toBe('********')
        ->and($view['items'][0]['hidden'])->toBe(['/token'])
        ->and($this->profiles->preview($ref))->toMatchArray(['applicable' => true, 'settings' => null, 'problems' => []]);
});

it('keeps a filled value at a secret or hidden place masked, with its hidden mark', function () {
    $key = MappingSettingKind::key('webhook', 'orders', $this->live->id(), 'live');
    afinaDecide([new SettingProposal($key, ['url' => 'https://hooks.example.test', 'token' => 'abcd' . bin2hex(random_bytes(12)), 'ref' => 'abcd' . bin2hex(random_bytes(16))])]);
    $ref = $this->profiles->draft($this->live->id(), 'Webhook', [['key' => $key, 'places' => ['/ref', '/token', '/url']]], [], 'manager:1');

    expect($this->profiles->version($ref)['items'][0]['hidden'])->toEqualCanonicalizing(['/ref', '/token']);

    // Neither value looks like a credential by itself: one sits under a secret name, the other at a place hidden before.
    $this->profiles->fill($ref, $key->hash, ['/token' => 'plain1', '/ref' => 'plain2', '/url' => 'https://hooks.example.test/v2'], 'manager:1');
    $item = $this->profiles->version($ref)['items'][0];

    expect($item['values'])->toBe(['/ref' => '********', '/token' => '********', '/url' => 'https://hooks.example.test/v2'])
        ->and($item['hidden'])->toEqualCanonicalizing(['/ref', '/token'])
        ->and(json_encode($this->profiles->version($ref)))->not->toContain('plain1')->not->toContain('plain2');
});

it('masks a filled value whose place lies under a secret name', function () {
    $key = MappingSettingKind::key('webhook', 'orders', $this->live->id(), 'live');
    afinaDecide([new SettingProposal($key, ['url' => 'https://hooks.example.test', 'mode' => 'all'])]);
    $ref = $this->profiles->draft($this->live->id(), 'Webhook', [['key' => $key, 'places' => ['/credentials/key']]], [], 'manager:1');
    $this->profiles->fill($ref, $key->hash, ['/credentials/key' => 'plain3'], 'manager:1');
    $item = $this->profiles->version($ref)['items'][0];

    expect($item['values'])->toBe(['/credentials/key' => '********'])
        ->and($item['hidden'])->toBe(['/credentials/key']);
});

it('refuses an approval recorded by the owner without saying where it is written down', function () {
    foreach ([null, '', '   '] as $evidence) {
        expect(($this->refusal)(fn () => new ProfileApprover(ProfileApprover::OWNER, 'Jana Novakova', '2026-12-20', null, $evidence)))->toBe(ProfileException::INVALID) ;
    }

    expect((new ProfileApprover(ProfileApprover::ACCOUNTANT, 'J. N.', '2026-12-20', 7))->evidence)->toBeNull();
});

it('lets only the accountant named as reviewer approve in aFina, and a manager record an approval given elsewhere', function () {
    $as = function (int $user, array $permissions, string $channel = Access::MANAGER): ProfileAdmin {
        afinaMcpAs($user, $permissions);

        return new ProfileAdmin($this->app, Access::current($channel));
    };
    $failure = function (callable $call): AdminFailure {
        try {
            $call();
        } catch (AdminFailure $e) {
            return $e;
        }

        throw new RuntimeException('The call was not refused.');
    };
    $manager = fn (string $channel = Access::MANAGER) => $as(1, [Permissions::VIEW, Permissions::MANAGE], $channel);
    $setting = ($this->tax)($this->live)->toArray();

    expect($failure(fn () => $manager()->draft(['connection' => $this->live->id(), 'name' => 'Tax', 'settings' => [$setting], 'reviewer_user_id' => 1]))->status)->toBe(422)
        ->and($failure(fn () => $as(7, [Permissions::ADVICE_ANSWER])->draft(['connection' => $this->live->id(), 'name' => 'Tax', 'settings' => [$setting]]))->status)->toBe(403);

    $ref = $manager()->draft(['connection' => $this->live->id(), 'name' => 'Tax', 'settings' => [$setting], 'reviewer_user_id' => 7, 'exclusions' => ['Gift cards']])['ref'];
    $hash = $as(7, [Permissions::ADVICE_ANSWER])->version(['ref' => $ref])['hash'];

    // Another accountant neither reads nor approves it.
    expect($failure(fn () => $as(8, [Permissions::ADVICE_ANSWER])->version(['ref' => $ref]))->status)->toBe(403)
        ->and($failure(fn () => $as(8, [Permissions::ADVICE_ANSWER])->approve(['ref' => $ref, 'hash' => $hash, 'approver' => 'Eva', 'approved_on' => '2026-12-21']))->status)->toBe(403);

    $as(7, [Permissions::ADVICE_ANSWER])->approve(['ref' => $ref, 'hash' => $hash, 'approver' => 'Jana Novakova', 'approved_on' => '2026-12-21']);

    expect($manager()->version(['ref' => $ref])['approver'])->toMatchArray(['source' => 'accountant', 'user_id' => 7, 'name' => 'Jana Novakova'])
        // Agents read no names.
        ->and($manager(Access::MCP)->version(['ref' => $ref])['approver'])->not->toHaveKey('name')
        ->and(json_encode($manager(Access::MCP)->list([])))->not->toContain('Jana')
        ->and($failure(fn () => $manager()->activate(['ref' => $ref, 'token' => 'x']))->status)->toBe(409);

    // An approval given by letter, recorded by the owner.
    $next = $manager()->draft(['connection' => $this->live->id(), 'name' => 'Tax', 'settings' => [$setting], 'profile' => explode('@', $ref)[0]])['ref'];
    $manager()->approve(['ref' => $next, 'hash' => $manager()->version(['ref' => $next])['hash'], 'approver' => 'Jana Novakova', 'approved_on' => '2026-12-21', 'evidence' => 'Letter']);

    expect($manager()->version(['ref' => $next])['approver'])->toMatchArray(['source' => 'owner', 'evidence' => 'Letter'])
        ->and($manager()->version(['ref' => $ref])['state'])->toBe('superseded')
        ->and($manager()->coverage(['setting' => $setting])['approvals'][0]['ref'])->toBe($next);
});

it('records what changed since an approval every minute with the settings', function () {
    $ref = ($this->approved)();
    afinaDecide([new SettingProposal(($this->tax)($this->live), 'S20')]);
    putenv('AFINA_SECRET=' . Elcreator\aFina\Security\Crypt::generateKey());

    try {
        [$code, $text] = afinaRunCommand(new SettingsActivateCommand(), [], afinaSettings(), afinaSettingHistory());
    } finally {
        putenv('AFINA_SECRET');
    }

    expect($code)->toBe(0)
        ->and($text)->toContain('1 new findings on approved settings profiles')
        ->and(DB::table('afina_setting_profile_flags')->count())->toBe(1)
        ->and(array_column($this->profiles->events($ref), 'event'))->toBe(['drafted', 'approved', 'flagged']);
});

it('shows agents the profiles, one version and the approvals of a setting without names', function () {
    $ref = ($this->approved)();
    afinaMcpAs(1, [Permissions::VIEW, Permissions::MANAGE]);
    $all = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ProfileListTool::class, ['connection' => $this->live->id()]);
    $one = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ProfileListTool::class, ['ref' => $ref]);
    $covered = afinaMcpCall(Elcreator\aFina\Mcp\Tools\ProfileListTool::class, ['setting' => ($this->tax)($this->live)->toArray()]);

    expect([$all['ok'], $one['ok'], $covered['ok']])->toBe([true, true, true])
        ->and($all['data']['profiles'][0]['versions'][0]['ref'])->toBe($ref)
        ->and(array_column($one['data']['events'], 'event'))->toBe(['drafted', 'approved'])
        ->and($covered['data']['approvals'][0]['ref'])->toBe($ref)
        ->and($all['json'] . $one['json'])->not->toContain('Jana');

    afinaMcpAs(9, [Permissions::VIEW]);
    expect(afinaMcpCall(Elcreator\aFina\Mcp\Tools\ProfileListTool::class, [])['ok'])->toBeFalse();
});

it('fills a draft with a value for each reviewed place, in any order, and nothing else', function () {
    $ref = $this->profiles->draft($this->live->id(), 'Modes', [['key' => ($this->erp)($this->live), 'places' => ['/notes', '/mode']]], [], 'manager:1');
    $target = ($this->erp)($this->live)->hash;

    expect(($this->refusal)(fn () => $this->profiles->fill($ref, $target, ['/mode' => 'orders'], 'manager:1')))->toBe(ProfileException::INVALID) ;

    $this->profiles->fill($ref, $target, ['/notes' => 'Checked', '/mode' => 'orders'], 'manager:1');

    expect($this->profiles->version($ref)['items'][0]['values'])->toBe(['/mode' => 'orders', '/notes' => 'Checked'])
        ->and(($this->refusal)(fn () => $this->profiles->fill($ref, str_repeat('a', 64), ['' => 1], 'manager:1')))->toBe(ProfileException::NOT_FOUND);
});

it('leaves the organization the source account was connected to out of a clone, and refuses one whose fields are not known', function () {
    $config = ['organization_id' => 'org-acme-4711'] + ($this->config)($this->live);
    DB::table('afina_connections')->where('id', $this->live->id())->update(['config' => json_encode($config)]);
    $source = ($this->approved)([], [['key' => ($this->erp)($this->live)]], 'Whole connection');
    expect(array_keys($this->profiles->version($source)['items'][0]['values']))->toContain('/organization_id');

    $sources = new Elcreator\aFina\Connections\ConnectionSources();
    $this->app->instance(Elcreator\aFina\Connections\ConnectionSources::class, $sources);
    expect(($this->refusal)(fn () => $this->profiles->clone($source, $this->other->id(), 'manager:1')))->toBe(ProfileException::INVALID) ;

    $sources->add(new class extends Elcreator\aFina\Connections\AbstractConnectionSource {
        public function schemas(): array
        {
            return [new Elcreator\aFina\Connections\ConnectionSchema('fakeerp', 'erp', ['live', 'test'], [
                new Elcreator\aFina\Connections\ConnectionField('base_url', 'string', true),
                new Elcreator\aFina\Connections\ConnectionField('mode', 'string'),
                new Elcreator\aFina\Connections\ConnectionField('organization_id', 'string', boundAfterConnect: true),
            ], 'Fake ERP')];
        }
    });
    $draft = $this->profiles->version($this->profiles->clone($source, $this->other->id(), 'manager:1'));

    expect($draft['items'][0]['places'])->toBe(['/base_url', '/mode'])
        ->and(json_encode($draft))->not->toContain('org-acme-4711');
});

it('keeps reading and checking profiles when a setting cannot be read, and stops counting a flagged approval as cover', function () {
    $ref = ($this->approved)();
    afinaDecide([new SettingProposal(($this->tax)($this->other), 'G23')]);
    $healthy = $this->profiles->draft($this->other->id(), 'Globex', [['key' => ($this->tax)($this->other)]], [], 'manager:1');
    $this->profiles->approve($healthy, $this->profiles->version($healthy)['hash'], ($this->owner)(), 'manager:1');
    expect($this->profiles->coverage(($this->tax)($this->live)))->toHaveCount(1);

    Carbon::setTestNow('2026-12-22 10:00:00');
    DB::table('afina_connections')->where('id', $this->live->id())->delete();
    $this->profiles->check();
    $reasons = array_column($this->profiles->version($ref)['flags'], 'reason');

    expect($reasons)->toContain('scope_changed')
        ->and($this->profiles->list())->toHaveCount(2)
        ->and($this->profiles->version($healthy)['needs_review'])->toBeFalse()
        // Covered before the finding, not after it.
        ->and($this->profiles->coverage(($this->tax)($this->live), new DateTimeImmutable('2026-12-21 12:00:00 UTC')))->toHaveCount(1)
        ->and($this->profiles->coverage(($this->tax)($this->live), new DateTimeImmutable('2026-12-22 12:00:00 UTC')))->toBe([]);
});

it('records each approval, its replacement, withdrawal and activation as evidence linked to the one before, and flags it with the profile', function () {
    $as = function (int $user, array $permissions): ProfileAdmin {
        afinaMcpAs($user, $permissions);

        return new ProfileAdmin($this->app, Access::current(Access::MANAGER));
    };
    $manager = fn () => $as(1, [Permissions::VIEW, Permissions::MANAGE]);
    $setting = ($this->tax)($this->live)->toArray();
    $evidence = new DecisionEvidence($this->app);
    $ofRef = fn (string $ref) => array_values(array_filter($evidence->history($this->live->id(), null, true), fn (array $r) => $r['subject'] === $ref));

    // The accountant approves with their own account.
    $v1 = $manager()->draft(['connection' => $this->live->id(), 'name' => 'Tax', 'settings' => [$setting], 'reviewer_user_id' => 7, 'guidance' => [$this->guidance]])['ref'];
    $as(7, [Permissions::ADVICE_ANSWER])->approve(['ref' => $v1, 'hash' => $as(7, [Permissions::ADVICE_ANSWER])->version(['ref' => $v1])['hash'], 'approver' => 'Jana Novakova',
        'approved_on' => '2026-12-21']);
    // A later approval given by letter replaces it; the owner records it, then activates it.
    $v2 = $manager()->draft(['connection' => $this->live->id(), 'name' => 'Tax', 'settings' => [$setting], 'profile' => explode('@', $v1)[0]])['ref'];
    $manager()->approve(['ref' => $v2, 'hash' => $manager()->version(['ref' => $v2])['hash'], 'approver' => 'Jana Novakova', 'approved_on' => '2026-12-21', 'evidence' => 'Letter']);
    $manager()->activate(['ref' => $v2, 'token' => $manager()->preview(['ref' => $v2])['token'], 'reason' => 'Letter received']);

    [$first] = $ofRef($v1);
    [$activation, $second] = $ofRef($v2);

    expect($first)->toMatchArray(['kind' => 'confirmation', 'outcome' => 'approved', 'role' => 'adviser', 'actor' => 'manager:7', 'guidance' => [$this->guidance],
        'source' => ['type' => 'profile_version', 'id' => (string) DB::table('afina_setting_profile_versions')->min('id')], 'followed_by' => ['id' => $second['id'], 'relation' => 'replaces']])
        ->and($first['flags'])->toBe(['superseded'])->and($first['needs_review'])->toBeFalse()
        ->and($second)->toMatchArray(['outcome' => 'recorded', 'role' => 'owner', 'actor' => 'manager:1', 'prior' => ['id' => $first['id'], 'relation' => 'replaces'], 'needs_review' => false])
        ->and($activation)->toMatchArray(['kind' => 'activation', 'outcome' => 'bound', 'basis_id' => $second['id'], 'reason' => 'Letter received'])
        ->and(json_encode($ofRef($v2)))->not->toContain('Jana')->not->toContain('Letter"');

    // A changed tax code flags the profile, and with it the evidence of its approval and activation; nothing is rewritten.
    afinaDecide([new SettingProposal(($this->tax)($this->live), 'S20')]);
    $this->profiles->check();
    [$activation, $second] = $ofRef($v2);

    expect($second['flags'])->toBe(['profile_flagged'])->and($activation['flags'])->toBe(['profile_flagged'])->and($activation['needs_review'])->toBeTrue();

    // Revoking the approval links to it and keeps it.
    $manager()->withdraw(['ref' => $v2, 'reason' => 'Accountant changed']);
    [$withdrawal, $activation, $second] = $ofRef($v2);

    expect($withdrawal)->toMatchArray(['outcome' => 'withdrawn', 'prior' => ['id' => $second['id'], 'relation' => 'withdraws'], 'reason' => 'Accountant changed'])
        ->and($second['followed_by'])->toBe(['id' => $withdrawal['id'], 'relation' => 'withdraws'])
        ->and($activation['flags'])->toContain('basis_changed')
        ->and(array_column($evidence->trace($activation['id'], $this->live->id()), 'id'))->toBe([$activation['id'], $second['id'], $first['id']]);
});

it('stops counting an approval as cover for its other settings once one reviewed setting changed', function () {
    $ref = ($this->approved)();
    $tax = ($this->tax)($this->live);

    Carbon::setTestNow('2026-12-22 10:00:00');
    ($this->setConfig)($this->live, ['mode' => 'orders']);
    $this->profiles->check();

    expect(array_column($this->profiles->version($ref)['flags'], 'subject'))->toBe([($this->erp)($this->live)->hash])
        // The tax code itself did not change, but the approval needs review as a whole.
        ->and($this->profiles->coverage($tax, new DateTimeImmutable('2026-12-22 12:00:00 UTC')))->toBe([])
        ->and($this->profiles->coverage($tax, new DateTimeImmutable('2026-12-21 12:00:00 UTC')))->toHaveCount(1);
});

it('checks the approvals of a setting before answering its coverage, without waiting for the scheduled check', function () {
    ($this->approved)();
    $tax = ($this->tax)($this->live);

    Carbon::setTestNow('2026-12-22 10:00:00');
    DB::table('afina_connections')->where('id', $this->live->id())->delete();

    expect($this->profiles->coverage($tax))->toBe([])
        ->and($this->profiles->coverage($tax, new DateTimeImmutable('2026-12-21 12:00:00 UTC')))->toHaveCount(1);
});

it('counts a change of another reviewed setting against the approval from the change, not from when it was found', function () {
    ($this->approved)();
    $tax = ($this->tax)($this->live);

    Carbon::setTestNow('2026-12-22 10:00:00');
    ($this->setConfig)($this->live, ['mode' => 'orders']);
    Carbon::setTestNow('2026-12-23 10:00:00');
    $this->profiles->check();

    expect($this->profiles->coverage($tax, new DateTimeImmutable('2026-12-22 09:00:00 UTC')))->toHaveCount(1)
        ->and($this->profiles->coverage($tax, new DateTimeImmutable('2026-12-22 12:00:00 UTC')))->toBe([])
        ->and($this->profiles->coverage($tax, new DateTimeImmutable('2026-12-23 12:00:00 UTC')))->toBe([]);
});

it('refuses a setting of another environment even when it carries the connection id', function () {
    // A test-environment mapping of a connection that is live now.
    $moved = afinaFakeConnection('initech', 'test');
    $stale = ($this->tax)($moved);
    afinaDecide([new SettingProposal($stale, 'T23')]);
    DB::table('afina_connections')->where('id', $moved->id())->update(['environment' => 'live']);

    expect(($this->refusal)(fn () => $this->profiles->draft($moved->id(), 'Tax', [['key' => $stale]], [], 'manager:1')))->toBe(ProfileException::INVALID);
});
