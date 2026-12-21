<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;

/** Who tells a later observation of a document, when it was read and what proves it. Use ids and codes, no names. */
final readonly class ObservedBy
{
    public string $seenAt;
    public ?string $occurredAt;

    /**
     * @param string $source who read it and how, such as `zoho`, `zoho.webhook` or `manager`
     * @param \DateTimeInterface|string|null $seenAt when the reading began (RFC 3339 UTC); now by default
     * @param \DateTimeInterface|string|null $occurredAt when the service says it happened; null when it does not say, never a guess
     * @param string|null $actor who did it in the service, as an id such as `user:12`; null when not known
     * @param string|null $reason a short text of the service; secrets are masked when stored
     * @param string|null $evidence a reference to the proof: an event id, a log entry, a document file id
     * @param string|null $reconciliationId the ReconciliationRecord::$id whose reading showed it
     */
    public function __construct(
        public string $source,
        \DateTimeInterface|string|null $seenAt = null,
        \DateTimeInterface|string|null $occurredAt = null,
        public ?string $actor = null,
        public ?string $reason = null,
        public ?string $evidence = null,
        public ?string $reconciliationId = null,
    ) {
        $this->seenAt = self::time($seenAt ?? Carbon::now());
        $this->occurredAt = $occurredAt === null ? null : self::time($occurredAt);

        if (preg_match(DocumentChange::PROVIDER, $source) !== 1) {
            throw new \InvalidArgumentException('The source of an observation is a lowercase id.');
        }

        foreach (['actor' => [$actor, 64], 'evidence' => [$evidence, 191], 'reconciliationId' => [$reconciliationId, 36]] as $name => [$value, $max]) {
            if ($value !== null && (trim($value) === '' || mb_strlen($value) > $max)) {
                throw new \InvalidArgumentException("An observation's {$name} is 1 to {$max} characters.");
            }
        }
    }

    private static function time(\DateTimeInterface|string $at): string
    {
        $at = $at instanceof \DateTimeInterface ? Timestamp::format($at) : $at;

        return Timestamp::parse($at) === null ? throw new \InvalidArgumentException('An observation time is an RFC 3339 UTC time with milliseconds or a DateTimeInterface.') : $at;
    }
}
