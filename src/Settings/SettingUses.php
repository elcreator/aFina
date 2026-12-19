<?php

namespace Elcreator\aFina\Settings;

use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the version of a setting each transaction uses. The first use() fixes it: the version in force at the
 * transaction's business time, whenever the work runs. Every later call, such as a retry after the settings were
 * switched, gets the same version. Work that waited and never asked has no version yet and gets one when it runs.
 */
final class SettingUses
{
    public function __construct(private SettingKinds $kinds, private SettingHistory $history, private SettingRecorder $recorder, private SettingChanges $changes)
    {
    }

    /**
     * The version to work with. Call it before the first write to the service and at every retry, outside database
     * transactions, and stop for a person when the answer needs review: nothing is fixed then.
     *
     * @param ?\DateTimeInterface $at when the transaction took place, such as the time of the order; null: now
     */
    public function use(SettingSubject $transaction, SettingKey $key, ?\DateTimeInterface $at = null): SettingUse
    {
        if ($this->db()->transactionLevel() > 0) {
            throw new \LogicException('Ask for the settings of a transaction outside database transactions, so the version is kept before the remote call.');
        }

        if ($transaction->environment !== $key->environment) {
            throw new \InvalidArgumentException('A transaction uses the settings of its own environment.');
        }

        if (!$this->history->installed()) {
            throw new SettingException(SettingException::NOT_FOUND, 'Run the aFina migrations first.');
        }

        $kind = $this->kinds->get($key->kind);

        // Due a moment ago and not applied yet counts already.
        $this->changes->activateDue();

        if (($stored = $this->row($transaction, $key)) === null) {
            $now = SettingClock::now();
            $at = $at === null || $at > $now ? null : $at;

            foreach ($this->history->open($key) as $change) {
                if ($change->changes($key) && $change->effectiveAt !== null && $change->effectiveAt <= ($at ?? $now)) {
                    return new SettingUse(null, null, review: SettingUse::PLAN_OPEN);
                }
            }

            $this->db()->transaction(function (DbConnection $db) use ($kind, $key, $transaction, $at, $now): void {
                $latest = $this->recorder->observe($key, $kind->read($key, true));
                $version = $at === null ? $latest : $this->history->at($key, $at);
                $basis = $version === null && $latest !== null ? SettingUse::ASSUMED : SettingUse::IN_FORCE;
                $db->table('afina_setting_uses')->insertOrIgnore($transaction->toArray() + [
                    'target' => $key->hash,
                    // 0: the setting did not exist and never had.
                    'revision' => $version->revision ?? ($latest === null ? 0 : 1),
                    'basis' => $basis,
                    'business_at' => $at === null ? null : SettingClock::write($at),
                    'created_at' => SettingClock::write($now),
                ]);
            });
            $stored = $this->row($transaction, $key);
        }

        $latest = $this->history->latest($key);
        $revision = (int) $stored->revision === 0 ? null : $this->history->revision($key, (int) $stored->revision);
        $superseded = ($latest->revision ?? 0) > (int) $stored->revision;

        try {
            $value = $revision === null ? null : $this->changes->real($revision, $kind->read($key));
        } catch (SettingException) {
            return new SettingUse($revision, null, $stored->basis, $superseded, SettingUse::VALUE_GONE);
        }

        return new SettingUse($revision, $value, $stored->basis, $superseded);
    }

    /**
     * The versions a transaction used, for explaining it later; without secrets.
     *
     * @return list<array{purpose: string, basis: string, revision: ?SettingRevision}>
     */
    public function of(string $source, string $entityType, string $entityId, string $environment = ''): array
    {
        if (!$this->history->installed()) {
            return [];
        }

        $rows = $this->db()->table('afina_setting_uses as u')->leftJoin('afina_setting_revisions as r', static fn ($join) => $join->on('r.target', '=', 'u.target')->on('r.revision', '=', 'u.revision'))
            ->where('u.source', $source)->where('u.entity_type', $entityType)->where('u.entity_id', $entityId)->where('u.environment', $environment)
            ->orderBy('u.id')->get(['r.*', 'u.purpose', 'u.basis']);

        return $rows->map(static fn (object $row) => ['purpose' => $row->purpose, 'basis' => $row->basis, 'revision' => $row->id === null ? null : SettingRevision::fromRow($row)])->all();
    }

    private function row(SettingSubject $transaction, SettingKey $key): ?object
    {
        return $this->db()->table('afina_setting_uses')->where($transaction->toArray())->where('target', $key->hash)->first();
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
