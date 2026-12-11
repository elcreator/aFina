<?php

namespace Elcreator\aFina\Webhooks;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WebhookController
{
    public function __construct(private ConnectorWebhookIntake $intake, private int $maxSeconds = 20)
    {
    }

    public function receive(Request $request, string $publicId): JsonResponse
    {
        if ($this->maxSeconds > 0 && function_exists('set_time_limit')) {
            @set_time_limit($this->maxSeconds);
        }

        // Cheap pre-check: refuse a declared oversize body before reading it.
        $declared = (int) $request->headers->get('content-length', '0');
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        $result = $declared > $this->intake->maxBodyBytes()
            ? $this->intake->tooLarge($publicId)
            : $this->intake->handle($publicId, new WebhookRequest($request->getContent(), $headers, clientIp: $request->ip()));

        return new JsonResponse($result->body === [] ? new \stdClass() : $result->body, $result->status);
    }
}
