<?php

namespace Elcreator\aFina\Transport;

/**
 * The site owner's answer, when the transport is connected, to whether the service may
 * have events from before the connection: none() or days(N). The site owner decides
 * whether sharing them is lawful for their data; there is no silent default.
 */
final readonly class HistoryDecision
{
    public const NONE = 'none';
    public const DAYS = 'days';

    /** @param int $days 0 for none */
    private function __construct(
        public string $mode,
        public int $days,
        public string $actorId,
        public string $reason,
    ) {
        if ($actorId === '' || strlen($actorId) > 64) {
            throw new \InvalidArgumentException('An actor id is 1 to 64 bytes.');
        }
    }

    /** Nothing from before the decision: the start mark is the stream head at that moment. */
    public static function none(string $actorId, string $reason = ''): self
    {
        return new self(self::NONE, 0, trim($actorId), trim($reason));
    }

    /** Events recorded in the $days days before the decision, through the history lane. */
    public static function days(int $days, string $actorId, string $reason = ''): self
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('A history period is at least 1 day.');
        }

        return new self(self::DAYS, $days, trim($actorId), trim($reason));
    }

    /** `none` or `days:N`, as recorded. */
    public function code(): string
    {
        return $this->mode === self::NONE ? self::NONE : self::DAYS . ':' . $this->days;
    }
}
