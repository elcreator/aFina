<?php

namespace Elcreator\aFina\Settings;

/** What a change means for one group of work. Not knowing is an answer of its own, never left out or shown as none. */
final readonly class SettingImpact
{
    /** Transactions that start after the change. */
    public const NEW_WORK = 'new_transactions';
    /** Work that waits or was started before the change. */
    public const QUEUED = 'queued_work';
    /** Documents and entries that exist already. */
    public const ISSUED = 'issued_documents';
    public const OTHER = 'other';

    public const NEW_VERSION = 'new_version';
    public const KEEPS_VERSION = 'keeps_version';
    public const REVIEW = 'needs_review';
    public const UNKNOWN = 'unknown';

    /**
     * @param string $area one of the areas above
     * @param string $effect NEW_VERSION, KEEPS_VERSION, REVIEW or UNKNOWN
     * @param string $message a translation key or plain text
     * @param ?int $count how many now; null when not counted
     * @param string $workflow the package or process concerned, such as a consumer id
     */
    public function __construct(public string $area, public string $effect, public string $message, public ?int $count = null, public string $workflow = '')
    {
        if (!in_array($area, [self::NEW_WORK, self::QUEUED, self::ISSUED, self::OTHER], true)
            || !in_array($effect, [self::NEW_VERSION, self::KEEPS_VERSION, self::REVIEW, self::UNKNOWN], true)) {
            throw new \InvalidArgumentException('Unknown area or effect of a setting impact.');
        }
    }

    /** @return array{area: string, effect: string, message: string, count: ?int, workflow: string} */
    public function toArray(): array
    {
        return ['area' => $this->area, 'effect' => $this->effect, 'message' => $this->message, 'count' => $this->count, 'workflow' => $this->workflow];
    }
}
