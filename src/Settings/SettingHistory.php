<?php

namespace Elcreator\aFina\Settings;

use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads the recorded versions of settings and the decisions behind them. Values come without secrets. */
final class SettingHistory
{
    public const MAX_PAGE = 200;

    private bool $installed = false;

    /** False until the migration ran: settings are then saved as before, without a history. */
    public function installed(): bool
    {
        return $this->installed = $this->installed || $this->db()->getSchemaBuilder()->hasTable('afina_setting_uses');
    }

    /** @param bool $lock read what is committed now, not what the caller's transaction saw first */
    public function latest(SettingKey $key, bool $lock = false): ?SettingRevision
    {
        return $this->one($this->of($key)->orderByDesc('revision')->when($lock, static fn (Builder $q) => $q->lockForUpdate()));
    }

    public function revision(SettingKey $key, int $revision): ?SettingRevision
    {
        return $this->one($this->of($key)->where('revision', $revision));
    }

    /**
     * The version in force at a moment; null before the first recorded one, when nobody knows. The answer is what the
     * history says, not proof of what a transaction used: see {@see SettingUses} for that.
     */
    public function at(SettingKey $key, \DateTimeInterface $time): ?SettingRevision
    {
        return $this->one($this->of($key)->where('in_force_at', '<=', SettingClock::write($time))->orderByDesc('revision'));
    }

    /** @return list<SettingRevision> newest first */
    public function revisions(SettingKey $key, int $limit = 50, ?int $before = null): array
    {
        return $this->many($this->of($key)->when($before !== null, static fn (Builder $q) => $q->where('revision', '<', $before))
            ->orderByDesc('revision')->limit(max(1, min(self::MAX_PAGE, $limit))));
    }

    /** @return list<SettingRevision> the versions one change made */
    public function revisionsOf(int $changeId): array
    {
        return $this->many($this->table()->where('change_id', $changeId)->orderBy('id'));
    }

    public function change(int $id): ?SettingChange
    {
        $row = $this->changes()->where('id', $id)->first();

        return $row === null ? null : SettingChange::fromRow($row);
    }

    /**
     * @param ?string $status one of the SettingChange statuses
     * @return list<SettingChange> newest first
     */
    public function recent(?string $status = null, int $limit = 50, ?int $before = null): array
    {
        return $this->changes()->when($status !== null, static fn (Builder $q) => $q->where('status', $status))
            ->when($before !== null, static fn (Builder $q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(max(1, min(self::MAX_PAGE, $limit)))->get()->map(SettingChange::fromRow(...))->all();
    }

    /**
     * Changes that wait for their date, or for a person since it came.
     *
     * @return list<SettingChange>
     */
    public function open(?SettingKey $key = null): array
    {
        $open = $this->changes()->whereIn('status', [SettingChange::SCHEDULED, SettingChange::NEEDS_REVIEW])->orderBy('effective_at')->orderBy('id')
            ->get()->map(SettingChange::fromRow(...));

        return $open->filter(static fn (SettingChange $c) => $key === null || $c->proposes($key))->values()->all();
    }

    private function of(SettingKey $key): Builder
    {
        return $this->table()->where('target', $key->hash);
    }

    private function one(Builder $query): ?SettingRevision
    {
        $row = $this->installed() ? $query->first() : null;

        return $row === null ? null : SettingRevision::fromRow($row);
    }

    /** @return list<SettingRevision> */
    private function many(Builder $query): array
    {
        return $query->get()->map(SettingRevision::fromRow(...))->all();
    }

    private function table(): Builder
    {
        return $this->db()->table('afina_setting_revisions');
    }

    private function changes(): Builder
    {
        return $this->db()->table('afina_setting_changes');
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
