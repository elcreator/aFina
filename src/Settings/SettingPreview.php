<?php

namespace Elcreator\aFina\Settings;

/** What a set of changes would do, with the token that lets exactly this be applied ({@see SettingChanges::apply()}). */
final readonly class SettingPreview
{
    /** @param list<SettingPreviewItem> $items */
    public function __construct(public string $token, public array $items, public ?EffectiveDate $effective)
    {
    }

    /** Whether apply() would accept it as things stand. */
    public function applicable(): bool
    {
        $changes = false;

        foreach ($this->items as $item) {
            if ($item->problem !== null) {
                return false;
            }

            $changes = $changes || $item->changes();
        }

        return $changes;
    }

    /** @return array<string, mixed> safe to show: no hidden value */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'applicable' => $this->applicable(),
            'effective' => $this->effective === null ? null
                : ['date' => $this->effective->date, 'time_zone' => $this->effective->timeZone, 'at' => $this->effective->at->format('Y-m-d\TH:i:s\Z')],
            'items' => array_map(static fn (SettingPreviewItem $item) => [
                'setting' => $item->key->toArray(),
                'label' => $item->current->label,
                'managed_by' => $item->current->managedBy,
                'where' => $item->current->where,
                'revision' => $item->revision,
                'changed_outside' => $item->outside,
                'current' => $item->shownCurrent->value,
                'proposed' => $item->shownValue->value,
                'diff' => $item->diff,
                'problem' => $item->problem === null ? null : ['reason' => $item->problem->reason, 'message' => $item->problem->getMessage()],
                'open_changes' => array_map(static fn (SettingChange $c) => ['id' => $c->id, 'status' => $c->status, 'effective_on' => $c->effectiveOn, 'time_zone' => $c->timeZone], $item->open),
                'impact' => array_map(static fn (SettingImpact $i) => $i->toArray(), $item->impact),
            ], $this->items),
        ];
    }
}
