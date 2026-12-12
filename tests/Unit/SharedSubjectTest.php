<?php

use Carbon\Carbon;
use Elcreator\aFina\Console\SubjectEraseCommand;
use Elcreator\aFina\Console\SubjectExportCommand;
use Elcreator\aFina\Console\SubjectFindCommand;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Privacy\CmsUsers;
use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Illuminate\Console\OutputStyle;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Another package answering evo.SubjectData for its own table; records what it was asked. */
final class AfinaK30Package
{
    /** @var list<array<string, mixed>> */
    public array $asked = [];

    public int $held = 2;

    public function __invoke(array $request): ?array
    {
        $this->asked[] = $request;

        if (($request['subject']['email'] ?? null) !== 'jana@example.com') {
            return null;
        }

        $answer = ['package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => $this->held];

        if ($request['dry_run']) {
            return $answer;
        }

        if ($request['action'] === 'export') {
            $answer['exported'] = [['code_last4' => '7Q2K', 'email' => 'jana@example.com']];
        }

        if ($request['action'] === 'erase') {
            $answer['erased'] = $this->held;
            $this->held = 0;
        }

        return $answer;
    }
}

function afinaK30Subject($command, array $args): array
{
    $output = new BufferedOutput();
    $input = new ArrayInput($args, $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, $output));

    return [$command->handle(new SubjectData(), new SharedSubject()), $output->fetch()];
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-07 10:00:00');
    $subscriptions = new SubscriptionRegistry();
    $subscriptions->subscribe('erp', [SubscriptionRegistry::ALL]);
    (new OutboxPublisher($subscriptions, 'eu'))->publish(IntegrationEvent::fromArray([
        'event_id' => IntegrationEvent::newId(),
        'event_type' => 'CustomerUpdated',
        'schema_version' => 1,
        'source' => 'shop',
        'source_entity_type' => 'evo_user',
        'source_entity_id' => '42',
        'occurred_at' => '2026-12-07T09:00:00.000Z',
        'recorded_at' => '2026-12-07T09:00:00.250Z',
        'correlation_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'payload' => ['status' => 'active', 'amount_minor' => 100, 'currency' => 'EUR', 'email' => 'jana@example.com'],
    ]));
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('stripe', 'customer', 'evo_user', '42'), 'cus_JANA'));

    $this->events = new Dispatcher($this->app);
    $this->app->instance('events', $this->events);
    $this->package = new AfinaK30Package();
    // Registered first: the package listening after it must still be asked.
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => throw new RuntimeException('Recipient jana@example.com is locked.'));
    $this->events->listen(SoftEvents::SUBJECT_DATA, $this->package);
    $this->args = ['--email' => 'jana@example.com', '--user' => '42', '--external' => ['cus_JANA']];
});

afterEach(function () {
    Carbon::setTestNow();
});

it('asks other packages on find, also with sharing off, and lists a failed listener without its message', function () {
    [$code, $out] = afinaK30Subject(new SubjectFindCommand(), $this->args);

    expect($code)->toBe(0)
        ->and($this->package->asked)->toBe([[
            'action' => 'find',
            'subject' => ['email' => 'jana@example.com', 'user_id' => '42', 'external_ids' => ['cus_JANA']],
            'dry_run' => false,
        ]])
        ->and($out)->toContain('events            1')
        ->and($out)->toContain(implode(PHP_EOL, ['Other packages:', 'listener #1       listener_failed (RuntimeException)', 'aVoucher          2 (avoucher_recipients)']))
        ->and($out)->not->toContain('locked')->not->toContain('jana@');
});

it('finds the subject in aFina by --email and --user alone', function () {
    $counts = (new SubjectData())->counts(Elcreator\aFina\Privacy\SubjectSelector::parse(['evo_user:42'], []));
    [, $byEmail] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'jana@example.com']);
    [, $byUser] = afinaK30Subject(new SubjectFindCommand(), ['--user' => '42']);

    expect($counts['events'])->toBe(1)->and($counts['external_refs'])->toBe(1)
        ->and($byEmail)->toContain('events            1')
        ->and($byUser)->toContain('events            1')->toContain('external_refs     1');

    [$code, $out] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'not-an-email']);
    [$userCode] = afinaK30Subject(new SubjectFindCommand(), ['--user' => '0']);

    expect($code)->toBe(1)->and($userCode)->toBe(1)->and($out)->toContain('--email takes an email address');
});

