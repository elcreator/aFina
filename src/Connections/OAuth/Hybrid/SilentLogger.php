<?php

namespace Elcreator\aFina\Connections\OAuth\Hybrid;

use Hybridauth\Logger\LoggerInterface;

/** hybridauth logs its whole config (client secret, tokens) and responses at debug level: nothing of it is kept. */
final class SilentLogger implements LoggerInterface
{
    public function info($message, array $context = [])
    {
    }

    public function debug($message, array $context = [])
    {
    }

    public function error($message, array $context = [])
    {
    }

    public function log($level, $message, array $context = [])
    {
    }
}
