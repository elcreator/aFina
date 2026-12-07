<?php

namespace Elcreator\aFina\Checkpoints;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads and moves afina_checkpoints cursors. Every change runs in a transaction that
 * holds the scope's row lock, so concurrent writers of one scope take turns and a
 * watermark never moves backwards. The cursor is a JSON object; a stream watermark
 * is kept under self::WATERMARK.
 */
final class CheckpointRepository
{
    public const WATERMARK = 'to_seq';

    public function __construct(private ?string $connection = null)
    {
    }

    public function get(CheckpointScope $scope): ?Checkpoint
    {
        $row = $this->db()->table('afina_checkpoints')->where($scope->toArray())->first();

        return $row === null ? null : self::hydrate($scope, $row);
    }

    /** The scope's stream watermark; 0 when it has none yet. */
    public function watermark(CheckpointScope $scope): int
    {
        return $this->get($scope)?->watermark() ?? 0;
    }

    /**
     * Moves the watermark to $position unless it is already there or further.
     *
     * @return Checkpoint the checkpoint after the call
     */
    public function advanceWatermark(CheckpointScope $scope, int $position): Checkpoint
    {
        if ($position < 0) {
            throw new \InvalidArgumentException('A watermark is a stream position, 0 or more.');
        }

        return $this->locked($scope, static fn (Checkpoint $current) => $position > $current->watermark()
            ? [self::WATERMARK => $position] + $current->cursor
            : null);
    }

    /**
     * Runs $change with the scope's row locked, creating the row first when it is missing.
     * A returned cursor is saved with the next revision; null leaves the row as it is.
     * Database work in $change joins the same transaction.
     *
     * @param \Closure(Checkpoint): (array<string, mixed>|null) $change
     */
    public function locked(CheckpointScope $scope, \Closure $change): Checkpoint
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $scope, $change) {
            $query = fn () => $db->table('afina_checkpoints')->where($scope->toArray());

            if (!$query()->exists()) {
                $now = Carbon::now();
                // A concurrent creator wins on the unique scope index; its row is locked below.
                $db->table('afina_checkpoints')->insertOrIgnore($scope->toArray() + [
                    'id' => (string) Str::uuid(), 'cursor' => null, 'revision' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $row = $query()->lockForUpdate()->first();
            $current = self::hydrate($scope, $row);
            $cursor = $change($current);

            if ($cursor === null) {
                return $current;
            }

            $now = Carbon::now();
            $query()->update([
                'cursor' => json_encode($cursor, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'revision' => $current->revision + 1,
                'last_success_at' => $now,
                'updated_at' => $now,
            ]);

            return new Checkpoint($scope, $cursor, $current->revision + 1, $now);
        });
    }

    private static function hydrate(CheckpointScope $scope, object $row): Checkpoint
    {
        $cursor = is_string($row->cursor) ? json_decode($row->cursor, true) : null;

        return new Checkpoint(
            $scope,
            is_array($cursor) ? $cursor : [],
            (int) $row->revision,
            $row->last_success_at === null ? null : Carbon::parse($row->last_success_at),
        );
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