it('keeps export and erase to aFina while sharing is off, and says so', function () {
    [$code, $out] = afinaK30Subject(new SubjectExportCommand(), $this->args);
    $export = json_decode($out, true);

    [$eraseCode, $eraseOut] = afinaK30Subject(new SubjectEraseCommand(), $this->args + ['--force' => true, '--actor' => 'dpo', '--reason' => 'request']);

    expect($code)->toBe(0)
        ->and($export)->not->toHaveKey('packages')
        ->and($export['packages_not_asked'])->toContain('privacy.shared_subject')
        ->and($eraseCode)->toBe(0)
        ->and($eraseOut)->toContain('Other packages were not asked')
        ->and($this->package->asked)->toBe([])
        ->and($this->package->held)->toBe(2);
});

it('adds what other packages exported to the export archive while sharing is on', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);

    [$code, $out] = afinaK30Subject(new SubjectExportCommand(), $this->args);
    $export = json_decode($out, true);

    expect($code)->toBe(0)
        ->and($export['locations']['events'])->toHaveCount(1)
        ->and($export['packages'])->toBe([
            ['package' => null, 'listener' => 1, 'error' => 'listener_failed', 'exception' => 'RuntimeException'],
            ['package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => 2, 'exported' => [['code_last4' => '7Q2K', 'email' => 'jana@example.com']]],
        ])
        ->and($export)->not->toHaveKey('packages_not_asked')
        ->and($out)->not->toContain('locked')
        ->and($this->package->asked[0])->toMatchArray(['action' => 'export', 'dry_run' => false]);
});

it('runs a dry run of the shared erasure without --force, then erases everywhere with it', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);

    [$dryCode, $dryOut] = afinaK30Subject(new SubjectEraseCommand(), $this->args);

    expect($dryCode)->toBe(1)
        ->and($this->package->asked[0])->toBe([
            'action' => 'erase',
            'subject' => ['email' => 'jana@example.com', 'user_id' => '42', 'external_ids' => ['cus_JANA']],
            'dry_run' => true,
        ])
        ->and($this->package->held)->toBe(2)
        ->and($dryOut)->toContain('aVoucher          2 (avoucher_recipients)')->toContain('Nothing erased')
        ->and(DB::table('afina_events')->whereNotNull('erased_at')->count())->toBe(0);

    [$code, $out] = afinaK30Subject(new SubjectEraseCommand(), $this->args + ['--force' => true, '--actor' => 'dpo', '--reason' => 'subject request']);
    $erasureId = DB::table('afina_erasures')->value('id');

    expect($code)->toBe(0)
        ->and($this->package->asked[1])->toBe([
            'action' => 'erase',
            'subject' => ['email' => 'jana@example.com', 'user_id' => '42', 'external_ids' => ['cus_JANA']],
            'dry_run' => false,
            'actor' => 'dpo',
            'reason' => 'subject request',
            'erasure_id' => $erasureId,
        ])
        ->and($this->package->held)->toBe(0)
        ->and(DB::table('afina_events')->whereNotNull('erased_at')->count())->toBe(1)
        ->and($out)->toContain(implode(PHP_EOL, ['Other packages:', 'listener #1       listener_failed (RuntimeException)', 'aVoucher          2 (avoucher_recipients)']));
});

