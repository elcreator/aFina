<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Guidance\SettingId;

/** A decision the owner has not taken yet. Left out once it is taken. */
final readonly class OpenQuestion
{
    public SettingId $id;

    /**
     * @param SettingId|string $id the setting or question it is about; its help and link are used
     * @param string $text the question, translation key or text
     * @param SetupRole $who whom to ask
     * @param bool $blocks whether the affected work waits for the answer
     * @param string $affects the work it touches
     * @param ?SetupTarget $target where it is answered, when that is not the setting itself
     */
    public function __construct(
        SettingId|string $id,
        public string $text,
        public SetupRole $who = SetupRole::ACCOUNTANT,
        public bool $blocks = false,
        public string $affects = '',
        public ?SetupTarget $target = null,
        public ?\DateTimeInterface $deadline = null,
        public string $deadlineSource = '',
    ) {
        $this->id = is_string($id) ? SettingId::parse($id) : $id;
    }
}
