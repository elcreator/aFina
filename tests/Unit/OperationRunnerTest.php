<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\LocalAuthorization;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationConflictException;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationException;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\Operations\UnauthorizedOperationException;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A remote service that deduplicates on the idempotency key and can be queried by it. */
final class AfinaFakeRemote
{
    public int $writes = 0;
    public int $reads = 0;

    /** @var array<string, array<string, mixed>> */
    public array $records = [];

    /** @return array<string, mixed> */
    public function create(string $key, array $body): array
    {
        $this->writes++;

        return $this->records[$key] ??= ['id' => 'R-' . (count($this->records) + 1), 'total' => $body['total'] ?? 0];
    }

    /** @return array<string, mixed>|null */
    public function lookup(string $key): ?array
    {
        $this->reads++;

        return $this->records[$key] ?? null;
    }
}

function afinaOperation(array $overrides = []): OperationRequest
{
    return new OperationRequest(...array_merge([
        'idempotencyKey' => 'invoice:order-1001',
        'class' => OperationClass::NORMAL_WRITE,
        'body' => ['order' => '1001', 'total' => 1999],
        'scope' => 'accounting.invoice.create',
        'connectionId' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01',
        'environment' => 'sandbox',
        'target' => 'order:1001',
        'actorId' => 'user:7',
        'correlationId' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02',
        'causationId' => 'evt-1',
        'recovery' => RecoveryStrategy::QUERY,
    ], $overrides));
}

function afinaOperationRow(string $key = 'invoice:order-1001'): ?object
{
    return DB::table('afina_operations')->where('idempotency_key', $key)->first();
}

