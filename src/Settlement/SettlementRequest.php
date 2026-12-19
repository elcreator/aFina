<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Events\Timestamp;

/** Which movements to report: those of one account posted from $from until right before $to. */
final readonly class SettlementRequest
{
    public string $from;
    public string $to;

    /** @param array<string, mixed> $cursor of the page before; empty for the first one */
    public function __construct(public SettlementScope $scope, \DateTimeInterface|string $from, \DateTimeInterface|string $to, public array $cursor = [])
    {
        $this->from = $from instanceof \DateTimeInterface ? Timestamp::format($from) : $from;
        $this->to = $to instanceof \DateTimeInterface ? Timestamp::format($to) : $to;

        if (Timestamp::parse($this->from) === null || Timestamp::parse($this->to) === null || $this->from >= $this->to) {
            throw new \InvalidArgumentException('A settlement period has a start before its end, both RFC 3339 UTC times with milliseconds.');
        }
    }

    /** @param array<string, mixed> $cursor */
    public function at(array $cursor): self
    {
        return new self($this->scope, $this->from, $this->to, $cursor);
    }
}
