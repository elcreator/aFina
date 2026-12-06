<?php

namespace Elcreator\aFina\Events;

final readonly class PublishResult
{
    /**
     * @param list<string> $consumers consumer ids holding a delivery for the event
     * @param bool $duplicate the event id was already stored with the same content; nothing new was written
     * @param bool $joinedTransaction written inside a transaction the caller opened on the same connection
     */
    public function __construct(
        public EventRecord $record,
        public array $consumers,
        public bool $duplicate,
        public bool $joinedTransaction,
    ) {
    }
}
