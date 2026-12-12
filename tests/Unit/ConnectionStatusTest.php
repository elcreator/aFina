<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Status transitions and throttle windows written by connectors at runtime: neither touches the
 * config revision or the credentials, so the owner's form keeps saving.
 */

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00.250', 'UTC'));
    $this->repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $this->id = $this->repo->upsert(new ConnectionChange('zoho', 'books', 'live', 'org1', 'active', ['region' => 'eu']))->id();
    $this->repo->replaceCredentials($this->id, 0, ['refresh_token' => 'demo-refresh']);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('moves the status without touching config, its revision or the credentials', function () {
    $before = $this->repo->get($this->id);
    $after = $this->repo->transitionStatus($this->id, 'needs_reauth', 'invalid_grant', ['active', 'degraded']);
    $stored = DB::table('afina_connections')->where('id', $this->id)->first();

    expect($after->status())->toBe('needs_reauth')
        ->and($after->statusReason())->toBe('invalid_grant')
        ->and($after->statusChangedAt()?->format('Y-m-d H:i:s.v e'))->toBe('2026-12-07 10:00:00.250 UTC')
        ->and(Carbon::parse($stored->status_changed_at)->format('Y-m-d H:i:s.v'))->toBe('2026-12-07 10:00:00.250')
        ->and($after->configRevision())->toBe($before->configRevision())
        ->and($after->credentialsRevision())->toBe($before->credentialsRevision())
        ->and($after->config())->toBe(['region' => 'eu'])
        ->and($this->repo->credentials($this->id))->toBe(['refresh_token' => 'demo-refresh'])
        ->and($this->repo->get($this->id)->toArray())->toMatchArray([
            'status' => 'needs_reauth',
            'status_reason' => 'invalid_grant',
            'status_changed_at' => '2026-12-07T10:00:00.250Z',
        ]);
});

it('refuses a transition from a status outside expectFrom and changes nothing', function () {
    $this->repo->upsert(new ConnectionChange('zoho', 'books', 'live', 'org1', 'disabled', null, 0));

    try {
        $this->repo->transitionStatus($this->id, 'active', 'token refreshed', ['needs_reauth']);
        $this->fail('expected a refusal');
    } catch (StatusTransitionException $e) {
        expect($e)->toBeInstanceOf(ConnectionException::class)
            ->and($e->current)->toBe('disabled')
            ->and($e->to)->toBe('active')
            ->and($e->expected)->toBe(['needs_reauth'])
            ->and($e->getMessage())->toContain('disabled')->toContain('needs_reauth');
    }

    $connection = $this->repo->get($this->id);

    expect($connection->status())->toBe('disabled')
        ->and($connection->statusReason())->toBeNull();
});

