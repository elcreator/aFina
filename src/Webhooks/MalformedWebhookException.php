<?php

namespace Elcreator\aFina\Webhooks;

/** The request is authentic or unchecked but cannot be read (bad JSON, missing fields): answered 400, never retried. */
final class MalformedWebhookException extends \RuntimeException
{
}