it('names the user to other packages when it is given only as --local=evo_user:<id>', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);

    [$findCode] = afinaK30Subject(new SubjectFindCommand(), ['--local' => ['evo_user:42']]);
    [$eraseCode] = afinaK30Subject(new SubjectEraseCommand(), ['--local' => ['customer:7', 'evo_user:42', 'evo_user:x'], '--user' => '42']);

    expect($findCode)->toBe(0)->and($eraseCode)->toBe(1)
        ->and(array_column($this->package->asked, 'subject'))->toBe([
            ['email' => null, 'user_id' => '42', 'external_ids' => []],
            ['email' => null, 'user_id' => '42', 'external_ids' => []],
        ]);
});

it('refuses two different users when other packages would be asked, before anything is erased', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $args = ['--local' => ['evo_user:42'], '--user' => '43', '--force' => true, '--actor' => 'dpo', '--reason' => 'request'];

    [$code, $out] = afinaK30Subject(new SubjectEraseCommand(), $args);
    [$findCode] = afinaK30Subject(new SubjectFindCommand(), ['--local' => ['evo_user:42', 'evo_user:43']]);

    expect($code)->toBe(1)->and($findCode)->toBe(1)
        ->and($out)->toContain('one Evolution CMS user at a time')
        ->and($this->package->asked)->toBe([])
        ->and(DB::table('afina_erasures')->count())->toBe(0);

    // Not shared while sharing is off: aFina alone handles both users as before.
    $this->app['config']->set(SharedSubject::SETTING, false);
    [$offCode] = afinaK30Subject(new SubjectEraseCommand(), $args);

    expect($offCode)->toBe(0)->and(DB::table('afina_erasures')->count())->toBe(1);
});

it('does not ask other packages when aFina refuses the erasure', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);

    [$code] = afinaK30Subject(new SubjectEraseCommand(), $this->args + ['--force' => true]);

    expect($code)->toBe(1)->and($this->package->asked)->toBe([]);
});

it('normalises answers: skips silent listeners, flags nonsense, caps counts and keeps fields to the action', function () {
    $events = new Dispatcher($this->app);
    $this->app->instance('events', $events);
    $events->listen(SoftEvents::SUBJECT_DATA, static fn () => null);
    $events->listen(SoftEvents::SUBJECT_DATA, static fn () => ['found' => 3]);
    $events->listen(SoftEvents::SUBJECT_DATA, static fn () => ['package' => 'aAnalytics', 'locations' => ['aa_identities', ['x']], 'found' => 'many',
        'exported' => ['ip' => '192.0.2.1'], 'erased' => -4]);
    $subject = SharedSubject::subject(null, '42', []);

    expect((new SharedSubject())->ask('find', $subject, false))->toBe([
        ['package' => null, 'listener' => 2, 'error' => 'invalid_answer'],
        ['package' => 'aAnalytics', 'locations' => ['aa_identities'], 'found' => 0],
    ]);

    $this->app['config']->set(SharedSubject::SETTING, true);

    expect((new SharedSubject())->ask('erase', $subject, false)[1])->toBe(['package' => 'aAnalytics', 'locations' => ['aa_identities'], 'found' => 0, 'erased' => 0])
        ->and((new SharedSubject())->ask('export', $subject, true)[1])->not->toHaveKey('exported')
        ->and((new SharedSubject())->ask('export', $subject, false)[1]['exported'])->toBe(['ip' => '192.0.2.1'])
        ->and(fn () => (new SharedSubject())->ask('delete', $subject, false))->toThrow(InvalidArgumentException::class);
});

it('asks nobody and prints as before without a dispatcher', function () {
    $this->app->offsetUnset('events');
    $this->app['config']->set(SharedSubject::SETTING, true);

    [, $out] = afinaK30Subject(new SubjectFindCommand(), $this->args);
    [, $export] = afinaK30Subject(new SubjectExportCommand(), $this->args);

    expect($out)->not->toContain('Other packages')
        ->and(json_decode($export, true)['packages'])->toBe([])
        ->and($this->package->asked)->toBe([]);
});

