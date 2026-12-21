<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Timestamp;

/** One page a provider answered. */
final readonly class SettlementPage
{
    public string $asOf;

    /**
     * @param list<SettlementEntry> $entries
     * @param \DateTimeInterface|string $asOf up to when the provider's data was complete when it answered: the time of the
     *        request, or the time the provider says it last refreshed its reports. Read before the period has ended, a report is partial
     * @param list<SettlementBalance> $balances on any page, once per balance and currency; leave out what is not told
     * @param array<string, mixed>|null $next the cursor of the next page, null after the last one
     * @param bool $complete false when something of this page is missing or could not be read
     */
    public function __construct(public array $entries, \DateTimeInterface|string $asOf, public array $balances = [], public ?array $next = null, public bool $complete = true)
    {
        $this->asOf = $asOf instanceof \DateTimeInterface ? Timestamp::format($asOf) : $asOf;

        if (Timestamp::parse($this->asOf) === null) {
            throw new \InvalidArgumentException('asOf is an RFC 3339 UTC time with milliseconds.');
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
