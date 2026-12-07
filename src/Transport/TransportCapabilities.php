<?php

namespace Elcreator\aFina\Transport;

final readonly class TransportCapabilities
{
    /**
     * @param bool $enabled false keeps the `remote` consumer unregistered
     * @param int $maxBatchSize most records one push may carry
     * @param list<string> $features negotiated feature names, opaque to the kernel
     */
    public function __construct(
        public bool $enabled,
        public int $maxBatchSize = 1,
        public array $features = [],
    ) {
        if ($maxBatchSize < 1 || $maxBatchSize > EventBatch::MAX_RECORDS) {
            throw new \InvalidArgumentException('A batch size is 1 to ' . EventBatch::MAX_RECORDS . '.');
        }
    }

    public static function disabled(): self
    {
        return new self(false);
    }
}
