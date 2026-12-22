<?php

namespace Elcreator\aFina\Guidance;

/** Asks the address of an official source with a HEAD request. Only the maintainer's report uses it, on request. */
final class StreamLinkProbe implements LinkProbe
{
    public function __construct(private readonly int $timeoutSeconds = 8)
    {
    }

    public function reachable(string $url): bool
    {
        if (!str_starts_with($url, 'https://')) {
            return false;
        }

        $context = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => $this->timeoutSeconds, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 3]]);
        $headers = @get_headers($url, false, $context);
        $status = 0;

        // After redirects the last status line is the answer.
        foreach (is_array($headers) ? $headers : [] as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return $status >= 200 && $status < 400;
    }
}