it('keeps the export archive whole when a package exports data JSON cannot hold', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn () => ['package' => 'aBroken', 'found' => 1, 'exported' => ['score' => NAN]]);

    [$code, $out] = afinaK30Subject(new SubjectExportCommand(), $this->args);
    $export = json_decode($out, true);

    expect($code)->toBe(0)
        ->and($export['locations']['events'])->toHaveCount(1)
        ->and($export['packages'][1]['package'])->toBe('aVoucher')
        ->and($export['packages'][2])->toBe(['package' => null, 'listener' => 3, 'error' => 'invalid_answer']);
});

it('keeps the needs_review rows of a package answer in the erasure record and the output', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
        'package' => 'aVoucher', 'locations' => ['avoucher_recipients'], 'found' => 1, 'erased' => 1,
        'needs_review' => [['location' => 'avoucher_notes', 'id' => '17', 'reason' => 'bare_local_id'], ['location' => '', 'id' => '1', 'reason' => 'x'], 'junk'],
    ] : null);

    $answers = (new SharedSubject())->ask('erase', SharedSubject::subject('jana@example.com', null, []), false);
    [, $out] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);
    $stored = json_decode((string) DB::table('afina_erasures')->value('needs_review'), true);

    expect(end($answers)['needs_review'])->toBe([['location' => 'avoucher_notes', 'id' => '17', 'reason' => 'bare_local_id']])
        ->and($stored['package:aVoucher:avoucher_notes'])->toBe(['rows' => [['id' => '17', 'reason' => 'bare_local_id']], 'overflow' => 0, 'next' => null])
        ->and($out)->toContain('avoucher_notes');
});

/** Evolution CMS user profiles; row ids differ from the user ids (internalKey) on purpose. */
function afinaK66Users(array $users): void
{
    Illuminate\Support\Facades\Schema::create('user_attributes', function (Illuminate\Database\Schema\Blueprint $t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey')->default(0);
        $t->string('email')->default('');
    });
    DB::table('user_attributes')->insert(array_map(static fn (string $email, int $key) => ['internalKey' => $key, 'email' => $email], $users, array_keys($users)));
}

it('names the Evolution CMS user an email belongs to, in any case, to other packages and to aFina', function () {
    afinaK66Users([7 => 'jana_x@example.com', 42 => 'Jana@Example.COM', 0 => 'jana@example.com']);

    [$code, $out] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'JANA@example.com']);

    expect($code)->toBe(0)
        ->and($this->package->asked[0]['subject'])->toBe(['email' => 'JANA@example.com', 'user_id' => '42', 'external_ids' => []])
        ->and($out)->toContain('Evolution CMS user 42 matched by --email.')
        ->and($out)->toContain('external_refs     1')->toContain('events            1');

    $this->app['config']->set(SharedSubject::SETTING, true);
    [$exportCode, $exportOut] = afinaK30Subject(new SubjectExportCommand(), ['--email' => 'jana@example.com']);
    $export = json_decode($exportOut, true);

    expect($exportCode)->toBe(0)
        ->and($export['evo_users_by_email'])->toBe(['42'])
        ->and($export['locations']['external_refs'])->toHaveCount(1)
        ->and($this->package->asked[1]['subject']['user_id'])->toBe('42');
});

it('asks no user when no Evolution CMS user has the email, and looks none up when a user is named', function () {
    afinaK66Users([43 => 'jana@example.com']);

    [, $none] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'nobody@example.com']);
    [$code, $named] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'jana@example.com', '--user' => '42']);

    expect($code)->toBe(0)
        ->and(array_column($this->package->asked, 'subject'))->toBe([
            ['email' => 'nobody@example.com', 'user_id' => null, 'external_ids' => []],
            ['email' => 'jana@example.com', 'user_id' => '42', 'external_ids' => []],
        ])
        ->and($none)->not->toContain('matched by --email')
        ->and($named)->not->toContain('matched by --email');
});

