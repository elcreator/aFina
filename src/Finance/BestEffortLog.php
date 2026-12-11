<?php

namespace Elcreator\aFina\Finance;

use Psr\Log\LoggerInterface;

/** Logging that never throws: an unwritable log destination must not interrupt a retry or recovery path. */
final class BestEffortLog
{
    /** @param array<string, mixed> $context */
    public static function warning(LoggerInterface $logger, string $message, array $context = []): void
    {
        try {
            $logger->warning($message, $context);
        } catch (\Throwable) {
            // Nothing else can report it.
        }
    }
}
