<?php

namespace Elcreator\aFina\Review;

/** Sends the kernel's mails to the operator: the digest of reviews and the notice about a held adjustment. Bound to the site's own mail settings; a test swaps it. */
interface DigestMailer
{
    /** @throws ReviewException when the mail was not sent */
    public function send(string $to, string $subject, string $body): void;
}