it('runs the erase dry run for the user an email matched and changes nothing', function () {
    afinaK66Users([42 => 'jana@example.com']);
    $this->app['config']->set(SharedSubject::SETTING, true);

    [$code, $out] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com']);

    expect($code)->toBe(1)
        ->and($this->package->asked[0])->toBe([
            'action' => 'erase',
            'subject' => ['email' => 'jana@example.com', 'user_id' => '42', 'external_ids' => []],
            'dry_run' => true,
        ])
        ->and($out)->toContain('Evolution CMS user 42 matched by --email.')->toContain('external_refs     1')->toContain('Nothing erased')
        ->and($this->package->held)->toBe(2)
        ->and(DB::table('afina_erasures')->count())->toBe(0)
        ->and(DB::table('afina_external_refs')->count())->toBe(1);
});

it('refuses an email two Evolution CMS users share while other packages would be asked, as for two users', function () {
    afinaK66Users([43 => 'jana@example.com', 42 => 'JANA@example.com']);
    $this->app['config']->set(SharedSubject::SETTING, true);
    $erase = ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request'];

    [$findCode, $findOut] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'jana@example.com']);
    [$code] = afinaK30Subject(new SubjectEraseCommand(), $erase);

    expect($findCode)->toBe(1)->and($code)->toBe(1)
        ->and($findOut)->toContain('--email matches Evolution CMS users 42, 43')->toContain('name one with --user')
        ->and($findOut)->not->toContain('jana@')
        ->and($this->package->asked)->toBe([])
        ->and(DB::table('afina_erasures')->count())->toBe(0);

    // Not shared while sharing is off: aFina erases for both users as for two --user.
    $this->app['config']->set(SharedSubject::SETTING, false);
    [$offCode, $offOut] = afinaK30Subject(new SubjectEraseCommand(), $erase);

    expect($offCode)->toBe(0)
        ->and($offOut)->toContain('Evolution CMS users 42, 43 matched by --email.')
        ->and(DB::table('afina_erasures')->count())->toBe(1)
        ->and(DB::table('afina_external_refs')->count())->toBe(0);
});

it('merges the needs_review rows of several listeners answering for the same package and location', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    foreach ([['1', 'a'], ['2', 'b']] as [$id, $reason]) {
        $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
            'package' => 'aVoucher', 'locations' => ['avoucher_notes'], 'found' => 1, 'erased' => 0,
            'needs_review' => [['location' => 'avoucher_notes', 'id' => $id, 'reason' => $reason]],
        ] : null);
    }

    [, $out] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);
    $stored = json_decode((string) DB::table('afina_erasures')->value('needs_review'), true);

    expect($stored['package:aVoucher:avoucher_notes']['rows'])->toBe([['id' => '1', 'reason' => 'a'], ['id' => '2', 'reason' => 'b']])
        ->and($out)->toContain('needs_review      2');
});

it('says the overflow of a package is in the package instead of offering a review page', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $rows = array_map(static fn (int $i) => ['location' => 'avoucher_notes', 'id' => (string) $i, 'reason' => 'x'], range(1, SubjectData::REVIEW_LIMIT + 3));
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
        'package' => 'aVoucher', 'locations' => ['avoucher_notes'], 'found' => 1, 'erased' => 0, 'needs_review' => $rows,
    ] : null);

    [, $out] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);

    expect($out)->toContain('+3 more, the rest is in the package')->and($out)->not->toContain('--after=');
});

it('substitutes invalid UTF-8 in needs_review fields instead of failing after the erasure', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
        'package' => 'aVoucher', 'locations' => ['avoucher_notes'], 'found' => 1, 'erased' => 1,
        'needs_review' => [['location' => 'avoucher_notes', 'id' => "7\xB1", 'reason' => 'bare_local_id']],
    ] : null);

    [$code, $out] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);
    $stored = json_decode((string) DB::table('afina_erasures')->value('needs_review'), true);

    expect($code)->toBe(0)->and($stored['package:aVoucher:avoucher_notes']['rows'][0]['reason'])->toBe('bare_local_id');

    $rows = (new SubjectData())->addPackageReview((string) DB::table('afina_erasures')->value('id'), 'aVoucher', [['location' => "n\xB1", 'id' => "8\xB1", 'reason' => 'x']]);
    expect($rows)->toHaveCount(1);
});

