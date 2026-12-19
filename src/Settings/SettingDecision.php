<?php

namespace Elcreator\aFina\Settings;

use Elcreator\aFina\Security\SecretMask;

/** Who changed a setting, why and how; travels with the write into the history. */
final readonly class SettingDecision
{
    /** Previewed and applied with {@see SettingChanges}. */
    public const DECISION = 'decision';
    /** Saved at once by a form, the console, an agent tool or a package, without a preview. */
    public const DIRECT = 'direct';
    /** Came from the configuration files. */
    public const FILE = 'file';
    /** Came from a connected or hosted service. */
    public const REMOTE = 'remote';
    /** Found different from the last recorded version: written past aFina. Actor and time are not known. */
    public const OUTSIDE = 'outside';
    /** What was stored when the history began. */
    public const BASELINE = 'baseline';

    public ?string $actor;
    public ?string $reason;

    /**
     * @param ?string $actor `manager:5`, `console`, ...; null when not known
     * @param ?string $reason null when none was given
     * @param ?int $changeId the decision the write belongs to; null for a write that is a decision of its own
     * @param ?\DateTimeImmutable $inForceAt since when it counts; null: since the write
     */
    public function __construct(
        ?string $actor = null,
        ?string $reason = null,
        public string $origin = self::DIRECT,
        public ?int $changeId = null,
        public ?\DateTimeImmutable $inForceAt = null,
    ) {
        // What every database takes as text: PostgreSQL refuses NUL bytes and broken UTF-8.
        [$actor, $reason] = array_map(static fn (?string $text) => trim(str_replace("\0", '', mb_scrub((string) $text, 'UTF-8'))), [$actor, $reason]);
        $this->actor = $actor === '' ? null : mb_strcut($actor, 0, 64);
        $this->reason = $reason === '' ? null : SecretMask::redact($reason, 500);
    }

    /** Part of a previewed decision: the write must not set off work (see {@see SettingKind::write()}). */
    public function isPreviewed(): bool
    {
        return $this->origin === self::DECISION;
    }
}
