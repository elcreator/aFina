<?php

namespace Elcreator\aFina\Settings;

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Writes the versions of settings. Everything that stores a setting calls record() in the transaction of the write,
 * while it holds the setting's row lock: the setting and its history are saved together or not at all.
 */
final class SettingRecorder
{
    private const MARK = 'setting-history';

    /** A longer difference is left out, so the history never needs a much larger statement than the setting did. */
    private const MAX_DIFF_BYTES = 262144;

    /** @param ?\Closure(): Crypt $crypt null, or one that throws CryptException: hidden values get no marks */
    public function __construct(private SettingHistory $history, private ?\Closure $crypt = null)
    {
    }

    /** Whether writes are recorded: the migration ran. */
    public function installed(): bool
    {
        return $this->history->installed();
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

        try {
            return DB::connection()->transaction(fn () => $this->add($key, $before, $after, $decision, $this->history->latest($key)));
        } catch (UniqueConstraintViolationException) {
            // MySQL shows a transaction that read before the state of then, without a version recorded meanwhile.
            return $this->add($key, $before, $after, $decision, $this->history->latest($key, true));
        }
    }

    private function add(SettingKey $key, SettingState $before, SettingState $after, SettingDecision $decision, ?SettingRevision $last): int
    {
        $last = $this->caughtUp($key, $before, $last);
        $was = SettingRedactor::redact($before->value, $before->secrets, $last->hidden ?? [], $before->openText);
        $is = SettingRedactor::redact($after->value, [...$before->secrets, ...$after->secrets], [...($last->hidden ?? []), ...$was->hidden], $after->openText);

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

        return $this->caughtUp($key, $state, $this->history->latest($key));
    }

    private function caughtUp(SettingKey $key, SettingState $state, ?SettingRevision $last): ?SettingRevision
    {
        if ($last === null && $state->value === null) {
            return null;
        }

        $found = SettingRedactor::redact($state->value, $state->secrets, $last->hidden ?? [], $state->openText);

        $moved = $last === null ? [] : $this->moved($last, $state, $last->version, $found->hidden);

        if ($last !== null && $moved === [] && SettingRedactor::same($last->redacted(), $found)) {
            return $last;
        }

        // Nobody saw the write: no actor and no reason, and the time is the one of finding it.
        $origin = $last === null ? SettingDecision::BASELINE : ($state->managedBy === SettingState::FILE ? SettingDecision::FILE : SettingDecision::OUTSIDE);
        $this->append($key, $state, $found, $last === null ? null
            : SettingRedactor::diff(SettingRedactor::fill($last->value, $state->value, array_values(array_diff($last->hidden, $moved))), $state->value, $last->redacted(), $found), new SettingDecision(origin: $origin), $last, false);

        return $this->history->latest($key);
    }

    /** Whether the history ends with the setting as it is stored, so observe() would record nothing. */
    public function isCurrent(SettingKey $key, SettingState $state): bool
    {
        $last = $this->history->latest($key);

        if ($last === null) {
            return $state->value === null;
        }

        $found = SettingRedactor::redact($state->value, $state->secrets, $last->hidden, $state->openText);

        return $this->moved($last, $state, $last->version, $found->hidden) === [] && SettingRedactor::same($last->redacted(), $found);
    }

