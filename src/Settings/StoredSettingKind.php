<?php

namespace Elcreator\aFina\Settings;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A kind whose values aFina keeps, for settings a package knew only from its configuration file before. While the file
 * sets a value, the file counts and the setting cannot be changed here; otherwise the stored value does.
 *
 * The package reads its setting with value(), or through {@see SettingUses} for a transaction.
 */
abstract class StoredSettingKind implements SettingKind
{
    private const TABLE = 'afina_settings';

    public function __construct(private SettingRecorder $recorder)
    {
    }

    /** What the configuration file sets, null when it leaves the setting open. */
    abstract protected function fileValue(SettingKey $key): mixed;

    /** The setting in the operator's words. */
    abstract protected function label(SettingKey $key): string;

    /** Where the file sets it, such as `cms.settings.aExample.rules`. */
    protected function where(SettingKey $key): string
    {
        return '';
    }

    /** Bytes of text that are published and so never a secret, see {@see SettingState}. */
    protected function openText(): int
    {
        return 0;
    }

    /** The value that counts now, null when nothing is set. */
    public function value(SettingKey $key): mixed
    {
        return $this->read($key)->value;
    }

    public function read(SettingKey $key, bool $lock = false): SettingState
    {
        $file = $this->fileValue($key);

        if ($file !== null) {
            return new SettingState($file, 0, SettingState::FILE, $this->label($key), $this->where($key), openText: $this->openText());
        }

        $row = $this->row($key)->when($lock, static fn ($q) => $q->lockForUpdate())->first();

        return new SettingState($row?->value === null ? null : json_decode($row->value, true, 512, JSON_THROW_ON_ERROR), (int) ($row->version ?? 0), SettingState::MANAGER, $this->label($key), openText: $this->openText());
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        $now = Carbon::now();
        $this->db()->table(self::TABLE)->insertOrIgnore(['kind' => $key->kind, 'setting_id' => self::id($key), 'environment' => $key->environment, 'connection_id' => $key->connectionId, 'version' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $written = $this->row($key)->where('version', $current->version)
            ->update(['value' => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR), 'version' => $current->version + 1, 'updated_at' => $now]);

        if ($written !== 1) {
            throw new SettingException(SettingException::STALE, 'The setting was changed meanwhile.', $key);
        }

        $this->recorder->record($key, $current, new SettingState($value, $current->version + 1, SettingState::MANAGER, $current->label, openText: $this->openText()), $decision);
    }

    public function applied(SettingKey $key, SettingDecision $decision): void
    {
    }

    /** The id as it is, or its hash when it is too long for the index. */
    private static function id(SettingKey $key): string
    {
        return mb_strlen($key->id) > 191 ? 'sha256:' . $key->hash : $key->id;
    }

    private function row(SettingKey $key): \Illuminate\Database\Query\Builder
    {
        return $this->db()->table(self::TABLE)->where('kind', $key->kind)->where('setting_id', self::id($key))->where('environment', $key->environment)->where('connection_id', $key->connectionId);
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection();
    }
}
