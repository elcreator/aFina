<?php

namespace Elcreator\aFina\Settings;

/** One recorded version of a setting, without secrets. Never changed afterwards. */
final readonly class SettingRevision
{
    /**
     * @param mixed $value as stored, hidden places masked; null when the setting does not exist in this version
     * @param list<string> $hidden
     * @param ?list<array<string, mixed>> $diff against the version before; null for what was there before the history,
     *        one place `''` with `omitted` when it was too long to keep
     * @param bool $timeKnown false when $inForceAt is only when aFina found the version
     * @param array<string, string> $marks by hidden place, {@see SettingRecorder::seal()}; not for showing
     */
    public function __construct(
        public int $id,
        public SettingKey $key,
        public int $revision,
        public int $changeId,
        public mixed $value,
        public array $hidden,
        public ?array $diff,
        public string $label,
        public string $managedBy,
        public int $version,
        public \DateTimeImmutable $inForceAt,
        public bool $timeKnown,
        public array $marks = [],
    ) {
    }

    public function redacted(): RedactedValue
    {
        return new RedactedValue($this->value, $this->hidden);
    }

    public static function fromRow(object $row): self
    {
        $json = static fn (?string $text) => $text === null ? null : json_decode($text, true, SettingRedactor::DEPTH, JSON_THROW_ON_ERROR);

        return new self((int) $row->id, new SettingKey($row->kind, $row->target_id, $row->environment, $row->connection_id), (int) $row->revision, (int) $row->change_id,
            $json($row->value), $json($row->hidden) ?? [], $json($row->diff), $row->label, $row->managed_by, (int) $row->version,
            SettingClock::read($row->in_force_at), (bool) $row->time_known, $json($row->marks) ?? []);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['setting' => $this->key->toArray(), 'label' => $this->label, 'revision' => $this->revision, 'change_id' => $this->changeId, 'exists' => $this->value !== null,
            'value' => $this->value, 'hidden' => $this->hidden, 'diff' => $this->diff, 'managed_by' => $this->managedBy,
            'in_force_at' => $this->inForceAt->format('Y-m-d\TH:i:s.v\Z'), 'time_known' => $this->timeKnown];
    }
}
