<?php

namespace Elcreator\aFina\Settings;

/** Why settings were not previewed, applied or activated. The message names settings and fields, never hidden values. */
final class SettingException extends \RuntimeException
{
    /** A setting or the history moved since the preview: nothing was written. Preview again. */
    public const STALE = 'stale';
    /** Set in the configuration files or by a hosted service: changed there, not here. */
    public const MANAGED = 'managed_elsewhere';
    public const INVALID = 'invalid';
    public const NOTHING = 'nothing_to_change';
    public const NOT_FOUND = 'not_found';
    /** The setting has a change waiting for its date already. */
    public const SCHEDULED = 'already_scheduled';
    /** The date has begun already: a change never applies to the past. */
    public const NOT_FUTURE = 'not_future';
    /** A hidden value would be needed that the history does not hold. */
    public const HIDDEN = 'hidden_value';
    /** The installed packages would no longer store what was decided. */
    public const RULES_CHANGED = 'rules_changed';
    /** An accounting decision, which an agent may not take. */
    public const PEOPLE_ONLY = 'people_only';
    /** A planned change met a fault, not a refusal, each time it was to be applied. */
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason, string $message, public readonly ?SettingKey $key = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
