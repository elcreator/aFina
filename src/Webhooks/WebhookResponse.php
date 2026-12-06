<?php

namespace Elcreator\aFina\Webhooks;

final readonly class WebhookResponse
{
    /** @param array<string, string> $body */
    public function __construct(public int $status, public array $body = [])
    {
    }
}
