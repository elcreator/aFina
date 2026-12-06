<?php

namespace Elcreator\aFina\Checkpoints;

/** The unique key of one afina_checkpoints row; '' is the default scope, never null. */
final readonly class CheckpointScope
{
    public function __construct(
        public string $consumerId,
        public string $cursorType,
        public string $connectionId = '',
        public string $source = '',
        public string $environment = '',
    ) {
        if ($consumerId === '' || strlen($consumerId) > 128 || $cursorType === '' || strlen($cursorType) > 64) {
            throw new \InvalidArgumentException('A checkpoint needs a consumer id of 1 to 128 bytes and a cursor type of 1 to 64.');
        }

        if (strlen($connectionId) > 36 || strlen($source) > 64 || strlen($environment) > 32) {
            throw new \InvalidArgumentException('A checkpoint connection id, source or environment is too long.');
        }
    }

    /** @return array{connection_id: string, source: string, environment: string, consumer_id: string, cursor_type: string} */
    public function toArray(): array
    {
        return [
            'connection_id' => $this->connectionId,
            'source' => $this->source,
            'environment' => $this->environment,
            'consumer_id' => $this->consumerId,
            'cursor_type' => $this->cursorType,
        ];
    }
}
