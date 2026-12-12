<?php

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afinaBoot();
    Carbon::setTestNow('2026-12-06 10:00:00');
    $this->repository = new CheckpointRepository();
    $this->scope = new CheckpointScope('remote', 'stream', source: 'agent');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('reads no checkpoint and a zero watermark before anything is saved', function () {
    expect($this->repository->get($this->scope))->toBeNull()
        ->and($this->repository->watermark($this->scope))->toBe(0);
});

it('moves the watermark forward only, one revision per move', function () {
    $first = $this->repository->advanceWatermark($this->scope, 5);
    $same = $this->repository->advanceWatermark($this->scope, 5);
    $back = $this->repository->advanceWatermark($this->scope, 3);

    Carbon::setTestNow('2026-12-06 10:05:00');
    $next = $this->repository->advanceWatermark($this->scope, 9);
    $row = DB::table('afina_checkpoints')->where($this->scope->toArray())->first();

    expect($first->watermark())->toBe(5)
        ->and($first->revision)->toBe(1)
        ->and($same->revision)->toBe(1)
        ->and($back->watermark())->toBe(5)
        ->and($next->watermark())->toBe(9)
        ->and($next->revision)->toBe(2)
        ->and($next->lastSuccessAt->toDateTimeString())->toBe('2026-12-06 10:05:00')
        ->and(json_decode($row->cursor, true))->toBe(['to_seq' => 9])
        ->and((int) $row->revision)->toBe(2)
        ->and(DB::table('afina_checkpoints')->count())->toBe(1)
        ->and(fn () => $this->repository->advanceWatermark($this->scope, -1))->toThrow(InvalidArgumentException::class);
});

it('reads and moves a row a package wrote directly, keeping its other cursor keys', function () {
    DB::table('afina_checkpoints')->insert($this->scope->toArray() + [
        'id' => 'cp-1', 'cursor' => json_encode(['to_seq' => 4, 'digest' => 'x']), 'revision' => 1,
        'last_success_at' => '2026-12-06 09:00:00', 'created_at' => '2026-12-06 09:00:00', 'updated_at' => '2026-12-06 09:00:00',
    ]);

    expect($this->repository->watermark($this->scope))->toBe(4)
        ->and($this->repository->get($this->scope)->lastSuccessAt->toDateTimeString())->toBe('2026-12-06 09:00:00');

    $moved = $this->repository->advanceWatermark($this->scope, 6);

    expect($moved->cursor)->toBe(['to_seq' => 6, 'digest' => 'x'])
        ->and($moved->revision)->toBe(2)
        ->and(rtrim(DB::table('afina_checkpoints')->value('id')))->toBe('cp-1');
});

it('keeps scopes apart and runs a locked change that may decline to save', function () {
    $other = new CheckpointScope('remote', 'fanout', source: 'afina');
    $this->repository->advanceWatermark($this->scope, 2);

    $kept = $this->repository->locked($other, static fn ($current) => null);
    $saved = $this->repository->locked($other, static fn ($current) => ['page' => $current->revision + 10]);

    expect($kept->revision)->toBe(0)
        ->and($kept->cursor)->toBe([])
        ->and($saved->cursor)->toBe(['page' => 10])
        ->and($saved->watermark())->toBe(0)
        ->and($this->repository->watermark($this->scope))->toBe(2)
        ->and(DB::table('afina_checkpoints')->count())->toBe(2);
});

it('rolls a failing change back', function () {
    $this->repository->advanceWatermark($this->scope, 2);

    expect(fn () => $this->repository->locked($this->scope, static function () {
        DB::table('afina_checkpoints')->update(['revision' => 99]);

        throw new RuntimeException('stop');
    }))->toThrow(RuntimeException::class);

    expect($this->repository->get($this->scope)->revision)->toBe(1);
});

it('validates the scope', function (array $args) {
    expect(fn () => new CheckpointScope(...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'no consumer' => [['', 'stream']],
    'no cursor type' => [['remote', '']],
    'long environment' => [['remote', 'stream', '', '', str_repeat('e', 33)]],
]);
