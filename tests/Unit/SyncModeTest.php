<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\HandoverAcknowledgement;
use Elcreator\aFina\Connections\SyncModeException;
use Elcreator\aFina\Connections\SyncModeSwitch;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Transport\DisconnectResult;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $this->connection = $this->repo->upsert(new ConnectionChange('dolibarr', 'erp', 'live', 'acme', 'active'));
    $this->columns = fn () => (array) DB::table('afina_connections')->where('id', $this->connection->id())
        ->first(['sync_mode', 'polling_owner', 'config_revision']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function afinaSwitch(Connection $c, string $mode, string $owner, ?int $revision = null): SyncModeSwitch
{
    return new SyncModeSwitch($c->id(), $revision ?? $c->configRevision(), $mode, $owner);
}

function afinaAck(SyncModeSwitch $s): HandoverAcknowledgement
{
    return new HandoverAcknowledgement($s->connectionId, $s->expectedRevision, $s->syncMode, $s->pollingOwner, 'svc-receipt-1');
}

it('reads the stored sync mode and polling owner, direct and instance by default', function () {
    expect($this->connection->syncMode())->toBe('direct')
        ->and($this->connection->pollingOwner())->toBe('instance')
        ->and($this->connection->pollsLocally())->toBeTrue()
        ->and($this->connection->toArray())->toMatchArray(['sync_mode' => 'direct', 'polling_owner' => 'instance']);
});

it('refuses an unacknowledged switch and leaves the connection unchanged', function () {
    $before = ($this->columns)();

    expect(fn () => $this->repo->switchSyncMode(afinaSwitch($this->connection, 'hosted', 'instance'), null))
        ->toThrow(SyncModeException::class, 'not acknowledged')
        ->and(($this->columns)())->toBe($before);
});

it('refuses an acknowledgement for another switch, revision or connection', function (Closure $ack) {
    $switch = afinaSwitch($this->connection, 'hosted', 'service');
    $before = ($this->columns)();

    expect(fn () => $this->repo->switchSyncMode($switch, $ack($switch)))->toThrow(SyncModeException::class, 'another switch')
        ->and(($this->columns)())->toBe($before);
})->with([
    'other target' => [fn (SyncModeSwitch $s) => new HandoverAcknowledgement($s->connectionId, $s->expectedRevision, 'hosted', 'instance')],
    'stale revision' => [fn (SyncModeSwitch $s) => new HandoverAcknowledgement($s->connectionId, $s->expectedRevision + 1, 'hosted', 'service')],
    'other connection' => [fn (SyncModeSwitch $s) => new HandoverAcknowledgement('another-id', $s->expectedRevision, 'hosted', 'service')],
]);

it('refuses a switch requested at an old revision', function () {
    $switch = afinaSwitch($this->connection, 'hosted', 'instance', $this->connection->configRevision() + 5);

    expect(fn () => $this->repo->switchSyncMode($switch, afinaAck($switch)))->toThrow(SyncModeException::class, 'revision conflict');
});

it('refuses direct mode polled by the service and unknown values', function () {
    expect(fn () => new SyncModeSwitch('x', 0, 'direct', 'service'))->toThrow(SyncModeException::class, 'instance only')
        ->and(fn () => new SyncModeSwitch('x', 0, 'local', 'instance'))->toThrow(SyncModeException::class)
        ->and(fn () => new HandoverAcknowledgement('x', 0, 'hosted', 'hosted'))->toThrow(SyncModeException::class);
});

it('applies an acknowledged switch in one write and bumps the revision', function () {
    $switch = afinaSwitch($this->connection, 'hosted', 'instance');

    $hosted = $this->repo->switchSyncMode($switch, afinaAck($switch));

    expect($hosted->syncMode())->toBe('hosted')
        ->and($hosted->pollingOwner())->toBe('instance')
        ->and($hosted->configRevision())->toBe($this->connection->configRevision() + 1)
        ->and($hosted->environment())->toBe('live')
        ->and($hosted->accountKey())->toBe('acme');
});

it('needs no acknowledgement to request the current state', function () {
    expect($this->repo->switchSyncMode(afinaSwitch($this->connection, 'direct', 'instance'), null)->configRevision())
        ->toBe($this->connection->configRevision());
});

it('hands polling to the service only while no local poller holds a lease', function () {
    $toService = afinaSwitch($this->connection, 'hosted', 'service');
    DB::table('afina_checkpoints')->insert([
        'id' => 'cp1', 'connection_id' => $this->connection->id(), 'consumer_id' => 'dolibarr.poll', 'cursor_type' => 'updated_at',
        'lease_token' => 'tok', 'lease_until' => Carbon::now()->addSeconds(60),
    ]);

    expect(fn () => $this->repo->switchSyncMode($toService, afinaAck($toService)))->toThrow(SyncModeException::class, 'local poller')
        ->and($this->repo->get($this->connection->id())->pollingOwner())->toBe('instance');

    afinaAdvance(61);
    $hosted = $this->repo->switchSyncMode($toService, afinaAck($toService));

    expect($hosted->pollingOwner())->toBe('service')
        ->and($hosted->pollsLocally())->toBeFalse();

    // Back to direct with the service's release, as a disconnect reports it.
    $back = afinaSwitch($hosted, 'direct', 'instance');
    $result = new DisconnectResult('disconnected', [afinaAck($back)]);
    $direct = $this->repo->switchSyncMode($back, $result->handovers[0]);

    expect($direct->syncMode())->toBe('direct')
        ->and($direct->pollingOwner())->toBe('instance');
});
