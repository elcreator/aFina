<?php

namespace Elcreator\aFina\Setup;

/** The last answer of a check for a scope, with whether it can still be relied on. */
final readonly class SetupRow
{
    /** A setting changed after the check ran. */
    public const CHANGED = 'changed';
    /** It ran too long ago. */
    public const OLD = 'old';

    /**
     * @param string $check key of the check
     * @param ?string $stale CHANGED, OLD or null
     * @param string $by what started the run: `schedule`, `console`, `manager:5`
     * @param \DateTimeInterface $since since when the status is the same
     */
    public function __construct(
        public string $check,
        public SetupScope $scope,
        public SetupResult $result,
        public ?string $stale,
        public \DateTimeInterface $ranAt,
        public string $by,
        public \DateTimeInterface $since,
    ) {
    }

    /** A gap found earlier is still shown as one; nothing out of date counts as passed. */
    public function status(): SetupStatus
    {
        return $this->stale !== null && in_array($this->result->status, [SetupStatus::PASSED, SetupStatus::INAPPLICABLE], true) ? SetupStatus::UNKNOWN : $this->result->status;
    }
}