it('looks the email up again on each run of the same command', function () {
    afinaK66Users([42 => 'jana@example.com', 43 => 'petr@example.com']);
    $command = new SubjectFindCommand();

    [, $first] = afinaK30Subject($command, ['--email' => 'jana@example.com']);
    [, $second] = afinaK30Subject($command, ['--email' => 'petr@example.com']);

    expect($first)->toContain('Evolution CMS user 42 matched by --email.')
        ->and($second)->toContain('Evolution CMS user 43 matched by --email.')
        ->and(array_column(array_column($this->package->asked, 'subject'), 'user_id'))->toBe(['42', '43']);
});

it('refuses an email more Evolution CMS users share than are looked up, even with sharing off', function () {
    afinaK66Users(array_fill_keys(range(1, CmsUsers::LIMIT), 'jana@example.com'));
    $all = CmsUsers::idsByEmail('jana@example.com');
    DB::table('user_attributes')->insert(['internalKey' => CmsUsers::LIMIT + 1, 'email' => 'JANA@example.com']);
    $this->app['config']->set(SharedSubject::SETTING, false);

    [$findCode, $findOut] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'jana@example.com']);
    [$code, $out] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);

    expect($all)->toHaveCount(CmsUsers::LIMIT)
        ->and($findCode)->toBe(1)->and($code)->toBe(1)
        ->and($findOut)->toContain('More than ' . CmsUsers::LIMIT . ' Evolution CMS users have this email')->toContain('--user')
        ->and($out)->toContain('More than ' . CmsUsers::LIMIT . ' Evolution CMS users have this email')
        ->and($this->package->asked)->toBe([])
        ->and(DB::table('afina_erasures')->count())->toBe(0);
});

it('says when no Evolution CMS user has the email', function () {
    afinaK66Users([42 => 'jana@example.com']);
    $this->app['config']->set(SharedSubject::SETTING, true);

    [, $find] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'nobody@example.com']);
    [, $erase] = afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'nobody@example.com']);
    [, $export] = afinaK30Subject(new SubjectExportCommand(), ['--email' => 'nobody@example.com']);
    [, $matchedExport] = afinaK30Subject(new SubjectExportCommand(), ['--email' => 'jana@example.com']);
    [, $named] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'nobody@example.com', '--user' => '42']);
    [, $matched] = afinaK30Subject(new SubjectFindCommand(), ['--email' => 'jana@example.com']);

    expect($find)->toContain('No Evolution CMS user has this email.')
        ->and($erase)->toContain('No Evolution CMS user has this email.')
        ->and(json_decode($export, true)['evo_users_by_email'])->toBe([])
        ->and(json_decode($export, true)['evo_users_by_email_note'])->toBe('No Evolution CMS user has this email.')
        ->and(json_decode($matchedExport, true))->not->toHaveKey('evo_users_by_email_note')
        ->and($named)->not->toContain('No Evolution CMS user')
        ->and($matched)->not->toContain('No Evolution CMS user');
});

it('keeps long package row ids whole up to 191 characters and marks a longer one as cut', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $long = str_repeat('a', 150);
    $longer = str_repeat('b', 300);
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
        'package' => 'aVoucher', 'locations' => ['avoucher_notes'], 'found' => 1, 'erased' => 0,
        'needs_review' => [['location' => 'avoucher_notes', 'id' => $long, 'reason' => 'x'], ['location' => 'avoucher_notes', 'id' => $longer, 'reason' => 'x']],
    ] : null);

    afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);
    $rows = json_decode((string) DB::table('afina_erasures')->value('needs_review'), true)['package:aVoucher:avoucher_notes']['rows'];

    expect($rows[0]['id'])->toBe($long)->and(mb_strlen($rows[1]['id']))->toBe(191)->and($rows[1]['id'])->toEndWith('...[cut]');
});

