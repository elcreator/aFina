<?php

namespace Elcreator\aFina\Settings;

use Illuminate\Support\Facades\DB;

/**
 * Writes the versions of settings. Everything that stores a setting calls record() in the transaction of the write,
 * while it holds the setting's row lock: the setting and its history are saved together or not at all.
 */
final class SettingRecorder
{
    public function __construct(private SettingHistory $history)
    {
    }

    /**
     * Records a write. Equal values, in whatever key order, make no version. A setting that was there before the
     * history, or was changed past aFina, gets that version first, so the difference shown is the one of this write.
     *
     * @param SettingState $before as read under the lock
     * @param SettingState $after as stored by the write
     * @return ?int the new revision, null when nothing changed or the migration has not run
     */
    public function record(SettingKey $key, SettingState $before, SettingState $after, SettingDecision $decision): ?int
    {
        if (!$this->history->installed() || SettingRedactor::fingerprint($before->value) === SettingRedactor::fingerprint($after->value)) {
            return null;
        }

        $last = $this->observe($key, $before);
        $was = SettingRedactor::redact($before->value, $before->secrets, $last->hidden ?? []);
        $is = SettingRedactor::redact($after->value, [...$before->secrets, ...$after->secrets], [...($last->hidden ?? []), ...$was->hidden]);

        return $this->append($key, $after, $is, SettingRedactor::diff($before->value, $after->value, $was, $is), $decision, $last);
    }

    /**
     * Makes sure the history ends with the setting as it is stored: records the first version of an unknown setting
     * and one that was written past aFina or in its file. Call it under the setting's row lock.
     *
     * @return ?SettingRevision the version that is stored now; null when there is neither a setting nor a history
     */
    public function observe(SettingKey $key, SettingState $state): ?SettingRevision
    {
        if (!$this->history->installed()) {
            return null;
        }

        $last = $this->history->latest($key);

        if ($last === null && $state->value === null) {
            return null;
        }

        $found = SettingRedactor::redact($state->value, $state->secrets, $last->hidden ?? []);

        if ($last !== null && SettingRedactor::same($last->redacted(), $found)) {
            return $last;
        }

        // Nobody saw the write: no actor and no reason, and the time is the one of finding it.
        $origin = $last === null ? SettingDecision::BASELINE : ($state->managedBy === SettingState::FILE ? SettingDecision::FILE : SettingDecision::OUTSIDE);
        $this->append($key, $state, $found, $last === null ? null : SettingRedactor::diff($last->value, $found->value, $last->redacted(), $found), new SettingDecision(origin: $origin), $last, false);

        return $this->history->latest($key);
    }

    /** Whether the history ends with the setting as it is stored, so observe() would record nothing. */
    public function isCurrent(SettingKey $key, SettingState $state): bool
    {
        $last = $this->history->latest($key);

        return $last === null ? $state->value === null : SettingRedactor::same($last->redacted(), SettingRedactor::redact($state->value, $state->secrets, $last->hidden));
    }

    /** @param ?list<array<string, mixed>> $diff */
    private function append(SettingKey $key, SettingState $state, RedactedValue $value, ?array $diff, SettingDecision $decision, ?SettingRevision $last, bool $timeKnown = true): int
    {
        $now = SettingClock::write(SettingClock::now());
        $json = static fn (mixed $data) => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $changeId = $decision->changeId ?? (int) DB::connection()->table('afina_setting_changes')->insertGetId([
            'status' => SettingChange::APPLIED, 'origin' => $decision->origin, 'actor_id' => $decision->actor, 'reason' => $decision->reason, 'decided_at' => $now, 'applied_at' => $now,
        ]);
        $revision = ($last->revision ?? 0) + 1;
        DB::connection()->table('afina_setting_revisions')->insert([
            'target' => $key->hash,
            'kind' => $key->kind,
            'target_id' => $key->id,
            'environment' => $key->environment,
            'connection_id' => $key->connectionId,
            'label' => mb_substr($state->label, 0, 191),
            'revision' => $revision,
            'change_id' => $changeId,
            'value' => $value->value === null ? null : $json($value->value),
            'hidden' => $value->hidden === [] ? null : $json($value->hidden),
            'diff' => $diff === null ? null : $json($diff),
            'managed_by' => $state->managedBy,
            'version' => $state->version,
            'in_force_at' => $decision->inForceAt === null ? $now : SettingClock::write($decision->inForceAt),
            'time_known' => $timeKnown,
        ]);

        return $revision;
    }
}