it('refuses unknown statuses, also in expectFrom, before touching the row', function () {
    expect(fn () => $this->repo->transitionStatus($this->id, 'revoked'))->toThrow(InvalidArgumentException::class, 'revoked')
        ->and(fn () => $this->repo->transitionStatus($this->id, 'paused', null, ['active', 'bogus']))->toThrow(InvalidArgumentException::class, 'bogus')
        ->and(fn () => $this->repo->transitionStatus($this->id, 'paused', null, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->repo->transitionStatus('missing', 'paused'))->toThrow(ConnectionException::class, 'not found')
        ->and($this->repo->get($this->id)->status())->toBe('active');
});

it('keeps the first reason and time when the connection is already in the target status', function () {
    $this->repo->transitionStatus($this->id, 'needs_reauth', 'invalid_grant', ['active']);
    Carbon::setTestNow(Carbon::now()->addMinute());

    // A second worker saw the same failure: the connection is no longer active, yet nothing is refused.
    $again = $this->repo->transitionStatus($this->id, 'needs_reauth', 'token revoked', ['active']);

    expect($again->statusReason())->toBe('invalid_grant')
        ->and($again->statusChangedAt()?->format('H:i:s'))->toBe('10:00:00');
});

it('scrubs secrets from the reason, caps it and stores an empty one as null', function () {
    $connection = $this->repo->transitionStatus($this->id, 'error', 'refresh failed: access_token=1000.abcdef0123456789 ' . str_repeat('word ', 80));
    $code = $this->repo->transitionStatus($this->id, 'needs_reauth', 'oauth_refresh_token_revoked');

    expect($connection->statusReason())->not->toContain('1000.abcdef0123456789')->toStartWith('refresh failed:')->toEndWith('...')
        ->and(strlen((string) $connection->statusReason()))->toBe(255)
        ->and($code->statusReason())->toBe('oauth_refresh_token_revoked')
        ->and($this->repo->transitionStatus($this->id, 'active', '   ')->statusReason())->toBeNull();
});

it('masks the connection\'s own credential values in the reason, however short', function () {
    $this->repo->replaceCredentials($this->id, 1, ['api_key' => 'k3y9', 'password' => 'p@ss/w0rd']);

    $connection = $this->repo->transitionStatus($this->id, 'needs_reauth', 'Revoked in Zoho: demo-refresh (k3y9, p%40ss%2Fw0rd, p@ss\/w0rd)');

    expect($connection->statusReason())->toBe('Revoked in Zoho: ******** (********, ********, ********)')
        ->and($this->repo->credentials($this->id))->toBe(['refresh_token' => 'demo-refresh', 'api_key' => 'k3y9', 'password' => 'p@ss/w0rd']);
});

it('keeps no free-text reason when the credentials cannot be read to check it', function () {
    $other = new ConnectionRepository(new Crypt(Crypt::generateKey()));

    $connection = $other->transitionStatus($this->id, 'needs_reauth', 'Revoked in Zoho: demo-refresh');

    expect($connection->status())->toBe('needs_reauth')->and($connection->statusReason())->toBeNull();
});

it('lets a UI save after a transition without a revision conflict, and that save clears the stale reason', function () {
    $form = $this->repo->get($this->id); // the owner opens the form
    $this->repo->transitionStatus($this->id, 'needs_reauth', 'invalid_grant');
    Carbon::setTestNow(Carbon::now()->addHour());

    $saved = $this->repo->upsert(new ConnectionChange('zoho', 'books', 'live', 'org1', 'active', ['region' => 'us'], $form->configRevision()));

    expect($saved->status())->toBe('active')
        ->and($saved->config())->toBe(['region' => 'us'])
        ->and($saved->configRevision())->toBe($form->configRevision() + 1)
        ->and($saved->statusReason())->toBeNull()
        ->and($saved->statusChangedAt()?->format('H:i'))->toBe('11:00');

    // A save that keeps the status keeps the reason of the last transition.
    $this->repo->transitionStatus($this->id, 'degraded', 'slow answers');
    $kept = $this->repo->upsert(new ConnectionChange('zoho', 'books', 'live', 'org1', 'degraded', null, $saved->configRevision()));

    expect($kept->statusReason())->toBe('slow answers');
});

it('records a throttle window readable through get()', function () {
    $until = new DateTimeImmutable('2026-12-08 00:00:00.123456', new DateTimeZone('UTC'));
    $connection = $this->repo->throttle($this->id, $until);

    expect($connection->throttledUntil()?->format('Y-m-d H:i:s.u e'))->toBe('2026-12-08 00:00:00.123000 UTC')
        ->and($this->repo->get($this->id)->throttledUntil()?->format('Y-m-d H:i:s.v'))->toBe('2026-12-08 00:00:00.123')
        ->and(DB::table('afina_connections')->where('id', $this->id)->value('throttled_until'))->toBe('2026-12-08 00:00:00.123')
        ->and($connection->toArray()['throttled_until'])->toBe('2026-12-08T00:00:00.123Z')
        ->and($connection->configRevision())->toBe(0)
        ->and($connection->status())->toBe('active');
});

it('stores the window in UTC whatever the zone of the given time', function () {
    $connection = $this->repo->throttle($this->id, new DateTimeImmutable('2026-12-07 13:00:00', new DateTimeZone('Europe/Bratislava')));

    expect($connection->throttledUntil()?->format('Y-m-d H:i:s e'))->toBe('2026-12-07 12:00:00 UTC');
});

it('never shortens a live window, extends it, starts over after it passed and lifts it with null', function () {
    $at = static fn (string $time) => new DateTimeImmutable("2026-12-07 {$time}", new DateTimeZone('UTC'));

    $this->repo->throttle($this->id, $at('11:00:00'));
    $shorter = $this->repo->throttle($this->id, $at('10:30:00')); // another worker got a shorter Retry-After
    $longer = $this->repo->throttle($this->id, $at('12:00:00'));

    expect($shorter->throttledUntil())->toEqual($at('11:00:00'))
        ->and($longer->throttledUntil())->toEqual($at('12:00:00'));

    Carbon::setTestNow($at('12:30:00'));
    $fresh = $this->repo->throttle($this->id, $at('12:45:00')); // the old window passed: an earlier time is fine

    expect($fresh->throttledUntil())->toEqual($at('12:45:00'))
        ->and($this->repo->throttle($this->id, null)->throttledUntil())->toBeNull()
        ->and($this->repo->get($this->id)->isThrottled())->toBeFalse()
        ->and($this->repo->throttle($this->id, null)->throttledUntil())->toBeNull()
        ->and(fn () => $this->repo->throttle('missing', null))->toThrow(ConnectionException::class);
});

it('answers isThrottled for a given or the current time, false at the end itself', function () {
    $connection = $this->repo->throttle($this->id, new DateTimeImmutable('2026-12-07 11:00:00', new DateTimeZone('UTC')));
    $at = static fn (string $time) => new DateTimeImmutable("2026-12-07 {$time}", new DateTimeZone('UTC'));

    expect($connection->isThrottled())->toBeTrue()
        ->and($connection->isThrottled($at('10:59:59')))->toBeTrue()
        ->and($connection->isThrottled($at('11:00:00')))->toBeFalse()
        ->and($connection->isThrottled(new DateTimeImmutable('2026-12-07 12:30:00', new DateTimeZone('Europe/Bratislava'))))->toBeFalse()
        ->and($this->repo->get($this->id)->isThrottled())->toBeTrue();

    Carbon::setTestNow($at('11:00:01'));

    expect($connection->isThrottled())->toBeFalse()
        ->and($this->repo->upsert(new ConnectionChange('zoho', 'books', 'live', 'org2'))->isThrottled())->toBeFalse();
});

it('leaves a throttle window alone on status changes and UI saves', function () {
    $this->repo->throttle($this->id, new DateTimeImmutable('2026-12-07 11:00:00', new DateTimeZone('UTC')));
    $this->repo->transitionStatus($this->id, 'needs_reauth', 'invalid_grant');
    $saved = $this->repo->upsert(new ConnectionChange('zoho', 'books', 'live', 'org1', 'active', null, 0));

    expect($saved->isThrottled())->toBeTrue()
        ->and($saved->configRevision())->toBe(1);
});