it('keeps a package named like a core location apart from it', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
        'package' => 'events', 'locations' => ['x'], 'found' => 1, 'erased' => 0, 'needs_review' => array_map(static fn (int $i) => ['location' => 'x', 'id' => (string) $i, 'reason' => 'a'], range(1, SubjectData::REVIEW_LIMIT + 3)),
    ] : null);

    afinaK30Subject(new SubjectEraseCommand(), ['--email' => 'jana@example.com', '--force' => true, '--actor' => 'dpo', '--reason' => 'request']);
    $stored = json_decode((string) DB::table('afina_erasures')->value('needs_review'), true);

    expect($stored)->toHaveKeys(['package:events:x', 'package:events'])->and($stored['package:events']['overflow'])->toBe(3)->and($stored['events']['overflow'] ?? 0)->toBe(0);
});

it('keeps package review locations up to 128 characters and marks a longer one as cut', function () {
    $this->app['config']->set(SharedSubject::SETTING, true);
    $whole = str_repeat('l', 128);
    $this->events->listen(SoftEvents::SUBJECT_DATA, static fn (array $request) => $request['action'] === 'erase' && !$request['dry_run'] ? [
        'package' => 'aVoucher', 'locations' => ['x'], 'found' => 1, 'erased' => 0,
        'needs_review' => [['location' => $whole, 'id' => '1', 'reason' => 'x'], ['location' => str_repeat('m', 300), 'id' => '2', 'reason' => 'x']],
    ] : null);

    $rows = (new SharedSubject())->ask('erase', SharedSubject::subject('jana@example.com', null, []), false);
    $locations = array_column(end($rows)['needs_review'], 'location');

    expect($locations[0])->toBe($whole)->and(mb_strlen($locations[1]))->toBe(128)->and($locations[1])->toEndWith('...[cut]');
});

it('escapes colons in package and location names so review keys stay unambiguous', function () {
    expect(SubjectData::packageKey('a:b', 'c'))->not->toBe(SubjectData::packageKey('a', 'b:c'))
        ->and(SubjectData::packageKey('a:b', 'c'))->toBe('package:a%3Ab:c')
        ->and(SubjectData::packageKey('100%'))->toBe('package:100%25')
        ->and(SubjectData::displayKey('package:a%3Ab:c%25'))->toBe('package:a:b:c%')
        ->and(SubjectData::displayKey('events'))->toBe('events');
});

it('keeps only the users whose email equals the given one in any case when the database also folds accents', function () {
    // Stands in for an accent-insensitive MySQL collation: the SQL prefilter returns é for e, PHP must reject it.
    DB::connection()->getPdo()->sqliteCreateFunction('LOWER', static fn ($v) => $v === null ? null : strtr(mb_strtolower((string) $v), ['é' => 'e']), 1);
    afinaK66Users([41 => 'jose@example.com', 42 => 'JOSÉ@example.com', 43 => 'josé@example.com', 44 => 'JOSE@Example.com']);

    expect(CmsUsers::idsByEmail('Jose@example.com'))->toBe(['41', '44']);
});

it('finds a user whose stored email has surrounding spaces, on every database', function () {
    afinaK66Users([51 => ' jana@example.com ', 52 => 'jana@example.org']);

    expect(CmsUsers::idsByEmail('Jana@example.com'))->toBe(['51']);
});

it('counts only the exact matches toward the limit when the database also folds accents', function () {
    DB::connection()->getPdo()->sqliteCreateFunction('LOWER', static fn ($v) => $v === null ? null : strtr(mb_strtolower((string) $v), ['é' => 'e']), 1);
    afinaK66Users(array_fill_keys(range(1, 250), 'josé@example.com') + array_fill_keys(range(301, 300 + CmsUsers::LIMIT), 'jose@example.com'));
    $exact = CmsUsers::idsByEmail('jose@example.com');
    DB::table('user_attributes')->insert(['internalKey' => 999, 'email' => 'JOSE@example.com']);

    expect($exact)->toBe(array_map('strval', range(301, 300 + CmsUsers::LIMIT)))
        ->and(fn () => CmsUsers::idsByEmail('jose@example.com'))->toThrow(\OverflowException::class);
});
