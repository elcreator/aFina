<?php

namespace Elcreator\aFina\Review;

/** The site's mail settings, through `evo()->sendmail()`, which answers false instead of throwing. */
final class EvoDigestMailer implements DigestMailer
{
    public function send(string $to, string $subject, string $body): void
    {
        try {
            $sent = evo()->sendmail(['to' => $to, 'subject' => $subject, 'body' => $body, 'type' => 'text']);
        } catch (\Throwable $e) {
            throw new ReviewException('The digest was not sent: ' . substr(strrchr('\\' . $e::class, '\\') ?: 'exception', 1));
        }

        if ($sent !== true) {
            throw new ReviewException('The digest was not sent: sendmail failed.');
        }
    }
}
