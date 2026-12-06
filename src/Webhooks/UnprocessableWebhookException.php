<?php

namespace Elcreator\aFina\Webhooks;

/** The event is authentic but cannot be turned into a fact (unknown type, bad shape). It is quarantined, not retried. */
final class UnprocessableWebhookException extends \RuntimeException
{
}
