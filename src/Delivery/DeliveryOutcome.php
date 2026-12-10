<?php

namespace Elcreator\aFina\Delivery;

/** What a subscriber reports for one delivery. */
final readonly class DeliveryOutcome
{
    public const SUCCEEDED = 'succeeded';
    public const RETRY = 'retry';
    public const PERMANENT = 'permanent';
    public const PARKED = 'parked';

    /** Wait codes: the service is not taking events now; see wait(). */
    public const INACTIVE = 'inactive';
    public const DEFERRED = 'deferred';
    public const NO_RECEIPT = 'no_receipt';

    /**
     * @param array<string, mixed>|null $receipt
     * @param string $code short machine code for logs, never free text
     * @param bool $waits a retry that costs no attempt
     * @param list<Subject> $wakeOn subjects whose new events wake a parked delivery
     */
    private function __construct(
        public string $kind,
        public string $error = '',
        public ?int $retryAfterSeconds = null,
        public string $remedy = '',
        public ?array $receipt = null,
        public ?int $ledgerIndex = null,
        public ?string $entryHash = null,
        public string $code = '',
        public bool $waits = false,
        public array $wakeOn = [],
        public ?\DateTimeImmutable $until = null,
        public ?\DateTimeImmutable $wakeAt = null,
        public ?ParkRelease $release = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $receipt remote reference to keep with the delivery; no secrets
     * @param int|null $ledgerIndex the remote ledger position, kept in its own column
     * @param string|null $entryHash the remote ledger entry hash, such as `sha256:<hex>`, kept in its own column
     */
    public static function succeeded(?array $receipt = null, ?int $ledgerIndex = null, ?string $entryHash = null): self
    {
        return new self(self::SUCCEEDED, receipt: $receipt, ledgerIndex: $ledgerIndex, entryHash: $entryHash);
    }

    /** @param int|null $retryAfterSeconds a remote hint such as Retry-After; null uses the backoff */
    public static function retry(string $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(self::RETRY, $reason, $retryAfterSeconds);
    }

    /**
     * A retry that does not use up an attempt: the delivery stays pending however long the service
     * is `inactive`; deferred and no-receipt waits only up to the delivery's wait limit
     * (`delivery.wait_limit`, see DeliveryWorker).
     * Repeated waits pause the consumer (see ConsumerPauses).
     *
     * @param string $code self::INACTIVE, self::DEFERRED or self::NO_RECEIPT
     * @param int|null $retryAfterSeconds a remote hint such as Retry-After; null waits one probe interval
     */
    public static function wait(string $code, string $reason, ?int $retryAfterSeconds = null): self
    {
        if (!in_array($code, [self::INACTIVE, self::DEFERRED, self::NO_RECEIPT], true)) {
            throw new \InvalidArgumentException('A wait code is inactive, deferred or no_receipt.');
        }

        return new self(self::RETRY, $reason, $retryAfterSeconds, code: $code, waits: true);
    }

    /**
     * The delivery waits for a known business condition, such as a payment another consumer has not
     * recorded yet: it costs no attempt, does not count for the wait limit, never pauses the consumer
     * and holds back only later events of its own aggregate for this consumer. It runs again as soon
     * as an event of a $wakeOn subject is published (or DeliveryWorker's safety recheck comes, after
     * 1 minute, doubling up to `delivery.park.recheck_max_minutes`). It goes dead with the code
     * `parked_expired` at $until, or `delivery.park.max_days` after it was first parked if that is
     * sooner. Parking again can bring that deadline forward, never move it later.
     *
     * With $wakeAt it runs again at that time instead of the safety rechecks (a wake still runs it
     * sooner; never after the deadline). With $release it ends as done, without calling the
     * subscriber, once the release condition holds (ParkRelease); its subject also wakes it.
     *
     * @param string $code machine code such as `AWAITING_PAYMENT_RECORD` (ErrorCode syntax), filterable like an error code
     * @param string $reason what it waits for, for the operator; no secrets
     * @param array<mixed> $wakeOn one subject or a list of them: `['source' => 'scommerce', 'entity_type' => 'order',
     *                             'entity_id' => '42']`; an empty list wakes only on the recheck
     * @param string|null $remedy what the operator can do meanwhile, as for permanent(): a translation key of your
     *                            package or plain text; kept while the delivery stays parked
     * @param \DateTimeInterface|null $wakeAt when to run it again; null or a past time uses the safety recheck
     */
    public static function park(string $code, string $reason, array $wakeOn, ?\DateTimeInterface $until = null, ?string $remedy = null,
        ?\DateTimeInterface $wakeAt = null, ?ParkRelease $release = null): self
    {
        if (preg_match('/^[A-Z][A-Z0-9_]{2,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('A park code is 3 to 64 upper-case letters, digits and underscores, such as AWAITING_PAYMENT_RECORD.');
        }

        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A park reason is required.');
        }

        $subjects = Subject::list($wakeOn);
        $subjects = $release === null ? $subjects : Subject::list(array_merge(array_map(static fn (Subject $s) => $s->toArray(), $subjects), [$release->subject->toArray()]));

        return new self(self::PARKED, trim($reason), remedy: trim((string) $remedy), code: $code, wakeOn: $subjects,
            until: $until === null ? null : \DateTimeImmutable::createFromInterface($until),
            wakeAt: $wakeAt === null ? null : \DateTimeImmutable::createFromInterface($wakeAt), release: $release);
    }

    /** @param string $code short machine code for logs, such as `rejected` */
    public static function permanent(string $reason, string $remedy = '', string $code = self::PERMANENT): self
    {
        return new self(self::PERMANENT, $reason, remedy: $remedy, code: $code);
    }
}