/** Makes the next local write fail, as if the process died before it. */
function afinaLocalWritesFail(bool $fail = true): void
{
    DB::statement('PRAGMA query_only = ' . ($fail ? 'ON' : 'OFF'));
}

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->remote = new AfinaFakeRemote();
    $this->runner = new DatabaseOperationRunner(60);
    $this->calls = 0;
    $this->effect = function (OperationContext $context) {
        $this->calls++;

        return $this->remote->create($context->idempotencyKey, $context->request->body);
    };
    $this->recover = function (OperationContext $context) {
        $found = $this->remote->lookup($context->idempotencyKey);

        return $found === null ? Recovery::absent() : Recovery::found($found);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

it('runs the effect once and records the result with its context and a redacted request', function () {
    $request = afinaOperation([
        'body' => ['order' => '1001', 'total' => 1999, 'api_key' => 'sk_live_51HxDemoValue', 'payer' => ['iban' => 'SK3112000000198742637541', 'name' => 'Ana']],
        'secretKeys' => ['iban'],
    ]);

    $result = $this->runner->run($request, $this->effect, $this->recover);
    $row = afinaOperationRow();
    $stored = json_decode($row->request, true);

    expect($result->succeeded())->toBeTrue()
        ->and($result->executed)->toBeTrue()
        ->and($result->recovered)->toBeFalse()
        ->and($result->attempts)->toBe(1)
        ->and($result->result)->toBe(['id' => 'R-1', 'total' => 1999])
        ->and($result->operationId)->toBe($row->id)
        ->and($this->remote->writes)->toBe(1)
        ->and($row->state)->toBe('succeeded')
        ->and($row->class)->toBe('normal_write')
        ->and($row->scope)->toBe('accounting.invoice.create')
        ->and($row->request_hash)->toBe($request->hash)
        ->and($row->request_hash)->toMatch('~^[0-9a-f]{64}$~')
        ->and($row->correlation_id)->toBe('0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02')
        ->and($row->causation_id)->toBe('evt-1')
        ->and($row->actor_id)->toBe('user:7')
        ->and($row->recovery_strategy)->toBe('query')
        ->and($row->lease_token)->toBeNull()
        ->and($row->finished_at)->not->toBeNull()
        ->and($stored['body'])->toBe(['order' => '1001', 'total' => 1999, 'api_key' => SecretMask::MASK, 'payer' => ['iban' => SecretMask::MASK, 'name' => 'Ana']])
        ->and($row->request)->not->toContain('sk_live_51HxDemoValue')
        ->and($row->request)->not->toContain('SK3112000000198742637541');
});

it('returns the stored result for the same key and request, whoever asks', function () {
    $first = $this->runner->run(afinaOperation(), $this->effect, $this->recover);
    $again = (new DatabaseOperationRunner(60))->run(
        afinaOperation(['actorId' => 'system:worker', 'correlationId' => 'other', 'causationId' => null]),
        $this->effect,
        $this->recover,
    );

    expect($again->operationId)->toBe($first->operationId)
        ->and($again->succeeded())->toBeTrue()
        ->and($again->executed)->toBeFalse()
        ->and($again->result)->toBe($first->result)
        ->and($this->calls)->toBe(1)
        ->and(afinaOperationRow()->actor_id)->toBe('user:7');
});

it('refuses the same key for a different request', function (array $change) {
    $this->runner->run(afinaOperation(), $this->effect, $this->recover);
    $before = afinaOperationRow();

    expect(fn () => $this->runner->run(afinaOperation($change), $this->effect, $this->recover))
        ->toThrow(OperationConflictException::class, 'invoice:order-1001');

    expect($this->calls)->toBe(1)
        ->and(afinaOperationRow())->toEqual($before);
})->with([
    'body' => [['body' => ['order' => '1001', 'total' => 2999]]],
    'downgraded class' => [['class' => OperationClass::READ]],
    'target' => [['target' => 'order:1002']],
    'environment' => [['environment' => 'live']],
]);

it('matches a retry after the account was bound to the operation recorded under the provisional key', function () {
    $connectionId = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01';
    $first = $this->runner->run(afinaOperation(['accountKey' => Connection::provisionalAccountKey($connectionId)]), $this->effect, $this->recover);
    // What ConnectionRepository::bindAccountKey() does to the row.
    DB::table('afina_operations')->where('idempotency_key', 'invoice:order-1001')->update(['account_key' => 'acct_real']);

    $again = $this->runner->run(afinaOperation(['accountKey' => 'acct_real']), $this->effect, $this->recover);

    expect($again->executed)->toBeFalse()
        ->and($again->result)->toBe($first->result)
        ->and($this->calls)->toBe(1)
        ->and(fn () => $this->runner->run(afinaOperation(['accountKey' => 'acct_real', 'body' => ['order' => '1001', 'total' => 2999]]), $this->effect, $this->recover))
        ->toThrow(OperationConflictException::class)
        ->and(fn () => $this->runner->run(afinaOperation(['accountKey' => 'acct_real', 'connectionId' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e09']), $this->effect, $this->recover))
        ->toThrow(OperationConflictException::class)
        ->and($this->calls)->toBe(1);
});

it('refuses a retry under another account than the one the provisional operation was bound to', function () {
    $connectionId = '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e01';
    $this->runner->run(afinaOperation(['accountKey' => Connection::provisionalAccountKey($connectionId)]), $this->effect, $this->recover);
    DB::table('afina_operations')->where('idempotency_key', 'invoice:order-1001')->update(['account_key' => 'acct_real']);

    expect(fn () => $this->runner->run(afinaOperation(['accountKey' => 'acct_other']), $this->effect, $this->recover))
        ->toThrow(OperationConflictException::class)
        ->and($this->calls)->toBe(1);
});

it('still refuses a retry under another account when none was provisional', function () {
    $this->runner->run(afinaOperation(['accountKey' => 'acct_one']), $this->effect, $this->recover);

    expect(fn () => $this->runner->run(afinaOperation(['accountKey' => 'acct_two']), $this->effect, $this->recover))
        ->toThrow(OperationConflictException::class)
        ->and($this->calls)->toBe(1);
});

it('keeps a falsy result such as 0', function () {
    $this->runner->run(afinaOperation(), fn () => 0, $this->recover);

    expect(afinaOperationRow()->result)->toBe('0')
        ->and($this->runner->run(afinaOperation(), $this->effect, $this->recover)->result)->toBe(0);
});

it('treats idempotency keys as case-sensitive', function () {
    $this->runner->run(afinaOperation(['idempotencyKey' => 'INV-1']), $this->effect, $this->recover);
    $this->runner->run(afinaOperation(['idempotencyKey' => 'inv-1']), $this->effect, $this->recover);

    expect($this->remote->writes)->toBe(2)
        ->and(DB::table('afina_operations')->count())->toBe(2);
});

it('runs safely after a crash before the remote call', function () {
    // The intent was recorded, then the process died before claiming it.
    $prepared = $this->runner->prepare(afinaOperation());

    expect($prepared->state)->toBe(OperationState::PENDING)
        ->and($prepared->retryable())->toBeTrue()
        ->and($this->calls)->toBe(0);

    $result = $this->runner->run(afinaOperation(), $this->effect, $this->recover);

    expect($result->succeeded())->toBeTrue()
        ->and($result->executed)->toBeTrue()
        ->and($result->attempts)->toBe(1)
        ->and($this->remote->writes)->toBe(1);
});

it('asks the remote before running again when a claimed attempt died before sending', function () {
    $died = function () {
        afinaLocalWritesFail();

        throw new RuntimeException('worker killed');
    };

    expect(fn () => $this->runner->run(afinaOperation(), $died, $this->recover))->toThrow(QueryException::class);
    afinaLocalWritesFail(false);

    expect(afinaOperationRow()->state)->toBe('running');

    afinaAdvance(61);
    $result = $this->runner->run(afinaOperation(), $this->effect, $this->recover);

    expect($result->succeeded())->toBeTrue()
        ->and($result->executed)->toBeTrue()
        ->and($result->attempts)->toBe(2)
        ->and($this->remote->reads)->toBe(1)
        ->and($this->remote->writes)->toBe(1);
})->skip(afinaOnServer(), 'needs SQLite: the local write failure is simulated with PRAGMA query_only');

it('recovers a remote success whose local write was lost, without a second remote call', function () {
    $effect = function (OperationContext $context) {
        $this->calls++;
        $record = $this->remote->create($context->idempotencyKey, $context->request->body);
        afinaLocalWritesFail();

        return $record;
    };

    expect(fn () => $this->runner->run(afinaOperation(), $effect, $this->recover))->toThrow(QueryException::class);
    afinaLocalWritesFail(false);

    // Within the lease the attempt may still be running somewhere: nobody else touches it.
    $live = $this->runner->run(afinaOperation(), $this->effect, $this->recover);

    expect($live->state)->toBe(OperationState::RUNNING)
        ->and($live->executed)->toBeFalse();

    // After the lease the outcome is unknown, and without recovery it stays so.
    afinaAdvance(61);
    $unknown = $this->runner->run(afinaOperation(['recovery' => RecoveryStrategy::NONE]), $this->effect);

    expect($unknown->state)->toBe(OperationState::UNKNOWN)
        ->and($unknown->needsRecovery())->toBeTrue()
        ->and($unknown->retryable())->toBeFalse()
        ->and($unknown->error)->toContain('lease expired during attempt 1')
        ->and($this->calls)->toBe(1);

    $recovered = $this->runner->run(afinaOperation(), $this->effect, $this->recover);

    expect($recovered->succeeded())->toBeTrue()
        ->and($recovered->recovered)->toBeTrue()
        ->and($recovered->executed)->toBeFalse()
        ->and($recovered->result)->toBe(['id' => 'R-1', 'total' => 1999])
        ->and($recovered->attempts)->toBe(1)
        ->and($this->calls)->toBe(1)
        ->and($this->remote->writes)->toBe(1)
        ->and($this->remote->reads)->toBe(1)
        ->and(afinaOperationRow()->finished_at)->not->toBeNull();

    expect($this->runner->run(afinaOperation(), $this->effect, $this->recover)->executed)->toBeFalse()
        ->and($this->remote->reads)->toBe(1);
})->skip(afinaOnServer(), 'needs SQLite: the local write failure is simulated with PRAGMA query_only');

it('never retries an unknown outcome blindly', function () {
    $timeout = function () {
        $this->calls++;

        throw new RuntimeException('cURL error 28: Operation timed out; Authorization: Bearer sk_live_51HxDemoToken');
    };

    $first = $this->runner->run(afinaOperation(), $timeout, $this->recover);
    $row = afinaOperationRow();

    expect($first->state)->toBe(OperationState::UNKNOWN)
        ->and($first->executed)->toBeTrue()
        ->and($row->lease_token)->toBeNull()
        ->and($row->finished_at)->toBeNull()
        ->and($row->last_error)->toContain('RuntimeException: cURL error 28')
        ->and($row->last_error)->not->toContain('sk_live_51HxDemoToken');

    $request = afinaOperation();
    $none = afinaOperation(['recovery' => RecoveryStrategy::NONE]);

    expect($this->runner->run($none, $this->effect)->state)->toBe(OperationState::UNKNOWN)
        ->and($this->runner->run($request, $this->effect, fn () => Recovery::inconclusive('Remote search is down'))->error)->toBe('Remote search is down')
        ->and($this->runner->run($request, $this->effect, fn () => throw new RuntimeException('read failed'))->error)->toBe('Recovery failed: RuntimeException: read failed')
        ->and($this->runner->run($request, $this->effect, fn () => 'yes')->state)->toBe(OperationState::UNKNOWN)
        ->and($this->calls)->toBe(1)
        ->and(afinaOperationRow()->lease_token)->toBeNull();

    // Only proven absence lets the effect run again.
    $result = $this->runner->run($request, $this->effect, $this->recover);

    expect($result->succeeded())->toBeTrue()
        ->and($result->executed)->toBeTrue()
        ->and($result->attempts)->toBe(2)
        ->and($this->calls)->toBe(2)
        ->and($this->remote->writes)->toBe(1);
});

it('carries the time the operation was first recorded into every attempt and recovery', function (string $timezone) {
    $previous = date_default_timezone_get();
    date_default_timezone_set($timezone);

    try {
        Carbon::setTestNow('2026-12-06 10:00:00');
        $recorded = Carbon::now()->getTimestamp();
        $seen = [];
        $effect = function (OperationContext $op) use (&$seen) {
            $seen[] = ['effect', $op->attempt, $op->createdAt];

            return count($seen) === 1 ? throw new RuntimeException('timeout') : ['id' => 'R-1'];
        };
        $recover = function (Recovery $answer) use (&$seen) {
            return function (OperationContext $op) use (&$seen, $answer) {
                $seen[] = ['recover', $op->attempt, $op->createdAt];

                return $answer;
            };
        };

        $this->runner->run(afinaOperation(), $effect, $recover(Recovery::absent()));
        afinaAdvance(3600);
        $this->runner->run(afinaOperation(), $effect, $recover(Recovery::inconclusive('search down')));
        afinaAdvance(2 * 86400);
        $this->runner->run(afinaOperation(), $effect, $recover(Recovery::inconclusive('search down')));
        afinaAdvance(60);
        $result = $this->runner->run(afinaOperation(), $effect, $recover(Recovery::absent()));
    } finally {
        date_default_timezone_set($previous);
    }

    expect($result->succeeded())->toBeTrue()
        ->and(array_map(static fn (array $s) => [$s[0], $s[1], $s[2] instanceof DateTimeImmutable ? $s[2]->getTimestamp() : null], $seen))->toBe([
            ['effect', 1, $recorded],
            ['recover', 1, $recorded],
            ['recover', 1, $recorded],
            ['recover', 1, $recorded],
            ['effect', 2, $recorded],
        ]);
})->with(['UTC', 'Europe/Bratislava']);

it('gives a null createdAt for a row recorded without one, and keeps the old constructor', function () {
    $this->runner->run(afinaOperation(), fn () => throw new RuntimeException('timeout'), $this->recover);
    DB::table('afina_operations')->update(['created_at' => null, 'created_ts' => null]);
    $seen = false;

    $this->runner->run(afinaOperation(), $this->effect, function (OperationContext $op) use (&$seen) {
        $seen = $op->createdAt;

        return Recovery::inconclusive('search down');
    });

    expect($seen)->toBeNull()
        ->and((new OperationContext('op-1', 'key-1', 1, afinaOperation()))->createdAt)->toBeNull();
});

it('stamps each dispatch to the effect, and gives a recovery both the creation and the last dispatch', function (string $timezone) {
    $previous = date_default_timezone_get();
    date_default_timezone_set($timezone);
    $at = static fn (?DateTimeInterface $t) => $t?->getTimestamp();

    try {
        Carbon::setTestNow('2026-12-06 10:00:00');
        $recorded = Carbon::now()->getTimestamp();
        // Recorded, then left pending by a request that provably never went out.
        $this->runner->run(afinaOperation(), fn () => throw new OperationNotSentException('connect refused'), $this->recover);
        $pendingStamp = afinaOperationRow()->last_dispatched_at;
        $seen = [];
        $effect = function (OperationContext $op) use (&$seen, $at) {
            $seen[] = ['effect', $op->attempt, $at($op->createdAt), $at($op->lastDispatchedAt), afinaOperationRow()->last_dispatched_at !== null];

            return count($seen) === 1 ? throw new RuntimeException('timeout') : ['id' => 'R-1'];
        };
        $recover = function (Recovery $answer) use (&$seen, $at) {
            return function (OperationContext $op) use (&$seen, $answer, $at) {
                $seen[] = ['recover', $op->attempt, $at($op->createdAt), $at($op->lastDispatchedAt), null];

                return $answer;
            };
        };

        afinaAdvance(600);
        $first = Carbon::now()->getTimestamp();
        $this->runner->run(afinaOperation(), $effect, $recover(Recovery::absent()));
        afinaAdvance(120);
        $this->runner->run(afinaOperation(), $effect, $recover(Recovery::inconclusive('search down')));
        $afterRecovery = Carbon::parse(afinaOperationRow()->last_dispatched_at)->getTimestamp();
        afinaAdvance(60);
        $second = Carbon::now()->getTimestamp();
        $result = $this->runner->run(afinaOperation(), $effect, $recover(Recovery::absent()));
        $stored = Carbon::parse(afinaOperationRow()->last_dispatched_at)->getTimestamp();
    } finally {
        date_default_timezone_set($previous);
    }

    expect($result->succeeded())->toBeTrue()
        ->and($pendingStamp)->not->toBeNull()
        ->and($afterRecovery)->toBe($first)
        ->and($stored)->toBe($second)
        ->and($seen)->toBe([
            ['effect', 2, $recorded, $first, true],
            ['recover', 2, $recorded, $first, null],
            ['recover', 2, $recorded, $first, null],
            ['effect', 3, $recorded, $second, true],
        ]);
})->with(['UTC', 'Europe/Bratislava']);

it('gives a recovery a null lastDispatchedAt for a row without one, and keeps the old constructor', function () {
    $this->runner->run(afinaOperation(), fn () => throw new RuntimeException('timeout'), $this->recover);
    DB::table('afina_operations')->update(['last_dispatched_at' => null, 'last_dispatched_ts' => null]);
    $seen = false;

    $this->runner->run(afinaOperation(), $this->effect, function (OperationContext $op) use (&$seen) {
        $seen = [$op->createdAt?->getTimestamp(), $op->lastDispatchedAt];

        return Recovery::inconclusive('search down');
    });

    expect($seen)->toBe([Carbon::now()->getTimestamp(), null])
        ->and((new OperationContext('op-1', 'key-1', 1, afinaOperation(), new DateTimeImmutable()))->lastDispatchedAt)->toBeNull();
});

it('settles an unknown outcome the remote reports as rejected', function () {
    $this->runner->run(afinaOperation(), fn () => throw new RuntimeException('timeout'), $this->recover);

    $result = $this->runner->run(afinaOperation(), $this->effect, fn () => Recovery::failed('Declined by the remote'));

    expect($result->state)->toBe(OperationState::FAILED)
        ->and($result->error)->toBe('Declined by the remote')
        ->and($this->calls)->toBe(0)
        ->and($this->runner->run(afinaOperation(), $this->effect, $this->recover)->state)->toBe(OperationState::FAILED);
});

it('goes back to pending when the request provably was not sent', function () {
    $refused = fn () => throw new OperationNotSentException('Connection refused');

    $result = $this->runner->run(afinaOperation(), $refused, $this->recover);

    expect($result->state)->toBe(OperationState::PENDING)
        ->and($result->retryable())->toBeTrue()
        ->and($result->error)->toBe('OperationNotSentException: Connection refused')
        ->and(afinaOperationRow()->lease_token)->toBeNull();

    $again = $this->runner->run(afinaOperation(), $this->effect, $this->recover);

    expect($again->succeeded())->toBeTrue()
        ->and($again->attempts)->toBe(2)
        ->and($again->error)->toBeNull()
        ->and($this->remote->reads)->toBe(0);
});

it('fails for good on a definite rejection and replays the failure', function () {
    $rejected = fn () => throw new OperationRejectedException('VAT number is invalid');

    $result = $this->runner->run(afinaOperation(), $rejected, $this->recover);

    expect($result->state)->toBe(OperationState::FAILED)
        ->and($result->error)->toBe('OperationRejectedException: VAT number is invalid')
        ->and(afinaOperationRow()->finished_at)->not->toBeNull();

    $again = $this->runner->run(afinaOperation(), $this->effect, $this->recover);

    expect($again->state)->toBe(OperationState::FAILED)
        ->and($again->executed)->toBeFalse()
        ->and($this->calls)->toBe(0);
});

it('refuses an irreversible operation without explicit local authorization', function () {
    $request = afinaOperation(['class' => OperationClass::IRREVERSIBLE, 'scope' => 'erp.order.cancel']);

    expect(fn () => $this->runner->run($request, $this->effect, $this->recover))->toThrow(UnauthorizedOperationException::class)
        ->and(fn () => $this->runner->prepare($request))->toThrow(UnauthorizedOperationException::class)
        ->and($this->calls)->toBe(0)
        ->and(DB::table('afina_operations')->count())->toBe(0);

    $authorized = afinaOperation([
        'class' => OperationClass::IRREVERSIBLE,
        'scope' => 'erp.order.cancel',
        'authorization' => new LocalAuthorization('user:7', 'Customer asked to cancel; password=hunter2'),
    ]);
    $result = $this->runner->run($authorized, $this->effect, $this->recover);
    $stored = json_decode(afinaOperationRow()->request, true);

    expect($result->succeeded())->toBeTrue()
        ->and($authorized->hash)->toBe($request->hash)
        ->and($stored['authorization']['actor_id'])->toBe('user:7')
        ->and($stored['authorization']['reason'])->toBe('Customer asked to cancel; password=' . SecretMask::MASK);
});

it('keeps a stale lease from recording a result', function (Closure $takeover, OperationState $state, mixed $stored) {
    $other = new DatabaseOperationRunner(60);
    $slow = function () use ($other, $takeover) {
        // The call outlives its lease and another worker takes the operation over meanwhile.
        afinaAdvance(61);
        $other->run(afinaOperation(), fn () => ['id' => 'never'], $takeover);

        return ['id' => 'stale'];
    };

    $result = $this->runner->run(afinaOperation(), $slow, $this->recover);
    $row = afinaOperationRow();

    expect($result->fenced)->toBeTrue()
        ->and($result->executed)->toBeTrue()
        ->and($result->state)->toBe($state)
        ->and($result->result)->toBe($stored)
        ->and($row->state)->toBe($state->value)
        ->and($row->result === null ? null : json_decode($row->result, true))->toBe($stored);
})->with([
    'recovered by the other worker' => [fn () => Recovery::found(['id' => 'R-remote']), OperationState::SUCCEEDED, ['id' => 'R-remote']],
    'still unknown' => [fn () => Recovery::inconclusive('Remote search is down'), OperationState::UNKNOWN, null],
]);

it('tells a concurrent caller the operation is running instead of running it twice', function () {
    $inner = null;
    $effect = function (OperationContext $context) use (&$inner) {
        $this->calls++;
        $inner = (new DatabaseOperationRunner(60))->run(afinaOperation(), $this->effect, $this->recover);

        return ['id' => 'R-1'];
    };

    $result = $this->runner->run(afinaOperation(), $effect, $this->recover);

    expect($result->succeeded())->toBeTrue()
        ->and($inner->state)->toBe(OperationState::RUNNING)
        ->and($inner->executed)->toBeFalse()
        ->and($this->calls)->toBe(1)
        ->and($this->remote->reads)->toBe(0);
});

it('refuses to run inside a database transaction', function () {
    expect(fn () => DB::transaction(fn () => $this->runner->run(afinaOperation(), $this->effect, $this->recover)))
        ->toThrow(OperationException::class, 'outside database transactions')
        ->and(DB::table('afina_operations')->count())->toBe(0);
});

it('stores an oversized request body as a placeholder', function () {
    $body = array_fill(0, 120, str_repeat('lorem ipsum ', 80));
    $this->runner->run(afinaOperation(['body' => $body]), $this->effect, $this->recover);
    $stored = json_decode(afinaOperationRow()->request, true);

    expect(strlen(afinaOperationRow()->request))->toBeLessThan(60000)
        ->and($stored['body'])->toStartWith('[omitted: ');
});

it('validates requests and recovery declarations', function () {
    expect(fn () => afinaOperation(['idempotencyKey' => ' ']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => afinaOperation(['idempotencyKey' => 'inv-1 ']))->toThrow(InvalidArgumentException::class, 'whitespace')
        ->and(fn () => afinaOperation(['idempotencyKey' => str_repeat('k', 192)]))->toThrow(InvalidArgumentException::class, 'idempotency key')
        ->and(fn () => afinaOperation(['scope' => str_repeat('s', 65)]))->toThrow(InvalidArgumentException::class, 'scope')
        ->and(fn () => afinaOperation(['connectionId' => str_repeat('c', 37)]))->toThrow(InvalidArgumentException::class, 'connection id')
        ->and(fn () => afinaOperation(['actorId' => str_repeat('a', 65)]))->toThrow(InvalidArgumentException::class, 'actor id')
        ->and(fn () => afinaOperation(['body' => ['amount' => PHP_INT_MAX]]))->toThrow(InvalidArgumentException::class, 'canonical JSON')
        ->and(fn () => new LocalAuthorization('user:7', ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->runner->run(afinaOperation(), $this->effect))->toThrow(InvalidArgumentException::class, 'no recovery callback')
        ->and(fn () => $this->runner->run(afinaOperation(['recovery' => RecoveryStrategy::NONE]), $this->effect, $this->recover))
        ->toThrow(InvalidArgumentException::class, 'declares no recovery')
        ->and(fn () => new DatabaseOperationRunner(0))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('afina_operations')->count())->toBe(0);
});

it('orders operation classes so a caller can enforce a minimum', function () {
    expect(OperationClass::IRREVERSIBLE->atLeast(OperationClass::FINANCIAL_WRITE))->toBeTrue()
        ->and(OperationClass::NORMAL_WRITE->atLeast(OperationClass::FINANCIAL_WRITE))->toBeFalse()
        ->and(OperationClass::READ->atLeast(OperationClass::READ))->toBeTrue();
});

it('tells a package where its operations stand without recording any', function () {
    $runner = new DatabaseOperationRunner();
    $recover = fn () => Recovery::inconclusive('not found yet');
    $runner->run(afinaOperation(), fn () => ['id' => 'R-1'], $recover);

    try {
        $runner->run(afinaOperation(['idempotencyKey' => 'invoice:order-1002']), fn () => throw new RuntimeException('timeout'), $recover);
    } catch (Throwable) {
        // The outcome is what the query below reports.
    }

    expect((new Elcreator\aFina\Operations\OperationQueries())->states(['invoice:order-1001', 'invoice:order-1002', 'invoice:order-1003']))
        ->toEqual(['invoice:order-1001' => OperationState::SUCCEEDED, 'invoice:order-1002' => OperationState::UNKNOWN])
        ->and(DB::table('afina_operations')->count())->toBe(2);
});
