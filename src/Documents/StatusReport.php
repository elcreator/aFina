<?php

namespace Elcreator\aFina\Documents;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;

/**
 * One status a package reports for one dimension of a document (DocumentStatus), with where it came
 * from. Also what DocumentQueries::history() returns, then with the event it published.
 */
final readonly class StatusReport
{
    public string $at;

    /** Whether $at was left out and is the time of the report. */
    public bool $defaultTime;

    /**
     * @param \DateTimeInterface|string|null $at when the reporting system says it happened (RFC 3339 UTC); now by default
     * @param string|null $reason a short reason, such as a rejection reason or `recipient_not_registered`; secrets are masked when stored
     * @param string|null $source who reported it, such as `peppol`, `ksef` or the provider id
     * @param string|null $actor a person or process at the source, when known
     * @param string|null $evidence a reference to the evidence: a document file id, a provider message id, a UPO number
     * @param bool $applied false for a report older than the dimension's current one, kept in the history only
     */
    public function __construct(
        public string $dimension,
        public string $status,
        \DateTimeInterface|string|null $at = null,
        public ?string $reason = null,
        public ?string $source = null,
        public ?string $actor = null,
        public ?string $evidence = null,
        public ?string $previousStatus = null,
        public bool $applied = true,
        public ?string $eventId = null,
    ) {
        if (!in_array($dimension, DocumentStatus::DIMENSIONS, true)) {
            throw new \InvalidArgumentException('A status dimension is one of ' . implode(', ', DocumentStatus::DIMENSIONS) . '.');
        }

        if (!DocumentStatus::valid($dimension, $status)) {
            throw new \InvalidArgumentException("A {$dimension} status is one of " . implode(', ', DocumentStatus::VALUES[$dimension]) . '.');
        }

        $this->defaultTime = $at === null;
        $at ??= Carbon::now();
        $this->at = $at instanceof \DateTimeInterface ? Timestamp::format($at) : $at;

        if (Timestamp::parse($this->at) === null) {
            throw new \InvalidArgumentException('A status time is an RFC 3339 UTC time with milliseconds or a DateTimeInterface.');
        }

        foreach (['source' => [$source, 64], 'actor' => [$actor, 64], 'evidence' => [$evidence, 191]] as $name => [$value, $max]) {
            if ($value !== null && ($value === '' || mb_strlen($value) > $max)) {
                throw new \InvalidArgumentException("A status {$name} is 1 to {$max} characters.");
            }
        }
    }
}
