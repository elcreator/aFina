<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\SecretMask;

/** One page a provider answered. */
final readonly class SettlementPage
{
    /** Why a page is incomplete: the connection may not read a part of it. */
    public const PERMISSION_MISSING = 'permission_missing';
    /** The provider has not prepared the report yet; reading it later may help. */
    public const REPORT_NOT_READY = 'report_not_ready';
    /** A movement or an amount of it could not be read. */
    public const UNREADABLE_MOVEMENT = 'unreadable_movement';
    public const OTHER = 'other';
    public const REASONS = [self::PERMISSION_MISSING, self::REPORT_NOT_READY, self::UNREADABLE_MOVEMENT, self::OTHER];

    /** Bytes of a note, after secrets are masked. */
    public const NOTE_LIMIT = 200;

    public string $asOf;
    public ?string $note;

    /**
     * @param list<SettlementEntry> $entries
     * @param \DateTimeInterface|string $asOf up to when the provider's data was complete when it answered: the time of the
     *        request, or the time the provider says it last refreshed its reports. Read before the period has ended, a report is partial
     * @param list<SettlementBalance> $balances on any page, once per balance and currency; leave out what is not told
     * @param array<string, mixed>|null $next the cursor of the next page, null after the last one
     * @param bool $complete false when something of this page is missing or could not be read
     * @param string|null $reason of an incomplete page, one of REASONS; null when it is not known
     * @param string|null $note a short text for the operator next to the reason, without ids of customers; secrets in it are masked
     */
    public function __construct(public array $entries, \DateTimeInterface|string $asOf, public array $balances = [], public ?array $next = null, public bool $complete = true,
        public ?string $reason = null, ?string $note = null)
    {
        $this->asOf = $asOf instanceof \DateTimeInterface ? Timestamp::format($asOf) : $asOf;
        $note = $note === null ? '' : SecretMask::redact($note, self::NOTE_LIMIT);
        $this->note = $note === '' ? null : $note;

        if (Timestamp::parse($this->asOf) === null) {
            throw new \InvalidArgumentException('asOf is an RFC 3339 UTC time with milliseconds.');
        }

        if (($reason !== null || $this->note !== null) && ($complete || !in_array($reason, self::REASONS, true))) {
            throw new \InvalidArgumentException('A reason, and a note with it, belong to an incomplete page; the reason is one of SettlementPage::REASONS.');
        }

        foreach ([SettlementEntry::class => $entries, SettlementBalance::class => $balances] as $class => $list) {
            foreach ($list as $item) {
                if (!$item instanceof $class) {
                    throw new \InvalidArgumentException("A settlement page has lists of {$class}.");
                }
            }
        }
    }
}
