<?php

namespace Elcreator\aFina\Finance\Webhooks;

/** What the Finance webhook route answers. The body never echoes input or internal ids. */
final readonly class WebhookResponse
{
    public function __construct(public int $status, public string $outcome)
    {
    }

    /** @return array{status: string} */
    public function body(): array
    {
        return ['status' => $this->outcome];
    }
}