    /**
     * The hidden places whose value in the setting as it is stored is not the one of the version, or may not be. The
     * marks tell; a place without one that can be checked counts as moved when the setting's own revision number is not
     * the one last seen, because then somebody wrote to it.
     *
     * @param int $seen the setting's own revision number when its hidden values were last known
     * @param list<string> $also places hidden now that the version may still show
     * @return list<string>
     */
    public function moved(SettingRevision $version, SettingState $state, int $seen, array $also = []): array
    {
        $crypt = $this->crypt();
        $moved = [];

        foreach (array_unique([...$version->hidden, ...$also]) as $path) {
            $now = SettingRedactor::at($state->value, $path);
            $was = SettingRedactor::at($version->value, $path);

            // Added or removed: everybody sees that.
            if ($now === null || $was === null) {
                continue;
            }

            if (in_array($path, $version->hidden, true)) {
                // Never hidden: an empty value or a switch.
                $same = in_array($now[0], [null, '', [], true, false], true) ? false
                    : (isset($version->marks[$path]) ? $crypt?->checkMark($version->marks[$path], self::marked($version->key, $path, $now[0]), self::MARK) : null);
            } else {
                $same = array_filter($version->hidden, static fn (string $hidden) => str_starts_with($hidden, $path . '/')) === []
                    ? SettingRedactor::fingerprint($was[0]) === SettingRedactor::fingerprint($now[0]) : null;
            }

            if (!($same ?? $state->version === $seen)) {
                $moved[] = $path;
            }
        }

        return $moved;
    }

    /**
     * Marks of the hidden values of a setting, to see later whether they are still the same: an HMAC under the site's
     * key, bound to the setting and the place. Nobody can guess a value from it without the key.
     *
     * @param list<string> $hidden
     * @return array<string, string> by place; empty without a usable key
     */
    public function seal(SettingKey $key, #[\SensitiveParameter] mixed $value, array $hidden): array
    {
        $crypt = $hidden === [] ? null : $this->crypt();
        $marks = [];

        foreach ($crypt === null ? [] : $hidden as $path) {
            if (($real = SettingRedactor::at($value, $path)) !== null) {
                $marks[$path] = $crypt->mark(self::marked($key, $path, $real[0]), self::MARK);
            }
        }

        return $marks;
    }

    private static function marked(SettingKey $key, string $path, mixed $value): string
    {
        return json_encode([$key->hash, $path, SettingRedactor::fingerprint($value)], JSON_THROW_ON_ERROR);
    }

    private function crypt(): ?Crypt
    {
        try {
            return $this->crypt === null ? null : ($this->crypt)();
        } catch (CryptException) {
            return null;
        }
    }

    /** Free text as the columns take it: a site on MySQL's three-byte utf8 has no room for an emoji. */
    private static function text(?string $text): ?string
    {
        $db = DB::connection();

        return $text !== null && in_array($db->getDriverName(), ['mysql', 'mariadb'], true) && in_array($db->getConfig('charset'), ['utf8', 'utf8mb3'], true)
            ? preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', $text) : $text;
    }

    /** @param ?list<array<string, mixed>> $diff */
    private function append(SettingKey $key, SettingState $state, RedactedValue $value, ?array $diff, SettingDecision $decision, ?SettingRevision $last, bool $timeKnown = true): int
    {
        $now = SettingClock::write(SettingClock::now());
        // ASCII only, like the settings themselves: some MySQL sites still use the three-byte utf8.
        $json = static fn (mixed $data) => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES, SettingRedactor::DEPTH);
        $changeId = $decision->changeId ?? (int) DB::connection()->table('afina_setting_changes')->insertGetId([
            'status' => SettingChange::APPLIED, 'origin' => $decision->origin, 'actor_id' => self::text($decision->actor), 'reason' => self::text($decision->reason), 'decided_at' => $now, 'applied_at' => $now,
        ]);
        $revision = ($last->revision ?? 0) + 1;
        $marks = $this->seal($key, $state->value, $value->hidden);
        $diff = $diff === null ? null : $json($diff);

        // Both sides of an open text, each letter of two bytes written as six.
        if ($diff !== null && strlen($diff) > max(self::MAX_DIFF_BYTES, 8 * $state->openText)) {
            $diff = $json([['path' => '', 'change' => 'changed', 'old' => null, 'new' => null, 'omitted' => true]]);
        }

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
            'marks' => $marks === [] ? null : $json($marks),
            'diff' => $diff,
            'managed_by' => $state->managedBy,
            'version' => $state->version,
            'in_force_at' => $decision->inForceAt === null ? $now : SettingClock::write($decision->inForceAt),
            'time_known' => $timeKnown,
        ]);

        return $revision;
    }
}
