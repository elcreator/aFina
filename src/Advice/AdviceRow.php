<?php

namespace Elcreator\aFina\Advice;

use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupTarget;

/** One decision and where its professional review stands: the recorded statement, if any, with what it covers. */
final readonly class AdviceRow
{
    /** The review-by day passed. */
    public const DUE_DATE = 'date';
    /** The setting has another value than when it was recorded. */
    public const DUE_CHANGED = 'changed';

    /**
     * @param string $subject the setting id
     * @param ?bool $open whether a setup check still lists the decision as open; null when the checks are not known
     * @param array<string, string> $topicParams for the placeholders of the topic
     * @param ?AdviceState $recorded the state of the statement before it fell due; null while there is none
     * @param ?string $due DUE_DATE or DUE_CHANGED while the state is `due`
     * @param ?string $on the day it was asked or advised, Y-m-d
     * @param ?SetupTarget $target where the check that lists the decision says it is answered; null to open the setting itself
     */
    public function __construct(
        public string $subject,
        public string $connectionId,
        public string $topic,
        public SetupRole $role,
        public AdviceState $state,
        public ?bool $open,
        public ?AdviceState $recorded = null,
        public ?string $due = null,
        public ?string $on = null,
        public ?string $adviser = null,
        public ?string $note = null,
        public ?string $evidence = null,
        public ?string $reviewBy = null,
        public ?string $actor = null,
        public ?string $recordedAt = null,
        public array $topicParams = [],
        public ?SetupTarget $target = null,
    ) {
    }
}
